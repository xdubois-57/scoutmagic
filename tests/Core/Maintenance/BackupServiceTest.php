<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Database\Connection;
use Core\Maintenance\BackupException;
use Core\Maintenance\BackupService;
use Core\Storage\Location\DeclaredStorageDirectories;
use PHPUnit\Framework\TestCase;
use Tests\Support\ZipTampering;
use Tests\UsesProductionEngine;

#[\PHPUnit\Framework\Attributes\Group('database')]
class BackupServiceTest extends TestCase
{
    use UsesProductionEngine;

    private string $basePath;
    private string $storagePath;
    private BackupService $service;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/backup_test_' . uniqid();
        $this->storagePath = $this->basePath . '/storage';

        // Minimal fake site tree: core/modules/public/storage with a
        // handful of files, including the sensitive/excluded directories
        // and a gallery media file, to exercise the include/exclude logic
        // without touching the real project tree.
        $this->makeFile('core/App.php', '<?php // app');
        $this->makeFile('modules/gallery/module.json', '{}');
        $this->makeFile('public/index.php', '<?php // entry');
        // Both are replaced wholesale by an update now that every channel
        // installs a CI-built artifact carrying vendor/ — so a rollback
        // that did not archive them would leave the restored code running
        // against the new dependencies and the new declared schema.
        $this->makeFile('vendor/autoload.php', '<?php // composer');
        $this->makeFile('vendor/twig/twig/src/Environment.php', '<?php // twig');
        $this->makeFile('schema/core.sql', 'CREATE TABLE members (id INT);');
        $this->makeFile('storage/keys/master.key', 'secret-key-bytes');
        $this->makeFile('storage/config/secrets.enc', 'secret-config');
        $this->makeFile('storage/temp/scratch.txt', 'ephemeral');
        $this->makeFile('storage/gallery/1/photo.jpg', 'fake-jpeg-bytes');
        $this->makeFile('storage/uploads/doc.pdf', 'fake-pdf-bytes');

        // Fake credentials — fine for tests that never actually shell out
        // to mysqldump (scope/password validation, file backup, encryption
        // support check all fail/succeed before touching the database).
        $this->connection = new Connection('127.0.0.1', 3306, 'nonexistent_db', 'nobody', '');
        $this->service = new BackupService($this->connection, $this->storagePath, $this->basePath);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    /**
     * The same service, told that these absolute directories are declared
     * storage locations — which since D10 is the only thing that keeps a
     * directory out of an archive.
     */
    private function serviceDeclaring(string ...$directories): BackupService
    {
        return new BackupService(
            $this->connection,
            $this->storagePath,
            $this->basePath,
            null,
            DeclaredStorageDirectories::fromPaths(array_values($directories))
        );
    }

    private function makeFile(string $relativePath, string $content): void
    {
        $path = $this->basePath . '/' . $relativePath;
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
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }

    // ————— The disk budget (Core\Storage\DiskBudget) —————

    /**
     * The estimate must cover everything the archive will actually read.
     * The direction that hurts is the quiet one: an estimate that leaves
     * out what the archive puts in reports « it fits » about a write that
     * does not, which is how an archive ends up truncated.
     */
    public function testTheFileBackupEstimateCoversTheTreeItIsAboutToArchive(): void
    {
        // core/App.php + modules/gallery/module.json + public/index.php +
        // vendor ×2 + schema/core.sql + storage/uploads/doc.pdf + the
        // gallery photo. The excluded trees (keys, config, temp) are not
        // in it — and the gallery IS, because this installation has
        // declared no storage location.
        $nothingDeclared = $this->service->estimateFileBackupBytes();
        $galleryDeclared = $this->serviceDeclaring($this->storagePath . '/gallery')
            ->estimateFileBackupBytes();

        $this->assertGreaterThan(0, $galleryDeclared);
        $this->assertSame(
            $galleryDeclared + strlen('fake-jpeg-bytes'),
            $nothingDeclared,
            'a declared location is exactly the difference between the two estimates'
        );
    }

    public function testTheFileBackupEstimateLeavesOutWhatTheArchiveLeavesOut(): void
    {
        $excludedBytes = strlen('secret-key-bytes') + strlen('secret-config') + strlen('ephemeral');
        $everything = 0;
        foreach (['core', 'docs', 'modules', 'public', 'schema', 'scripts', 'storage', 'types', 'vendor'] as $top) {
            $everything += \Core\Storage\DirectorySize::measure($this->basePath . '/' . $top, [], \Core\Storage\DirectoryWalk::Archive);
        }

        $this->assertSame(
            $everything - $excludedBytes,
            $this->service->estimateFileBackupBytes()
        );
    }

    /**
     * The full backup writes four trees, not the safety backup's six —
     * `vendor` and `schema` are deliberately absent from it. An estimate
     * that summed all six would inflate the pre-write check by the whole
     * of `vendor/` and could refuse a backup that would have fitted.
     */
    public function testTheEstimateSizesOnlyTheTreesTheCallerWillArchive(): void
    {
        $everything = $this->service->estimateFileBackupBytes();
        $fullBackupOnly = $this->service->estimateFileBackupBytes(['core', 'modules', 'public', 'storage']);

        $vendorAndSchema = strlen('<?php // composer')
            + strlen('<?php // twig')
            + strlen('CREATE TABLE members (id INT);');

        $this->assertSame($everything - $vendorAndSchema, $fullBackupOnly);
    }

