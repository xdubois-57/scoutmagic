<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File\Task;

use Core\File\DataMigrationDeposits;
use Core\File\PlainFileCopies;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Hourly: deletes what the data migration module left in
 * `storage/temp/data_migration/` once nothing has touched it for 24 hours
 * (`core`/`purge_data_migration_deposits`, issue #1259 —
 * {@see DataMigrationDeposits}).
 *
 * A core task rather than the module's, because the module's own purge
 * stops having a handler the moment the module is disabled, and disabling
 * it once the migration is over is exactly what it is for. Seeded
 * unconditionally from `public/index.php` and re-armed through
 * `Core\Scheduler\RecurringRun`, like every recurring chain.
 *
 * The same hourly pass sweeps the plaintext a crashed process left in
 * `storage/temp/` while handling a document stored encrypted (issue
 * #1733): a decrypted copy, an upload being staged
 * ({@see \Core\File\PlainFileCopies::sweepStaleIn()}).
 */
final class PurgeDataMigrationDepositsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_data_migration_deposits';
    public const REFERENCE = 'hourly';
    public const INTERVAL_SECONDS = 3600;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context): void {
                $plaintext = PlainFileCopies::sweepStaleIn($context->storagePath . '/temp', time());
                if ($plaintext > 0) {
                    $context->journal->log(
                        'core',
                        'stale_plaintext_copies_purged',
                        'info',
                        'Copies temporaires en clair laissées par un traitement interrompu supprimées',
                        ['entries' => $plaintext]
                    );
                }
                $deleted = (new DataMigrationDeposits($context->storagePath))->sweep(time());
                if ($deleted > 0) {
                    // A count only: a file name can be a person's.
                    $context->journal->log(
                        'core',
                        'data_migration_deposits_purged',
                        'info',
                        'Fichiers de migration de données supprimés au terme de leur conservation',
                        ['entries' => $deleted]
                    );
                }
            },
            static function () use ($context): void {
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))
                    ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
            }
        );
    }
}
