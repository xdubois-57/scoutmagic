<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Maintenance\Health\Security\HostInventory;
use Core\Maintenance\Health\Security\HostSecuritySnapshot;
use Core\Maintenance\Health\Security\HostSecurityStore;
use Core\Maintenance\Health\Security\ObservedComponent;
use Core\Maintenance\Health\Security\WebRuntimeFacts;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\System\CronExecutionFacts;

/**
 * The cron's side of the host security check (issue #1632): when a
 * measured version — PHP, OpenSSL or cURL of the site or of the cron, or
 * the database server — is not the one the last check compared, the check
 * runs within the hour instead of leaving « Pas à jour » on screen for a
 * week after the host updated.
 *
 * **Run by `public/cron.php`, right after the cron measured itself**
 * ({@see CronExecutionFacts::recordIfDue()} returns true at most every
 * ten minutes), so the comparison costs a visitor nothing: it reads three
 * settings and the snapshot, and asks the connection its server version.
 *
 * A component the last check could not measure and that is measured now
 * counts as changed — that is the deployment case the issue started from,
 * where the first check ran before any visit and any cron pass. A
 * component that went unmeasured since is not a change: the check's own
 * retry rule covers it.
 *
 * **It never queues a second chain**: {@see SchedulerService::expedite()}
 * seeds a dead chain, brings the queued row forward, and leaves a running
 * one alone. A row already due within the hour is left as it is, which is
 * also what keeps one change from being announced on every pass.
 */
final class HostSecurityVersionWatch
{
    /**
     * Compares and, when a version changed, brings the check forward and
     * journals why. Best effort: a diagnostic never fails a cron pass.
     *
     * @return string|null the reason journaled, null when nothing was brought forward
     */
    public static function afterCronProbe(\PDO $pdo, JournalService $journal, int $now): ?string
    {
        try {
            // A settings service of its own: the cron's was loaded before
            // this pass measured anything, and would answer the old facts.
            $settings = new SettingService(new SettingRepository($pdo));
            $snapshot = (new HostSecurityStore($settings))->latest();
            if ($snapshot === null) {
                // The first check is the seed's business.
                return null;
            }

            $changes = self::changes(
                $snapshot,
                HostInventory::collect(
                    WebRuntimeFacts::read($settings),
                    CronExecutionFacts::read($settings),
                    CheckHostSecurityHandler::serverAttribute($pdo, \PDO::ATTR_DRIVER_NAME),
                    CheckHostSecurityHandler::serverAttribute($pdo, \PDO::ATTR_SERVER_VERSION),
                    $now
                )
            );
            if ($changes === []) {
                return null;
            }

            $moved = (new SchedulerService(new SchedulerRepository($pdo)))->expedite(
                'core',
                CheckHostSecurityHandler::TASK_KEY,
                CheckHostSecurityHandler::REFERENCE,
                HostSecuritySnapshot::EARLY_RECHECK_SECONDS
            );
            if (!$moved) {
                return null;
            }

            $reason = implode(' ; ', $changes);
            CheckHostSecurityHandler::journalEarlyRerun(
                $journal,
                $reason,
                ['reason' => 'version_changed', 'changes' => $changes]
            );

            return $reason;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Every measured component whose version is not the one the snapshot
     * holds for its subject, worded for the journal: « version changée :
     * PHP du site 8.5.12 → 8.5.13 », « composant nouvellement mesuré : PHP
     * du site 8.5.13 ».
     *
     * @param list<ObservedComponent> $current
     * @return list<string>
     */
    public static function changes(HostSecuritySnapshot $snapshot, array $current): array
    {
        $changes = [];
        foreach ($current as $component) {
            if ($component->presence !== ObservedComponent::PRESENT || $component->version === null) {
                continue;
            }
            $before = $snapshot->find($component->subject)?->version;
            if ($before === $component->version) {
                continue;
            }
            $changes[] = $before === null
                ? 'composant nouvellement mesuré : ' . $component->label() . ' ' . $component->version
                : 'version changée : ' . $component->label() . ' ' . $before . ' → ' . $component->version;
        }

        return $changes;
    }
}
