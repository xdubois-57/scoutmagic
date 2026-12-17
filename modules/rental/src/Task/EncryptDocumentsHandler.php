<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Task;

use Core\File\Task\EncryptStoredDocumentsHandler;
use Modules\Rental\Document\DocumentType;

/**
 * The documents of a booking (`rental_documents`, their review copies)
 * and of an asset's compliance (`rental_compliance_items`), encrypted at
 * rest. The photos of a reading or of the premises stay in clear
 * (DocumentType::isEncryptedAtRest()), with their thumbnails.
 *
 * The migration itself is Core\File\Task\EncryptStoredDocumentsHandler's
 * (issue #1733); this class only says which files are the module's
 * documents.
 */
final class EncryptDocumentsHandler extends EncryptStoredDocumentsHandler
{
    public const MODULE_ID = 'rental';
    public const TASK_KEY = 'encrypt_documents';

    protected function plainDocumentIdsAfter(\PDO $pdo, int $after, int $limit): array
    {
        $inClear = DocumentType::storedInClear();

        return self::idsAbove(
            $pdo,
            'SELECT DISTINCT f.id FROM (
                SELECT d.file_id AS id FROM rental_documents d
                 WHERE d.document_type NOT IN (' . implode(', ', array_fill(0, count($inClear), '?')) . ')
                UNION SELECT d.review_file_id FROM rental_documents d WHERE d.review_file_id IS NOT NULL
                UNION SELECT c.file_id FROM rental_compliance_items c WHERE c.file_id IS NOT NULL
             ) documents
             JOIN files f ON f.id = documents.id
             WHERE f.encrypted = 0 AND f.id > ? ORDER BY f.id LIMIT ?',
            $inClear,
            $after,
            $limit
        );
    }
}
