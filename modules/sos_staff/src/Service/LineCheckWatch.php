<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Service;

use Core\Scheduler\SchedulerService;
use Core\Service\DateInput;
use Modules\SosStaff\Task\ReconcileRedirectHandler;

/**
 * Whether the SOS line is still checked by the scheduler (issue #1520).
 *
 * Every change of duty and the hourly check run as scheduled tasks. When
 * the server's cron stops, none of them runs, and nothing said so to the
 * chefs d'unité: the only signal was core's « no task for 48 hours », shown
 * to the super-administrators. The SOS line cannot wait two days, so this
 * is judged on a web request — the attention page, the SOS dashboard — from
 * what the hourly check left behind:
 *
 *  - the time of the last check the scheduler ran
 *    (SosSettingsService::lastLineCheckAt()), stale once it is older than
 *    STALE_AFTER_HOURS — two hourly runs missed;
 *  - before any check was ever recorded (a new installation, or one updated
 *    to this version), the hourly run still waiting — or left `processing`
 *    by a killed pass — although it was due more than
 *    STALE_AFTER_HOURS - 1 hours ago.
 */
class LineCheckWatch
{
    public const STALE_AFTER_HOURS = 3;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private SosSettingsService $settings,
        private ?SchedulerService $scheduler = null,
        private ?\Closure $clock = null
    ) {
    }

    /** The last check the scheduler ran, null when none was ever recorded. */
    public function lastCheckAt(): ?\DateTimeImmutable
    {
        return $this->settings->lastLineCheckAt();
    }

    /**
     * True when the scheduled checks have stopped — and with them every
     * change of duty.
     */
    public function isStale(): bool
    {
        // Elapsed seconds, not `modify('-3 hours')`: that subtracts on the
        // wall clock, and across a change of time it would be an hour off.
        $now = $this->now()->getTimestamp();
        $lastCheck = $this->lastCheckAt();
        if ($lastCheck !== null) {
            return $now - $lastCheck->getTimestamp() > self::STALE_AFTER_HOURS * 3600;
        }

        $due = $this->oldestWaitingHourlyRun();

        return $due !== null && $now - $due->getTimestamp() > (self::STALE_AFTER_HOURS - 1) * 3600;
    }

    /**
     * The hourly run still waiting — or claimed by a pass that was killed
     * and that only a later pass would recover: with the cron stopped, that
     * row stays `processing`, and it is just as overdue.
     */
    private function oldestWaitingHourlyRun(): ?\DateTimeImmutable
    {
        if ($this->scheduler === null) {
            return null;
        }

        $oldest = null;
        foreach (
            $this->scheduler->findAllForTask(
                ReconcileRedirectHandler::MODULE_ID,
                ReconcileRedirectHandler::TASK_KEY,
                100
            ) as $row
        ) {
            if (!in_array($row['status'], ['pending', 'processing'], true)
                || $row['reference'] !== ReconcileRedirectHandler::REFERENCE_HOURLY
            ) {
                continue;
            }
            $runAt = DateInput::fromStorage((string) $row['run_at']);
            if ($runAt !== null && ($oldest === null || $runAt < $oldest)) {
                $oldest = $runAt;
            }
        }

        return $oldest;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable();
    }
}