    /**
     * A backup refused for want of room must fail BEFORE writing anything:
     * a truncated archive is worse than no archive, because nothing reveals
     * it until the day somebody restores it.
     */
    public function testAFileBackupIsRefusedRatherThanTruncatedWhenTheQuotaIsAlreadyFull(): void
    {
        $service = new BackupService(
            new Connection('127.0.0.1', 3306, 'nonexistent_db', 'nobody', ''),
            $this->storagePath,
            $this->basePath,
            $this->tinyQuotaBudget()
        );

        $this->expectException(\Core\Storage\InsufficientDiskSpaceException::class);
        try {
            $service->createFileBackup();
        } finally {
            $this->assertSame(
                [],
                glob($this->storagePath . '/maintenance/*') ?: [],
                'nothing should have been staged'
            );
        }
    }

    public function testAFullBackupIsRefusedBeforeEitherHalfExists(): void
    {
        $service = new BackupService(
            new Connection('127.0.0.1', 3306, 'nonexistent_db', 'nobody', ''),
            $this->storagePath,
            $this->basePath,
            $this->tinyQuotaBudget()
        );

        $this->expectException(\Core\Storage\InsufficientDiskSpaceException::class);
        try {
            $service->createFullBackup('full_no_gallery', 'un-mot-de-passe');
        } finally {
            $this->assertSame([], glob($this->storagePath . '/maintenance/*') ?: []);
        }
    }

    /**
     * The test database is SQLite and has no `information_schema` at all.
     * That must read as "could not size this", never as a failure — a
     * backup refusing to start because the server would not report its own
     * size would be the guard breaking the thing it protects.
     */
    public function testADatabaseSizeThatCannotBeReadFallsBackToAFloor(): void
    {
        $this->assertGreaterThan(0, $this->service->estimateDatabaseDumpBytes());
    }

    /**
     * The dump and the archive are reserved TOGETHER, or each passes on a
     * reading the other is about to spend.
     *
     * `createFullBackup()` documents this trap for its own two halves —
     * « checking them one at a time would let the dump succeed and the
     * archive run out of room half-written ». Four task handlers took the
     * same pair through `createDatabaseDump()` then `createFileBackup()`
     * and reserved neither: each per-write check looked complete on its
     * own, and both were measured against the same pre-dump reading.
     */
    public function testTheDumpAndTheArchiveAreReservedTogether(): void
    {
        $dump = $this->service->estimateDatabaseDumpBytes();
        $archive = $this->service->estimateFileBackupBytes();
        $margin = \Core\Storage\DiskBudget::SAFETY_MARGIN_BYTES;

        // A quota that covers the larger of the two writes with its margin,
        // but not their sum: one at a time, both would pass.
        $quota = $margin + max($dump, $archive) + intdiv(min($dump, $archive), 2);
        $service = new BackupService(
            $this->connection,
            $this->storagePath,
            $this->basePath,
            $this->budgetWithQuota($quota)
        );

        $this->expectException(\Core\Storage\InsufficientDiskSpaceException::class);
        $service->ensureRoomForDumpAndArchive();
    }

    public function testARoomyBudgetReservesThePairSilently(): void
    {
        $this->service->ensureRoomForDumpAndArchive();

        $this->addToAssertionCount(1);
    }

    /**
     * The caller's own extra write is charged with the pair, never after
     * it — `Task\InstallUpdateHandler` has a third write (the artifact
     * workspace) and it is the one that lands on a disk the safety backup
     * has just filled.
     */
    public function testAnExtraWriteIsChargedWithThePairRatherThanAfterIt(): void
    {
        $dump = $this->service->estimateDatabaseDumpBytes();
        $archive = $this->service->estimateFileBackupBytes();
        $margin = \Core\Storage\DiskBudget::SAFETY_MARGIN_BYTES;
        $extra = 8 * 1024 * 1024;

        // Enough for the pair, not for the pair plus the extra.
        $quota = $margin + $dump + $archive + intdiv($extra, 2);
        $service = new BackupService(
            $this->connection,
            $this->storagePath,
            $this->basePath,
            $this->budgetWithQuota($quota)
        );

        $service->ensureRoomForDumpAndArchive();

        $this->expectException(\Core\Storage\InsufficientDiskSpaceException::class);
        $service->ensureRoomForDumpAndArchive($extra);
    }

    private function budgetWithQuota(int $bytes): \Core\Storage\DiskBudget
    {
        $pdo = \Tests\DatabaseTestHelper::createTestDatabase();
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($pdo));
        $settings->register(\Core\Storage\DiskBudget::QUOTA_SETTING, '', 'text', 'Quota', 'Quota');
        $settings->set(\Core\Storage\DiskBudget::QUOTA_SETTING, (string) $bytes);

