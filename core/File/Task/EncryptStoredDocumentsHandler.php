<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File\Task;

use Core\File\FileEncryptionMigrator;
use Core\File\FileRepository;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Encrypts at rest, in the background, the documents a module stored in
 * clear before issue #1733 — a camp's, a booking's, a mailing's, a
 * received mail's. Each module owns one subclass and says, from its own
 * tables, which files are its documents (the core cannot know: a module's
 * photos stay in clear, by the maintainer's decision).
 *
 * **Resumable, a batch at a time.** A pass takes the next BATCH plaintext
 * files after the cursor it was given, encrypts them one by one through
 * `Core\File\FileEncryptionMigrator` (in place, crash-safe, idempotent),
 * and comes back a minute later from where it stopped. A file it cannot
 * encrypt — gone from the disk, too large to be served once encrypted,
 * refused by the disk — is passed over, so one bad file never holds the
 * rest back. A round that finds nothing more comes back the next day and
 * starts again from the first file: a backup restored from before the
 * migration brings documents in clear back, and they are taken again.
 *
 * Re-armed through `RecurringRun` (issue #1601), whatever the pass did.
 */
abstract class EncryptStoredDocumentsHandler implements TaskHandlerInterface
{
    public const BATCH = 50;
    public const REFERENCE = 'daily';
    public const CATCH_UP_SECONDS = 60;
    public const INTERVAL_SECONDS = 86400;
    public const FIRST_RUN_DELAY_SECONDS = 300;
    public const JOURNAL_EVENT = 'stored_documents_encrypted';
    public const JOURNAL_FAILURE = 'stored_documents_encryption_failed';

    /** The module that owns the documents: the task's module and the journal's category. */
    public const MODULE_ID = '';
    public const TASK_KEY = '';

    /** Seeds the subclass's chain, a few minutes after the module is enabled. */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        self::bootstrapChain($scheduler, static::MODULE_ID, static::TASK_KEY);
    }

    protected function moduleId(): string
    {
        return static::MODULE_ID;
    }

    protected function taskKey(): string
    {
        return static::TASK_KEY;
    }

    /**
     * Runs a subclass's selector: `$sql` ends with `f.id > ? ORDER BY f.id
     * LIMIT ?`, after any `$leading` string parameters of its own.
     *
     * @param list<string> $leading
     * @return list<int>
     */
    protected static function idsAbove(\PDO $pdo, string $sql, array $leading, int $after, int $limit): array
    {
        $statement = $pdo->prepare($sql);
        $position = 1;
        foreach ($leading as $value) {
            $statement->bindValue($position++, $value);
        }
        $statement->bindValue($position++, $after, \PDO::PARAM_INT);
        $statement->bindValue($position, $limit, \PDO::PARAM_INT);
        $statement->execute();

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The ids of this module's documents still in clear (`files.encrypted
     * = 0`), above `$after`, ascending, at most `$limit` of them.
     *
     * @return list<int>
     */
    abstract protected function plainDocumentIdsAfter(\PDO $pdo, int $after, int $limit): array;

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        $after = is_int($payload['after'] ?? null) ? max(0, $payload['after']) : 0;
        /** @var int|null $next the cursor of the next pass, null once a round is over */
        $next = null;

        RecurringRun::run(
            $context,
            $this->moduleId(),
            $this->taskKey(),
            function () use ($pdo, $context, $after, &$next): void {
                $next = $this->encryptBatch($pdo, $context, $after);
            },
            function () use ($pdo, &$next): void {
                SchedulerService::forPdo($pdo)->rearmAfter(
                    $this->moduleId(),
                    $this->taskKey(),
                    self::REFERENCE,
                    $next === null ? self::INTERVAL_SECONDS : self::CATCH_UP_SECONDS,
                    $next === null ? [] : ['after' => $next]
                );
            }
        );
    }

    /**
     * Seeds a module's chain — from `public/scheduler-bootstrap.php`, when
     * the module is enabled. seed() and not rearm(): a chain already live
     * is left alone.
     */
    public static function bootstrapChain(SchedulerService $scheduler, string $moduleId, string $taskKey): void
    {
        $scheduler->seedAfter($moduleId, $taskKey, self::REFERENCE, self::FIRST_RUN_DELAY_SECONDS);
    }

    /** @return int|null the cursor to resume from, or null when the round is over */
    private function encryptBatch(\PDO $pdo, TaskContext $context, int $after): ?int
    {
        $ids = $this->plainDocumentIdsAfter($pdo, $after, self::BATCH);
        $migrator = new FileEncryptionMigrator(new FileRepository($pdo), $context->encryption, $context->storagePath);

        $counts = [
            FileEncryptionMigrator::ENCRYPTED => 0,
            FileEncryptionMigrator::ALREADY => 0,
            FileEncryptionMigrator::MISSING => 0,
            FileEncryptionMigrator::TOO_LARGE => 0,
            FileEncryptionMigrator::FAILED => 0,
        ];
        $last = $after;
        foreach ($ids as $id) {
            $counts[$migrator->encrypt($id)]++;
            $last = $id;
        }

        $this->journal($context, $counts);

        return count($ids) >= self::BATCH ? $last : null;
    }

    /**
     * Counts only — never a file name, which can be a person's. A line
     * when something was encrypted; a warning when the disk refused a
     * file, which is the one outcome an administrator can act on. A file
     * missing or too large is told within the first, not on its own every
     * day.
     *
     * @param array<string, int> $counts
     */
    private function journal(TaskContext $context, array $counts): void
    {
        if ($counts[FileEncryptionMigrator::ENCRYPTED] > 0) {
            $context->journal->log(
                $this->moduleId(),
                self::JOURNAL_EVENT,
                'info',
                $counts[FileEncryptionMigrator::ENCRYPTED] . ' document(s) chiffré(s) au repos.',
                $counts
            );
        }
        if ($counts[FileEncryptionMigrator::FAILED] > 0) {
            $context->journal->log(
                $this->moduleId(),
                self::JOURNAL_FAILURE,
                'warning',
                $counts[FileEncryptionMigrator::FAILED]
                    . ' document(s) n\'ont pas pu être chiffrés : le disque a refusé l\'écriture. '
                    . 'Nouvel essai au prochain passage.',
                $counts
            );
        }
    }
}
