<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Task;

use Core\Config\AppClock;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Import\MemberYearRepository;
use Core\Member\MemberAccountResolver;
use Core\Member\MemberDocumentMailer;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Service\IntegerInput;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Repository\MemberNameRepository;
use Modules\Attestations\Service\BatchDistributionService;
use Modules\Attestations\Service\BatchPublicationService;

/**
 * Sends one slice of a published batch, then re-arms itself while work
 * remains.
 *
 * A slice rather than the whole batch, and the scheduler rather than the
 * request that asked for it: two hundred certificates are two hundred SMTP
 * round trips, and a burst is what ruins a domain's deliverability. Same
 * reason, same shape, as the mass-mail module's own send.
 *
 * **Re-arming happens from inside `handle()`, which is why it works.**
 * `SchedulerService::rearm()` guards on `find()`, which only sees `pending`
 * rows — and `claimOverdue()` flipped this task to `processing` before
 * calling us, so the guard does not find *us* and the successor is really
 * scheduled (ARCHITECTURE.md §8.5).
 *
 * **And it happens in a `finally`** (issue #1447), the shape of the
 * mailing queue's chain (`Modules\MassMail\Task\SendBatchHandler`, §8.96bis).
 * Only a single send is caught inside the slice; a database that refused,
 * the final notification failing, anything else used to escape before the
 * re-arm, and the batch then read « Envoi en cours » for ever with half
 * the families told. A failed slice now queues its successor while the
 * batch is unfinished, up to {@see MAX_CONSECUTIVE_FAILURES} in a row, and
 * the exception is still rethrown so the scheduler marks the run failed.
 * Past the cap the chain stops, and the batch screen offers « Reprendre
 * l'envoi » (`BatchPublicationService::resumeDistribution()`): the task is
 * per batch, so no composition root could start it again on its own.
 */
class SendCertificatesHandler implements TaskHandlerInterface
{
    /**
     * How many slices in a row may fail before the chain stops re-arming.
     * A passing outage — a database restarted, a relay down for a few
     * minutes — heals on its own well inside it; a cause that stays would
     * otherwise fail once per retry for ever, a journal line each time.
     */
    public const MAX_CONSECUTIVE_FAILURES = 5;

    /**
     * How long after a failed slice its successor runs. Not « now », which
     * is the next cron pass a minute later: five failures would then spend
     * the cap inside an outage of five minutes.
     */
    public const RETRY_DELAY_SECONDS = 300;

    /** The payload key carrying how many slices in a row have failed. */
    private const FAILURES_KEY = 'consecutive_failures';

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $batchId = IntegerInput::id($payload['batch_id'] ?? null);
        if ($batchId === null) {
            return;
        }

