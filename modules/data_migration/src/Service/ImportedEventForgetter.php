<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Service;

use Modules\Calendar\Api\EmptiedCalendarCleanupInterface;
use Modules\DataMigration\Importer\IcsCalendarImporter;
use Modules\DataMigration\Repository\ItemMappingRepository;

/**
 * Forgets that the events of an emptied calendar were imported (issue
 * #2112), so the same ICS address fills it again. Only those events'
 * correspondences: another calendar's stay, and so does that of an event
 * deleted alone, which an import must not bring back (specifications.md
 * §49.3).
 *
 * Whether the tables exist is asked when a calendar is emptied, as
 * Modules\Presences\Service\InstalledPresenceEventCleanup does: a module
 * switched off after the migration keeps its correspondences, and would
 * find the emptied events « déjà présents » once switched on again.
 */
final class ImportedEventForgetter implements EmptiedCalendarCleanupInterface
{
    /**
     * @param \Closure(): bool $isInstalled whether the module has ever been
     *        installed on this site, so its tables exist
     */
    public function __construct(
        private ItemMappingRepository $mappings,
        private \Closure $isInstalled
    ) {
    }

    public function forgetEmptiedEvents(array $eventIds): void
    {
        if (($this->isInstalled)()) {
            $this->mappings->forgetTargets(IcsCalendarImporter::TARGET_TYPE, array_map('strval', $eventIds));
        }
    }
}
