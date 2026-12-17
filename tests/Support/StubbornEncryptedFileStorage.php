<?php

declare(strict_types=1);

namespace Tests\Support;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRecord;
use Core\File\StoredFileNotRemovedException;

/**
 * An {@see EncryptedFileStorageService} that stores normally and, while
 * `$refuses` is true, cannot remove a file — the bytes stay on the disk and
 * the exception is the one the real service throws (issue #1705).
 *
 * For the callers that are handed a storage; a handler that builds its own
 * from the task context is tested through {@see UnremovableFiles} instead.
 */
final class StubbornEncryptedFileStorage extends EncryptedFileStorageService
{
    public bool $refuses = true;

    public function deleteBlob(FileRecord $file): void
    {
        if ($this->refuses) {
            throw new StoredFileNotRemovedException();
        }

        parent::deleteBlob($file);
    }
}
