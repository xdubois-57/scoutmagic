<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Importer;

use Core\Config\ScoutYearService;
use Core\File\ChunkedUploadStore;
use Core\Import\MemberRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\ImportedMemberEmailWriter;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;
use Modules\DataMigration\Importer\MemberEmailsImporter;
use Modules\DataMigration\Manifest\ManifestReader;
use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Repository\Run;
use Modules\DataMigration\Repository\RunRepository;
use Modules\DataMigration\Service\ImportEngine;
use Modules\DataMigration\Service\MissingScoutYears;
use Modules\DataMigration\Service\RunService;
use Modules\DataMigration\Service\UploadStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Support\TestArchive;
use Tests\UsesProductionEngine;

/**
 * « Adresses e-mail secondaires », end to end on the engine production
 * runs, with the committed archives of `tests/fixtures/data-migration/
 * scoutmagic-member-emails/` — the ones the format document describes and
 * the end-to-end scenario deposits.
 *
 * On MariaDB/MySQL because what decides « one row per address » is the
 * UNIQUE index of `member_emails` inside the item's transaction, and what
 * decides « without duplicates » is the correspondence table's byte
 * comparison.
 */
#[Group('database')]
final class MemberEmailsImportOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const FIXTURES = __DIR__ . '/../../../fixtures/data-migration/scoutmagic-member-emails/';

    private \PDO $pdo;
    private string $storage = '';
    private EncryptionService $encryption;
    private MemberEmailRepository $emails;
    private MemberEmailsImporter $importer;
    private ImportedMemberEmailWriter $writer;
    private RunService $service;
    private int $yearId;
    private int $adminId;
    private int $memberId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->storage = sys_get_temp_dir() . '/dm_emails_' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0700, true);
        $now = new \DateTimeImmutable('2026-12-11 10:00:00');
        $clock = static fn (): \DateTimeImmutable => $now;

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2026-2027', '2026-09-01', '2027-08-31', 1)");
        $this->yearId = (int) $this->pdo->lastInsertId();
        $this->adminId = $this->member('E2E-ADMIN');
        $this->memberId = $this->member('E2E-MEMBER');

        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->emails = new MemberEmailRepository($this->pdo, $this->encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->writer = new ImportedMemberEmailWriter($this->emails, $journal);
        $this->importer = new MemberEmailsImporter(new MemberRepository($this->pdo), $this->writer, new ItemMappingRepository($this->pdo));

        $runs = new RunRepository($this->pdo, $this->encryption);
        $uploads = new UploadStorage($this->storage);
        $years = new MissingScoutYears(new ScoutYearService($this->pdo), $clock);
        $this->service = new RunService(
            $runs,
            new ImportEngine(
                $this->pdo,
                $runs,
                new ItemMappingRepository($this->pdo),
                $years,
                $uploads,
                new ManifestReader(),
                $journal,
                0.0,
                $clock
            ),
            $years,
            $uploads,
            new ChunkedUploadStore($this->storage),
            $journal,
            $clock
        );
    }

    protected function tearDown(): void
    {
        if ($this->storage !== '') {
            self::removeTree($this->storage);
        }
    }

    public function testTheExampleArchiveIsAnalysedWithoutWritingAnything(): void
    {
        $run = $this->analysed('exemple.zip');

        $this->assertSame(MemberEmailsImporter::FORMAT, $run->format);
        $this->assertSame(3, $run->analysis['total']);
        $this->assertSame(3, $run->analysis['to_import']);
        $this->assertSame([], $run->analysis['ignored']);
        $this->assertSame(0, $this->rowsIn('member_emails'));
        $this->assertSame(0, $this->rowsIn('data_migration_items'));
    }

    public function testTheExampleArchiveGivesEachMemberTheirConfirmedAddresses(): void
    {
        $run = $this->imported('exemple.zip');

        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame(3, $run->report['imported']);
        $this->assertSame([], $run->report['ignored']);
        $this->assertSame(0, $run->report['errors']);

        $rows = $this->pdo->query('SELECT member_id, source, status, confirmation_token_hash, confirmed_at, created_at FROM member_emails ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([$this->adminId, $this->adminId, $this->memberId], array_map(static fn (array $r): int => (int) $r['member_id'], $rows));
        $this->assertSame(['manual'], array_values(array_unique(array_column($rows, 'source'))));
        $this->assertSame(['valid'], array_values(array_unique(array_column($rows, 'status'))));
        $this->assertSame([null], array_values(array_unique(array_column($rows, 'confirmation_token_hash'))));
        $this->assertNotContains(null, array_column($rows, 'confirmed_at'));
        // The old site's date where it gave one.
        $this->assertSame('2023-09-14 20:15:00', $rows[0]['created_at']);
        $this->assertSame('2024-01-03 09:00:00', $rows[1]['created_at']);

        // Written in lower case, and found by it.
        $this->assertSame(
            MemberEmail::STATUS_VALID,
            $this->emails->findByMemberAndEmail($this->memberId, 'famille.essai@example.org')?->status
        );
        $this->assertSame([$this->memberId], $this->emails->findMemberIdsByValidBlindIndex(
            $this->encryption->blindIndex('famille.essai@example.org', 'email')
        ));
    }

    public function testNothingIsSentAndNeitherTheJournalNorTheMappingKeepAnAddress(): void
    {
        $this->imported('exemple.zip');

        foreach (['notifications', 'mail_deferred_messages', 'mail_send_receipts'] as $table) {
            $this->assertSame(0, $this->rowsIn($table), $table);
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_email_added'")->fetchColumn());
        $this->assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_email_imported'")->fetchColumn());

        foreach (['event_log', 'data_migration_items', 'data_migration_runs'] as $table) {
            $dump = json_encode($this->pdo->query('SELECT * FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC));
            $this->assertStringNotContainsStringIgnoringCase('example.org', (string) $dump, $table);
        }
        $mapped = $this->pdo->query('SELECT source_kind, source_id FROM data_migration_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame('email', $mapped[0]['source_kind']);
        $this->assertSame('E2E-ADMIN/' . $this->emails->addressKey('parent2.exemple@example.org'), $mapped[0]['source_id']);
        // Keyed: the unkeyed hash of a guessable address is not what is kept.
        $this->assertStringNotContainsString(hash('sha256', 'parent2.exemple@example.org'), $mapped[0]['source_id']);
    }

    public function testARerunOfTheSameFileImportsNothing(): void
    {
        $run = $this->imported('exemple.zip');

        $again = $this->drive($this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.'));
        $this->assertSame(3, $again->analysis['present']);
        $this->assertSame(0, $again->analysis['to_import']);
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(0, $again->report['imported']);
        $this->assertSame(3, $again->report['present']);
        $this->assertSame(3, $this->rowsIn('member_emails'));
    }

    public function testAnAddressRemovedByTheMemberIsNotImportedAgain(): void
    {
        $run = $this->imported('exemple.zip');
        $this->pdo->prepare("UPDATE member_emails SET status = 'inactive' WHERE member_id = ? AND status = 'valid'")
            ->execute([$this->memberId]);

        $again = $this->drive($this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.'));
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(0, $again->report['imported']);
        $this->assertSame(3, $this->rowsIn('member_emails'));
        $this->assertSame(
            MemberEmail::STATUS_INACTIVE,
            $this->emails->findByMemberAndEmail($this->memberId, 'famille.essai@example.org')?->status
        );
    }

    public function testAnAddressTheMemberHasInAnyStatusIsKeptAsItIs(): void
    {
        $pending = $this->emails->create($this->adminId, 'parent2.exemple@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING, 'hash', new \DateTimeImmutable('2026-12-20'));
        $inactive = $this->emails->create($this->memberId, 'famille.essai@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_INACTIVE, null, null);

        $run = $this->analysed('exemple.zip');
        $this->assertSame(2, $run->analysis['present']);
        $this->assertSame(1, $run->analysis['to_import']);
        $this->assertSame([MemberEmailsImporter::TAG_ALREADY_THERE => 2], $run->analysis['tags']);

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(1, $run->report['imported']);
        $this->assertSame(2, $run->report['present']);
        $this->assertSame(MemberEmail::STATUS_PENDING, $this->emails->findById($pending)?->status);
        $this->assertSame(MemberEmail::STATUS_INACTIVE, $this->emails->findById($inactive)?->status);
        $this->assertSame(3, $this->rowsIn('member_emails'));
    }

    public function testTheDeskAddressOfAMemberIsIgnored(): void
    {
        $this->deskAddress($this->memberId, 'Famille.Essai@example.org');

        $run = $this->imported('exemple.zip');

        $this->assertSame(2, $run->report['imported']);
        $this->assertSame([ImportedMemberEmailWriter::REASON_PRIMARY => 1], $run->report['ignored']);
        $this->assertNull($this->emails->findByMemberAndEmail($this->memberId, 'famille.essai@example.org'));
    }

    public function testAMemberIsFoundByTheDeskIdOfAMergedRecord(): void
    {
        $this->pdo->prepare("UPDATE members SET desk_id = 'NOUVEAU-1' WHERE id = ?")->execute([$this->adminId]);
        $this->pdo->prepare("INSERT INTO member_desk_id_aliases (member_id, desk_id) VALUES (?, 'E2E-ADMIN')")
            ->execute([$this->adminId]);

        $run = $this->imported('exemple.zip');

        $this->assertSame(3, $run->report['imported']);
        $this->assertCount(2, $this->emails->findByMember($this->adminId));
    }

    public function testAnUnknownMemberIsIgnoredAndNeverCreated(): void
    {
        $this->pdo->prepare('DELETE FROM members WHERE id = ?')->execute([$this->memberId]);

        $run = $this->imported('exemple.zip');

        $this->assertSame(2, $run->report['imported']);
        $this->assertSame([MemberEmailsImporter::REASON_UNKNOWN_MEMBER => 1], $run->report['ignored']);
        $this->assertSame(1, $this->rowsIn('members'));
    }

    public function testEachInvalidLineIsIgnoredWithItsReasonAndTheOthersImported(): void
    {
        $run = $this->analysed('elements-invalides.zip');

        $this->assertSame(9, $run->analysis['total']);
        $this->assertSame(2, $run->analysis['to_import']);
        $this->assertSame(
            [
                MemberEmailsImporter::REASON_UNKNOWN_MEMBER => 1,
                MemberEmailsImporter::REASON_UNREADABLE_LINE => 1,
                MemberEmailsImporter::REASON_MISSING_FIELD => 2,
                MemberEmailsImporter::REASON_NUMERIC_ID => 1,
                ImportedMemberEmailWriter::REASON_INVALID => 1,
                MemberEmailsImporter::REASON_DUPLICATE => 1,
            ],
            $run->analysis['ignored']
        );

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(2, $run->report['imported']);
        $this->assertSame($run->analysis['ignored'], $run->report['ignored']);
        $this->assertSame(0, $run->report['errors']);
        $this->assertNotNull($this->emails->findByMemberAndEmail($this->adminId, 'bonne.exemple@example.org'));
        // « hier » is no date: the address is imported all the same.
        $this->assertNotNull($this->emails->findByMemberAndEmail($this->memberId, 'autre.exemple@example.org'));
    }

    public function testTheReportNamesTheLineAndNeverTheAddress(): void
    {
        $run = $this->analysed('elements-invalides.zip');

        $references = array_column($run->analysis['samples'], 'reference');
        $this->assertContains('desk INCONNU-0001 · ligne 1', $references);
        $this->assertContains('ligne 2', $references);
        $this->assertContains('desk E2E-ADMIN · ligne 8', $references);
        $this->assertStringNotContainsStringIgnoringCase('example.org', (string) json_encode($run->analysis));
    }

    public function testTheSixthAddressIsRefusedCountingThoseTheImportJustAdded(): void
    {
        $this->emails->create($this->memberId, 'un@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null);
        $this->emails->create($this->memberId, 'deux@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_INACTIVE, null, null);
        $zip = self::archive([
            ['E2E-MEMBER', 'trois@example.org'],
            ['E2E-MEMBER', 'trois@example.org'],
            ['E2E-MEMBER', 'quatre@example.org'],
            ['E2E-MEMBER', 'cinq@example.org'],
            ['E2E-MEMBER', 'six@example.org'],
            ['E2E-ADMIN', 'six@example.org'],
        ]);

        $run = $this->analysedArchive($zip);
        // The preview says what the execution will do: the analysis writes
        // nothing, yet counts the addresses it is about to add.
        $this->assertSame(4, $run->analysis['to_import']);
        $this->assertSame(
            [MemberEmailsImporter::REASON_DUPLICATE => 1, ImportedMemberEmailWriter::REASON_TOO_MANY => 1],
            $this->sorted($run->analysis['ignored'])
        );

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(4, $run->report['imported']);
        $this->assertSame(0, $run->report['errors']);
        $this->assertSame(5, count($this->emails->findByMember($this->memberId)));
        $this->assertNull($this->emails->findByMemberAndEmail($this->memberId, 'six@example.org'));
        // The same address on another member's sheet is another line.
        $this->assertNotNull($this->emails->findByMemberAndEmail($this->adminId, 'six@example.org'));
    }

    public function testTheReportNeverShowsAnAddressThatWasPutInTheDeskIdField(): void
    {
        $zip = TestArchive::build(
            ['emails.jsonl' => json_encode(['desk_id' => 'parent@example.org', 'email' => 'bonne@example.org']) . "\n"
                . json_encode(['desk_id' => 'autre@example.org']) . "\n"
                . json_encode(['desk_id' => '004518', 'email' => 'inconnue@example.org']) . "\n"],
            ['format' => MemberEmailsImporter::FORMAT, 'format_version' => '1.0.0']
        );

        $run = $this->analysedArchive($zip);

        $references = array_column($run->analysis['samples'], 'reference');
        $this->assertSame(['ligne 1', 'ligne 2', 'desk 004518 · ligne 3'], $references);
        $this->assertStringNotContainsString('@', (string) json_encode($run->analysis));
    }

    public function testAnAddressTheMemberRemovedSinceAFormerRunIsNotCountedAgainstTheCap(): void
    {
        $first = $this->imported(self::archive([['E2E-MEMBER', 'retiree@example.org']]));
        $this->assertSame(1, $first->report['imported']);
        // The member removes it, then adds four others.
        $this->pdo->prepare('DELETE FROM member_emails WHERE member_id = ?')->execute([$this->memberId]);
        foreach (['a', 'b', 'c', 'd'] as $letter) {
            $this->emails->create($this->memberId, $letter . '@example.org', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID, null, null);
        }

        $run = $this->analysedArchive(self::archive([['E2E-MEMBER', 'retiree@example.org'], ['E2E-MEMBER', 'nouvelle@example.org']]));

        // The first line is « déjà présente » by its mapping and not
        // brought back; it does not take the fifth place.
        $this->assertSame(1, $run->analysis['present']);
        $this->assertSame(1, $run->analysis['to_import']);
        $this->assertSame([], $run->analysis['ignored']);

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));
        $this->assertSame(1, $run->report['imported']);
        $this->assertNull($this->emails->findByMemberAndEmail($this->memberId, 'retiree@example.org'));
        $this->assertNotNull($this->emails->findByMemberAndEmail($this->memberId, 'nouvelle@example.org'));
    }

    public function testTheSameAddressMayBelongToSeveralMembers(): void
    {
        $zip = self::archive([['E2E-ADMIN', 'parents@example.org'], ['E2E-MEMBER', 'Parents@Example.org']]);

        $run = $this->imported($zip);

        $this->assertSame(2, $run->report['imported']);
        $this->assertNotNull($this->emails->findByMemberAndEmail($this->adminId, 'parents@example.org'));
        $this->assertNotNull($this->emails->findByMemberAndEmail($this->memberId, 'parents@example.org'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedArchives(): array
    {
        return [
            'wrong fingerprint' => ['invalide-empreinte.zip', 'ne correspond pas au manifeste'],
            'unknown major version' => ['invalide-version.zip', 'version 2.0.0'],
            'extension not accepted' => ['invalide-extension.zip', 'n\'a pas une extension acceptée'],
        ];
    }

    #[DataProvider('refusedArchives')]
    public function testABrokenArchiveIsRefusedWholeBeforeAnyWrite(string $fixture, string $expected): void
    {
        $run = $this->drive($this->deposit(self::FIXTURES . $fixture));

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertStringContainsString($expected, (string) $run->rejectionReason);
        $this->assertSame(0, $this->rowsIn('member_emails'));
    }

    public function testAFileOverTheLineCeilingRefusesTheArchive(): void
    {
        // The ceiling is 50 000 lines (MemberEmailsImporter::MAX_LINES); a
        // smaller one keeps the test quick, the rule is the same.
        $this->importer = new MemberEmailsImporter(new MemberRepository($this->pdo), $this->writer, new ItemMappingRepository($this->pdo), 3);
        $zip = self::archive(array_fill(0, 4, ['E2E-ADMIN', 'a@example.org']));

        $run = $this->drive($this->deposit($zip));

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertStringContainsString('plus de 3 lignes', (string) $run->rejectionReason);
        $this->assertSame(0, $this->rowsIn('member_emails'));

        $this->importer = new MemberEmailsImporter(new MemberRepository($this->pdo), $this->writer, new ItemMappingRepository($this->pdo), 4);
        $this->assertSame(Run::ANALYSED, $this->drive($this->deposit(self::archive(array_fill(0, 4, ['E2E-ADMIN', 'a@example.org']))))->state);
    }

    /**
     * @param array<string, int> $reasons
     * @return array<string, int>
     */
    private function sorted(array $reasons): array
    {
        ksort($reasons);

        return $reasons;
    }

    private function member(string $deskId): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function deskAddress(int $memberId, string $email): void
    {
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->yearId,
            $this->encryption->encrypt('Léa', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);
    }

    private function rowsIn(string $table): int
    {
        // A table name cannot be bound, so it must be one of these.
        $tables = [
            'member_emails', 'data_migration_items', 'members',
            'notifications', 'mail_deferred_messages', 'mail_send_receipts',
        ];
        if (!in_array($table, $tables, true)) {
            throw new \InvalidArgumentException('Unexpected table: ' . $table);
        }

        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    /**
     * An archive of the format, built for one test.
     *
     * @param list<array{string, string}> $lines desk id, address
     */
    private static function archive(array $lines): string
    {
        $jsonl = '';
        foreach ($lines as [$deskId, $email]) {
            $jsonl .= json_encode(['desk_id' => $deskId, 'email' => $email], JSON_UNESCAPED_SLASHES) . "\n";
        }

        return TestArchive::build(
            ['emails.jsonl' => $jsonl],
            ['format' => MemberEmailsImporter::FORMAT, 'format_version' => '1.0.0']
        );
    }

    /**
     * @param string $fixtureOrArchive a fixture name, or the path of an archive built by the test
     */
    private function imported(string $fixtureOrArchive): Run
    {
        $run = str_contains($fixtureOrArchive, '/')
            ? $this->analysedArchive($fixtureOrArchive)
            : $this->analysed($fixtureOrArchive);

        return $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));
    }

    private function analysed(string $fixture): Run
    {
        // A copy: the deposit moves its fragment, and the fixture stays.
        $copy = sys_get_temp_dir() . '/dm_emails_fixture_' . bin2hex(random_bytes(6)) . '.zip';
        copy(self::FIXTURES . $fixture, $copy);

        return $this->analysedArchive($copy);
    }

    private function analysedArchive(string $zip): Run
    {
        $run = $this->drive($this->deposit($zip));
        $this->assertSame(Run::ANALYSED, $run->state, (string) $run->rejectionReason);

        return $run;
    }

    private function deposit(string $zip): Run
    {
        $chunk = sys_get_temp_dir() . '/dm_emails_chunk_' . bin2hex(random_bytes(6));
        copy($zip, $chunk);

        $result = $this->service->receiveChunk(
            $this->importer,
            bin2hex(random_bytes(16)),
            'test-session',
            0,
            $chunk,
            true,
            'adresses-secondaires.zip',
            null
        );
        @unlink($chunk);

        return $result['run'] ?? $this->fail('The last fragment created no run.');
    }

    private function drive(Run $run): Run
    {
        for ($i = 0; $i < 200 && in_array($run->state, [Run::UPLOADED, Run::CONFIRMED, Run::RUNNING], true); $i++) {
            $run = $this->service->advance($this->importer, $run);
        }

        return $run;
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
