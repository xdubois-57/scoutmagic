<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Service;

use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Service\ImportedEventForgetter;
use PHPUnit\Framework\TestCase;

/** Issue #2112: which correspondences an emptied calendar takes with it. */
final class ImportedEventForgetterTest extends TestCase
{
    public function testOnlyTheEmptiedEventsAreForgotten(): void
    {
        $mappings = $this->createMock(ItemMappingRepository::class);
        $mappings->expects($this->once())->method('forgetTargets')->with('calendar_event', ['4', '7']);

        (new ImportedEventForgetter($mappings, static fn(): bool => true))->forgetEmptiedEvents([4, 7]);
    }

    public function testASiteThatNeverInstalledTheModuleHasNoTableToTouch(): void
    {
        $mappings = $this->createMock(ItemMappingRepository::class);
        $mappings->expects($this->never())->method('forgetTargets');

        (new ImportedEventForgetter($mappings, static fn(): bool => false))->forgetEmptiedEvents([4]);
    }
}
