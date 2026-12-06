<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Maintenance\BackupService;
use Core\Maintenance\Task\RestoreBackupHandler;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\SecretManager;
use Core\Statistics\InstallationIdentityService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;
use Tests\Support\PortableHints;

/**
 * The other entry point: a portable archive uploaded to a site that is
 * already running.
 *
 * **Its sibling `RestoreBackupHandlerTest` cannot reach here**, and that is
 * why this class exists rather than three more cases over there. That one
 * drives the handler against a connection the safety backup fails fast
 * on — deliberately, because what it asserts is refusals and failure
 * paths. The whole success path of a portable restore therefore lives
 * beyond it: the safety copy that actually completes, the archive applied,
 * the migration queued.
 *
 * So this is the roadmap's « restauration depuis Maintenance », end to end
 * on a real server, and the counterpart of the wizard's own test.
 *
 * @group database
 */
#[Group('database')]
final class PortableMaintenanceRestoreTest extends TestCase
{
    use UsesProductionEngine;

    private const PASSPHRASE = 'quatre mots parfaitement ordinaires';
    private const ORIGIN_ID = 'aaaabbbbccccddddeeeeffff00001111';
    /** This site's own identity, when it is not the archive's. */
    private const OWN_ID = '9999888877776666555544443333aaaa';
    private const ORIGIN_ENCRYPTION_KEY = 'la-clef-de-colonne-de-l-origine=';

    private \PDO $pdo;
    private Connection $connection;
    private TaskContext $context;
    private RestoreBackupHandler $handler;
    /**
     * The list of backups after a portable restore is this server's
     * (#847, part 3), so the passwords that open them are this server's
     * too — the safety copy's among them, or « Annuler cette
     * restauration » could not open it — and none of the origin's.
     */
    public function testTheArchivesPasswordsAfterAPortableRestoreAreTodays(): void
    {
        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $this->buildOriginArchive(),
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);
        $rows = $this->pdo->query(
            "SELECT payload FROM scheduled_actions WHERE task_key = 'restore_backup' AND status = 'pending'"
                . ' ORDER BY id DESC'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotSame([], $rows);
        $resumePayload = json_decode((string) $rows[0]['payload'], true);
        $this->assertIsArray($resumePayload);
        $safetyId = (int) $resumePayload['safety_backup_id'];

        $this->handler->handle($resumePayload, $this->context);

        $secrets = (new SecretManager(
            $this->siteBase . '/storage/keys/master.key',
            $this->siteBase . '/storage/config/secrets.enc'
        ))->readSecrets();
        $this->assertSame('le-mot-de-passe-d-une-archive-du-jour', $secrets['backup_password_99'] ?? null);
        $this->assertArrayNotHasKey('backup_password_5', $secrets, 'a password of the origin\'s list');
        $this->assertArrayHasKey('backup_password_' . $safetyId, $secrets, 'the safety copy could not be opened');
        $this->assertSame(
            RestoreBackupHandler::SAFETY_TYPE,
            $this->pdo->query("SELECT type FROM backups WHERE id = {$safetyId}")->fetchColumn()
        );
    }

    private string $siteBase;
    private string $originBase;
    private string $originMasterKey;
    private int $userId;

    /** @var string[] */
    private array $cleanupPaths = [];

