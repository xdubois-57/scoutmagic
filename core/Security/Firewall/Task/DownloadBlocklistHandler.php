<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\Task;

use Core\Http\BoundedHttpClient;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallSettings;
use Core\Security\Firewall\SecondOpinion\DownloadOutcome;
use Core\Security\Firewall\SecondOpinion\SecondOpinionAdministration;
use Core\Security\Firewall\SecondOpinion\SecondOpinionFactory;

/**
 * Downloads the CrowdSec list every night (#2108, D4 a). Without an access,
 * or with the firewall off, it sends nothing and comes back the next night.
 *
 * A failed download is journalled and never thrown: the list in place is
 * kept, and nothing else depends on it.
 */
class DownloadBlocklistHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'download_firewall_blocklist';
    public const REFERENCE = 'nightly';

    private const HOUR = 3;
    /** A free account is refused before 24 hours have passed, to the second. */
    private const INTERVAL_SECONDS = 86400 + 120;
    /** Those two minutes a night add up; past this, one night is skipped and it starts again at its hour. */
    private const LONGEST_DRIFT_SECONDS = 3 * 3600;
    /** « Déjà téléchargée aujourd'hui » is ordinary, unless no list came for this long. */
    private const STALE_HOURS = 72;

    public function __construct(private BoundedHttpClient $http = new BoundedHttpClient())
    {
    }

    public function handle(array $payload, TaskContext $context): void
    {
        $secondOpinion = fn(): SecondOpinionFactory => new SecondOpinionFactory(
            $context->connection->getPdo(),
            $context->settings,
            $context->journal,
            $context->encryption,
            $context->storagePath,
            $this->http
        );

        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context, $secondOpinion): void {
                if ((new FirewallSettings($context->settings))->mode() !== FirewallMode::Off) {
                    self::download($context, $secondOpinion()->administration());
                }
            },
            static function () use ($context, $secondOpinion): void {
                $updatedAt = $secondOpinion()->blocklist()->header()['at'] ?? null;
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->rearm(
                    'core',
                    self::TASK_KEY,
                    self::REFERENCE,
                    self::nextRunAt(new \DateTimeImmutable(), $updatedAt, random_int(0, 59))
                );
            }
        );
    }

    private static function download(TaskContext $context, SecondOpinionAdministration $admin): void
    {
        $now = new \DateTimeImmutable();
        $outcome = $admin->refreshBlocklist($now, true);
        if ($outcome === null || $outcome === DownloadOutcome::Updated) {
            return;
        }
        $updatedAt = $admin->blocklistStatus()->updatedAt;
        if ($outcome === DownloadOutcome::AlreadyToday
            && $updatedAt !== null && $updatedAt > $now->modify('-' . self::STALE_HOURS . ' hours')
        ) {
            return;
        }
        $context->journal->log(
            'core',
            'waf_blocklist_failed',
            'warning',
            'Pare-feu : la liste CrowdSec n\'a pas pu être mise à jour, l\'ancienne est gardée',
            ['outcome' => $outcome->value, 'updated_at' => $updatedAt?->format('Y-m-d H:i')]
        );
    }

    /**
     * The next night at three and $minute minutes — drawn at random, so that
     * the installations do not all ask together — and never less than 24 hours after the last list received.
     */
    public static function nextRunAt(
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $updatedAt,
        int $minute
    ): \DateTimeImmutable {
        $night = $now->setTime(self::HOUR, $minute);
        if ($night <= $now) {
            $night = $night->modify('+1 day');
        }
        $earliest = $updatedAt?->modify('+' . self::INTERVAL_SECONDS . ' seconds');
        if ($earliest === null || $earliest <= $night) {
            return $night;
        }

        return $earliest->getTimestamp() - $night->getTimestamp() <= self::LONGEST_DRIFT_SECONDS
            ? $earliest
            : $night->modify('+1 day');
    }
}
