<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\UsageStats\Privacy;

use Core\Privacy\RetentionUnit;
use Modules\UsageStats\Privacy\UsageStatsProcessingDeclarations;
use Modules\UsageStats\Retention;
use PHPUnit\Framework\TestCase;

/**
 * The usage counters name nobody (schema.sql): they are declared for the
 * register, with the retention the purge really applies, and have no data
 * provider (chantier #1672).
 */
final class UsageStatsDeclarationsTest extends TestCase
{
    public function testTheCountersAreDeclaredWithThePurgesOwnDurationAndNoDataProvider(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/usage_stats/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $declarations = new UsageStatsProcessingDeclarations();

        $this->assertSame(['declarations' => UsageStatsProcessingDeclarations::class], $manifest['privacy']);
        $this->assertSame('usage_stats', $declarations->moduleId());
        $retention = $declarations->processingDeclarations()[0]->retention;
        $this->assertTrue($retention->enforced);
        $this->assertSame([Retention::SCOUT_YEARS_KEPT, RetentionUnit::ScoutYears], [$retention->defaultAmount, $retention->unit]);
    }
}
