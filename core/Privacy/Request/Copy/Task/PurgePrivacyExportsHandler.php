<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy\Task;

use Core\Privacy\Request\Copy\PrivacyExport;
use Core\Privacy\Request\Copy\PrivacyExportService;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Deletes the copies of a person's data past their lifetime
 * ({@see PrivacyExport::LIFETIME_HOURS}), their archives, and any file of
 * `storage/temp/privacy-exports/` no copy names
 * (`core`/`privacy_export_purge`, chantier RGPD IT-11).
 *
 * Seeded daily by `public/scheduler-bootstrap.php`, brought forward by
 * every copy prepared to the moment the first one expires, and re-armed
 * (RecurringRun) for the next expiry — or a day later when none is left. The
 * service journals what it deleted (`privacy_exports_purged`).
 */
class PurgePrivacyExportsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'privacy_export_purge';

    public const INTERVAL_SECONDS = 86400;

    public function handle(array $payload, TaskContext $context): void
    {
        $delay = self::INTERVAL_SECONDS;
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context, &$delay): void {
                $service = PrivacyExportService::fromContext($context);
                $now = new \DateTimeImmutable();
                $service->purge($now);
                $delay = $service->nextPurgeDelay($now);
            },
            static function () use ($context, &$delay): void {
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->rearmAfter(
                    'core',
                    self::TASK_KEY,
                    PrivacyExportService::PURGE_REFERENCE,
                    $delay
                );
            }
        );
    }
}
