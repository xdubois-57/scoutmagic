<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Dmarc\Task;

use Core\Mail\Feedback\Dmarc\DmarcReportRepository;
use Core\Mail\Feedback\Dmarc\SourceNames;
use Core\Net\DnsReverseLookup;
use Core\Net\ReverseLookup;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Looks up the public names of the servers the DMARC reports list (issue
 * #2016), so the page only ever reads an answer.
 *
 * Daily, like the reports. Every bound is {@see SourceNames}'s: how many
 * addresses, how long an answer stands, and the wall-clock budget handed
 * here. Nothing escapes to the scheduler: a throwing handler ends its own
 * chain.
 */
class ResolveDmarcSourceNamesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'resolve_mail_dmarc_source_names';
    public const REFERENCE = 'daily';

    /** How long one run may spend asking, as for the MX records. */
    public const BUDGET_SECONDS = 20.0;

    /** The window of reports whose sources are looked up: the one the page shows. */
    public const WINDOW_DAYS = 30;

    private const INTERVAL_SECONDS = 86400;

    public function __construct(
        /** Replaced in tests: a test of this task never reaches the network. */
        private ?ReverseLookup $lookup = null,
        private float $budgetSeconds = self::BUDGET_SECONDS
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        try {
            $sources = (new DmarcReportRepository($pdo))->sourcesSince(
                new \DateTimeImmutable('-' . self::WINDOW_DAYS . ' days'),
                SourceNames::MAX_ADDRESSES
            );
            $counts = SourceNames::refresh(
                $context->settings,
                array_column($sources, 'source_ip'),
                $this->lookup ?? new DnsReverseLookup(),
                $this->budgetSeconds
            );

            if ($counts['asked'] > 0 || $counts['postponed'] > 0) {
                $context->journal->log(
                    'core',
                    'mail_dmarc_source_names_resolved',
                    'info',
                    'Noms publics des serveurs des rapports DMARC recherchés',
                    $counts
                );
            }
        } catch (\Throwable $error) {
            $context->journal->log(
                'core',
                'mail_dmarc_source_names_failed',
                'error',
                'Recherche des noms publics des serveurs des rapports DMARC impossible',
                ['error' => $error::class]
            );
        }

        (new SchedulerService(new SchedulerRepository($pdo)))
            ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }
}