        return new \Core\Storage\DiskBudget($this->storagePath, $settings);
    }

    /** A disk budget whose declared quota is far smaller than this fake site. */
    private function tinyQuotaBudget(): \Core\Storage\DiskBudget
    {
        $pdo = \Tests\DatabaseTestHelper::createTestDatabase();
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($pdo));
        $settings->register(\Core\Storage\DiskBudget::QUOTA_SETTING, '', 'text', 'Quota', 'Quota');
        $settings->set(\Core\Storage\DiskBudget::QUOTA_SETTING, '1');

        return new \Core\Storage\DiskBudget($this->storagePath, $settings);
    }

    public function testSupportsZipEncryptionOnThisEnvironment(): void
    {
        // Documents the actual capability of the CI/dev environment this
        // suite runs in — if this ever flips to false, every full-backup
        // test below (and the feature itself) needs re-evaluating.
        $this->assertTrue($this->service->supportsZipEncryption());
    }

    /**
     * A tree the walk cannot open part-way through stops the archive rather
     * than leaving a partial one in the staging folder, and the reason
     * reaches the caller unchanged.
     *
     * The directory is made unopenable by the one means that holds for the
     * root this suite runs as: the process runs out of file descriptors, a
     * kernel limit a shared host really sets. Each level of the recursive
     * walk keeps its directory open, so a tree deeper than the descriptors
     * left fails on its way down — after core/ and modules/ were added.
     */
    public function testAWalkThatCannotOpenADirectoryLeavesNoPartialArchive(): void
    {
        if (!function_exists('posix_setrlimit') || !is_dir('/proc/self/fd')) {
            $this->markTestSkipped('Needs posix_setrlimit() and /proc to lower the descriptor limit.');
        }
        $deep = $this->basePath . '/public';
        for ($level = 0; $level < 12; $level++) {
            $deep .= '/n' . $level;
        }
        $this->makeFile(substr($deep, strlen($this->basePath) + 1) . '/profond.txt', 'tout au fond');
        // Loaded before the limit is lowered: autoloading opens a file too.
        class_exists(\Core\Storage\DirectorySize::class);
        class_exists(\Core\Storage\DirectoryWalk::class);

        $limits = posix_getrlimit();
        $soft = (int) $limits['soft openfiles'];
        $hard = $limits['hard openfiles'] === 'unlimited' ? -1 : (int) $limits['hard openfiles'];
        $open = count(scandir('/proc/self/fd') ?: []) - 2;
        $this->assertTrue(posix_setrlimit(POSIX_RLIMIT_NOFILE, $open + 4, $hard));
        try {
            $this->service->createFileBackup();
            $this->fail('An archive that could not walk its trees was reported as written.');
        } catch (\UnexpectedValueException $e) {
            $caught = $e;
        } finally {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
        }

        $this->assertStringContainsString('Too many open files', $caught->getMessage());
        $this->assertSame([], glob($this->storagePath . '/maintenance/files_*') ?: []);
    }

    public function testCreateFileBackupExcludesKeysConfigAndTempByDefault(): void
    {
        $zipPath = $this->service->createFileBackup();
        $entries = $this->zipEntryNames($zipPath);

        $this->assertNotContains('storage/keys/master.key', $entries);
        $this->assertNotContains('storage/config/secrets.enc', $entries);
        $this->assertNotContains('storage/temp/scratch.txt', $entries);
        $this->assertContains('core/App.php', $entries);
        $this->assertContains('public/index.php', $entries);
        $this->assertContains('storage/uploads/doc.pdf', $entries);

        unlink($zipPath);
    }

    /**
     * The safety backup an automatic rollback restores from must contain
     * everything an install replaces. Until every channel started
     * installing a CI-built artifact, the development channel's zipball
     * carried no vendor/ at all, so leaving it out of the backup was
     * accidentally consistent; it no longer is. Restoring core/modules/
     * public/storage alone would put the previous version's code back on
     * top of the new version's dependencies and the new version's declared
     * schema — the mixed state this codebase has already paid for.
     */
    public function testCreateFileBackupArchivesVendorAndSchemaSoARollbackCanPutThemBack(): void
    {
        $zipPath = $this->service->createFileBackup();
        $entries = $this->zipEntryNames($zipPath);

        $this->assertContains('vendor/autoload.php', $entries);
        $this->assertContains('vendor/twig/twig/src/Environment.php', $entries);
        $this->assertContains('schema/core.sql', $entries);

        unlink($zipPath);
    }

    /**
     * D10, both halves in one test: a declared location leaves the
     * archive, and a `storage/` directory nobody declared stays in it.
     *
     * The second assertion is the one that stops the rule being read as
     * « an archive no longer carries `storage/` ». It carries all of it
     * except what has a lifecycle of its own.
     */
    public function testAnArchiveDropsADeclaredLocationAndKeepsEveryOtherStorageDirectory(): void
    {
        $service = $this->serviceDeclaring($this->storagePath . '/gallery');

        $zipPath = $service->createFileBackup();
        $entries = $this->zipEntryNames($zipPath);

        $this->assertNotContains('storage/gallery/1/photo.jpg', $entries);
        $this->assertContains('storage/uploads/doc.pdf', $entries);

        unlink($zipPath);
    }

    /**
     * The same directory, undeclared, is archived — so what the previous
     * test observes is the DECLARATION and not the name `gallery`, which
     * is exactly what the old `$includeGallery` could not tell apart.
     */
    public function testAnArchiveKeepsTheGalleryFolderWhenNoLocationIsDeclared(): void
    {
        $zipPath = $this->service->createFileBackup();
        $entries = $this->zipEntryNames($zipPath);

        $this->assertContains('storage/gallery/1/photo.jpg', $entries);

        unlink($zipPath);
    }

    /**
     * A location declared OUTSIDE `storage/` — a mounted disk, a second
     * volume — is excluded too, and the archive is otherwise untouched.
     *
     * This is the case the old rule could not express at all: it spelled
     * one path under `storage/`, so a location anybody had moved was
     * archived whatever the caller asked for.
     */
    public function testAnArchiveDropsALocationDeclaredOutsideTheStorageFolder(): void
    {
        $this->makeFile('mounted/photos/holiday.jpg', 'fake-jpeg-on-a-nas');
        $this->makeFile('storage/uploads/kept.pdf', 'still-archived');

        $service = new BackupService(
            $this->connection,
            $this->storagePath,
            $this->basePath,
            null,
            DeclaredStorageDirectories::fromPaths([$this->basePath . '/mounted/photos'])
        );

        $zipPath = $service->createFileBackup();
        $entries = $this->zipEntryNames($zipPath);

        $this->assertNotContains('mounted/photos/holiday.jpg', $entries);
        $this->assertContains('storage/uploads/kept.pdf', $entries);
        $this->assertContains('storage/gallery/1/photo.jpg', $entries);

        unlink($zipPath);
    }

    public function testAnArchiveWhoseMembersAllReadWholeIsAccepted(): void
    {
        $this->service->assertArchiveReadsWhole($this->archiveOfOneFile('mot de passe'), 'mot de passe');
        $this->service->assertArchiveReadsWhole($this->archiveOfOneFile(null));
    }

    /**
     * A compressed AES member whose authentication code no longer matches:
     * extractTo() writes it without a word.
     */
    public function testAnArchiveHoldingAnAlteredEncryptedMemberIsRefused(): void
    {
        $archive = $this->archiveOfOneFile('mot de passe');
        ZipTampering::flipLastByteOfFirstMember($archive);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('ne peut pas être relu en entier');
        $this->service->assertArchiveReadsWhole($archive, 'mot de passe');
    }

    public function testAnArchiveHoldingAClearMemberWithAWrongChecksumIsRefused(): void
    {
        $archive = $this->archiveOfOneFile(null, \ZipArchive::CM_STORE);
        ZipTampering::flipLastByteOfFirstMember($archive);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('ne peut pas être relu en entier');
        $this->service->assertArchiveReadsWhole($archive);
    }

    public function testAnArchiveThatCannotBeOpenedIsRefusedBeforeItsMembersAreRead(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('Impossible d\'ouvrir');
        $this->service->assertArchiveReadsWhole($this->basePath . '/no_such_archive.zip');
    }

    /**
     * extractTo() writes the last of two entries of one name, a read by name
     * answers the first: neither check would see the one written.
     */
    public function testAnArchiveHoldingTwoEntriesOfOneNameIsRefused(): void
    {
        $path = $this->basePath . '/twice.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE) === true);
        $zip->addFromString('public/a.txt', 'first');
        $zip->addFromString('public/b.txt', 'second');
        $zip->close();
        // libzip never writes a name twice: renamed in the bytes, both headers.
        file_put_contents($path, str_replace('public/b.txt', 'public/a.txt', (string) file_get_contents($path)));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('entrée en double');
        $this->service->assertArchiveReadsWhole($path);
    }

    /** One file under a restorable tree, encrypted when a password is given. */
    private function archiveOfOneFile(?string $password, int $compression = \ZipArchive::CM_DEFLATE): string
    {
        $path = $this->basePath . '/one_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE) === true);
        $zip->addFromString('public/page.php', str_repeat("<?php // page\n", 200));
        $zip->setCompressionName('public/page.php', $compression);
        if ($password !== null) {
            $this->assertTrue($zip->setEncryptionName('public/page.php', \ZipArchive::EM_AES_256, $password));
        }
        $zip->close();

        return $path;
    }

    public function testCreateFullBackupRejectsInvalidScope(): void
    {
        $this->expectException(BackupException::class);
        $this->service->createFullBackup('not_a_real_scope', 'password123');
    }

    public function testCreateFullBackupRejectsEmptyPassword(): void
    {
        $this->expectException(BackupException::class);
        $this->service->createFullBackup('full_config', '');
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testRestoreFilesAcceptsAGenuineBackupArchive(): void
    {
        // A real archive from this service round-trips cleanly through the
        // new entry-vetting guard.
        $zipPath = $this->service->createFileBackup();

        $dest = sys_get_temp_dir() . '/backup_restore_' . uniqid();
        mkdir($dest, 0755, true);
        $service = new BackupService(
            new Connection('127.0.0.1', 3306, 'x', 'y', ''),
            $dest . '/storage',
            $dest
        );

        $service->restoreFiles($zipPath);

        $this->assertFileExists($dest . '/core/App.php');
        $this->assertFileExists($dest . '/public/index.php');
        $this->removeDirectory($dest);
    }

    /**
     * Issue #1938: a rollback keeps no file the failed version added, and
     * still never touches what no manifest lists.
     */
    public function testARollbackRemovesTheFilesTheFailedVersionAddedAndKeepsTheOperatorsOwn(): void
    {
        $this->writeManifestOfTheTree();
        $zipPath = $this->service->createFileBackup();

        // The failed update: a new code file and a new module land, the
        // manifest is replaced by the new version's; the operator adds a file.
        $this->makeFile('public/added-by-failed-version.php', '<?php');
        $this->makeFile('modules/newmod/module.json', '{}');
        $this->writeManifestOfTheTree();
        $this->makeFile('public/operator.txt', 'mine');

        $this->service->restoreFiles($zipPath);

        $this->assertFileDoesNotExist($this->basePath . '/public/added-by-failed-version.php');
        $this->assertDirectoryDoesNotExist($this->basePath . '/modules/newmod');
        $this->assertFileExists($this->basePath . '/public/operator.txt');
        $this->assertFileExists($this->basePath . '/core/App.php');
        $this->assertFileExists($this->basePath . '/storage/keys/master.key');
    }

    /**
     * Issue #2044: the safety copy an update takes holds `docs/`,
     * `scripts/` and `types/` too, so a rollback puts back the help and
     * tooling the failed version changed there and removes what it added
     * — while a file at the root, which no backup holds, is left alone.
     */
    public function testARollbackPutsBackDocsScriptsAndTypesAndRemovesWhatTheFailedVersionAdded(): void
    {
        $this->makeFile('docs/help/guide.md', 'v1');
        $this->makeFile('scripts/tool.sh', 'v1');
        $this->makeFile('types/globals.d.ts', 'v1');
        $this->writeManifestOfTheTree();
        $zipPath = $this->service->createFileBackup();

        // The failed update to N+1: each of the three trees changed and
        // added to, a file added at the root, the manifest replaced.
        $this->makeFile('docs/help/guide.md', 'v2');
        $this->makeFile('docs/help/added.md', 'v2');
        $this->makeFile('scripts/added.sh', 'v2');
        $this->makeFile('types/added.d.ts', 'v2');
        $this->makeFile('root-added.txt', 'v2');
        $this->writeManifestOfTheTree();

        $this->service->restoreFiles($zipPath);

        $this->assertStringEqualsFile($this->basePath . '/docs/help/guide.md', 'v1');
        $this->assertFileDoesNotExist($this->basePath . '/docs/help/added.md');
        $this->assertFileDoesNotExist($this->basePath . '/scripts/added.sh');
        $this->assertFileDoesNotExist($this->basePath . '/types/added.d.ts');
        $this->assertStringEqualsFile($this->basePath . '/scripts/tool.sh', 'v1');
        $this->assertStringEqualsFile($this->basePath . '/types/globals.d.ts', 'v1');
        $this->assertFileExists($this->basePath . '/root-added.txt');
    }

    /**
     * Issue #2044: the operator's own backup holds four trees, not
     * `vendor/`, `schema/` nor `docs/`. Restoring one taken before an
     * update must leave what the update added there — those trees are not
     * put back — and every file at the root, while still removing what
     * the update added under a tree the backup does hold.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testRestoringAFourTreeBackupAfterAnUpdateDeletesOnlyInTheTreesItHolds(): void
    {
        $this->makeFile('docs/help/guide.md', 'v1');
        $this->makeFile('composer.lock', '{"v":1}');
        $this->writeManifestOfTheTree();
        $result = $this->realDbService()->createFullBackup('full_no_gallery', 'correct-horse-battery-staple');

        // The update to N+1: new files in every tree, the root replaced.
        $this->makeFile('vendor/newpkg/src/Loaded.php', '<?php');
        $this->makeFile('schema/added.sql', 'CREATE TABLE added (id INT);');
        $this->makeFile('docs/help/added.md', 'v2');
        $this->makeFile('root-added.txt', 'v2');
        $this->makeFile('public/added-by-update.php', '<?php');
        $this->writeManifestOfTheTree();

        $this->realDbService()->restoreFiles($result['zipPath'], 'correct-horse-battery-staple');

        $this->assertFileExists($this->basePath . '/vendor/newpkg/src/Loaded.php');
        $this->assertFileExists($this->basePath . '/schema/added.sql');
        $this->assertFileExists($this->basePath . '/docs/help/added.md');
        $this->assertFileExists($this->basePath . '/root-added.txt');
        $this->assertFileDoesNotExist($this->basePath . '/public/added-by-update.php');

        unlink($result['zipPath']);
        unlink($result['dbDumpPath']);
    }

    /**
     * Review of #2058: an empty directory entry restores nothing, so it
     * does not open its tree to the prune. An archive with real files under
     * core/ and only a bare `vendor/` marker leaves the live vendor/ alone,
     * even where the two manifests disagree about it.
     */
    public function testABareDirectoryEntryDoesNotOpenItsTreeToThePrune(): void
    {
        $this->makeFile('vendor/pkg/Loaded.php', '<?php');
        $this->writeManifestOfTheTree();

        // The restored version: core/ only, its manifest without vendor/.
        $other = sys_get_temp_dir() . '/bare-dir-' . bin2hex(random_bytes(4));
        mkdir($other . '/core', 0755, true);
        file_put_contents($other . '/core/App.php', '<?php');
        \Core\Maintenance\FileManifest::write(
            $other,
            \Core\Maintenance\FileManifest::serialize(\Core\Maintenance\FileManifest::build($other))
        );
        $zipPath = $other . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFile($other . '/core/App.php', 'core/App.php');
        $zip->addFile($other . '/core/files.manifest', 'core/files.manifest');
        $zip->addEmptyDir('vendor');
        $zip->close();

        $this->service->restoreFiles($zipPath);

        $this->assertFileExists($this->basePath . '/vendor/pkg/Loaded.php');
        unlink($zipPath);
        $this->removeDirectory($other);
    }

    public function testARestoreWhoseArchiveHasNoManifestDeletesNothing(): void
    {
        $zipPath = $this->service->createFileBackup();
        $this->makeFile('public/added-later.php', '<?php');
        $this->writeManifestOfTheTree();

        $this->service->restoreFiles($zipPath);

        $this->assertFileExists($this->basePath . '/public/added-later.php');
    }

    private function writeManifestOfTheTree(): void
    {
        \Core\Maintenance\FileManifest::write(
            $this->basePath,
            \Core\Maintenance\FileManifest::serialize(\Core\Maintenance\FileManifest::build($this->basePath))
        );
    }

    /**
     * The one thing that had to be true before an update's safety copy
     * could stop carrying the gallery (issue #298).
     *
     * The fear was precise and worth the test: if a rollback REPLACED
     * `storage/` with the archive's copy of it, dropping the gallery from
     * the archive would delete every photo the first time an update failed
     * — an inefficiency turned into data loss. It does not. The single
     * extraction point below writes the archive's entries over the live
     * tree and touches nothing else, so what the archive never held stays
     * exactly where it was.
     *
     * Restoring into the tree it was taken from, rather than into an empty
     * directory, is the whole point: an empty destination would prove the
     * extraction works and say nothing about what it leaves behind.
     */
    public function testAGalleryFreeArchiveRestoresWithoutTouchingThePhotosOnDisk(): void
    {
        $zipPath = $this->serviceDeclaring($this->storagePath . '/gallery')->createFileBackup();

        // The failed update: code overwritten, photos added since the
        // safety copy was taken.
        file_put_contents($this->basePath . '/core/App.php', '<?php // half-installed next version');
        $this->makeFile('storage/gallery/2/later.jpg', 'uploaded-after-the-backup');

        $this->service->restoreFiles($zipPath);

        $this->assertSame(
            '<?php // app',
            file_get_contents($this->basePath . '/core/App.php'),
            'the rollback did not put the previous version back'
        );
        $this->assertSame(
            'fake-jpeg-bytes',
            file_get_contents($this->basePath . '/storage/gallery/1/photo.jpg'),
            'a photo absent from the archive was overwritten by the rollback'
        );
        $this->assertFileExists(
            $this->basePath . '/storage/gallery/2/later.jpg',
            'a photo uploaded after the safety copy was deleted by the rollback'
        );

        unlink($zipPath);
    }

    public function testRestoreFilesRejectsAnEntryThatEscapesTheInstallRoot(): void
    {
        $zipPath = $this->maliciousZip(fn(\ZipArchive $z) => $z->addFromString('../evil.php', '<?php'));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('chemin non autorisé');
        $this->service->restoreFiles($zipPath);
    }

    public function testRestoreFilesRejectsAnAbsolutePathEntry(): void
    {
        $zipPath = $this->maliciousZip(fn(\ZipArchive $z) => $z->addFromString('/etc/cron.d/evil', 'x'));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('chemin non autorisé');
        $this->service->restoreFiles($zipPath);
    }

    /**
     * **A failed extraction still empties the compiled templates** (issue
     * #1103, Claude review of #1175). extractTo() writes entry by entry and
     * does not undo what it wrote before failing: a template planted ahead
     * of an entry the password cannot open stays on disk — PHP the next page
     * runs — unless the cache is emptied whatever the outcome.
     */
    public function testAFailedRestoreStillEmptiesTheCompiledTemplates(): void
    {
        $zipPath = $this->maliciousZip(function (\ZipArchive $z): void {
            $z->addFromString('storage/temp/twig_cache/v/planted.php', '<?php echo "planted";');
            $z->addFromString('storage/uploads/b.pdf', 'des octets');
            $z->setEncryptionName('storage/uploads/b.pdf', \ZipArchive::EM_AES_256, 'le-bon-mot-de-passe');
        });

        try {
            $this->service->restoreFiles($zipPath, 'un-autre-mot-de-passe');
            $this->fail('An extraction the password cannot complete was reported as a success.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('extraction', $e->getMessage());
        } finally {
            @unlink($zipPath);
        }

        $this->assertFileDoesNotExist($this->basePath . '/storage/temp/twig_cache/v/planted.php');
    }

    public function testRestoreFilesRejectsAnEntryOutsideTheKnownBackupStructure(): void
    {
        // A well-formed relative path, but not one a real backup contains
        // — e.g. planting a workflow, or the installer, into the tree. It
        // used to be 'vendor/autoload.php', which stopped being an example
        // of "not ours" the day the backup started archiving vendor/.
        $zipPath = $this->maliciousZip(fn(\ZipArchive $z) => $z->addFromString('.github/workflows/evil.yml', 'on: push'));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('contenu inattendu');
        $this->service->restoreFiles($zipPath);
    }

    /**
     * A backup taken before vendor/ and schema/ joined the archived set
     * must still restore, exactly as it always did. RESTORABLE_TOP_LEVEL
     * is a superset check — nothing in it is required to be present — and
     * the day that inverts is the day every existing backup on every
     * installed site silently becomes unrestorable, discovered only when
     * one is actually needed.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testAnOlderBackupWithoutVendorOrSchemaStillRestores(): void
    {
        $zipPath = sys_get_temp_dir() . '/backup_legacy_' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        // Exactly the four trees a pre-change backup contained.
        $zip->addFromString('core/App.php', '<?php // old');
        $zip->addFromString('modules/gallery/module.json', '{}');
        $zip->addFromString('public/index.php', '<?php // old entry');
        $zip->addFromString('storage/uploads/doc.pdf', 'fake-pdf-bytes');
        $zip->close();

        $dest = sys_get_temp_dir() . '/backup_legacy_restore_' . uniqid();
        mkdir($dest, 0755, true);
        $service = new BackupService(
            new Connection('127.0.0.1', 3306, 'x', 'y', ''),
            $dest . '/storage',
            $dest
        );

        $service->restoreFiles($zipPath);

        $this->assertFileExists($dest . '/core/App.php');
        $this->assertFileExists($dest . '/public/index.php');
        $this->assertDirectoryDoesNotExist($dest . '/vendor');

        unlink($zipPath);
        $this->removeDirectory($dest);
    }

    public function testRestoreFilesRejectsASymlinkEntry(): void
    {
        $zipPath = sys_get_temp_dir() . '/backup_symlink_' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('public/link', '/etc/passwd');
        // Stamp the entry with the Unix symlink mode (S_IFLNK) in the high
        // 16 bits of the external attributes, the way a real symlink is
        // recorded in a zip.
        $zip->setExternalAttributesName('public/link', \ZipArchive::OPSYS_UNIX, (0xA000 | 0777) << 16);
        $zip->close();

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('lien symbolique');
        $this->service->restoreFiles($zipPath);
    }

    /**
     * @param callable(\ZipArchive): void $addEntries
     */
    private function maliciousZip(callable $addEntries): string
    {
        $zipPath = sys_get_temp_dir() . '/backup_malicious_' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        // A plausible-looking legitimate entry alongside the hostile one, so
        // the test proves the guard rejects the archive as a whole.
        $zip->addFromString('core/App.php', '<?php');
        $addEntries($zip);
        $zip->close();

        return $zipPath;
    }

    /**
     * Core\Maintenance\BackupException is marked
     * Core\Exception\UserFacingException, which is a claim about EVERY
     * message it is constructed with. These two wrap sites used to build
     * theirs as a French sentence PLUS '(' . $e->getMessage() . ')' — so a
     * PDO/ZipArchive/filesystem error was appended to a string the display
     * sites then showed verbatim. The cause now travels as $previous.
     */
    public function testAFailedDumpSaysNothingTheDatabaseDriverSaid(): void
    {
        // $this->service points at nonexistent_db / nobody — the dump fails
        // at connection time, with a PDOException full of driver detail.
        try {
            $this->service->createDatabaseDump();
            $this->fail('The dump was expected to fail against bogus credentials');
        } catch (BackupException $e) {
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
            $this->assertStringNotContainsString('nonexistent_db', $e->getMessage());
            $this->assertStringNotContainsString('nobody', $e->getMessage());
            $this->assertStringContainsString('journal des événements', $e->getMessage());
            // Not lost — the cause is still attached for the stack trace.
            $this->assertNotNull($e->getPrevious());
            $this->assertStringContainsString('SQLSTATE', (string) $e->getPrevious()?->getMessage());
        }
    }

    public function testAFailedRestoreSaysNothingTheDatabaseDriverSaidEither(): void
    {
        $dumpPath = $this->storagePath . '/temp/fake-dump.sql';
        @mkdir(dirname($dumpPath), 0755, true);
        file_put_contents($dumpPath, "SELECT 1;\n");

        try {
            $this->service->restoreDatabase($dumpPath);
            $this->fail('The restore was expected to fail against bogus credentials');
        } catch (BackupException $e) {
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
            $this->assertStringNotContainsString('nonexistent_db', $e->getMessage());
            $this->assertNotNull($e->getPrevious());
        }
    }

    public function testCreateDatabaseDumpProducesANonEmptySqlFile(): void
    {
        $service = $this->realDbService();

        $path = $service->createDatabaseDump();

        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));
        unlink($path);
    }

    /**
     * End-to-end proof that restoreDatabase() (Core\Database\
     * DatabaseRestorer, pure PHP — see its own docblock for why this
     * replaced shelling out to a `mysql` binary) actually round-trips a
     * real dump: insert a row with content designed to break a naive
     * statement splitter (a semicolon and a quote in the same string),
     * dump the whole database, delete the row, restore, and confirm the
     * exact row is back.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testRestoreDatabaseRoundTripsARealDumpIncludingTrickyContent(): void
    {
        $connection = $this->realDbConnection();
        $service = new BackupService($connection, $this->storagePath, $this->basePath);
        $pdo = $connection->getPdo();

        $trickyValue = "rendez-vous à 14h; n'oublie pas!";
        $settingKey = 'backup_restore_test_' . bin2hex(random_bytes(4));

        $pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (NULL, ?, ?, \'text\', \'test\', \'test\')'
        )->execute([$settingKey, $trickyValue]);

        $dumpPath = $service->createDatabaseDump();

        $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$settingKey]);
        $this->assertFalse(
            $this->fetchSettingValue($pdo, $settingKey),
            'row should be gone before restore — otherwise the assertion below proves nothing'
        );

        $service->restoreDatabase($dumpPath);

        $this->assertSame($trickyValue, $this->fetchSettingValue($pdo, $settingKey));

        $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$settingKey]);
        unlink($dumpPath);
    }

    private function fetchSettingValue(\PDO $pdo, string $settingKey): string|false
    {
        $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $stmt->execute([$settingKey]);
        $value = $stmt->fetchColumn();
        return $value === null ? false : $value;
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testCreateFullBackupProducesAZipWhoseDatabaseEntryNeedsThePassword(): void
    {
        $service = $this->realDbService();

        $result = $service->createFullBackup('full_config', 'correct-horse-battery-staple');

        $this->assertFileExists($result['zipPath']);
        $this->assertFileExists($result['dbDumpPath']);

        $zip = new \ZipArchive();
        $zip->open($result['zipPath']);
        $zip->setPassword('correct-horse-battery-staple');
        $this->assertNotFalse($zip->getFromName('database.sql'));
        $zip->close();

        // Wrong password must fail to decrypt.
        $zip2 = new \ZipArchive();
        $zip2->open($result['zipPath']);
        $zip2->setPassword('wrong-password');
        $this->assertFalse(@$zip2->getFromName('database.sql'));
        $zip2->close();

        unlink($result['zipPath']);
        unlink($result['dbDumpPath']);
    }

    /**
     * The database alone (issue #619, IT-04): the full dump, encrypted in
     * its archive, and nothing else — no file tree.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTheDatabaseScopeArchivesTheFullDumpAloneEncrypted(): void
    {
        $service = $this->realDbService();

        $result = $service->createFullBackup('database', 'correct-horse-battery-staple');

        $this->assertSame(['database.sql'], $this->zipEntryNames($result['zipPath']));
        $zip = new \ZipArchive();
        $zip->open($result['zipPath']);
        $this->assertNotSame(0, $zip->statName('database.sql')['encryption_method']);
        $zip->setPassword('correct-horse-battery-staple');
        $this->assertSame(file_get_contents($result['dbDumpPath']), $zip->getFromName('database.sql'));
        $zip->close();

        unlink($result['zipPath']);
        unlink($result['dbDumpPath']);
    }

    /**
     * No password is the in-clear fallback IT-04 decided for a host that
     * cannot encrypt: the archive is written, readable without one.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testWithoutAPasswordTheArchiveIsWrittenInClear(): void
    {
        $service = $this->realDbService();

        $result = $service->createFullBackup('database', null);

        $zip = new \ZipArchive();
        $zip->open($result['zipPath']);
        $this->assertSame(0, $zip->statName('database.sql')['encryption_method']);
        $this->assertNotFalse($zip->getFromName('database.sql'));
        $zip->close();

        unlink($result['zipPath']);
        unlink($result['dbDumpPath']);
    }

    /** The portable archive has no in-clear fallback: it carries the site's keys. */
    public function testThePortableArchiveIsNeverWrittenWithoutAPassword(): void
    {
        $write = new \ReflectionMethod(BackupService::class, 'writeArchive');

        $this->expectException(BackupException::class);
        $write->invoke(
            $this->service,
            \Core\Maintenance\Backup::PORTABLE_TYPE,
            null,
            new \Core\Maintenance\Portable\PortableManifest('1.0.0', null, new \DateTimeImmutable()),
            \Tests\Support\PortableHints::sample('1.0.0')
        );
    }

    /**
     * Builds a BackupService against a real MySQL/MariaDB server, skipped
     * only where no server was promised (`UsesProductionEngine`), since the
     * dump and the restore genuinely need a live engine.
     *
     * The tests need `settings`/`module_registry`
     * (Core\Maintenance\BackupService::CONFIG_ONLY_TABLES) to exist, and
     * a restore replaces every table of the database it is pointed at — so
     * both run against this class's own database, holding the whole
     * production schema and emptied before each test, never against the
     * `TEST_DB_NAME` every other class shares.
     */
    private function realDbService(): BackupService
    {
        return new BackupService($this->realDbConnection(), $this->storagePath, $this->basePath);
    }

    private function realDbConnection(): Connection
    {
        $this->productionEngine();

        return $this->productionEngineSchemaConnection();
    }

    /**
     * @return string[]
     */
    private function zipEntryNames(string $zipPath): array
    {
        $zip = new \ZipArchive();
        $zip->open($zipPath);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        return $names;
    }

    /**
     * Issue #1487: a backup whose process died is found by the id its files
     * carry, and by nothing else.
     */
    public function testStagedFilesCarryTheirBackupsIdAndAreFoundByIt(): void
    {
        $service = new BackupService($this->connection, $this->storagePath, $this->basePath, null, null, 42);
        $stagingPath = new \ReflectionMethod($service, 'stagingPath');

        $mine = $stagingPath->invoke($service, 'backup', 'zip');
        $this->assertMatchesRegularExpression('/\/backup_b42_\d{4}-\d{2}-\d{2}_\d{6}_[0-9a-f]{16}\.zip$/', $mine);
        file_put_contents($mine, 'x');

        $anonymous = $stagingPath->invoke($this->service, 'backup', 'zip');
        $this->assertDoesNotMatchRegularExpression('/_b\d+_/', basename($anonymous));
        file_put_contents($anonymous, 'x');
        $other = dirname($mine) . '/database_b4_2026-12-06_101010_aaaaaaaaaaaaaaaa.sql';
        file_put_contents($other, 'x');
        $longer = dirname($mine) . '/database_b420_2026-12-06_101010_bbbbbbbbbbbbbbbb.sql';
        file_put_contents($longer, 'x');

        $this->assertSame([$mine], BackupService::stagedFilesOf($this->storagePath, 42));
        $this->assertSame([$other], BackupService::stagedFilesOf($this->storagePath, 4));
        $this->assertSame([], BackupService::stagedFilesOf($this->storagePath, 7));
        $this->assertSame([], BackupService::stagedFilesOf($this->basePath . '/nowhere', 42));
    }
}
