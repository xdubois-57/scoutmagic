<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Task;

use Core\Config\AppClock;
use Core\Config\ScoutYearService;
use Core\Import\MemberYearRepository;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\ScoutYear\ScoutYearResolver;

/**
 * The retention of the privacy policy's acknowledgements and versions
 * (chantier RGPD #1672, IT-06, « Décidé »):
 *
 * - an acknowledgement older than {@see PrivacyPolicyService::RETENTION_YEARS}
 *   goes, except the latest of an address a member of the current scout
 *   year is attached to (PolicyAcknowledgementRepository::purgeOlderThan()) —
 *   the public year, resolved as every page resolves it (ScoutYearResolver),
 *   never `scout_years.is_current`, which every year carries as 1;
 * - then a version archived before the same date goes once nothing cites
 *   it: no acknowledgement, no module row ({@see \Core\Privacy\CitesPolicyVersions},
 *   the rental bookings), no magic link still waiting to open a session,
 *   and never the version archived last nor the one in force
 *   (PrivacyPolicyVersionRepository::deleteUncited()). When a module could
 *   not be asked, no version goes this pass.
 *
 * A pass that removed something writes one journal line with the two
 * counts (`core` / `privacy_policy_acknowledgements_purged`).
 *
 * A core task, seeded by `public/scheduler-bootstrap.php`; re-armed daily
 * through RecurringRun, whether the pass worked or threw.
 */
class PurgePolicyAcknowledgementsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'privacy_policy_acknowledgement_purge';
    public const REFERENCE = 'daily';

    private const INTERVAL_SECONDS = 86400;

    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            static function () use ($context, $pdo): void {
                $before = AppClock::now()->modify('-' . PrivacyPolicyService::RETENTION_YEARS . ' years');
                $currentYear = (new ScoutYearResolver(
                    new ScoutYearService($pdo),
                    $context->settings,
                    new MemberYearRepository($pdo)
                ))->getCurrentPublicYear();
                $acknowledgements = (new PolicyAcknowledgementRepository($pdo, $context->encryption))
                    ->purgeOlderThan($before, $currentYear['id']);

                $cited = $context->privacy()->citedPolicyVersions();
                $versions = $cited === null ? 0 : (new PrivacyPolicyVersionRepository($pdo))->deleteUncited(
                    $before,
                    [...$cited, ...self::inForce($context)]
                );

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
            },
            static function () use ($pdo): void {
                (new SchedulerService(new SchedulerRepository($pdo)))
                    ->rearmAfter('core', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
            }
        );
    }

    /**
     * The version in force as the pages last found it
     * (PrivacyPolicyService::IN_FORCE_SETTING), kept like a cited one: it
     * may be older than the version archived last when an earlier text
     * came back into force.
     *
     * @return list<string>
     */
    private static function inForce(TaskContext $context): array
    {
        $version = (string) $context->settings->get(PrivacyPolicyService::IN_FORCE_SETTING, null, '');

        return PrivacyPolicyVersion::isWellFormed($version) ? [$version] : [];
    }
}
