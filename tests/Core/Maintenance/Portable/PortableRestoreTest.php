<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance\Portable;

use Core\Database\Connection;
use Core\Maintenance\BackupException;
use Core\Maintenance\BackupService;
use Core\Maintenance\Portable\PortableArchive;
use Core\Maintenance\Portable\PortableKeys;
use Core\Maintenance\Portable\PortableManifest;
use Core\Maintenance\Portable\PortableRestore;
use Core\Security\SecretManager;
use Core\Statistics\InstallationIdentityService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;
use Tests\Support\PortableHints;

/**
 * One installation's archive, restored onto a different installation.
 *
 * **Two real install roots, never one.** The failure this feature exists to
 * prevent, and the one D5 is written against, only appears when the machine
 * being restored ONTO has credentials of its own to lose. A test that
 * restores an archive over the installation that produced it would pass
 * with the credential handling deleted entirely, because both sides would
 * hold the same values.
 *
 * @group database
 */
#[Group('database')]
final class PortableRestoreTest extends TestCase
{
    use UsesProductionEngine;

    private const PASSPHRASE = 'quatre mots parfaitement ordinaires';
    private const ORIGIN_ID = 'aaaabbbbccccddddeeeeffff00001111';

    /** What only the origin has, and what the restore exists to carry. */
    private const ORIGIN_ENCRYPTION_KEY = 'la-clef-de-colonne-de-l-origine=';

    private string $originBase;
    private string $targetBase;
    private ?string $zipPath = null;
    private ?string $dbDumpPath = null;
    private string $originMasterKey;

    protected function setUp(): void
    {
        $this->originBase = sys_get_temp_dir() . '/portable_origin_' . uniqid();
        $this->targetBase = sys_get_temp_dir() . '/portable_target_' . uniqid();
        $this->originMasterKey = random_bytes(32);

        // The origin: content, and secrets naming ITS database.
        $this->makeFile($this->originBase, 'core/App.php', '<?php // origin app');
        $this->makeFile($this->originBase, 'public/index.php', '<?php // origin entry');
        $this->makeFile($this->originBase, 'storage/uploads/tresorerie.pdf', 'les comptes de l\'unite');
        $this->writeSecrets($this->originBase, $this->originMasterKey, [
            'db_host' => 'ancien-hebergeur.example',
            'db_port' => 3306,
            'db_name' => 'ancienne_base',
            'db_user' => 'ancien_user',
            'db_password' => 'ancien-mot-de-passe',
            'base_url' => 'https://ancien.example',
            'encryption_key' => self::ORIGIN_ENCRYPTION_KEY,
            'smtp_host' => 'smtp.example',
            'vapid_private_key' => 'la-clef-vapid-de-l-origine',
        ]);

        // The target: a different machine, with credentials of its own that
        // the restore must not touch.
        $this->makeFile($this->targetBase, 'storage/uploads/.gitkeep', '');
        $this->writeSecrets($this->targetBase, random_bytes(32), $this->targetOwnedSecrets() + [
            'encryption_key' => 'la-clef-du-site-neuf-a-remplacer',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->zipPath, $this->dbDumpPath] as $path) {
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }
        $this->removeDirectory($this->originBase);
        $this->removeDirectory($this->targetBase);
    }

    /** @return array<string, mixed> */
    private function targetOwnedSecrets(): array
    {
        return [
            'db_host' => '127.0.0.1',
            'db_port' => 3306,
            'db_name' => 'base_du_site_neuf',
            'db_user' => 'user_du_site_neuf',
            'db_password' => 'mot-de-passe-du-site-neuf',
            'base_url' => 'https://nouveau.example',
        ];
    }

    /**
     * **The one that matters: the new machine keeps its own database.**
     *
     * Writing the origin's `secrets.enc` wholesale is the obvious
     * implementation and the one that bricks a fresh installation — it
     * points the new site at the old site's database host, name and
     * password. Either those are wrong and the site will not start, or
     * they are right and the new site is quietly writing into a database
     * that still belongs to somebody else.
     */
    public function testTheTargetKeepsItsOwnDatabaseCredentials(): void
    {
        $this->restoreOntoTarget();

        $restored = $this->readSecrets($this->targetBase);

        foreach ($this->targetOwnedSecrets() as $key => $expected) {
            $this->assertSame($expected, $restored[$key] ?? null, $key . ' was overwritten by the archive.');
        }
    }

