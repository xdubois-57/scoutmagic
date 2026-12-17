<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

use Core\Exception\UserFacingException;

/**
 * The encrypted bytes of a stored file are still on the disk after the
 * attempt to remove them (rights, a read-only volume, a lock).
 *
 * Thrown by {@see EncryptedFileStorageService::deleteBlob()} so that the
 * `files` record is NOT removed behind it: a record that survives is what
 * lets a later pass find the file and try again, where a record that went
 * with a file that stayed leaves bytes nothing references and nothing will
 * ever delete (issue #1705). The message names neither the file nor its
 * path: it is read by whoever catches it, and written to a journal.
 *
 * Marked {@see UserFacingException}: the one message is a constant French
 * sentence that names nothing internal, so an interactive deletion may show it.
 */
final class StoredFileNotRemovedException extends \RuntimeException implements UserFacingException
{
    public function __construct()
    {
        parent::__construct('Le fichier chiffré n\'a pas pu être supprimé du disque.');
    }
}
