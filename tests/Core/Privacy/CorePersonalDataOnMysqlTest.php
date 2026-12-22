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
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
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
        $this->assertSame(['members/photos/lea.jpg'], array_map(static fn($f) => $f->relativePath, $export->files));
    }

    /**
     * Chantier RGPD IT-11, « Décidé » : the internal notes on a member are
     * not excluded by default from an access request. The copy gives their
     * text and dates — for the superadmin's review — never their author.
     */
    public function testTheExportGivesTheStaffNotesWithTheirTextAndDatesButNotTheirAuthor(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->note($member, 'Allergique aux arachides');
        $this->note($member, 'Parents séparés, prévenir les deux');
        $this->pdo->prepare(
            "UPDATE member_notes SET created_at = '2026-10-01 09:00:00', updated_at = '2026-10-03 18:30:00'
             WHERE member_id = ? ORDER BY id LIMIT 1"
        )->execute([$member]);
        $this->pdo->prepare(
            "UPDATE member_notes SET created_at = '2026-10-05 09:00:00' WHERE member_id = ? AND updated_at IS NULL"
        )->execute([$member]);
        $other = $this->member('DESK-2', 'Martin', 'Tom', '2013-01-01', null);
        $this->note($other, 'Note sur Tom');

        $export = $this->provider()->export(new PrivacySubject([$member]));

        $notes = null;
        foreach ($export->blocks as $block) {
            if ($block->title === 'Notes internes du staff') {
                $notes = $block;
            }
        }
        $this->assertNotNull($notes);
        $this->assertCount(2, $notes->records);
        $this->assertSame('Allergique aux arachides', $notes->records[0]['Note']);
        $this->assertSame('2026-10-01 09:00:00', $notes->records[0]['Écrite le']);
        $this->assertSame('2026-10-03 18:30:00', $notes->records[0]['Modifiée le']);
        $this->assertSame('Parents séparés, prévenir les deux', $notes->records[1]['Note']);
        $this->assertSame(['Note', 'Écrite le', 'Modifiée le'], array_keys($notes->records[0]), 'Never the author.');
        $copy = json_encode([$export->blocks, $export->files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Note sur Tom', $copy, 'Another member\'s note is not hers.');
    }

    public function testANoteThatNoLongerDecryptsIsSaidUnreadableRatherThanFailingTheCopy(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->pdo->prepare('INSERT INTO member_notes (member_id, body) VALUES (?, ?)')->execute([$member, 'not a ciphertext']);

        $export = $this->provider()->export(new PrivacySubject([$member]));

        $bodies = [];
        foreach ($export->blocks as $block) {
            if ($block->title === 'Notes internes du staff') {
                $bodies = array_column($block->records, 'Note');
            }
        }
        $this->assertSame(['(illisible)'], $bodies);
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

        $subject = new PrivacySubject([], [$account], ['parent@example.org']);
        $provider = $this->provider();
        $preview = $provider->erasurePreview($subject, self::context());
        $this->assertSame(1, self::line($preview, 'magic_links'));
        $this->assertSame(1, self::line($preview, 'account_files'));

        $this->pdo->beginTransaction();
        $result = $provider->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();

        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('notifications', 'user_account_id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$photo]));
        $this->assertSame(0, $this->countWhere('magic_links', 'email_blind_index = ?', [$index]));
        $this->assertSame(0, $this->countWhere('mail_send_receipts', 'email_blind_index = ?', [$index]));
        $this->assertSame(1, $this->countWhere('mail_send_receipts', 'email_blind_index = ?', [$otherIndex]));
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

    public function testAMemberWhoseYearDoesNotDecryptGivesASubjectThatSaysItsKeysAreIncomplete(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $resolver = new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption));
        $this->assertTrue($resolver->forMember($member)?->isComplete());

        $this->pdo->prepare('UPDATE member_years SET last_name_encrypted = ? WHERE member_id = ?')
            ->execute(['not a ciphertext', $member]);

        $subject = $resolver->forMember($member);
        $this->assertNotNull($subject);
        $this->assertSame([], $subject->nameDobKeys());
        $this->assertFalse($subject->isComplete(), 'A key lost to a decryption failure is said, not dropped.');
    }

    public function testAnAccountWhoseAddressDoesNotDecryptIsStillTheSubjectAndSaysItIsIncomplete(): void
    {
        $account = $this->account('parent@example.org');
        $resolver = new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption));
        $this->assertTrue($resolver->forUserAccount($account)?->isComplete());

        $this->pdo->prepare('UPDATE user_accounts SET email_encrypted = ? WHERE id = ?')
            ->execute(['not a ciphertext', $account]);

        $subject = $resolver->forUserAccount($account);
        $this->assertNotNull($subject, 'The account exists: an unreadable address is no reason to lose it.');
        $this->assertSame([$account], $subject->userAccountIds());
        $this->assertSame([], $subject->emailAddresses());
        $this->assertFalse($subject->isComplete(), 'An address lost to a decryption failure is said, not dropped.');
    }

    public function testAnAddressAloneIsGivenWhatTheErasureWouldDeleteUnderIt(): void
    {
        $index = $this->encryption->blindIndex('renter@example.org', 'email');
        $this->pdo->prepare(
            "INSERT INTO magic_links (email_blind_index, token_hash, expires_at, created_at)
             VALUES (?, 'secret-hash', '2026-12-01 10:15:00', '2026-12-01 10:00:00')"
        )->execute([$index]);
        $this->pdo->prepare(
            "INSERT INTO password_reset_tokens (email_blind_index, token_hash, expires_at, created_at)
             VALUES (?, 'secret-hash', '2026-12-01 11:00:00', '2026-12-01 10:00:00')"
        )->execute([$index]);
        $this->pdo->prepare(
            "INSERT INTO mail_bounce_states (email_encrypted, email_blind_index, category, severity, status_code,
                failures, first_seen_at, last_seen_at) VALUES (?, ?, 'mailbox_full', 'permanent', '5.2.2', 2,
                '2026-11-01 08:00:00', '2026-11-20 08:00:00')"
        )->execute([$this->encryption->encrypt('renter@example.org', 'mail_bounce_states.email'), $index]);
        $this->pdo->prepare("INSERT INTO mail_send_receipts (email_blind_index, last_send_at) VALUES (?, '2026-11-30 09:00:00')")
            ->execute([$index]);
        $subject = (new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption)))
            ->forEmailAddress('renter@example.org');
        $this->assertNotNull($subject);

        $export = $this->provider()->export($subject);

        $blocks = [];
        foreach ($export->blocks as $block) {
            $blocks[$block->title] = $block->records;
        }
        $this->assertSame([
            'Liens de connexion demandés',
            'Demandes de nouveau mot de passe',
            'État de distribution des e-mails',
            'Dernier e-mail envoyé',
        ], array_keys($blocks));
        $this->assertSame('mailbox_full', $blocks['État de distribution des e-mails'][0]['Type de problème']);
        $this->assertSame(2, $blocks['État de distribution des e-mails'][0]['Échecs consécutifs']);
        $this->assertSame('2026-11-30 09:00:00', $blocks['Dernier e-mail envoyé'][0]['Envoyé le']);
        $flat = json_encode($blocks, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($index, $flat, 'The blind index is never handed over.');
        $this->assertStringNotContainsString('secret-hash', $flat, 'Nor the hashed token.');

        $nobody = $this->provider()->export(new PrivacySubject([], [], ['nobody@example.org']));
        $this->assertTrue($nobody->isEmpty());
    }

    public function testTheExportCarriesTheBadgesAndSectionTotemsOfEveryYear(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $yearRow = (int) $this->pdo->query("SELECT id FROM member_years WHERE member_id = {$member}")->fetchColumn();
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label) VALUES ('L', 'Louveteaux')");
        $branch = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, 'M1', 'Meute')")->execute([$branch]);
        $section = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO badges (name) VALUES ('Infirmier')");
        $badge = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO member_badges (member_year_id, badge_id, assigned_at) VALUES (?, ?, '2026-10-01 18:00:00')")
            ->execute([$yearRow, $badge]);
        $this->pdo->prepare('INSERT INTO member_section_totems (member_year_id, section_id, totem_encrypted) VALUES (?, ?, ?)')
            ->execute([$yearRow, $section, $this->encryption->encrypt('Akela', 'member_section_totems.totem')]);

        $blocks = [];
        foreach ($this->provider()->export(new PrivacySubject([$member]))->blocks as $block) {
            $blocks[$block->title] = $block->records;
        }

        $this->assertSame('Infirmier', $blocks['Badges'][0]['Badge']);
        $this->assertSame('2026-2027', $blocks['Badges'][0]['Année scoute']);
        $this->assertSame('Meute', $blocks['Totems de section'][0]['Section']);
        $this->assertSame('Akela', $blocks['Totems de section'][0]['Totem']);
    }

    public function testTheAccountExportCarriesItsNotificationChoicesAndSaysItHasASignatureWithoutShowingIt(): void
    {
        $account = $this->account('parent@example.org');
        $this->pdo->prepare("INSERT INTO notification_preferences (user_account_id, type_id, in_app, push, email) VALUES (?, 'news', 1, 0, NULL)")
            ->execute([$account]);
        $this->pdo->prepare("INSERT INTO user_account_signatures (user_account_id, image_encrypted, updated_at) VALUES (?, ?, '2026-11-02 12:00:00')")
            ->execute([$account, $this->encryption->encrypt('PNG-BYTES-OF-THE-SIGNATURE', 'user_account_signature')]);

        $export = $this->provider()->export(new PrivacySubject([], [$account], ['parent@example.org']));
        $blocks = [];
        foreach ($export->blocks as $block) {
            $blocks[$block->title] = $block;
        }

        $this->assertSame(
            ['Type de notification' => 'news', 'Dans le site' => 'oui', 'Notification push' => 'non', 'E-mail' => 'par défaut'],
            array_slice($blocks['Préférences de notification']->records[0], 0, 4)
        );
        $this->assertSame('2026-11-02 12:00:00', $blocks['Signature']->records[0]['Enregistrée le']);
        $this->assertNotNull($blocks['Signature']->note);
        $this->assertStringNotContainsString('PNG-BYTES', json_encode($export->blocks, JSON_THROW_ON_ERROR));
    }

    public function testTheAccountExportCarriesItsWelcomeAndGettingStartedChoices(): void
    {
        $account = $this->account('parent@example.org');
        $other = $this->account('autre@example.org');
        $this->pdo->prepare(
            "UPDATE user_accounts SET push_invitation_dismissed_at = '2026-11-03 08:00:00',
                    passkey_invitation_dismissed_at = '2026-11-03 08:01:00',
                    getting_started_hidden_at = '2026-11-04 09:00:00' WHERE id = ?"
        )->execute([$account]);
        $settle = $this->pdo->prepare(
            'INSERT INTO getting_started_settled_steps (user_account_id, step, settled_at) VALUES (?, ?, ?)'
        );
        $settle->execute([$account, 'family_email', '2026-11-05 10:00:00']);
        $settle->execute([$account, 'calendar', '2026-11-06 11:00:00']);
        $settle->execute([$other, 'calendar', '2026-11-07 12:00:00']);

        $export = $this->provider()->export(new PrivacySubject([], [$account], ['parent@example.org']));
        $record = [];
        foreach ($export->blocks as $block) {
            if ($block->title === 'Compte d\'accès') {
                $record = $block->records[0];
            }
        }

        $this->assertSame('2026-11-03 08:00:00', $record['Notifications refusées dans la fenêtre de bienvenue le']);
        $this->assertSame('2026-11-03 08:01:00', $record['Clé numérique refusée dans la fenêtre de bienvenue le']);
        $this->assertSame('2026-11-04 09:00:00', $record['Carte « Bien démarrer » masquée le']);
        $this->assertSame(
            'Abonner mon calendrier (le 2026-11-06 11:00:00), Ajouter une adresse e-mail familiale (le 2026-11-05 10:00:00)',
            $record['Étapes « Bien démarrer » marquées']
        );
    }

    public function testAReplacedMemberPhotoIsHandedOverAndErasedWithTheMember(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $old = $this->file('members/photos/lea-2025.jpg', null);
        $this->pdo->prepare("UPDATE files SET owner_type = 'member_photo', owner_id = ? WHERE id = ?")->execute([$member, $old]);
        $this->photo($member, 'members/photos/lea-2026.jpg');
        $other = $this->member('DESK-2', 'Martin', 'Tom', '2013-01-01', null);
        $othersOld = $this->file('members/photos/tom-2025.jpg', null);
        $this->pdo->prepare("UPDATE files SET owner_type = 'member_photo', owner_id = ? WHERE id = ?")->execute([$other, $othersOld]);

        $subject = new PrivacySubject([$member]);
        $paths = array_map(static fn($f) => $f->relativePath, $this->provider()->export($subject)->files);
        $this->assertEqualsCanonicalizing(['members/photos/lea-2025.jpg', 'members/photos/lea-2026.jpg'], $paths);

        $preview = $this->provider()->erasurePreview($subject, self::context());
        $this->assertSame(2, self::line($preview, 'member_files'));
        $this->pdo->beginTransaction();
        $result = $this->provider()->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();

        $this->assertSame(0, $this->countWhere('files', 'id = ?', [$old]));
        $this->assertContains('members/photos/lea-2025.jpg', array_map(static fn($f) => $f->relativePath, $result->filesToDelete));
        $this->assertSame(1, $this->countWhere('files', 'id = ?', [$othersOld]), 'Another member\'s old photo stays.');
    }

    public function testAPlanThatErasesAMemberButNotTheirNotesIsRefusedBeforeAnythingIsDeleted(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->note($member, 'Note');
        $subject = new PrivacySubject([$member]);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $withoutNotes = new ErasurePlan('core', array_values(array_filter(
            $preview->lines,
            static fn($line) => $line->key !== 'member_notes'
        )));

        try {
            $this->provider()->erase($subject, $withoutNotes, self::context());
            $this->fail('The member\'s notes would have gone by cascade, unapproved.');
        } catch (\LogicException) {
        }

        $this->assertSame(1, $this->countWhere('member_notes', 'member_id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('member_years', 'member_id = ?', [$member]));
    }

    public function testAPlanThatErasesAnAccountButNotItsNotificationsIsRefused(): void
    {
        $account = $this->account('parent@example.org');
        $this->notification($account, null);
        $subject = new PrivacySubject([], [$account], ['parent@example.org']);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $withoutNotifications = new ErasurePlan('core', array_values(array_filter(
            $preview->lines,
            static fn($line) => $line->key !== 'account_notifications'
        )));

        $this->expectException(\LogicException::class);

        try {
            $this->provider()->erase($subject, $withoutNotifications, self::context());
        } finally {
            $this->assertSame(1, $this->countWhere('notifications', 'user_account_id = ?', [$account]));
            $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$account]));
        }
    }

    public function testAPlanThatErasesAPhotoRowButNotItsFileIsRefused(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->photo($member, 'members/photos/lea.jpg');
        $account = $this->account('parent@example.org');
        $photo = $this->file('accounts/parent.jpg', null);
        $this->pdo->prepare('INSERT INTO user_account_photos (user_account_id, file_id) VALUES (?, ?)')->execute([$account, $photo]);
        $subject = new PrivacySubject([$member], [$account]);
        $preview = $this->provider()->erasurePreview($subject, self::context());

        foreach (['member_photos' => 'member_files', 'user_account_photos' => 'account_files'] as $rows => $files) {
            $plan = new ErasurePlan('core', array_values(array_filter(
                $preview->lines,
                static fn($line) => $line->key === $rows
            )));
            try {
                $this->provider()->erase($subject, $plan, self::context());
                $this->fail("{$rows} without {$files} would leave the file behind, unreachable.");
            } catch (\LogicException) {
            }
        }

        $this->assertSame(1, $this->countWhere('member_photos', 'member_id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('user_account_photos', 'user_account_id = ?', [$account]));
    }

    public function testAPlanThatErasesTheFilesButKeepsARowPointingAtThemIsRefusedBeforeAnythingIsDeleted(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $this->photo($member, 'members/photos/lea.jpg');
        $this->document($member, 'members/documents/lea.pdf');
        $account = $this->account('parent@example.org');
        $photo = $this->file('accounts/parent.jpg', null);
        $this->pdo->prepare('INSERT INTO user_account_photos (user_account_id, file_id) VALUES (?, ?)')->execute([$account, $photo]);
        $subject = new PrivacySubject([$member], [$account]);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $filesBefore = $this->countWhere('files', '1 = ?', [1]);

        $plans = [
            'member_photos' => ['member_files', 'member_documents'],
            'member_documents' => ['member_files', 'member_photos'],
            'user_account_photos' => ['account_files'],
        ];
        foreach ($plans as $kept => $approved) {
            $plan = new ErasurePlan('core', array_values(array_filter(
                $preview->lines,
                static fn($line) => in_array($line->key, $approved, true)
            )));
            try {
                $this->provider()->erase($subject, $plan, self::context());
                $this->fail("The files would have gone with {$kept} still pointing at them.");
            } catch (\LogicException $e) {
                $this->assertStringContainsString($kept, $e->getMessage());
            }
        }

        $this->assertSame($filesBefore, $this->countWhere('files', '1 = ?', [1]));
        $this->assertSame(1, $this->countWhere('member_photos', 'member_id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('member_documents', 'member_id = ?', [$member]));
        $this->assertSame(1, $this->countWhere('user_account_photos', 'user_account_id = ?', [$account]));
    }

    public function testAPlanOfFilesAloneIsAcceptedWhenNoPhotoOrDocumentRowPointsAtThem(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $replaced = $this->file('members/photos/lea-2025.jpg', null);
        $this->pdo->prepare("UPDATE files SET owner_type = 'member_photo', owner_id = ? WHERE id = ?")
            ->execute([$member, $replaced]);
        $owned = $this->file('members/other/lea.pdf', $member);
        $subject = new PrivacySubject([$member]);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $this->assertSame(2, self::line($preview, 'member_files'));
        $plan = new ErasurePlan('core', array_values(array_filter(
            $preview->lines,
            static fn($line) => $line->key === 'member_files'
        )));

        $this->pdo->beginTransaction();
        $result = $this->provider()->erase($subject, $plan, self::context());
        $this->pdo->commit();

        $this->assertSame(2, $result->deleted);
        $this->assertSame(0, $this->countWhere('files', 'id IN (?, ?)', [$replaced, $owned]));
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$member]));
    }

    public function testANotificationAboutTheMemberSentToTheirOwnAccountIsCountedOnce(): void
    {
        $member = $this->member('DESK-1', 'Dupont', 'Léa', '2014-03-02', null);
        $account = $this->account('lea@example.org');
        $this->notification($account, $member);
        $this->notification($account, null);
        $subject = new PrivacySubject([$member], [$account], ['lea@example.org']);

        $preview = $this->provider()->erasurePreview($subject, self::context());
        $this->assertSame(1, self::line($preview, 'member_notifications'));
        $this->assertSame(1, self::line($preview, 'account_notifications'));

        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
        $this->pdo->beginTransaction();
        $this->provider()->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();
        $after = (int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
        $this->assertSame(
            self::line($preview, 'member_notifications') + self::line($preview, 'account_notifications'),
            $before - $after,
            'The preview counts the notifications the erasure deletes, each once.'
        );
    }

    public function testErasingAnAccountTakesTheTracesNoForeignKeyTakesWithIt(): void
    {
        $account = $this->account('parent@example.org');
        $other = $this->account('other@example.org');
        foreach ([$account, $other] as $id) {
            $this->pdo->prepare('INSERT INTO push_subscription_request_log (user_account_id) VALUES (?)')->execute([$id]);
            $this->pdo->prepare("INSERT INTO security_alert_slots (user_account_id, kind, slot, claimed_at) VALUES (?, 'login', 1, NOW())")
                ->execute([$id]);
            $this->pdo->prepare("INSERT INTO account_action_log (user_account_id, scope, created_at) VALUES (?, 'x', NOW())")
                ->execute([$id]);
        }
        $subject = new PrivacySubject([], [$account], ['parent@example.org']);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $this->assertSame(1, self::line($preview, 'push_subscription_request_log'));
        $this->assertSame(1, self::line($preview, 'security_alert_slots'));
        $this->assertSame(1, self::line($preview, 'account_action_log'));

        $this->pdo->beginTransaction();
        $this->provider()->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();

        $this->assertSame(0, $this->countWhere('push_subscription_request_log', 'user_account_id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('security_alert_slots', 'user_account_id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('account_action_log', 'user_account_id = ?', [$account]));
        $this->assertSame(1, $this->countWhere('push_subscription_request_log', 'user_account_id = ?', [$other]));
        $this->assertSame(1, $this->countWhere('security_alert_slots', 'user_account_id = ?', [$other]));
    }

    public function testThePreviewSaysTheJournalKeepsTheIpAddress(): void
    {
        $account = $this->account('parent@example.org');
        $preview = $this->provider()->erasurePreview(new PrivacySubject([], [$account]), self::context());

        $journal = array_values(array_filter($preview->lines, static fn($line) => $line->key === 'security_journal'))[0];
        $this->assertStringContainsString('adresse IP', (string) $journal->reason);
        $this->assertStringNotContainsString('ne mèneront plus à personne', (string) $journal->reason);
    }

    /**
     * Chantier RGPD, IT-06: an address's acknowledgements of the privacy
     * policy are handed over and erased with the address; a version an
     * account published stays — people took note of it — and loses its
     * author; nobody else's acknowledgement is touched.
     */
    public function testThePolicyAcknowledgementsGoWithTheAddressAndThePublishedVersionsLoseTheirAuthor(): void
    {
        $account = $this->account('parent@example.org');
        $version = PrivacyPolicyVersion::of('<p>Texte de l\'unité</p>', new \DateTimeImmutable('2026-10-01 09:00:00'), $account);
        (new PrivacyPolicyVersionRepository($this->pdo))->insert($version);
        $acknowledgements = new PolicyAcknowledgementRepository($this->pdo, $this->encryption);
        $acknowledgements->record($account, 'Parent@Example.org', $version->version, new \DateTimeImmutable('2026-10-02 08:00:00'));
        $acknowledgements->record(null, 'other@example.org', $version->version, new \DateTimeImmutable('2026-10-03 08:00:00'));
        $subject = new PrivacySubject([], [$account], ['parent@example.org']);

        $export = $this->provider()->export($subject);
        $block = null;
        foreach ($export->blocks as $candidate) {
            if ($candidate->title === 'Prises de connaissance de la politique de protection des données') {
                $block = $candidate;
            }
        }
        $this->assertNotNull($block);
        $this->assertSame([['Version' => $version->version, 'Le' => '2026-10-02 08:00:00']], $block->records);

        $preview = $this->provider()->erasurePreview($subject, self::context());
        $this->assertSame(1, self::line($preview, 'privacy_policy_acknowledgements'));
        $this->assertSame(1, self::line($preview, 'privacy_policy_version_authors'));

        $this->pdo->beginTransaction();
        $result = $this->provider()->erase($subject, ErasurePlan::approve('core', $preview), self::context());
        $this->pdo->commit();

        $this->assertSame(1, $result->anonymised);
        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$account]));
        $this->assertSame(1, $this->countWhere(
            'privacy_policy_versions',
            'version = ? AND created_by_user_account_id IS NULL',
            [$version->version]
        ), 'The text stays, without its author.');
        $this->assertSame(1, $this->countWhere('privacy_policy_acknowledgements', '1 = ?', [1]), 'Only the other address\'s.');
        $this->assertSame(0, $this->countWhere(
            'privacy_policy_acknowledgements',
            'email_blind_index = ?',
            [$this->encryption->blindIndex('parent@example.org', 'email')]
        ));
    }

    public function testAPlanThatErasesAnAccountButKeepsItNamedAsAPolicyAuthorIsRefused(): void
    {
        $account = $this->account('parent@example.org');
        (new PrivacyPolicyVersionRepository($this->pdo))->insert(
            PrivacyPolicyVersion::of('<p>Texte</p>', new \DateTimeImmutable('2026-10-01 09:00:00'), $account)
        );
        $subject = new PrivacySubject([], [$account], ['parent@example.org']);
        $preview = $this->provider()->erasurePreview($subject, self::context());
        $withoutAuthors = new ErasurePlan('core', array_values(array_filter(
            $preview->lines,
            static fn($line) => $line->key !== 'privacy_policy_version_authors'
        )));

        $this->expectException(\LogicException::class);

        try {
            $this->provider()->erase($subject, $withoutAuthors, self::context());
        } finally {
            $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$account]));
            $this->assertSame(1, $this->countWhere('privacy_policy_versions', 'created_by_user_account_id = ?', [$account]));
        }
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
