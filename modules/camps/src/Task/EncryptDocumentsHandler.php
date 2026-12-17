<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Task;

use Core\File\Task\EncryptStoredDocumentsHandler;

/**
 * The documents of a camp (`camp_documents`) — contracts, quotes, what a
 * chief uploaded or filed from a received mail — encrypted at rest. The
 * preview image of a link (`camp_links.image_file_id`) is not a document
 * and stays in clear.
 *
 * The migration itself is Core\File\Task\EncryptStoredDocumentsHandler's
 * (issue #1733); this class only says which files are the module's
 * documents.
 */
final class EncryptDocumentsHandler extends EncryptStoredDocumentsHandler
{
    public const MODULE_ID = 'camps';
    public const TASK_KEY = 'encrypt_documents';

    protected function plainDocumentIdsAfter(\PDO $pdo, int $after, int $limit): array
    {
        return self::idsAbove(
            $pdo,
            'SELECT DISTINCT f.id FROM files f JOIN camp_documents d ON d.file_id = f.id
              WHERE f.encrypted = 0 AND f.id > ? ORDER BY f.id LIMIT ?',
            [],
            $after,
            $limit
        );
    }
}
