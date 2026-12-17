<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Task;

use Core\File\Task\EncryptStoredDocumentsHandler;
use Core\Scheduler\SchedulerService;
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

    public static function bootstrap(SchedulerService $scheduler): void
    {
        self::bootstrapChain($scheduler, self::MODULE_ID, self::TASK_KEY);
    }

    protected function moduleId(): string
    {
        return self::MODULE_ID;
    }

    protected function taskKey(): string
    {
        return self::TASK_KEY;
    }

    protected function plainDocumentIdsAfter(\PDO $pdo, int $after, int $limit): array
    {
        $inClear = DocumentType::storedInClear();
        $statement = $pdo->prepare(
            'SELECT DISTINCT f.id FROM (
                SELECT d.file_id AS id FROM rental_documents d
                 WHERE d.document_type NOT IN (' . implode(', ', array_fill(0, count($inClear), '?')) . ')
                UNION SELECT d.review_file_id FROM rental_documents d WHERE d.review_file_id IS NOT NULL
                UNION SELECT c.file_id FROM rental_compliance_items c WHERE c.file_id IS NOT NULL
             ) documents
             JOIN files f ON f.id = documents.id
             WHERE f.encrypted = 0 AND f.id > ? ORDER BY f.id LIMIT ?'
        );
        $position = 1;
        foreach ($inClear as $type) {
            $statement->bindValue($position++, $type);
        }
        $statement->bindValue($position++, $after, \PDO::PARAM_INT);
        $statement->bindValue($position, $limit, \PDO::PARAM_INT);
        $statement->execute();

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }
}
