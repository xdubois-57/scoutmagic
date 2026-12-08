<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

use Core\Security\DecryptionException;
use Core\Security\EncryptionService;

/**
 * The encrypted ZIP of a copy of somebody's data, on disk (chantier RGPD,
 * IT-11), and the directory that holds it.
 *
 * - **Encrypted or not written** (roadmap, « Pièges »): every entry is
 *   AES-256 under the copy's password, each `setEncryptionName()` answer
 *   checked, and the closed archive is read back to prove no entry is in
 *   clear. A host whose libzip cannot encrypt gets no archive at all —
 *   there is no clear-text fallback, unlike the safety copies of
 *   Core\Maintenance\BackupPasswords::forSafetyCopy().
 * - **Nothing in clear on the disk, ever.** The document, the data and the
 *   attachments are handed to libzip from memory (an encrypted attachment
 *   is decrypted into memory, a plain one read from where it already is):
 *   no plain temporary file exists to forget. An archive that fails is
 *   discarded before it is written, and any file it left is deleted.
 * - **Never public.** `storage/temp/privacy-exports/`, outside the web
 *   root and outside every backup (`temp` is not archived,
 *   Core\Maintenance\BackupService::NON_ARCHIVED_STORAGE_SUBDIRS), mode
 *   0700; the name is 128 random bits and `.zip`, and {@see pathOf()}
 *   answers only a name of that exact shape, inside that directory — no
 *   name from a request ever reaches the file system.
 * - **Entry names are ours**: `copie-des-donnees.html`, `donnees.json`,
 *   `pieces/001.pdf`… never a label or a file name somebody typed.
 */
final class PrivacyExportArchive
{
    /** Relative to the storage root. */
    public const DIRECTORY = 'temp/privacy-exports';

    public const DOCUMENT = 'copie-des-donnees.html';

    public const DATA = 'donnees.json';

    /** A file of the directory older than this, that no copy names, is deleted by {@see sweep()}. */
    public const SWEEP_AFTER_SECONDS = 3600;

    private const NAME_PATTERN = '/^[a-f0-9]{32}\.zip$/';

    /** The context `files` rows are encrypted under (Core\File\EncryptedFileStorageService). */
    private const FILE_CONTEXT = 'file_storage';

    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/heic' => 'heic',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'message/rfc822' => 'eml',
        'application/zip' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    /**
     * @param (\Closure(): bool)|null $encryptionProbe whether this host's
     *        libzip encrypts; null asks libzip itself ({@see probe()})
     */
    public function __construct(
        private readonly string $storagePath,
        private readonly EncryptionService $encryption,
        private readonly ?\Closure $encryptionProbe = null
    ) {
    }

    /**
     * Whether an archive can be encrypted here — asked before a copy is
     * queued, so the refusal reaches the page rather than a failed task.
     */
    public function encryptionSupported(): bool
    {
        return $this->encryptionProbe !== null ? ($this->encryptionProbe)() : self::probe();
    }

    /**
     * Writes the archive of $copy, every entry encrypted with $password,
     * and answers its name.
     *
     * @param array{
     *     unit: string,
     *     subject: string,
     *     received_on: \DateTimeImmutable,
     *     prepared_at: \DateTimeImmutable
     * } $meta
     * @throws PrivacyExportBuildException nothing was kept on the disk
     */
    public function write(ReviewedCopy $copy, array $meta, string $password): string
    {
        if ($password === '' || !$this->encryptionSupported()) {
            throw new PrivacyExportBuildException('encryption_unavailable');
        }
        $directory = $this->directory();
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new PrivacyExportBuildException('write_failed');
        }

        // What each kept file becomes in the archive: read first, so the
        // document can say which could not be.
        $entries = [];
        $contents = [];
        $number = 0;
        foreach ($copy->modules as $m => $module) {
            $entries[$m] = [];
            foreach ($module['files'] as $f => $file) {
                $content = $this->contentOf($file['file']->relativePath, $file['file']->encrypted);
                if ($content === null) {
                    $entries[$m][$f] = null;
                    continue;
                }
                $number++;
                $entry = sprintf(
                    'pieces/%03d.%s',
                    $number,
                    self::extensionOf($file['file']->mimeType, $file['file']->relativePath)
                );
                $entries[$m][$f] = $entry;
                $contents[$entry] = $content;
            }
        }

