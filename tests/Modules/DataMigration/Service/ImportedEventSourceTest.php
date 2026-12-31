<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Service;

use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Service\ImportedEventSource;
use PHPUnit\Framework\TestCase;

/** Which events the calendar may take for imported ones (#2264). */
final class ImportedEventSourceTest extends TestCase
{
    public function testTheEventsOfTheIcsImportAndNoOther(): void
    {
        $mappings = $this->createMock(ItemMappingRepository::class);
        $mappings->expects($this->once())->method('targetIds')
            ->with('ics', 'event', 'calendar_event')->willReturn(['4', '7']);

        $this->assertSame([4, 7], (new ImportedEventSource($mappings, static fn(): bool => true))->importedEventIds());
    }

    public function testASiteThatNeverInstalledTheModuleHasNoTableToRead(): void
    {
        $mappings = $this->createMock(ItemMappingRepository::class);
        $mappings->expects($this->never())->method('targetIds');

        $this->assertSame([], (new ImportedEventSource($mappings, static fn(): bool => false))->importedEventIds());
    }
}
