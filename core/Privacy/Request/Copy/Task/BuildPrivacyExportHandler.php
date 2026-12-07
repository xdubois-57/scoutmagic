<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy\Task;

use Core\Privacy\Request\Copy\PrivacyExportService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Writes the encrypted archive of one copy of a person's data
 * (`core`/`privacy_export_build`, chantier RGPD IT-11), queued by
 * {@see PrivacyExportService::prepare()} with the copy's id — and nothing
 * else: the password and the review stay encrypted in `privacy_exports`,
 * never in a payload the scheduler shows.
 *
 * The service journals what it did (`privacy_export_prepared`,
 * `privacy_export_failed`) and never throws for a copy that cannot be
 * written: that copy is marked failed, its page says why, and a retry would
 * find nothing to claim.
 */
class BuildPrivacyExportHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'privacy_export_build';

    public function handle(array $payload, TaskContext $context): void
    {
        $exportId = $payload['export_id'] ?? null;
        if (!is_int($exportId) || $exportId <= 0) {
            $context->journal->log(
                'core',
                'privacy_export_failed',
                'error',
                'Copie des données : tâche reçue sans copie à préparer',
                ['failure' => 'payload']
            );

            return;
        }

        PrivacyExportService::fromContext($context)->build($exportId, new \DateTimeImmutable());
    }
}