        $name = bin2hex(random_bytes(16)) . '.zip';
        $path = $directory . '/' . $name;
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new PrivacyExportBuildException('write_failed');
        }
        try {
            self::add($zip, self::DOCUMENT, ['string', PrivacyExportDocument::html($copy, $meta, $entries)], $password);
            self::add($zip, self::DATA, ['string', PrivacyExportDocument::json($copy, $meta, $entries)], $password);
            foreach ($contents as $entry => $content) {
                self::add($zip, $entry, $content, $password);
            }
            if (!$zip->close()) {
                throw new PrivacyExportBuildException('write_failed');
            }
        } catch (\Throwable $e) {
            self::discard($zip);
            $this->removeLeftovers($path);
            throw $e instanceof PrivacyExportBuildException ? $e : new PrivacyExportBuildException('write_failed', $e);
        }

        if (!self::everyEntryIsEncrypted($path, 2 + count($contents))) {
            $this->removeLeftovers($path);
            throw new PrivacyExportBuildException('encryption_unavailable');
        }

        return $name;
    }

    /** The archive's path, when $name is an archive's name and the file is there; null otherwise. */
    public function pathOf(?string $name): ?string
    {
        if ($name === null || preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }
        $path = $this->directory() . '/' . $name;

        return is_file($path) && !is_link($path) ? $path : null;
    }

    /**
     * Moves an archive out of the way under a fresh random name — the name
     * a download streams, then deletes: a second request for the old name
     * finds nothing. Null when it is not there.
     */
    public function takeForSending(string $name): ?string
    {
        $path = $this->pathOf($name);
        if ($path === null) {
            return null;
        }
        $sending = $this->directory() . '/' . bin2hex(random_bytes(16)) . '.sending';

        return @rename($path, $sending) ? $sending : null;
    }

    /**
     * Dates archive $name now, so that {@see sweep()} spares it for the
     * next hour — a download about to stop naming it. False when it is not
     * there or cannot be dated: the download must not be claimed then.
     */
    public function refresh(string $name): bool
    {
        $path = $this->pathOf($name);

        return $path !== null && @touch($path);
    }

    public function delete(?string $name): void
    {
        $path = $this->pathOf($name);
        if ($path !== null) {
            @unlink($path);
        }
    }

    /**
     * Deletes every file of the directory that no copy names and that is
     * older than {@see SWEEP_AFTER_SECONDS}: an archive whose copy was
     * deleted, one a stopped download left under its sending name, the
     * leftover of a process killed while writing. Younger files may be a
     * copy being written or a download being streamed.
     *
     * @param list<string> $liveNames
     * @return int the files deleted
     */
    public function sweep(array $liveNames, \DateTimeImmutable $now): int
    {
        $live = array_flip($liveNames);
        $deleted = 0;
        foreach (glob($this->directory() . '/*') ?: [] as $path) {
            if (isset($live[basename($path)]) || !is_file($path)) {
                continue;
            }
            $modified = @filemtime($path);
            if ($modified !== false && $now->getTimestamp() - $modified < self::SWEEP_AFTER_SECONDS) {
                continue;
            }
            if (@unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    public function directory(): string
    {
        return rtrim($this->storagePath, '/') . '/' . self::DIRECTORY;
    }

    /**
     * The libzip of this host encrypts: a throwaway one-entry archive in
     * the system's temporary directory, as
     * Core\Maintenance\BackupService::supportsZipEncryption() asks it.
     */
    public static function probe(): bool
    {
        if (!class_exists(\ZipArchive::class) || !defined(\ZipArchive::class . '::EM_AES_256')) {
            return false;
        }
        $path = sys_get_temp_dir() . '/scoutmagic_privacy_zip_probe_' . bin2hex(random_bytes(8)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return false;
        }
        $zip->addFromString('probe.txt', 'probe');
        $supported = $zip->setEncryptionName('probe.txt', \ZipArchive::EM_AES_256, 'probe-password');
        $zip->close();
        @unlink($path);

        return $supported;
    }

    /**
     * The bytes of an attachment: decrypted into memory when the file is
     * encrypted at rest, its path when it is plain — libzip reads it at
     * close. Null when it is not a file inside the storage root (a path
     * PersonalFile already refuses to climb out of, checked again on the
     * resolved path), or does not read or decrypt.
     *
     * @return array{0: 'string'|'path', 1: string}|null
     */
    private function contentOf(string $relativePath, bool $encrypted): ?array
    {
        $root = realpath($this->storagePath);
        $path = realpath($this->storagePath . '/' . ltrim($relativePath, '/'));
        if ($root === false || $path === false || !str_starts_with($path, $root . '/') || !is_file($path)) {
            return null;
        }
        if (!$encrypted) {
            return is_readable($path) ? ['path', $path] : null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        try {
            return ['string', $this->encryption->decrypt($raw, self::FILE_CONTEXT)];
        } catch (DecryptionException) {
            return null;
        }
    }

    /**
     * @param array{0: 'string'|'path', 1: string} $content
     * @throws PrivacyExportBuildException
     */
    private static function add(\ZipArchive $zip, string $entry, array $content, string $password): void
    {
        $added = $content[0] === 'path' ? $zip->addFile($content[1], $entry) : $zip->addFromString($entry, $content[1]);
        if (!$added) {
            throw new PrivacyExportBuildException('write_failed');
        }
        if (!$zip->setEncryptionName($entry, \ZipArchive::EM_AES_256, $password)) {
            throw new PrivacyExportBuildException('encryption_unavailable');
        }
    }

    /** Read back: the archive holds $expected entries, every one of them AES-256. */
    private static function everyEntryIsEncrypted(string $path, int $expected): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            if ($zip->numFiles !== $expected) {
                return false;
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false || $stat['encryption_method'] !== \ZipArchive::EM_AES_256) {
                    return false;
                }
            }

            return true;
        } finally {
            $zip->close();
        }
    }

    /** Drops what was added before it reaches the disk: libzip writes nothing for an archive left empty. */
    private static function discard(\ZipArchive $zip): void
    {
        try {
            $zip->unchangeAll();
            $zip->close();
        } catch (\Throwable) {
            // Already closed, or failed to: the leftovers go below.
        }
    }

    /** The archive and any temporary file libzip left beside it. */
    private function removeLeftovers(string $path): void
    {
        @unlink($path);
        foreach (glob($path . '.*') ?: [] as $leftover) {
            @unlink($leftover);
        }
    }

    private static function extensionOf(?string $mimeType, string $relativePath): string
    {
        if ($mimeType !== null && isset(self::EXTENSIONS[strtolower($mimeType)])) {
            return self::EXTENSIONS[strtolower($mimeType)];
        }
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,5}$/', $extension) === 1 ? $extension : 'bin';
    }
}