        $hasMore = false;
        $failure = null;
        try {
            $hasMore = $this->distribution($context)->sendSlice(
                $batchId,
                (string) ($context->settings->get('site_name') ?? 'Votre unité')
            );
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            if ($failure !== null) {
                $this->afterFailedSlice($batchId, $payload, $context, $failure);
            } elseif ($hasMore) {
                // Immediately: the queue drains itself through the
                // scheduler's own continuation (§8.5), so "now" means the
                // next slice rather than the next hour. Allowed to throw:
                // no failure of the slice is on its way out to be hidden,
                // and the run is then marked failed with the re-arm's own
                // error, the batch screen offering the resume.
                $this->rearm($context, $batchId, AppClock::now(), []);
            }
        }
    }

    private function distribution(TaskContext $context): BatchDistributionService
    {
        $pdo = $context->connection->getPdo();
        $fileRepository = new FileRepository($pdo);
        $fileStorage = new EncryptedFileStorageService(
            $fileRepository,
            $context->encryption,
            $context->storagePath
        );

        return new BatchDistributionService(
            new BatchRepository($context->connection),
            new BatchLineRepository($context->connection, $context->encryption),
            new MemberNameRepository($context->connection, $context->encryption),
            new MemberService(
                new MemberYearRepository($pdo),
                new MemberProfileRepository($context->connection, $context->encryption),
                null,
                new MemberEmailRepository($pdo, $context->encryption)
            ),
            new MemberDocumentMailer($context->mailService, $fileStorage, $context->storagePath),
            new MemberAccountResolver(
                new MemberYearRepository($pdo),
                new MemberEmailRepository($pdo, $context->encryption),
                $context->userAccounts
            ),
            $context->journal,
            $context->notifications
        );
    }

    /**
     * After a slice that threw: re-arm while the batch is unfinished and
     * the cap allows it, and journal it in the module's own words.
     *
     * **Nothing here may throw.** It runs in the `finally` while the
     * slice's own exception is on its way out, and PHP lets an exception
     * thrown there replace that one — the scheduler would then record the
     * re-arm's error instead of the cause (issue #1601). The usual cause,
     * the database, is also the likeliest reason this fails, so a re-arm
     * that could not be written is journaled as such, and the batch screen
     * offers the resume as soon as no run of the batch is queued.
     *
     * « Unfinished » rather than « lines pending »: a slice that failed
     * while resolving who to notify leaves no line pending and still has
     * the notification to send. Unfinished means `notified_at` is still
     * NULL, and the notification claims it BEFORE dispatching
     * (`BatchRepository::claimNotification()`), so a slice that failed in
     * or after the dispatch reads finished and is never re-armed to
     * notify every account a second time.
     *
     * @param array<string, mixed> $payload
     */
    private function afterFailedSlice(int $batchId, array $payload, TaskContext $context, \Throwable $failure): void
    {
        $failures = self::consecutiveFailures($payload) + 1;
        $pending = null;
        $halted = false;
        $unfinished = false;
        $rearmFailure = null;

        try {
            $batch = (new BatchRepository($context->connection))->findById($batchId);
            $unfinished = $batch !== null && $batch->isPublished() && $batch->notifiedAt === null;
            $halted = $unfinished && $failures >= self::MAX_CONSECUTIVE_FAILURES;

            if ($unfinished && !$halted) {
                $this->rearm(
                    $context,
                    $batchId,
                    SchedulerService::secondsFromNow(self::RETRY_DELAY_SECONDS, AppClock::now()),
                    [self::FAILURES_KEY => $failures]
                );
            }
        } catch (\Throwable $e) {
            $rearmFailure = $e;
        }

        // Only for the journal line, so read after the re-arm and on its
        // own: a lock wait on the very lines the slice was claiming must
        // not cost the batch its next slice.
        try {
            $pending = (new BatchLineRepository($context->connection, $context->encryption))
                ->countPendingDelivery($batchId);
        } catch (\Throwable) {
            $pending = null;
        }

        $description = match (true) {
            $rearmFailure !== null => sprintf(
                'Lot %d : une tranche d\'envoi a échoué et la suivante n\'a pas pu être planifiée. '
                    . '« Reprendre l\'envoi », sur la page du lot, relance les attestations restantes.',
                $batchId
            ),
            !$unfinished => sprintf(
                'Lot %d : une tranche d\'envoi a échoué alors que l\'envoi était déjà clos ; rien n\'est relancé.',
                $batchId
            ),
            $halted => sprintf(
                'Lot %d : tranche d\'envoi en échec %d fois de suite, envoi suspendu. '
                    . '« Reprendre l\'envoi », sur la page du lot, relance les attestations restantes.',
                $batchId,
                $failures
            ),
            default => sprintf(
                'Lot %d : une tranche d\'envoi a échoué ; la suivante reprendra les attestations restantes.',
                $batchId
            ),
        };

        try {
            $context->journal->log(
                'attestations',
                'certificates_slice_failed',
                'error',
                $description,
                [
                    'batch_id' => $batchId,
                    'pending' => $pending,
                    'error_class' => $failure::class,
                    'consecutive_failures' => $failures,
                    'rearm_error_class' => $rearmFailure !== null ? $rearmFailure::class : null,
                ]
            );
        } catch (\Throwable) {
            // Nobody left to tell: the journal goes through the same
            // database that may just have refused. The scheduler's own
            // `scheduler_task_failed` still records the slice's error.
        }
    }

    /**
     * The chain's next link. The payload travels with it: rearm()
     * schedules a fresh row, and one without a batch id is a task that
     * wakes up, finds nothing to do and stops the chain halfway through a
     * send. Only the batch and the failure count are carried — never the
     * scheduler's reserved keys this run was handed.
     *
     * @param array<string, int> $extra
     */
    private function rearm(TaskContext $context, int $batchId, \DateTimeInterface $when, array $extra): void
    {
        SchedulerService::forPdo($context->connection->getPdo())->rearm(
            'attestations',
            BatchPublicationService::TASK_KEY,
            (string) $batchId,
            $when,
            ['batch_id' => $batchId] + $extra
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function consecutiveFailures(array $payload): int
    {
        $value = $payload[self::FAILURES_KEY] ?? 0;

        return is_int($value) ? max(0, $value) : 0;
    }
}
