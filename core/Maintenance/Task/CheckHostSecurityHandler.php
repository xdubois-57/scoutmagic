<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Task;

use Core\Alert\OperationalAlertRepository;
use Core\Alert\OperationalAlertService;
use Core\Journal\JournalService;
use Core\Maintenance\Health\Security\HostInventory;
use Core\Maintenance\Health\Security\HostSecurityAlertCheck;
use Core\Maintenance\Health\Security\HostSecurityService;
use Core\Maintenance\Health\Security\HostSecuritySnapshot;
use Core\Maintenance\Health\Security\HostSecurityStore;
use Core\Maintenance\Health\Security\HttpReferenceSource;
use Core\Maintenance\Health\Security\ReferenceSource;
use Core\Maintenance\Health\Security\WebRuntimeFacts;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\System\CronExecutionFacts;

/**
 * The weekly host security check (issue #1358, lot 3): read what the web
 * and the cron measured, consult the reference sources, store the dated
 * snapshot, then run the per-component alerts against it.
 *
 * **It never measures its own process.** It may run in the cron or in the
 * scheduler a visit wakes up, and either way `PHP_VERSION` here is not the
 * other context's; it reads {@see WebRuntimeFacts} and
 * {@see CronExecutionFacts} instead. Only the database server is asked
 * directly, through the connection — that is the server's version, not
 * this process's.
 *
 * **Re-armed whatever happens**, through RecurringRun: a source that fails is
 * already absorbed by the service, and anything worse must still leave the
 * chain alive for next week. The next occurrence is:
 *
 * - one minute away when part of the advisories waited for the NVD's rate
 *   limit ({@see HostSecurityService::NVD_REQUESTS_PER_RUN}) — the
 *   continuation finds everything already fetched in the cache;
 * - within the hour while a context (the site, the cron) has no usable
 *   measurement, for at most {@see HostSecuritySnapshot::
 *   MEASUREMENT_RETRY_SECONDS} after the first check that found it so
 *   (issue #1632) — the moment is kept in the snapshot, and past it the
 *   lines say why and the rhythm is weekly again;
 * - a week away otherwise.
 *
 * An early re-run carries `rerun` in its payload, and asks a source only
 * for what the cache does not know at all: a component newly measured or
 * whose version changed. `rearm()` is the guard: a run that overlaps a
 * queued occurrence queues nothing, so visits, a slow run or a retry
 * never make a second chain. The other early re-run — a measured version
 * that changed since this snapshot — is noticed by the cron
 * ({@see HostSecurityVersionWatch}), which brings the queued row forward
 * rather than queueing one.
 */