    protected function setUp(): void
    {
        $this->connection = $this->realDbConnection();
        $this->pdo = $this->connection->getPdo();
        $this->handler = new RestoreBackupHandler();

        $this->siteBase = sys_get_temp_dir() . '/portable_maintenance_' . uniqid();
        $this->originBase = $this->siteBase . '_origin';
        $this->originMasterKey = random_bytes(32);

        // The site being restored ONTO: its own keys, its own credentials.
        $this->write($this->siteBase, 'core/App.php', '<?php // le site en place');
        $this->write($this->siteBase, 'storage/uploads/ancien.pdf', 'un document deja la');
        $this->write($this->siteBase, 'storage/keys/master.key', random_bytes(32));
        (new SecretManager(
            $this->siteBase . '/storage/keys/master.key',
            $this->siteBase . '/storage/config/secrets.enc'
        ))->writeSecrets($this->targetSecrets() + [
            'encryption_key' => 'la-clef-du-site-en-place-a-jeter',
            'backup_password_99' => 'le-mot-de-passe-d-une-archive-du-jour',
        ]);

        // The site the archive came from.
        $this->write($this->originBase, 'core/App.php', '<?php // origine');
        $this->write($this->originBase, 'storage/uploads/tresorerie.pdf', 'les comptes de l\'unite');
        $this->write($this->originBase, 'storage/keys/master.key', $this->originMasterKey);
        (new SecretManager(
            $this->originBase . '/storage/keys/master.key',
            $this->originBase . '/storage/config/secrets.enc'
        ))->writeSecrets([
            'db_host' => 'ancien-hebergeur.example',
            'db_name' => 'ancienne_base',
            'db_password' => 'ancien-mot-de-passe',
            'encryption_key' => self::ORIGIN_ENCRYPTION_KEY,
            'backup_password_5' => 'le-mot-de-passe-d-une-archive-de-l-origine',
        ]);

        $statement = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $statement->execute(['enc', hash('sha256', 'portable-maintenance-' . uniqid())]);
        $this->userId = (int) $this->pdo->lastInsertId();

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settings = new SettingService(new SettingRepository($this->pdo));
        $this->context = new TaskContext(
            $this->connection,
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $settings,
            new UserAccountRepository($this->pdo, $encryption),
            $this->siteBase . '/storage'
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanupPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->removeDirectory($this->siteBase);
        $this->removeDirectory($this->originBase);
    }

    /** @return array<string, mixed> */
    private function targetSecrets(): array
    {
        return [
            'db_host' => '127.0.0.1',
            'db_name' => 'la_base_du_site_en_place',
            'db_password' => 'le-mot-de-passe-du-site-en-place',
        ];
    }

    /**
     * **The whole Maintenance path, on a real server.**
     *
     * A safety copy that actually completes, an archive applied over a
     * running site, and the migration queued for the pass that follows.
     * What is asserted is what an operator would check: their data is
     * there, their database credentials were not replaced by the old
     * host's, and the site can read what it was handed.
     */
    public function testAPortableUploadIsRestoredOverARunningSite(): void
    {
        $archivedGeneration = \Tests\SessionGenerationFixture::forPdo($this->pdo)->current();
        $archivePath = $this->buildOriginArchive();

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $archivePath,
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $this->assertSame(
            [],
            $this->journalEntries('backup_restore_failed'),
            'the safety backup or the restore failed: ' . $this->lastJournalMessage()
        );
        $this->assertSame([], $this->journalEntries('portable_restore_refused'));

        $betweenPasses = $this->readSetting(\Core\Security\SessionGeneration::SETTING);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) $betweenPasses);
        $this->assertNotSame($archivedGeneration, $betweenPasses);

        // The origin's data arrived.
        $this->assertFileExists($this->siteBase . '/storage/uploads/tresorerie.pdf');
        $this->assertSame(
            $this->originMasterKey,
            file_get_contents($this->siteBase . '/storage/keys/master.key'),
            'the site cannot read the data it was just handed'
        );

        // And its own credentials survived (D5).
        $restored = (new SecretManager(
            $this->siteBase . '/storage/keys/master.key',
            $this->siteBase . '/storage/config/secrets.enc'
        ))->readSecrets();
        $this->assertSame(self::ORIGIN_ENCRYPTION_KEY, $restored['encryption_key'] ?? null);
        foreach ($this->targetSecrets() as $key => $expected) {
            $this->assertSame($expected, $restored[$key] ?? null, $key . ' was taken from the archive.');
        }

