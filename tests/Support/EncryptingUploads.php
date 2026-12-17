<?php

declare(strict_types=1);

namespace Tests\Support;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Security\EncryptionService;
use Core\Storage\DiskBudget;

/**
 * An UploadHandler wired as the composition root wires it (issue #1733):
 * with the encrypted storage, so the callers that ask for `encryptAtRest`
 * — camp documents, rental documents, mail attachments — are exercised on
 * the path production takes rather than refused with a LogicException.
 *
 * The keys default to the ones the tests use for every other encrypted
 * column; a test that reads the files back with its own EncryptionService
 * passes it.
 */
final class EncryptingUploads
{
    public static function handler(
        FileRepository $files,
        string $storagePath,
        ?DiskBudget $diskBudget = null,
        ?EncryptionService $encryption = null
    ): UploadHandler {
        return new UploadHandler(
            $files,
            $storagePath,
            $diskBudget,
            new EncryptedFileStorageService($files, $encryption ?? self::encryption(), $storagePath)
        );
    }

    public static function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }
}
