<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Task;

use Core\File\Task\EncryptStoredDocumentsHandler;

/**
 * The attachments of the received mail (`inbound_message_attachments`)
 * — what a camp, a booking or the finances then file is the same `files`
 * row — encrypted at rest.
 *
 * The migration itself is Core\File\Task\EncryptStoredDocumentsHandler's
 * (issue #1733); this class only says which files are the module's
 * documents.
 */
final class EncryptAttachmentsHandler extends EncryptStoredDocumentsHandler
{
    public const MODULE_ID = 'inbound_mail';
    public const TASK_KEY = 'encrypt_attachments';

    protected function plainDocumentIdsAfter(\PDO $pdo, int $after, int $limit): array
    {
        return self::idsAbove(
            $pdo,
            'SELECT DISTINCT f.id FROM files f JOIN inbound_message_attachments a ON a.file_id = f.id
              WHERE f.encrypted = 0 AND f.id > ? ORDER BY f.id LIMIT ?',
            [],
            $after,
            $limit
        );
    }
}
