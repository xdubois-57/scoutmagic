<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * A file on disk that belongs to the subject: a piece of a copy of their
 * data (capability 2), or a file to delete once an erasure has committed
 * (capability 3).
 *
 * **Deleted after the commit, never inside the transaction** (roadmap,
 * IT-04): a file removed before a rollback would leave a restored row
 * pointing at nothing. So a provider never unlinks a file in `erase()`: it
 * hands it back, and the engine deletes it once the rows are gone for good.
 *
 * The path is relative to the storage root (`storage/`), as `files.
 * relative_path` and every module store theirs; reading an encrypted one
 * goes through `Core\File\EncryptedFileStorageService`.
 */
final class PersonalFile
{
    /**
     * @param string $label what it is, in French — « Photo de l'année 2024-2025 »
     * @param string $relativePath under the storage root, never absolute,
     *        never climbing out of it
     */
    public function __construct(
        public readonly string $label,
        public readonly string $relativePath,
        public readonly bool $encrypted,
        public readonly ?string $mimeType = null
    ) {
        if (trim($label) === '') {
            throw new \InvalidArgumentException('A personal file needs a French label.');
        }
        $path = str_replace('\\', '/', $relativePath);
        if (trim($path) === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path) === 1
            || str_contains($path, "\0")
        ) {
            throw new \InvalidArgumentException('A personal file path is relative to the storage root.');
        }
    }
}
