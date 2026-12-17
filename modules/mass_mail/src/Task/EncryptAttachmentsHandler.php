<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Task;

use Core\File\Task\EncryptStoredDocumentsHandler;
use Core\Scheduler\SchedulerService;

/**
 * The attachments of a mailing (`mass_mail_attachments`), uploaded by a
 * chief or brought by the import of the mail history, encrypted at rest.
 *
 * The migration itself is Core\File\Task\EncryptStoredDocumentsHandler's
 * (issue #1733); this class only says which files are the module's
 * documents.
 */
final class EncryptAttachmentsHandler extends EncryptStoredDocumentsHandler
{
    public const MODULE_ID = 'mass_mail';
    public const TASK_KEY = 'encrypt_attachments';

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
        $statement = $pdo->prepare(
            'SELECT DISTINCT f.id FROM files f JOIN mass_mail_attachments a ON a.file_id = f.id
              WHERE f.encrypted = 0 AND f.id > ? ORDER BY f.id LIMIT ?'
        );
        $statement->bindValue(1, $after, \PDO::PARAM_INT);
        $statement->bindValue(2, $limit, \PDO::PARAM_INT);
        $statement->execute();

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }
}
