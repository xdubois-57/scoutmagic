<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Api;

/**
 * A module that knows which events were copied from another site
 * (ARCHITECTURE.md §7.6). The calendar keeps no such mark: the data
 * migration module's correspondences are the only trace, and the one-off
 * cleanup of imported titles (Service\ImportedTitleCleanup, #2264) must
 * touch no other event.
 */
interface ImportedEventSourceInterface
{
    /**
     * @return list<int> ids of events, some of which may be gone since
     */
    public function importedEventIds(): array;
}
