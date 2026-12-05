<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The core's own RGPD provider (chantier #1672 IT-02) on the production
 * engine and the real schema: the order of its deletes is decided by
 * foreign keys SQLite does not enforce by default — `member_photos` before
 * `files`, `member_years` before `members`, a merged record unlinked before
 * its root — and it must remove one person without touching another.
 */
#[Group('database')]
final class CorePersonalDataOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2026-2027', '2026-09-01', '2027-08-31')");
        $this->yearId = (int) $this->pdo->lastInsertId();
    }

    public function testTheResolverFollowsMergesAndNeverTakesAChildsAddressAsTheirOwn(): void
    {
        $root = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', 'parent@example.org');
        $absorbed = $this->member('DESK-1B', 'DUPONT', 'Léa', '2014-03-02', null);
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ?, merged_at = NOW() WHERE id = ?')
            ->execute([$root, $absorbed]);
        $account = $this->account('Parent@Example.org');

        $resolver = new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption));

        $fromAbsorbed = $resolver->forMember($absorbed);
        $this->assertNotNull($fromAbsorbed);
        $this->assertSame([$root, $absorbed], $fromAbsorbed->memberIds());
        $this->assertSame([], $fromAbsorbed->emailAddresses(), 'A child\'s address is often a parent\'s.');
        $this->assertSame([], $fromAbsorbed->userAccountIds());
        $this->assertCount(1, $fromAbsorbed->nameDobKeys(), 'One person, one key, however the name was typed.');

        $fromAccount = $resolver->forUserAccount($account);
        $this->assertNotNull($fromAccount);
        $this->assertSame(['parent@example.org'], $fromAccount->emailAddresses());

        $fromAddress = $resolver->forEmailAddress(' PARENT@example.org ');
        $this->assertNotNull($fromAddress);
        $this->assertSame([$account], $fromAddress->userAccountIds());

        $this->assertNull($resolver->forMember(999999));
        $this->assertNull($resolver->forUserAccount(999999));
        $this->assertNull($resolver->forEmailAddress('  '));
    }

    public function testTheExportGivesThePersonTheirDataInFrench(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', 'lea@example.org');
        $this->note($member, 'Allergique aux arachides');
        $this->photo($member, 'members/photos/lea.jpg');

        $export = $this->provider()->export(new PrivacySubject([$member]));

        $titles = array_map(static fn($b) => $b->title, $export->blocks);
        $this->assertSame(['Fiche de membre', 'Années scoutes', 'Adresses', 'Notes internes du staff'], $titles);
        $this->assertSame('Léa', $export->blocks[1]->records[0]['Prénom']);
        $this->assertSame('Rue des Tilleuls', $export->blocks[2]->records[0]['Rue']);
        $this->assertSame('Allergique aux arachides', $export->blocks[3]->records[0]['Note']);
        $this->assertSame(['members/photos/lea.jpg'], array_map(static fn($f) => $f->relativePath, $export->files));
    }

    public function testThePreviewWritesNothingAndSaysWhatItKeeps(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->note($member, 'Note');
        $before = $this->counts();

        $preview = $this->provider()->erasurePreview(new PrivacySubject([$member]), self::context());

        $this->assertSame($before, $this->counts());
        $this->assertSame(1, self::line($preview, 'member_notes'));
        $this->assertSame(1, self::line($preview, 'member_years'));
        $this->assertSame(1, self::line($preview, 'members'));
        $this->assertTrue($preview->hasUnknownCount(), 'The Desk files are kept, their content uncounted.');
    }

    public function testErasingAMemberRemovesThemAndTheirMergedRecordsAndNobodyElse(): void
    {
        $lea = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $absorbed = $this->member('DESK-1B', 'Dupont', 'Lea', '2014-03-02', null);
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ?, merged_at = NOW() WHERE id = ?')
            ->execute([$lea, $absorbed]);
        $this->note($lea, 'Note sur Léa');
        $this->photo($lea, 'members/photos/lea.jpg');
        $this->document($absorbed, 'members/documents/lea.pdf');
        $account = $this->account('staff@example.org');
        $this->notification($account, $lea);

        $other = $this->member('DESK-2', 'Martin', 'Tom', '2013-01-01', null);
        $this->note($other, 'Note sur Tom');
        $this->photo($other, 'members/photos/tom.jpg');
        $this->notification($account, $other);

        $subject = (new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption)))->forMember($lea);
        $this->assertNotNull($subject);
        $provider = $this->provider();
        $preview = $provider->erasurePreview($subject, self::context());

        $this->pdo->beginTransaction();
        $result = $provider->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();

        $this->assertSame(0, $this->countWhere('members', 'id IN (?, ?)', [$lea, $absorbed]));
        $this->assertSame(0, $this->countWhere('member_years', 'member_id IN (?, ?)', [$lea, $absorbed]));
        $this->assertSame(0, $this->countWhere('member_notes', 'member_id = ?', [$lea]));
        $this->assertSame(0, $this->countWhere('notifications', 'member_id = ?', [$lea]));
        $this->assertSame(0, $this->countWhere('files', "relative_path LIKE 'members/%/lea.%'", []));
        $this->assertEqualsCanonicalizing(
            ['members/photos/lea.jpg', 'members/documents/lea.pdf'],
            array_map(static fn($f) => $f->relativePath, $result->filesToDelete),
            'The files go after the commit, by the engine — never inside the transaction.'
        );

        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$other]), 'Another member is untouched.');
        $this->assertSame(1, $this->countWhere('member_notes', 'member_id = ?', [$other]));
        $this->assertSame(1, $this->countWhere('member_photos', 'member_id = ?', [$other]));
        $this->assertSame(1, $this->countWhere('notifications', 'member_id = ?', [$other]));
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$account]), 'The staff\'s account is not the member\'s.');
    }

    public function testErasingAnAccountTakesItsAddressTracesAndCascadesButNotTheJournal(): void
    {
        $account = $this->account('parent@example.org');
        $this->notification($account, null);
        $photo = $this->file('accounts/parent.jpg', null);
        $this->pdo->prepare('INSERT INTO user_account_photos (user_account_id, file_id) VALUES (?, ?)')->execute([$account, $photo]);
        $index = $this->encryption->blindIndex('parent@example.org', 'email');
        $this->pdo->prepare('INSERT INTO magic_links (email_blind_index, token_hash, expires_at) VALUES (?, ?, NOW())')
            ->execute([$index, str_repeat('c', 64)]);
        $this->pdo->prepare('INSERT INTO mail_send_receipts (email_blind_index, last_send_at) VALUES (?, NOW())')->execute([$index]);
        $otherIndex = $this->encryption->blindIndex('other@example.org', 'email');
        $this->pdo->prepare('INSERT INTO mail_send_receipts (email_blind_index, last_send_at) VALUES (?, NOW())')->execute([$otherIndex]);
        // No foreign key: nothing took them with the account before IT-04.
        $this->pdo->prepare('INSERT INTO push_subscription_request_log (user_account_id) VALUES (?)')->execute([$account]);
        $this->pdo->prepare("INSERT INTO security_alert_slots (user_account_id, kind, slot, claimed_at) VALUES (?, 'login', 1, NOW())")
            ->execute([$account]);

        $subject = new PrivacySubject([], [$account], ['parent@example.org']);
        $provider = $this->provider();
        $preview = $provider->erasurePreview($subject, self::context());
        $this->assertSame(1, self::line($preview, 'magic_links'));
        $this->assertSame(1, self::line($preview, 'account_files'));
        $this->assertSame(1, self::line($preview, 'push_subscription_requests'));
        $this->assertSame(1, self::line($preview, 'security_alert_slots'));

        $this->pdo->beginTransaction();
        $result = $provider->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();

        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('notifications', 'user_account_id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$photo]));
        $this->assertSame(0, $this->countWhere('magic_links', 'email_blind_index = ?', [$index]));
        $this->assertSame(0, $this->countWhere('mail_send_receipts', 'email_blind_index = ?', [$index]));
        $this->assertSame(1, $this->countWhere('mail_send_receipts', 'email_blind_index = ?', [$otherIndex]));
        $this->assertSame(0, $this->countWhere('push_subscription_request_log', 'user_account_id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('security_alert_slots', 'user_account_id = ?', [$account]));
        $this->assertSame(['accounts/parent.jpg'], array_map(static fn($f) => $f->relativePath, $result->filesToDelete));
    }

    public function testErasingExecutesOnlyTheLinesThePlanApproved(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->note($member, 'Note');
        $subject = new PrivacySubject([$member]);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $notesOnly = new ErasurePlan('core', array_values(array_filter(
            $preview->lines,
            static fn($line) => $line->key === 'member_notes'
        )));

        $this->provider()->erase($subject, $notesOnly, self::context());

        $this->assertSame(0, $this->countWhere('member_notes', 'member_id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('member_years', 'member_id = ?', [$member]));
    }

    public function testAMemberIsNeverErasedWhileThePlanKeepsTheirFiles(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->photo($member, 'members/photos/lea.jpg');
        $subject = new PrivacySubject([$member]);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $withoutFiles = new ErasurePlan('core', array_values(array_filter(
            $preview->lines,
            static fn($line) => $line->key !== 'member_files'
        )));

        $this->expectException(\LogicException::class);

        $this->provider()->erase($subject, $withoutFiles, self::context());
    }

    private function provider(): CorePersonalDataProvider
    {
        return new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption));
    }

    private static function context(): ErasureContext
    {
        return new ErasureContext(ErasureOrigin::Request, new \DateTimeImmutable('2026-12-02 10:00:00'));
    }

    private static function line(ErasurePreview $preview, string $key): ?int
    {
        foreach ($preview->lines as $line) {
            if ($line->key === $key) {
                return $line->count;
            }
        }
        self::fail("No preview line {$key}.");
    }

    private function member(string $deskId, string $last, string $first, string $birthDate, ?string $email): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                birth_date_encrypted, email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->yearId,
            $this->encryption->encrypt($first, 'member_years.first_name'),
            $this->encryption->encrypt($last, 'member_years.last_name'),
            $this->encryption->encrypt($birthDate, 'member_years.birth_date'),
            $email === null ? null : $this->encryption->encrypt($email, 'member_years.email'),
            $email === null ? null : $this->encryption->blindIndex($email, 'email'),
        ]);
        $yearRow = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO member_addresses (member_year_id, address_type, street_encrypted) VALUES (?, 'main', ?)"
        )->execute([$yearRow, $this->encryption->encrypt('Rue des Tilleuls', 'member_addresses.street')]);

        return $memberId;
    }

    private function account(string $email): int
    {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
            $this->encryption->encrypt($normalized, 'user_accounts.email'),
            $this->encryption->blindIndex($normalized, 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function note(int $memberId, string $body): void
    {
        $this->pdo->prepare('INSERT INTO member_notes (member_id, body) VALUES (?, ?)')
            ->execute([$memberId, $this->encryption->encrypt($body, 'member_notes.body')]);
    }

    private function file(string $path, ?int $ownerMemberId): int
    {
        $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, owner_member_id)
             VALUES (?, 'x', 'image/jpeg', 10, ?)"
        )->execute([$path, $ownerMemberId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function photo(int $memberId, string $path): void
    {
        $this->pdo->prepare('INSERT INTO member_photos (member_id, scout_year_id, file_id) VALUES (?, ?, ?)')
            ->execute([$memberId, $this->yearId, $this->file($path, null)]);
    }

    private function document(int $memberId, string $path): void
    {
        $this->pdo->prepare(
            "INSERT INTO member_documents (member_id, scout_year_id, title, file_id) VALUES (?, ?, 'Attestation', ?)"
        )->execute([$memberId, $this->yearId, $this->file($path, null)]);
    }

    private function notification(int $accountId, ?int $memberId): void
    {
        $this->pdo->prepare(
            "INSERT INTO notifications (user_account_id, member_id, type_id, title, body) VALUES (?, ?, 'test', ?, ?)"
        )->execute([
            $accountId,
            $memberId,
            $this->encryption->encrypt('Titre', 'notifications.title'),
            $this->encryption->encrypt('Texte', 'notifications.body'),
        ]);
    }

    /** @param list<int|string> $parameters */
    private function countWhere(string $table, string $where, array $parameters): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}");
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = [];
        foreach (['members', 'member_years', 'member_addresses', 'member_notes', 'files'] as $table) {
            $counts[$table] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }

        return $counts;
    }
}