        // The uploaded archive does not outlive the operation.
        $this->assertFileDoesNotExist($archivePath);
    }

    /**
     * The migration is queued rather than run, and the pass that will run
     * it is told this restore was portable.
     *
     * Forgetting that flag would not fail: the restore would finish, and
     * the site would go on reporting itself as the installation it
     * replaced.
     */
    public function testTheResumePassIsToldTheRestoreWasPortable(): void
    {
        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $this->buildOriginArchive(),
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $rows = $this->pdo->query(
            "SELECT payload FROM scheduled_actions WHERE task_key = 'restore_backup' ORDER BY id DESC"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotSame([], $rows, 'no follow-up pass was queued at all');

        $payload = json_decode((string) $rows[0]['payload'], true);
        $this->assertIsArray($payload);
        $this->assertTrue($payload['resume_migration'] ?? false);
        $this->assertTrue($payload['portable'] ?? false, 'the resumed pass will not adopt a new identity');
        $this->assertSame(self::ORIGIN_ID, $payload['portable_origin_installation_id'] ?? null);

        // And the target's own keys, held aside on the disk so a failure
        // on that later pass still has them to give back. The PATH
        // travels, never the key material — this row is readable by
        // anything that can read the queue.
        $held = $payload['portable_secrets_hold'] ?? null;
        $this->assertIsString($held);
        $this->assertFileExists($held);
        $this->assertStringNotContainsString(
            (string) file_get_contents($this->siteBase . '/storage/keys/master.key'),
            (string) $rows[0]['payload'],
            'the key material itself is in the scheduler row'
        );
    }

    /**
     * **The pass that finishes the job**, and the only place D6 actually
     * happens on this route.
     *
     * The restore itself cannot adopt the new identity: at that moment the
     * database is the ORIGIN's, and an origin running an older ScoutMagic
     * has no `statistics_restored_from` row to write into. So the flag
     * travels in the queued payload and the work happens here, after the
     * migration — which is exactly the arrangement that would go unnoticed
     * if it broke, because a restore that forgets it finishes cleanly and
     * simply goes on reporting itself as the site it replaced.
     *
     * The resumed pass is run from the payload the previous one queued,
     * not from a payload written here: a test that composed its own would
     * agree with itself and prove nothing about what was handed over.
     */
    public function testTheResumedPassGivesTheRestoredSiteANewIdentity(): void
    {
        // Seeded into the database the archive is about to be made from,
        // so the dump genuinely carries the origin's identity — asserted
        // on below, before the resumed pass, so that a restore which
        // adopted nothing cannot pass.
        $this->seedSetting(InstallationIdentityService::INSTALLATION_ID_SETTING, self::ORIGIN_ID);
        $this->seedSetting(InstallationIdentityService::RESTORED_FROM_SETTING, '');
        // Cleared before the archive is made, so the dump carries none and
        // the one counted at the end can only have been written by the
        // resumed pass. The database is this class's own and emptied
        // before each test, so this is belt and braces; it keeps the count
        // below meaningful if the fixture ever stops being.
        $this->pdo->exec("DELETE FROM event_log WHERE event_type = 'portable_restore_completed'");

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $this->buildOriginArchive(),
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $rows = $this->pdo->query(
            "SELECT payload FROM scheduled_actions WHERE task_key = 'restore_backup' ORDER BY id DESC"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotSame([], $rows, 'no follow-up pass was queued at all');
        $resumePayload = json_decode((string) $rows[0]['payload'], true);
        $this->assertIsArray($resumePayload);

        // The rows the restored database carries at this point are the
        // ORIGIN's — including its identifier, which is the thing that
        // must not survive.
        $this->assertSame(
            self::ORIGIN_ID,
            $this->readSetting(InstallationIdentityService::INSTALLATION_ID_SETTING)
        );

        $this->handler->handle($resumePayload, $this->context);

        $this->assertSame(
            '',
            $this->readSetting(InstallationIdentityService::INSTALLATION_ID_SETTING),
            'the restored site still answers with the identity of the site it came from'
        );
        $this->assertSame(
            self::ORIGIN_ID,
            $this->readSetting(InstallationIdentityService::RESTORED_FROM_SETTING),
            'the move reads as an abandonment: nothing records where this site came from'
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'portable_restore_completed'"
            )->fetchColumn(),
            'the move was not journalled, so nothing on the site says it happened'
        );
    }

    public function testAFailedSessionRotationCanStillRestoreTheTargetsKeys(): void
    {
        $masterKey = file_get_contents($this->siteBase . '/storage/keys/master.key');
        $secrets = (new SecretManager(
            $this->siteBase . '/storage/keys/master.key',
            $this->siteBase . '/storage/config/secrets.enc'
        ))->readSecrets();
        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $this->buildOriginArchive(),
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);
        $row = $this->pdo->query(
            "SELECT payload, requested_by_user_account_id FROM scheduled_actions
             WHERE task_key = 'restore_backup' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $payload = json_decode((string) $row['payload'], true);
        $this->assertIsArray($payload);
        // SchedulerRunner supplies the actor stored beside the payload.
        $payload['requested_by_user_account_id'] = isset($row['requested_by_user_account_id'])
            ? (int) $row['requested_by_user_account_id']
            : null;
        $this->assertFileExists($payload['portable_secrets_hold']);

        $this->pdo->exec(
            "CREATE TRIGGER reject_auth_generation_write BEFORE UPDATE ON settings FOR EACH ROW
             BEGIN
                 IF NEW.setting_key = 'auth_session_generation' THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Generation write refused';
                 END IF;
             END"
        );
        try {
            $this->handler->handle($payload, $this->context);

            $this->assertSame($masterKey, file_get_contents($this->siteBase . '/storage/keys/master.key'));
            $restored = (new SecretManager(
                $this->siteBase . '/storage/keys/master.key',
                $this->siteBase . '/storage/config/secrets.enc'
            ))->readSecrets();
            // The safety backup legitimately adds its own kept password.
            $this->assertSame($secrets, array_intersect_key($restored, $secrets));
            $this->assertNotSame([], $this->journalEntries('backup_restore_rolled_back'));
            $this->assertSame([], $this->journalEntries('backup_restore_rollback_failed'));
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS reject_auth_generation_write');
        }
    }

    /**
     * A passphrase that opens nothing is refused, and the site is left
     * exactly as it was — no safety copy taken, nothing replaced.
     */
    public function testAWrongPassphraseChangesNothingOnTheRunningSite(): void
    {
        $before = file_get_contents($this->siteBase . '/storage/keys/master.key');
        // An off-site send under way: a refused restore must not have
        // stopped it (#847, part 3) — « Rien n'a été modifié » is true.
        $sending = $this->siteBase . '/storage/maintenance/hors_site_en_cours.zip';
        $this->write($this->siteBase, 'storage/maintenance/hors_site_en_cours.zip', 'archive portable');
        $this->pdo->exec("DELETE FROM scheduled_actions WHERE task_key = 'send_remote_backup'");
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, reference, payload, run_at, status)
             VALUES ('core', 'send_remote_backup', 'auto', ?, NOW(), 'pending')"
        )->execute([json_encode(['archive_path' => $sending, 'remote_name' => 'copie.zip', 'location_id' => 0])]);

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $this->buildOriginArchive(),
            'encrypted_password' => $this->encryptedPassphrase('une phrase qui n\'ouvre rien'),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $this->assertNotSame([], $this->journalEntries('portable_restore_refused'));
        $this->assertSame([], $this->journalEntries('backup_restore_failed'));
        $this->assertSame($before, file_get_contents($this->siteBase . '/storage/keys/master.key'));
        $this->assertFileDoesNotExist($this->siteBase . '/storage/uploads/tresorerie.pdf');
        $this->assertFileExists($sending, 'the off-site send was stopped by a restore that never started');
        $this->assertSame([], $this->journalEntries('remote_backup_interrupted'));
    }

    /**
     * No room for the safety copy, no restore: a declared quota the site
     * already fills refuses the copy before it is written, and the portable
     * path stops there with the running site untouched.
     */
    public function testASafetyCopyWithoutRoomStopsThePortableRestoreBeforeAnythingIsReplaced(): void
    {
        $archivePath = $this->buildOriginArchive();
        $keyBefore = file_get_contents($this->siteBase . '/storage/keys/master.key');
        $this->seedSetting(\Core\Storage\DiskBudget::QUOTA_SETTING, '1048576');

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $archivePath,
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $failed = $this->journalEntries('backup_restore_failed');
        $this->assertCount(1, $failed);
        $this->assertSame(
            'Échec de la sauvegarde de sécurité préalable à la restauration portable',
            $failed[0]['description']
        );
        $this->assertStringStartsWith(
            'Espace disque insuffisant',
            (string) (json_decode((string) $failed[0]['context'], true)['error'] ?? '')
        );
        $this->assertSame($keyBefore, file_get_contents($this->siteBase . '/storage/keys/master.key'));
        $this->assertFileDoesNotExist($this->siteBase . '/storage/uploads/tresorerie.pdf');
        $this->assertFileDoesNotExist($archivePath);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM backups')->fetchColumn());
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'restore_backup'")
                ->fetchColumn()
        );
    }

    /**
     * An archive whose own key cannot read its own secrets is only found
     * out at the last step, once the database and the files have been
     * replaced: the restore rolls back to the safety copy, and the site's
     * own keys are put back before that copy is opened.
     */
    public function testAnArchiveWhoseKeysCannotReadItsSecretsIsRolledBackWithTheSitesOwnKeys(): void
    {
        file_put_contents($this->originBase . '/storage/config/secrets.enc', 'des octets qui ne veulent rien dire');
        $archivePath = $this->buildOriginArchive();
        $keyBefore = file_get_contents($this->siteBase . '/storage/keys/master.key');
        $secretsBefore = (new SecretManager(
            $this->siteBase . '/storage/keys/master.key',
            $this->siteBase . '/storage/config/secrets.enc'
        ))->readSecrets();

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $archivePath,
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $this->assertNotSame([], $this->journalEntries('backup_restore_rolled_back'));
        $this->assertSame([], $this->journalEntries('backup_restore_rollback_failed'));
        // The line that carried the error is written before the rollback
        // restores the safety dump, which predates it, so it goes with the
        // rolled-back database (#1229): the cause lives in the rolled-back
        // entry, written after.
        $this->assertSame([], $this->journalEntries('backup_restore_failed'));
        $rolledBack = $this->journalEntries('backup_restore_rolled_back');
        $this->assertNotSame(
            '',
            (string) (json_decode((string) $rolledBack[0]['context'], true)['error'] ?? ''),
            'a rollback that succeeds must still say why it was needed'
        );

        $this->assertSame($keyBefore, file_get_contents($this->siteBase . '/storage/keys/master.key'));
        $restored = (new SecretManager(
            $this->siteBase . '/storage/keys/master.key',
            $this->siteBase . '/storage/config/secrets.enc'
        ))->readSecrets();
        // The safety copy legitimately adds its own kept password.
        $this->assertSame($secretsBefore, array_intersect_key($restored, $secretsBefore));
        $this->assertSame([], glob($this->siteBase . '/storage/temp/portable_secrets_*') ?: []);
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'restore_backup' AND status = 'pending'"
            )->fetchColumn(),
            'a rolled-back restore queued a resume pass'
        );
    }

    // ── today's erasure list, and which installation the archive is ──

    /**
     * **An archive of another installation does not inherit this site's
     * erasure list** (RGPD, IT-04, D7). Its people are not this site's:
     * replaying today's erasures onto it would erase whoever holds the
     * same ids there. So the files this site still owed a deletion are
     * tried once more BEFORE the archive replaces the tree — while each
     * path is still this installation's own file — the list is left
     * behind, the journal says so, and the purge is not hurried, since
     * nothing it would replay came back.
     */
    public function testAnArchiveOfAnotherInstallationLeavesTodaysErasuresBehindAndSaysSo(): void
    {
        $this->seedSetting(InstallationIdentityService::INSTALLATION_ID_SETTING, self::OWN_ID);
        $this->seedPurgeChainTomorrow();
        $archivePath = $this->buildOriginArchive();
        $this->recordTodaysErasure();
        $stuckFile = $this->recordTodaysPendingFile();

        $this->handler->handle($this->uploadPayload($archivePath), $this->context);

        $this->assertSame([], $this->journalEntries('backup_restore_failed'), $this->lastJournalMessage());
        $this->assertFileDoesNotExist(
            $stuckFile,
            'the file still owed a deletion was not tried again before another installation\'s tree replaced it'
        );
        $this->assertFalse($this->resumePayload()['storage_bindings_same_installation'] ?? null);

        $this->runResumedPasses();

        $this->assertSame(
            0,
            $this->erasureCount(),
            'today\'s erasure list was replayed onto another installation\'s people'
        );
        $warnings = $this->journalEntries('restore_erasures_not_carried');
        $this->assertCount(1, $warnings, 'the operator is not told that today\'s erasures were left behind');
        $this->assertSame('warning', $warnings[0]['level']);
        $this->assertSame(
            ['erasures_not_carried' => 1, 'pending_files_not_carried' => 1],
            json_decode((string) $warnings[0]['context'], true)
        );
        $this->assertPurgeNotHurried();
    }

    /**
     * The archive of THIS installation is the same people: today's erasure
     * list and the files still owed a deletion are put back, the purge
     * replays the list within the minute rather than at its next daily
     * pass, and nothing is announced as left behind. The pending file is
     * not tried before the restore either — it stays queued, for the purge.
     */
    public function testAnArchiveOfThisInstallationCarriesTodaysErasuresAndHurriesThePurge(): void
    {
        $this->seedSetting(InstallationIdentityService::INSTALLATION_ID_SETTING, self::ORIGIN_ID);
        $this->seedPurgeChainTomorrow();
        $archivePath = $this->buildOriginArchive();
        $this->recordTodaysErasure();
        $stuckFile = $this->recordTodaysPendingFile();

        $this->handler->handle($this->uploadPayload($archivePath), $this->context);

        $this->assertSame([], $this->journalEntries('backup_restore_failed'), $this->lastJournalMessage());
        $this->assertFileExists($stuckFile, 'this installation\'s own pending deletions were tried as if foreign');
        $this->assertTrue($this->resumePayload()['storage_bindings_same_installation'] ?? null);

        $this->runResumedPasses();

        $this->assertSame(
            1,
            $this->erasureCount(),
            'today\'s erasure list was lost by restoring this site\'s own archive'
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_pending_file_deletions')->fetchColumn()
        );
        $this->assertSame([], $this->journalEntries('restore_erasures_not_carried'));
        $this->assertPurgeHurried();
    }

    /**
     * **No identity is not the same identity.** A site that has none yet,
     * restoring an archive that names none, cannot know the two are the
     * same installation, so it treats the archive as another's — the
     * direction a wrong guess cannot erase anybody in. Only a pending
     * file is owed here, which is enough on its own to be announced.
     */
    public function testASiteWithoutAnIdentityTreatsAnArchiveWithoutOneAsAnothers(): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE setting_key = ?')
            ->execute([InstallationIdentityService::INSTALLATION_ID_SETTING]);
        $this->seedPurgeChainTomorrow();
        $archivePath = $this->buildOriginArchive(null);
        $stuckFile = $this->recordTodaysPendingFile();

        $this->handler->handle($this->uploadPayload($archivePath), $this->context);

        $this->assertSame([], $this->journalEntries('backup_restore_failed'), $this->lastJournalMessage());
        $this->assertFileDoesNotExist($stuckFile);
        $this->assertFalse($this->resumePayload()['storage_bindings_same_installation'] ?? null);

        $this->runResumedPasses();

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_pending_file_deletions')->fetchColumn(),
            'another installation\'s tree inherited this site\'s pending deletions'
        );
        $warnings = $this->journalEntries('restore_erasures_not_carried');
        $this->assertCount(1, $warnings);
        $this->assertSame(
            ['erasures_not_carried' => 0, 'pending_files_not_carried' => 1],
            json_decode((string) $warnings[0]['context'], true)
        );
        $this->assertPurgeNotHurried();
    }

    /** @return array<string, mixed> */
    private function uploadPayload(string $archivePath): array
    {
        return [
            'source' => 'upload',
            'uploaded_temp_path' => $archivePath,
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ];
    }

    /** An erasure recorded today, after the archive was made: only the held state knows it. */
    private function recordTodaysErasure(): void
    {
        $this->pdo->exec(
            "INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES ('member', 4242, '2020-01-01 00:00:00', 'retention', '2034-09-02 03:00:00')"
        );
    }

    /** A file an erasure could not delete yet, queued and still on the disk. */
    private function recordTodaysPendingFile(): string
    {
        $relative = 'uploads/members/photo_effacee.jpg';
        $this->write($this->siteBase, 'storage/' . $relative, 'la photo d\'une personne effacée');
        $this->pdo->prepare(
            'INSERT INTO privacy_pending_file_deletions (relative_path, attempts, noted_at, last_attempt_at)
             VALUES (?, 1, ?, ?)'
        )->execute([$relative, '2034-09-02 03:00:00', '2034-09-02 03:00:00']);

        return $this->siteBase . '/storage/' . $relative;
    }

    /**
     * The retention purge's daily chain, due tomorrow — in the archive
     * as on the site, so the restore re-arms it at that date and only an
     * expedite can bring it forward.
     */
    private function seedPurgeChainTomorrow(): void
    {
        $this->pdo->prepare('DELETE FROM scheduled_actions WHERE task_key = ?')
            ->execute([\Core\Privacy\Task\PurgeFormerMembersHandler::TASK_KEY]);
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, reference, run_at, status)
             VALUES ('core', ?, ?, ?, 'pending')"
        )->execute([
            \Core\Privacy\Task\PurgeFormerMembersHandler::TASK_KEY,
            \Core\Privacy\Task\PurgeFormerMembersHandler::REFERENCE,
            (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
        ]);
    }

    private function purgeRunAt(): \DateTimeImmutable
    {
        $statement = $this->pdo->prepare(
            "SELECT run_at FROM scheduled_actions WHERE module_id = 'core' AND task_key = ? AND status = 'pending'"
        );
        $statement->execute([\Core\Privacy\Task\PurgeFormerMembersHandler::TASK_KEY]);
        $runAts = $statement->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $runAts, 'the retention purge\'s daily chain is not live exactly once');

        return new \DateTimeImmutable((string) $runAts[0]);
    }

    private function assertPurgeHurried(): void
    {
        $this->assertLessThanOrEqual(
            new \DateTimeImmutable('+5 minutes'),
            $this->purgeRunAt(),
            'the purge was left for its next daily pass with erased people back in the database'
        );
    }

    private function assertPurgeNotHurried(): void
    {
        $this->assertGreaterThan(
            new \DateTimeImmutable('+1 hour'),
            $this->purgeRunAt(),
            'the purge was brought forward with no erasure to replay'
        );
    }

    private function erasureCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM privacy_erasures WHERE subject_kind = 'member' AND subject_id = 4242"
        )->fetchColumn();
    }

    /**
     * The payload of the follow-up pass the restore queued, with the actor
     * SchedulerRunner supplies from beside it.
     *
     * @return array<string, mixed>
     */
    private function resumePayload(): array
    {
        $row = $this->pdo->query(
            "SELECT payload, requested_by_user_account_id FROM scheduled_actions
             WHERE task_key = 'restore_backup' AND status = 'pending' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [];
        }
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload)) {
            return [];
        }
        $payload['requested_by_user_account_id'] = isset($row['requested_by_user_account_id'])
            ? (int) $row['requested_by_user_account_id']
            : null;

        return $payload;
    }

    /** Every follow-up pass, up to the last one, which is where the state is put back. */
    private function runResumedPasses(): void
    {
        for ($pass = 0; $pass < 20; $pass++) {
            $payload = $this->resumePayload();
            if ($payload === []) {
                return;
            }
            $this->pdo->exec("DELETE FROM scheduled_actions WHERE task_key = 'restore_backup' AND status = 'pending'");
            $this->handler->handle($payload, $this->context);
        }
        $this->fail('The restore never finished its resumed passes.');
    }

    private function seedSetting(string $key, string $value): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
        $this->pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, setting_type, label, description) VALUES (?, ?, ?, ?, ?)'
        )->execute([$key, $value, 'text', $key, '']);
    }

    private function readSetting(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * **A site whose own secrets cannot be read is refused, not restored
     * over.**
     *
     * This used to answer an empty array, and an empty array means "this
     * machine owns no credentials to keep" — `installSecrets()` only
     * overrides the keys it is handed. So an unreadable `secrets.enc`
     * ended with the ORIGIN's database host, name and password live in
     * the file just written: the exact D5 outcome, reached by a failure
     * nobody would ever see, on a site that was working a minute earlier.
     *
     * Refusing costs nothing, because it happens before the safety backup
     * and before the first write.
     */
    public function testASiteWhoseOwnSecretsAreUnreadableIsRefusedRatherThanRestoredOver(): void
    {
        $archivePath = $this->buildOriginArchive();
        $keyBefore = file_get_contents($this->siteBase . '/storage/keys/master.key');

        // Both files still there, so the site still looks configured — it
        // is the CONTENT that has gone wrong, which is the case an
        // existence check cannot see.
        file_put_contents($this->siteBase . '/storage/config/secrets.enc', 'des octets qui ne veulent rien dire');

        $this->handler->handle([
            'source' => 'upload',
            'uploaded_temp_path' => $archivePath,
            'encrypted_password' => $this->encryptedPassphrase(self::PASSPHRASE),
            'requested_by_user_account_id' => $this->userId,
        ], $this->context);

        $this->assertNotSame([], $this->journalEntries('portable_restore_refused'));
        $this->assertSame([], $this->journalEntries('backup_restore_failed'));
        $this->assertSame($keyBefore, file_get_contents($this->siteBase . '/storage/keys/master.key'));
        $this->assertFileDoesNotExist($this->siteBase . '/storage/uploads/tresorerie.pdf');
    }

    /** Builds the origin's archive and puts it where an upload would be. */
    private function buildOriginArchive(?string $originId = self::ORIGIN_ID): string
    {
        $service = new BackupService($this->connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample('0.0.1'), $originId);
        $this->cleanupPaths[] = $result['dbDumpPath'];

        $uploaded = $this->siteBase . '/storage/temp/uploaded_' . bin2hex(random_bytes(6)) . '.zip';
        @mkdir(dirname($uploaded), 0755, true);
        rename($result['zipPath'], $uploaded);
        $this->cleanupPaths[] = $uploaded;

        return $uploaded;
    }

    private function encryptedPassphrase(string $passphrase): string
    {
        return base64_encode($this->context->encryption->encrypt($passphrase, 'backup_password'));
    }

    /**
     * This test's own journal entries, and nobody else's.
     *
     * Scoped to the account created in `setUp()`. The database is this
     * class's own and emptied before each test, but a restore puts back
     * every row the dump carried, and an unscoped read would count those
     * as this pass's — which is how a passing assertion can be made to
     * fail by what the archive happened to hold.
     *
     * @return array<int, array<string, mixed>>
     */
    private function journalEntries(string $eventType): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM event_log WHERE event_type = ? AND user_account_id = ?'
        );
        $statement->execute([$eventType, $this->userId]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function lastJournalMessage(): string
    {
        $statement = $this->pdo->prepare(
            'SELECT description, context FROM event_log WHERE user_account_id = ? ORDER BY id DESC LIMIT 1'
        );
        $statement->execute([$this->userId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? (string) $row['description'] . ' ' . (string) $row['context'] : '(no journal entry)';
    }

    private function write(string $base, string $relativePath, string $contents): void
    {
        $path = $base . '/' . $relativePath;
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $contents);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * This class's own database, migrated with the whole production
     * schema and emptied, rather than `TEST_DB_NAME`: a restore replaces
     * every table of the database it runs against, which is not something
     * to do to the one every other class shares.
     */
    private function realDbConnection(): Connection
    {
        $this->productionEngine();

        return $this->productionEngineSchemaConnection();
    }
}