final class CheckHostSecurityHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'host_security_check';
    public const REFERENCE = 'weekly';
    public const CONTINUATION_SECONDS = 60;

    /** The journal line of an early re-run, whichever side decided it (issue #1632). */
    public const JOURNAL_EARLY_RERUN = 'host_security_early_check';

    /** How the journal line names a context whose lines are unmeasured. */
    private const CONTEXT_WORDS = ['web' => 'site', 'cron' => 'tâches planifiées'];

    public function __construct(private readonly ?ReferenceSource $source = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $complete = true;
        $rerun = is_string($payload['rerun'] ?? null) ? $payload['rerun'] : null;
        /** @var array<string, string> $waiting contexts still within their retry window, and why */
        $waiting = [];

        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            function () use (&$complete, $context, $rerun, &$waiting): void {
                $pdo = $context->connection->getPdo();
                $store = new HostSecurityStore($context->settings);
                $store->register();

                $now = time();
                $web = WebRuntimeFacts::read($context->settings);
                $cron = CronExecutionFacts::read($context->settings);

                // When each context was first found unmeasured: carried over
                // from the last snapshot while the gap lasts, dropped with it.
                $previous = $store->latest();
                $since = [];
                $overdue = [];
                $gapsWithinWindow = [];
                foreach (HostInventory::gaps($web, $cron, $now) as $gapContext => $kind) {
                    $since[$gapContext] = $previous?->measurementGaps[$gapContext] ?? $now;
                    if ($now - $since[$gapContext] >= HostSecuritySnapshot::MEASUREMENT_RETRY_SECONDS) {
                        $overdue[] = $gapContext;
                    } else {
                        $gapsWithinWindow[$gapContext] = $kind;
                    }
                }

                $components = HostInventory::collect(
                    $web,
                    $cron,
                    self::serverAttribute($pdo, \PDO::ATTR_DRIVER_NAME),
                    self::serverAttribute($pdo, \PDO::ATTR_SERVER_VERSION),
                    $now,
                    $overdue
                );

                $snapshot = (new HostSecurityService($store, $this->source ?? new HttpReferenceSource()))
                    ->refresh($components, $now, $since, $rerun !== null);
                $complete = $snapshot->complete;
                // Only a run that saved its snapshot may ask to come back
                // within the hour: the snapshot is what carries the moment a
                // gap was first seen, so a run that failed before saving would
                // restart the 48-hour window every hour and never reach it.
                // A failed run falls through to the weekly occurrence.
                $waiting = $gapsWithinWindow;

                (new OperationalAlertService(
                    new OperationalAlertRepository($pdo),
                    $context->notifications,
                    $context->journal
                ))->run(HostSecurityAlertCheck::forSnapshot($snapshot));
            },
            function () use (&$complete, $context, $rerun, &$waiting): void {
                $this->scheduleNext($context, $complete, $rerun, $waiting);
            }
        );
    }

    /** A PDO attribute of the server, null when it cannot be read — also the cron's comparison. */
    public static function serverAttribute(\PDO $pdo, int $attribute): ?string
    {
        try {
            $value = $pdo->getAttribute($attribute);

            return is_string($value) && $value !== '' ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Next week at a jittered night hour — the same courtesy
     * {@see CheckStableUpdateHandler} pays the APIs it calls, so every
     * installation does not ask the NVD in the same second —, in one
     * minute to finish an incomplete run, or within the hour while a
     * context waits for its first measurement.
     *
     * @param array<string, string> $waiting
     */
    private function scheduleNext(TaskContext $context, bool $complete, ?string $rerun, array $waiting): void
    {
        $scheduler = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));

        if (!$complete) {
            $scheduler->rearmAfter(
                'core',
                self::TASK_KEY,
                self::REFERENCE,
                self::CONTINUATION_SECONDS,
                $rerun !== null ? ['rerun' => $rerun] : []
            );

            return;
        }

        if ($waiting !== []) {
            $queued = $scheduler->rearmAfter(
                'core',
                self::TASK_KEY,
                self::REFERENCE,
                HostSecuritySnapshot::EARLY_RECHECK_SECONDS,
                ['rerun' => 'unmeasured']
            );
            if ($queued) {
                self::journalEarlyRerun(
                    $context->journal,
                    self::unmeasuredReason($waiting),
                    ['reason' => 'unmeasured', 'contexts' => $waiting]
                );
            }

            return;
        }

        $next = (new \DateTimeImmutable('+7 days'))
            ->setTime(3, 0)
            ->modify('+' . random_int(0, 7200) . ' seconds');
        $scheduler->rearm('core', self::TASK_KEY, self::REFERENCE, $next);
    }

    /**
     * « composant jamais mesuré (site, tâches planifiées) », or « mesure
     * trop ancienne (…) » for a context whose facts aged out.
     *
     * @param array<string, string> $waiting
     */
    private static function unmeasuredReason(array $waiting): string
    {
        $parts = [];
        $wordsByKind = [
            HostInventory::GAP_MISSING => 'composant jamais mesuré',
            HostInventory::GAP_STALE => 'mesure trop ancienne',
        ];
        foreach ($wordsByKind as $kind => $words) {
            $contexts = array_keys(array_filter($waiting, static fn(string $k): bool => $k === $kind));
            if ($contexts !== []) {
                $parts[] = $words . ' (' . implode(', ', array_map(
                    static fn(string $c): string => self::CONTEXT_WORDS[$c] ?? $c,
                    $contexts
                )) . ')';
            }
        }

        return implode(' ; ', $parts);
    }

    /**
     * One `info` line per early re-run, with its reason (issue #1632). The
     * versions it may name are the host's, not anybody's personal data.
     * Best effort: a journal that refuses its row never costs the chain.
     *
     * @param array<string, mixed> $details
     */
    public static function journalEarlyRerun(JournalService $journal, string $reason, array $details): void
    {
        try {
            $journal->log(
                'core',
                self::JOURNAL_EARLY_RERUN,
                'info',
                'Contrôle de sécurité de l\'hébergement relancé dans l\'heure : ' . $reason,
                $details
            );
        } catch (\Throwable) {
            // The re-run is queued; its journal line is the cheaper loss.
        }
    }
}