    /**
     * An origin whose own `secrets.enc` no longer matches its key still
     * writes an archive — creating one only carries the bytes — and that
     * archive's two halves cannot read each other. The restore says so in
     * a sentence the operator can act on, and **before it has written
     * anything** (issue #1228): the target is left exactly as it was — its
     * key, its secrets, so its own database credentials — not holding a key
     * and a blob that open nothing.
     */
    public function testAnArchiveWhoseOwnKeyCannotReadItsSecretsIsRefusedAsUnusable(): void
    {
        $targetKey = (string) file_get_contents($this->targetBase . '/storage/keys/master.key');
        $targetSecrets = (string) file_get_contents($this->targetBase . '/storage/config/secrets.enc');
        file_put_contents($this->originBase . '/storage/config/secrets.enc', 'des octets qui ne veulent rien dire');

        try {
            $this->restoreOntoTarget();
            $this->fail('An archive whose key cannot read its own secrets was installed.');
        } catch (BackupException $e) {
            $this->assertSame(
                'Les clés de cette sauvegarde ne permettent pas de lire ses propres secrets — l\'archive est '
                . 'inutilisable.',
                $e->getMessage()
            );
            $this->assertInstanceOf(\Core\Security\DecryptionException::class, $e->getPrevious());
        }

        $this->assertSame($targetKey, file_get_contents($this->targetBase . '/storage/keys/master.key'));
        $this->assertSame($targetSecrets, file_get_contents($this->targetBase . '/storage/config/secrets.enc'));
        $this->assertSame(
            $this->targetOwnedSecrets()['db_password'],
            $this->readSecrets($this->targetBase)['db_password'] ?? null,
            'the target still opens its own secrets, database credentials included'
        );
    }

    /**
     * The other way the two halves can disagree: a well-formed `secrets.enc`
     * sealed by ANOTHER key. Just as unusable, and just as refused before a
     * write.
     */
    public function testAnArchiveWhoseKeyIsNotTheOneThatSealedItsSecretsLeavesTheTargetAlone(): void
    {
        $targetKey = (string) file_get_contents($this->targetBase . '/storage/keys/master.key');
        $targetSecrets = (string) file_get_contents($this->targetBase . '/storage/config/secrets.enc');
        // The origin's blob, re-sealed under a key its master.key is not.
        $this->makeFile($this->originBase, 'storage/keys/other.key', random_bytes(32));
        (new SecretManager(
            $this->originBase . '/storage/keys/other.key',
            $this->originBase . '/storage/config/secrets.enc'
        ))->writeSecrets(['encryption_key' => 'x']);

        try {
            $this->restoreOntoTarget();
            $this->fail('An archive whose key did not seal its secrets was installed.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('inutilisable', $e->getMessage());
        }

        $this->assertSame($targetKey, file_get_contents($this->targetBase . '/storage/keys/master.key'));
        $this->assertSame($targetSecrets, file_get_contents($this->targetBase . '/storage/config/secrets.enc'));
    }

    /**
     * And the half that would make keeping them pointless: everything the
     * archive exists to carry does arrive.
     *
     * A restore that preserved the target's credentials by preserving the
     * whole file would pass the test above and be completely useless — the
     * new site would start, and would not read a single encrypted column.
     */
    public function testTheEncryptionKeysOfTheOriginDoArrive(): void
    {
        $this->restoreOntoTarget();

        $restored = $this->readSecrets($this->targetBase);

        $this->assertSame(self::ORIGIN_ENCRYPTION_KEY, $restored['encryption_key'] ?? null);
        $this->assertSame('la-clef-vapid-de-l-origine', $restored['vapid_private_key'] ?? null);
        $this->assertSame('smtp.example', $restored['smtp_host'] ?? null);
        $this->assertSame(
            $this->originMasterKey,
            file_get_contents($this->targetBase . '/storage/keys/master.key'),
            'the master key on the target is not the origin\'s, so nothing it wrote can be read'
        );
    }

    public function testTheFilesOfTheOriginArrive(): void
    {
        $this->restoreOntoTarget();

        $this->assertFileExists($this->targetBase . '/storage/uploads/tresorerie.pdf');
        $this->assertSame(
            'les comptes de l\'unite',
            file_get_contents($this->targetBase . '/storage/uploads/tresorerie.pdf')
        );
    }

    /**
     * **No compiled template survives a restore** (issue #1103). A file in
     * `storage/temp/twig_cache/` is PHP the next page runs; whatever the
     * extraction guards let through, the restore ends by emptying it.
     */
    public function testTheCompiledTemplatesOfTheTargetAreEmptied(): void
    {
        $this->makeFile($this->targetBase, 'storage/temp/twig_cache/1.0.0/ab/abcdef.php', '<?php // compiled');

        $this->restoreOntoTarget();

        $this->assertDirectoryDoesNotExist($this->targetBase . '/storage/temp/twig_cache');
        $this->assertFileExists($this->targetBase . '/storage/uploads/tresorerie.pdf');
    }

    /**
     * An archive this site produced stays restorable when it carries the
     * deny-all `.htaccess` the site writes into a storage directory — and
     * that file is the one thing not put back (issue #1103).
     */
    public function testAnHtaccessTheSiteWroteDoesNotStopTheRestoreAndIsNotWritten(): void
    {
        $this->makeFile($this->originBase, 'storage/restore/incoming/.htaccess', "Require all denied\n");

        $this->restoreOntoTarget();

        $this->assertFileExists($this->targetBase . '/storage/uploads/tresorerie.pdf');
        $this->assertFileDoesNotExist($this->targetBase . '/storage/restore/incoming/.htaccess');
    }

    /**
     * The archive's own bookkeeping never lands on the restored site.
     *
     * A `secrets/` directory in the site root would hold the SEALED bytes
     * next to the live key — the archive's whole protection undone by the
     * restore that used it.
     */
    public function testNeitherTheSealedSecretsNorTheManifestAreLeftOnDisk(): void
    {
        $this->restoreOntoTarget();

        $this->assertDirectoryDoesNotExist($this->targetBase . '/secrets');
        $this->assertFileDoesNotExist($this->targetBase . '/' . PortableManifest::MEMBER);
    }

    /**
     * **What is written is what was checked** (issue #1521): each entry by
     * its index, to its canonical path. A real archive with an empty file
     * restores it empty, and the root of the installation gains nothing.
     */
    public function testARestoreWritesEachCheckedEntryWhereItsNameSaysAndNothingElse(): void
    {
        $this->makeFile($this->originBase, 'storage/uploads/vide.txt', '');
        $before = scandir($this->targetBase) ?: [];

        $this->restoreOntoTarget();

        $this->assertSame(
            'les comptes de l\'unite',
            file_get_contents($this->targetBase . '/storage/uploads/tresorerie.pdf')
        );
        $this->assertSame('', file_get_contents($this->targetBase . '/storage/uploads/vide.txt'));
        $this->assertSame($before, scandir($this->targetBase) ?: [], 'nothing new at the root of the installation');
    }

    /**
     * **The twin with backslashes** (issue #1521): appended beside a real
     * member, in clear, by somebody holding the archive but not its
     * passphrase. It used to pass every check under its normalised name and
     * be written under its raw one — at the root of the installation on
     * Linux. Refused at the door, and nothing is written.
     */
    public function testAnEntryNamedWithBackslashesIsRefusedAndNothingIsWritten(): void
    {
        $service = new BackupService($this->realDbConnection(), $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }
        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->zipPath) === true);
        $this->assertTrue($zip->addFromString('storage\\uploads\\tresorerie.pdf', '<svg onload="alert(1)"/>'));
        $this->assertTrue($zip->close());
        $before = scandir($this->targetBase) ?: [];

