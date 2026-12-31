<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Service;

use Modules\Calendar\Api\ImportedEventSourceInterface;
use Modules\DataMigration\Importer\IcsCalendarImporter;
use Modules\DataMigration\Repository\ItemMappingRepository;

/**
 * Tells the calendar which of its events the ICS import copied (#2264), from
 * the correspondences. Asked whether or not the module is enabled, as
 * ImportedEventForgetter is and for the same reason: a module switched off
 * after the migration keeps its tables.
 */
final class ImportedEventSource implements ImportedEventSourceInterface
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

    public function importedEventIds(): array
    {
        if (!($this->isInstalled)()) {
            return [];
        }

        $ids = $this->mappings->targetIds(
            IcsCalendarImporter::FORMAT,
            IcsCalendarImporter::KIND,
            IcsCalendarImporter::TARGET_TYPE
        );

        return array_map('intval', $ids);
    }
}
