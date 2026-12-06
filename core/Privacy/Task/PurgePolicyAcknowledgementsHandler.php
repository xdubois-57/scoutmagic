<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Task;

use Core\Config\AppClock;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * The retention of the privacy policy's acknowledgements and versions
 * (chantier RGPD #1672, IT-06, « Décidé »):
 *
 * - an acknowledgement older than {@see PrivacyPolicyService::RETENTION_YEARS}
 *   goes, except the latest of an address a member of the current scout
 *   year is attached to (PolicyAcknowledgementRepository::purgeOlderThan());
 * - then a version archived before the same date goes once nothing cites
 *   it: no acknowledgement, no module row ({@see \Core\Privacy\CitesPolicyVersions},
 *   the rental bookings), and never the version archived last. When a
 *   module could not be asked, no version goes this pass.
 *
 * A pass that removed something writes one journal line with the two
 * counts (`core` / `privacy_policy_acknowledgements_purged`).
 *
 * A core task, seeded by `public/scheduler-bootstrap.php`; re-armed daily
 * in `finally`, whether the pass worked or threw.
 */
class PurgePolicyAcknowledgementsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'privacy_policy_acknowledgement_purge';
    public const REFERENCE = 'daily';

    private const INTERVAL_SECONDS = 86400;

    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        try {
            $before = AppClock::now()->modify('-' . PrivacyPolicyService::RETENTION_YEARS . ' years');
            $acknowledgements = (new PolicyAcknowledgementRepository($pdo, $context->encryption))
                ->purgeOlderThan($before);

            $cited = $context->privacy()->citedPolicyVersions();
            $versions = $cited === null ? 0 : (new PrivacyPolicyVersionRepository($pdo))->deleteUncited($before, $cited);

            // One line a pass that removed something, with counts only —
            // never an address nor who took note of what.
            if ($acknowledgements > 0 || $versions > 0) {
                $context->journal->log(
                    'core',
                    'privacy_policy_acknowledgements_purged',
                    'info',
                    'Purge des prises de connaissance de la politique de protection des données.',
                    ['acknowledgements' => $acknowledgements, 'versions' => $versions]
                );
            }
        } finally {
            (new SchedulerService(new SchedulerRepository($pdo)))
                ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
        }
    }
}