        try {
            PortableArchive::open($this->zipPath, self::PASSPHRASE);
            $this->fail('An archive with a backslash-named entry was opened.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('nom invalide', $e->getMessage());
        }

        $this->assertSame($before, scandir($this->targetBase) ?: []);
        $this->assertFileDoesNotExist($this->targetBase . '/storage/uploads/tresorerie.pdf');
    }

    /**
     * **The write's own length check** (PR #1642 review). The digest walk
     * refuses a member longer than its header first; `writeEntry()` holds
     * the same rule where a byte reaches the disk, so the two cannot
     * disagree. Reached here without the digest walk, on a genuine archive
     * whose storage file declares fewer bytes than it holds: refused, and
     * nothing left where it would have gone.
     */
    public function testTheExtractionRefusesAnEntryLongerThanItsHeaderOnItsOwn(): void
    {
        $service = new BackupService($this->realDbConnection(), $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }
        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $this->assertTrue($this->understateDeclaredSize($this->zipPath, 'storage/uploads/tresorerie.pdf', 4));

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);
        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->extractFiles($archive);
            $this->fail('An entry longer than its header was written.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('extraction', $e->getMessage());
        } finally {
            $archive->close();
        }

        $this->assertFileDoesNotExist($this->targetBase . '/storage/uploads/tresorerie.pdf');
    }

    /**
     * D6 and its neighbours, on a real database.
     *
     * The identifier is blanked rather than replaced so that
     * `InstallationIdentityService` mints the next one through its own
     * concurrency-safe claim — so what is asserted here is that the site
     * no longer answers with the origin's identity, and that asking for one
     * produces something new.
     */
    public function testTheRestoredInstallationBecomesANewOneRatherThanASecondCopy(): void
    {
        $connection = $this->realDbConnection();
        $pdo = $connection->getPdo();

        $this->seedSetting($pdo, InstallationIdentityService::INSTALLATION_ID_SETTING, self::ORIGIN_ID);
        $this->seedSetting($pdo, PortableRestore::RESTORED_FROM_SETTING, '');
        $this->seedSetting($pdo, 'base_url', 'https://ancien.example');

        (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))
            ->adoptNewIdentity($pdo, self::ORIGIN_ID, 'https://nouveau.example');

        $this->assertSame(
            '',
            $this->readSetting($pdo, InstallationIdentityService::INSTALLATION_ID_SETTING),
            'the restored site still answers with the identity of the site it came from'
        );
        $this->assertSame(self::ORIGIN_ID, $this->readSetting($pdo, PortableRestore::RESTORED_FROM_SETTING));
        $this->assertSame('https://nouveau.example', $this->readSetting($pdo, 'base_url'));
    }

    /**
     * The push subscriptions of the old domain go.
     *
     * A service worker is bound to its origin: carried elsewhere, every
     * endpoint is already dead, and keeping them means every send spends a
     * request collecting a 410 before pruning what was never going to work.
     */
    public function testThePushSubscriptionsOfTheOldDomainAreEmptied(): void
    {
        $connection = $this->realDbConnection();
        $pdo = $connection->getPdo();

        $pdo->exec('DELETE FROM push_subscriptions');
        $userId = $this->seedUserAccount($pdo);
        $pdo->prepare(
            'INSERT INTO push_subscriptions (user_account_id, endpoint, endpoint_blind_index, auth_key, p256dh_key) '
            . 'VALUES (?, ?, ?, ?, ?)'
        )->execute([$userId, 'x', str_repeat('a', 64), 'y', 'z']);
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn());

        (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))
            ->adoptNewIdentity($pdo, null, null);

        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn());
    }

    /**
     * An origin old enough to predate the push subscriptions has no such
     * table in its dump, and a table that is not there holds nothing to
     * empty: the new identity is still adopted, and nothing is created.
     */
    public function testAnOriginThatPredatesPushSubscriptionsStillAdoptsTheNewIdentity(): void
    {
        $pdo = \Tests\DatabaseTestHelper::createTestDatabase();
        $pdo->exec('DROP TABLE push_subscriptions');
        $this->seedSetting($pdo, InstallationIdentityService::INSTALLATION_ID_SETTING, self::ORIGIN_ID);
        $this->seedSetting($pdo, PortableRestore::RESTORED_FROM_SETTING, '');
        $this->seedSetting($pdo, 'base_url', 'https://ancien.example');

        (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))
            ->adoptNewIdentity($pdo, self::ORIGIN_ID, 'https://nouveau.example');

        $this->assertSame('', $this->readSetting($pdo, InstallationIdentityService::INSTALLATION_ID_SETTING));
        $this->assertSame(self::ORIGIN_ID, $this->readSetting($pdo, PortableRestore::RESTORED_FROM_SETTING));
        $this->assertSame('https://nouveau.example', $this->readSetting($pdo, 'base_url'));
        $this->assertSame(
            0,
            (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'push_subscriptions'")->fetchColumn()
        );
    }

    /**
     * **The whole sequence, on a real database**: the archive's dump goes
     * back, its data goes back, its keys go in last.
     *
     * Last is deliberate and is the reason these four steps live in one
     * method rather than in each caller: an installation whose restore
     * died half way still holds the keys to the database it had before,
     * rather than the keys to one it never received.
     *
     * This is the wizard's path in miniature — the roadmap's « restauration
     * sur une base vide depuis l'assistant » — minus the HTTP layer, which
     * is what `SetupPortableRestoreTest` covers.
     */
    public function testTheWholeSequenceRestoresTheDatabaseTheDataAndTheKeys(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        // A row that exists only in the ORIGIN's database, so that "the dump
        // came back" is a fact about content and not about a table existing.
        $marker = 'unite-' . bin2hex(random_bytes(4));
        $this->seedSetting($connection->getPdo(), 'site_name', $marker);

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        // The target's database is emptied of that fact before the restore,
        // exactly as a freshly installed one would be.
        $this->seedSetting($connection->getPdo(), 'site_name', 'site tout neuf');

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);
        $archive->verifyDeclaredMembers();

        (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
            $archive,
            new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
            $this->targetOwnedSecrets(),
            $connection->getPdo()
        );
        $archive->close();

        $this->assertSame(
            $marker,
            $this->readSetting($connection->getPdo(), 'site_name'),
            'the origin\'s database did not come back'
        );
        $this->assertFileExists($this->targetBase . '/storage/uploads/tresorerie.pdf');
        $this->assertSame(
            $this->originMasterKey,
            file_get_contents($this->targetBase . '/storage/keys/master.key')
        );

        $restored = $this->readSecrets($this->targetBase);
        $this->assertSame(self::ORIGIN_ENCRYPTION_KEY, $restored['encryption_key'] ?? null);
        foreach ($this->targetOwnedSecrets() as $key => $expected) {
            $this->assertSame($expected, $restored[$key] ?? null, $key . ' was overwritten by the archive.');
        }

        // And the dump it wrote to do all that does not survive it.
        $this->assertSame(
            [],
            glob($this->targetBase . '/storage/temp/portable_restore_*.sql') ?: [],
            'the restored dump was left behind in storage/temp'
        );
    }

    /**
     * An archive with no database in it is refused, rather than restoring
     * the files of a site whose data never arrives.
     */
    public function testAnArchiveWithoutADatabaseIsRefused(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->zipPath) === true);
        $this->assertTrue($zip->deleteName('database.sql'));
        $zip->close();

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);

        $this->expectException(BackupException::class);

        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
                $archive,
                new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
                $this->targetOwnedSecrets(),
                $connection->getPdo()
            );
        } finally {
            $archive->close();
        }
    }

    /**
     * An archive carrying no site data is refused, and refused early.
     *
     * It is not a corrupt file — it opens, its digests match, its
     * database is there — which is exactly why it needs saying: without
     * this the restore would replace the database with the origin's and
     * then extract nothing, leaving a site whose data and whose files
     * disagree.
     */
    public function testAnArchiveWithNoSiteFilesIsRefusedBeforeTheDatabaseIsReplaced(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->zipPath) === true);
        for ($i = $zip->numFiles - 1; $i >= 0; $i--) {
            $stat = $zip->statIndex($i);
            if ($stat !== false && str_starts_with((string) $stat['name'], 'storage/')) {
                $this->assertTrue($zip->deleteIndex($i));
            }
        }
        $zip->close();

        $intact = 'cible-intacte-' . bin2hex(random_bytes(4));
        $this->seedSetting($connection->getPdo(), 'site_name', $intact);

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);

        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
                $archive,
                new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
                $this->targetOwnedSecrets(),
                $connection->getPdo()
            );
            $this->fail('An archive with nothing to restore was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('aucun fichier à restaurer', $e->getMessage());
        } finally {
            $archive->close();
        }

        $this->assertSame($intact, $this->readSetting($connection->getPdo(), 'site_name'));
    }

    /**
     * An archive whose key cannot read its own secrets is refused before the
     * DATABASE is replaced, not only before the keys are written (issue
     * #1228): it used to be found by the very last step, by an installation
     * that no longer had its own data.
     */
    public function testAnArchiveWhoseKeyCannotReadItsSecretsIsRefusedBeforeTheDatabaseIsReplaced(): void
    {
        file_put_contents($this->originBase . '/storage/config/secrets.enc', 'des octets qui ne veulent rien dire');

        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $intact = 'cible-intacte-' . bin2hex(random_bytes(4));
        $this->seedSetting($connection->getPdo(), 'site_name', $intact);
        $targetSecrets = (string) file_get_contents($this->targetBase . '/storage/config/secrets.enc');

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);

        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
                $archive,
                new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
                $this->targetOwnedSecrets(),
                $connection->getPdo()
            );
            $this->fail('An archive whose key cannot read its secrets was applied.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('inutilisable', $e->getMessage());
        } finally {
            $archive->close();
        }

        $this->assertSame($intact, $this->readSetting($connection->getPdo(), 'site_name'), 'the database is the target\'s');
        $this->assertSame($targetSecrets, file_get_contents($this->targetBase . '/storage/config/secrets.enc'));
        $this->assertFileDoesNotExist($this->targetBase . '/core/App.php', 'no file of the archive was extracted');
    }

    /**
     * **A dump that inflates far past what its own header declares.**
     *
     * The size the ceiling is checked against comes from the zip's
     * central directory — which is to say from whoever wrote the archive.
     * An entry may declare a few kilobytes and expand to gigabytes;
     * DEFLATE ratios past 1000:1 are ordinary, and `PortableRestore` has
     * no disk budget of its own. So the declared size has to bound the
     * COPY, not merely be compared with it once the disk is full.
     *
     * Capping alone would not be enough either, and that is the half this
     * test actually bites on: with the copy capped and nothing checking
     * for what follows, a payload longer than its header claims is
     * SILENTLY TRUNCATED — and a dump cut at a statement boundary
     * restores without complaint, which is the failure this whole method
     * is written against. Remove the one-byte read past the cap and this
     * test fails, on the message.
     *
     * The cap itself is a `$length` argument, and its effect — how many
     * bytes reached the disk before the refusal — is not observable from
     * outside without a filesystem quota, so what is asserted here is the
     * refusal and the absence of truncation, not the byte count.
     *
     * The archive is genuine — written by `BackupService` — and only its
     * central-directory size field is altered afterwards, because that is
     * exactly the one thing an attacker controls and the reader believes.
     */
    public function testADumpThatInflatesPastItsDeclaredSizeIsRefused(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $this->assertTrue($this->understateDeclaredSize($this->zipPath, 'database.sql', 1000));

        $intact = 'cible-intacte-' . bin2hex(random_bytes(4));
        $this->seedSetting($connection->getPdo(), 'site_name', $intact);

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);

        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
                $archive,
                new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
                $this->targetOwnedSecrets(),
                $connection->getPdo()
            );
            $this->fail('A dump larger than the size it declares was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('en entier', $e->getMessage());
        } finally {
            $archive->close();
        }

        $this->assertSame(
            [],
            glob($this->targetBase . '/storage/temp/portable_restore_*.sql') ?: [],
            'the partial dump was left on the disk it was about to fill'
        );
        $this->assertSame($intact, $this->readSetting($connection->getPdo(), 'site_name'));
    }

    /**
     * Rewrites one entry's declared uncompressed size in the zip's central
     * directory, leaving the payload alone.
     *
     * Hand-patched bytes, deliberately: `ZipArchive` cannot produce an
     * archive that lies about itself, and an archive that lies about
     * itself is the whole subject.
     */
    private function understateDeclaredSize(string $zipPath, string $entry, int $declared): bool
    {
        $raw = (string) file_get_contents($zipPath);
        $offset = 0;
        $patched = false;

        while (($position = strpos($raw, "PK\x01\x02", $offset)) !== false) {
            $nameLength = (int) unpack('v', substr($raw, $position + 28, 2))[1];
            if (substr($raw, $position + 46, $nameLength) === $entry) {
                $raw = substr_replace($raw, pack('V', $declared), $position + 24, 4);
                $patched = true;
            }
            $offset = $position + 4;
        }

        file_put_contents($zipPath, $raw);

        return $patched;
    }

    /**
     * **Sealed secrets that do not unseal are refused while the target is
     * intact** (#1245).
     *
     * Unsealing writes nothing, yet it ran LAST — after the database had
     * been replaced and the files extracted — so an archive whose secrets
     * could not be opened was refused by an installation that no longer had
     * its own data. Here the archive is genuine and only its master key's
     * envelope is replaced, with a digest the manifest agrees with: every
     * check that came before passes, and the one that matters is the first
     * thing the restore does.
     */
    public function testSecretsThatDoNotUnsealAreRefusedBeforeTheDatabaseIsReplaced(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];
        $this->replaceSealedMasterKeyWithGarbage($this->zipPath);

        $intact = 'cible-intacte-' . bin2hex(random_bytes(4));
        $this->seedSetting($connection->getPdo(), 'site_name', $intact);
        $targetKeyBefore = (string) file_get_contents($this->targetBase . '/storage/keys/master.key');

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);
        $archive->verifyDeclaredMembers();

        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
                $archive,
                new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
                $this->targetOwnedSecrets(),
                $connection->getPdo()
            );
            $this->fail('An archive whose secrets do not unseal was restored.');
        } catch (BackupException $e) {
            $this->assertNotSame('', $e->getMessage());
        } finally {
            $archive->close();
        }

        $this->assertSame($intact, $this->readSetting($connection->getPdo(), 'site_name'), 'the database is untouched');
        $this->assertFileDoesNotExist(
            $this->targetBase . '/storage/uploads/tresorerie.pdf',
            'and no file of the archive was extracted'
        );
        $this->assertSame(
            $targetKeyBefore,
            (string) file_get_contents($this->targetBase . '/storage/keys/master.key'),
            'and the target keeps its own key'
        );
    }

    /**
     * Replaces the sealed master key of a genuine archive with bytes that
     * are not an envelope, then re-declares its digest — so the archive is
     * consistent with itself and only fails to UNSEAL.
     */
    private function replaceSealedMasterKeyWithGarbage(string $zipPath): void
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);

        $keys = PortableKeys::derive(self::PASSPHRASE, PortableKeys::parseComment($zip->getArchiveComment()));
        $zip->setPassword($keys->archivePassword());

        $manifest = json_decode(
            \Core\Maintenance\Portable\SecretEnvelope::open(
                (string) $zip->getFromName(PortableManifest::MEMBER),
                $keys->envelopeKey()
            ),
            true
        );
        $this->assertIsArray($manifest);

        $member = PortableManifest::SECRET_MEMBERS['keys/master.key'];
        $garbage = 'des octets qui ne sont pas une enveloppe';
        $manifest['members'][$member] = ['sha256' => hash('sha256', $garbage), 'bytes' => strlen($garbage)];

        $sealedManifest = \Core\Maintenance\Portable\SecretEnvelope::seal(
            (string) json_encode($manifest),
            $keys->envelopeKey()
        );
        foreach ([[$member, $garbage], [PortableManifest::MEMBER, $sealedManifest]] as [$name, $bytes]) {
            $this->assertTrue($zip->addFromString($name, $bytes));
            $this->assertTrue($zip->setEncryptionName($name, \ZipArchive::EM_AES_256, $keys->archivePassword()));
        }

        $this->assertTrue($zip->close());
    }

    /**
     * **A hostile entry is refused while the target is still intact.**
     *
     * `restorableEntries()` is where a `..` path, a symlink or a payload
     * over the ceiling is caught, and it used to be reached only through
     * `extractFiles()` — which runs AFTER the database has been replaced.
     * The refusal still happened, on an installation whose own data was
     * already gone: the archive cost exactly what it would have cost if it
     * had been accepted. So what is asserted here is not that the archive
     * is refused, which was never in doubt, but that the target's database
     * is untouched when it is.
     */
    public function testAHostileEntryIsRefusedBeforeTheDatabaseIsReplaced(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        // The name the archive's dump carries, so that "the database was
        // replaced" is a fact about content rather than about a table.
        $this->seedSetting($connection->getPdo(), 'site_name', 'le site de l\'archive');

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->zipPath) === true);
        $this->assertTrue($zip->addFromString('storage/../../evil.txt', 'des octets choisis ailleurs'));
        $zip->close();

        $intact = 'cible-intacte-' . bin2hex(random_bytes(4));
        $this->seedSetting($connection->getPdo(), 'site_name', $intact);

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);

        try {
            (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))->apply(
                $archive,
                new BackupService($connection, $this->targetBase . '/storage', $this->targetBase),
                $this->targetOwnedSecrets(),
                $connection->getPdo()
            );
            $this->fail('An archive containing a path outside the install root was accepted.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('chemin non autorisé', $e->getMessage());
        } finally {
            $archive->close();
        }

        $this->assertSame(
            $intact,
            $this->readSetting($connection->getPdo(), 'site_name'),
            'the target\'s database was replaced before the archive was found to be unusable'
        );
        $this->assertFileDoesNotExist(
            $this->targetBase . '/storage/uploads/tresorerie.pdf',
            'the archive\'s files landed on a target the restore then refused'
        );
    }

    /**
     * **What the safety backup cannot put back.**
     *
     * `BackupService::createFileBackup()` excludes `storage/keys/` and
     * `storage/config/` in every mode — secrets never travel in an
     * ordinary archive — so the automatic rollback restores the database
     * and the file tree and leaves whatever keys are on disk. After a
     * failed portable restore those are the ARCHIVE's, and both outcomes
     * are bad: an installation that cannot read the data just handed back
     * to it, or one quietly pointed at the origin's database while the
     * journal says the previous state was restored.
     *
     * Hence the snapshot. This asserts it round-trips the two files whose
     * loss is unrecoverable.
     */
    public function testTheTargetsOwnKeysCanBePutBackAfterAFailedRestore(): void
    {
        $restore = new PortableRestore($this->targetBase, $this->targetBase . '/storage');

        $before = $restore->secretsSnapshot();
        $this->assertNotNull($before['storage/keys/master.key'] ?? null);

        // Whatever a half-finished restore left behind.
        file_put_contents($this->targetBase . '/storage/keys/master.key', 'la clef de l\'archive');
        file_put_contents($this->targetBase . '/storage/config/secrets.enc', 'le blob de l\'archive');

        $restore->restoreSecretsSnapshot($before);

        $this->assertSame(
            $before['storage/keys/master.key'],
            file_get_contents($this->targetBase . '/storage/keys/master.key')
        );
        $this->assertSame(
            $before['storage/config/secrets.enc'],
            file_get_contents($this->targetBase . '/storage/config/secrets.enc')
        );
    }

    /**
     * **And on a fresh installation, putting back "nothing" means
     * deleting.**
     *
     * This is the wizard's case and the one that matters most there. A
     * failed restore that left the archive's keys behind would leave
     * `SecretManager::isInitialized()` answering true — so the next
     * attempt is refused as "already configured", on a site with no
     * database, no account and no way forward. The operator would be stuck
     * for good, by a failure that should have cost them one retry.
     */
    public function testAFreshInstallationIsLeftUnconfiguredRatherThanHalfConfigured(): void
    {
        $freshBase = $this->targetBase . '/fresh';
        @mkdir($freshBase . '/storage/keys', 0700, true);
        @mkdir($freshBase . '/storage/config', 0700, true);

        $restore = new PortableRestore($freshBase, $freshBase . '/storage');
        $before = $restore->secretsSnapshot();
        $this->assertNull($before['storage/keys/master.key']);

        file_put_contents($freshBase . '/storage/keys/master.key', 'la clef de l\'archive');
        file_put_contents($freshBase . '/storage/config/secrets.enc', 'le blob de l\'archive');
        $this->assertTrue(
            (new SecretManager(
                $freshBase . '/storage/keys/master.key',
                $freshBase . '/storage/config/secrets.enc'
            ))->isInitialized()
        );

        $restore->restoreSecretsSnapshot($before);

        $this->assertFalse(
            (new SecretManager(
                $freshBase . '/storage/keys/master.key',
                $freshBase . '/storage/config/secrets.enc'
            ))->isInitialized(),
            'the wizard would refuse the next attempt as already configured'
        );
    }

    /**
     * **The snapshot has to outlive the process that took it.**
     *
     * On the Maintenance path the migration is deferred to the scheduler,
     * so a restore can fail on a pass that runs hours later, in another
     * process, with the in-memory snapshot long gone. The rollback there
     * restores the database and the file tree from the safety archive —
     * which structurally cannot carry `storage/keys/` or
     * `storage/config/`. Held only in memory, the target's own keys would
     * be recoverable on the synchronous failure and lost on the deferred
     * one, and the second is the worse: the site comes back with its own
     * database and somebody else's key, while the journal reports a clean
     * recovery.
     *
     * What travels between the two passes is the PATH — never the key
     * material, which would then sit in a scheduler row.
     */
    public function testTheTargetsOwnKeysSurviveAFailureOnALaterPass(): void
    {
        $restore = new PortableRestore($this->targetBase, $this->targetBase . '/storage');
        $before = $restore->secretsSnapshot();

        $held = $restore->holdSecretsAside($before);
        $this->assertFileExists($held);
        $this->assertStringNotContainsString(
            (string) $before['storage/keys/master.key'],
            (string) file_get_contents($held),
            'the key is in the held file as plain bytes'
        );

        // What the first pass then did, and what the resumed one has to
        // undo: the archive's keys are on disk and the snapshot is gone.
        file_put_contents($this->targetBase . '/storage/keys/master.key', 'la clef de l\'archive');
        file_put_contents($this->targetBase . '/storage/config/secrets.enc', 'le blob de l\'archive');
        unset($before, $restore);

        // A different instance, as a later pass would be.
        (new PortableRestore($this->targetBase, $this->targetBase . '/storage'))
            ->restoreSecretsHeldAside($held);

        $restored = $this->readSecrets($this->targetBase);
        foreach ($this->targetOwnedSecrets() as $key => $expected) {
            $this->assertSame($expected, $restored[$key] ?? null, $key . ' did not survive the resumed pass.');
        }
        $this->assertFileDoesNotExist($held, 'the held key material was left on disk after being used');
    }

    /**
     * And on a fresh installation it deletes, exactly as the in-memory
     * snapshot does — the wizard's case, where leaving the archive's keys
     * behind makes the next attempt refuse itself as already configured.
     */
    public function testAFreshInstallationIsLeftUnconfiguredByTheHeldSnapshotToo(): void
    {
        $freshBase = $this->targetBase . '/fresh_hold';
        @mkdir($freshBase . '/storage/keys', 0700, true);
        @mkdir($freshBase . '/storage/config', 0700, true);

        $restore = new PortableRestore($freshBase, $freshBase . '/storage');
        $held = $restore->holdSecretsAside($restore->secretsSnapshot());

        file_put_contents($freshBase . '/storage/keys/master.key', 'la clef de l\'archive');
        file_put_contents($freshBase . '/storage/config/secrets.enc', 'le blob de l\'archive');

        $restore->restoreSecretsHeldAside($held);

        $this->assertFalse(
            (new SecretManager(
                $freshBase . '/storage/keys/master.key',
                $freshBase . '/storage/config/secrets.enc'
            ))->isInitialized()
        );
    }

    /** Builds the origin's archive and restores it onto the target root. */
    private function restoreOntoTarget(): void
    {
        $service = new BackupService($this->realDbConnection(), $this->originBase . '/storage', $this->originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample(), self::ORIGIN_ID);
        $this->zipPath = $result['zipPath'];
        $this->dbDumpPath = $result['dbDumpPath'];

        $archive = PortableArchive::open($this->zipPath, self::PASSPHRASE);
        $archive->verifyDeclaredMembers();

        $restore = new PortableRestore($this->targetBase, $this->targetBase . '/storage');
        $restore->extractFiles($archive);
        $restore->installSecrets($archive, $this->targetOwnedSecrets());

        $archive->close();
    }

    /** @param array<string, mixed> $secrets */
    private function writeSecrets(string $base, string $masterKey, array $secrets): void
    {
        $this->makeFile($base, 'storage/keys/master.key', $masterKey);
        (new SecretManager($base . '/storage/keys/master.key', $base . '/storage/config/secrets.enc'))
            ->writeSecrets($secrets);
    }

    /** @return array<string, mixed> */
    private function readSecrets(string $base): array
    {
        return (new SecretManager($base . '/storage/keys/master.key', $base . '/storage/config/secrets.enc'))
            ->readSecrets();
    }

    private function seedSetting(\PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
        $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, setting_type, label, description) VALUES (?, ?, ?, ?, ?)'
        )->execute([$key, $value, 'text', $key, '']);
    }

    /**
     * A subscription needs an account to belong to — the foreign key is the
     * point, not an obstacle: it is what makes emptying this table on a
     * restore a decision rather than a side effect of the accounts arriving.
     */
    private function seedUserAccount(\PDO $pdo): int
    {
        $blindIndex = hash('sha256', 'portable-restore-test-' . uniqid());
        $pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['chiffre', $blindIndex]);

        return (int) $pdo->lastInsertId();
    }

    private function readSetting(\PDO $pdo, string $key): ?string
    {
        $statement = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    private function makeFile(string $base, string $relativePath, string $content): void
    {
        $path = $base . '/' . $relativePath;
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $content);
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
