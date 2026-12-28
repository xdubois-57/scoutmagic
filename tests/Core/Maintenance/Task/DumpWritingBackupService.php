<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance\Task;

use Core\Maintenance\BackupServiceInterface;

/**
 * A backup service that writes REAL files into a directory and can fail on
 * demand at the archive step — the half-written state of issue #1504, where
 * the database export is on the disk and the file archive could not be made.
 *
 * Handler tests that only mocked the service could never see a file left
 * behind: the rule under test is about what the handler does with the files,
 * so the files have to exist.
 */
final class DumpWritingBackupService implements BackupServiceInterface
{
    public function __construct(private readonly string $dir, private readonly bool $archiveFails = false)
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }
    }

    public function ensureRoomForDumpAndArchive(int $extraBytes = 0): void
    {
    }

    public function createDatabaseDump(): string
    {
        $path = $this->dir . '/database_' . bin2hex(random_bytes(4)) . '.sql';
        file_put_contents($path, '-- fake dump');

        return $path;
    }

    public function createConfigOnlyDump(): string
    {
        return $this->createDatabaseDump();
    }

    public function createFileBackup(?string $password = null): string
    {
        if ($this->archiveFails) {
            throw new \RuntimeException('archive could not be written');
        }

        $path = $this->dir . '/files_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('marker.txt', 'fake backup');
        $zip->close();

        return $path;
    }

    public function createFullBackup(string $scope, ?string $password): array
    {
        return ['zipPath' => $this->createFileBackup(), 'dbDumpPath' => $this->createDatabaseDump()];
    }

    public function createPortableBackup(
        string $passphrase,
        \Core\Maintenance\Portable\PortableArchiveHints $hints,
        ?string $installationId
    ): array {
        return $this->createFullBackup('full_no_gallery', $passphrase);
    }

    public function supportsZipEncryption(): bool
    {
        return false;
    }

    public function restoreDatabase(string $dumpPath): void
    {
    }

    public function restoreFiles(string $archivePath, ?string $password = null): void
    {
    }
}
