<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\AbandonedMigration;
use PHPUnit\Framework\TestCase;

/**
 * The banner's record keeps a capped list of statements (#1492); the count it
 * shows must still be the real one.
 */
final class AbandonedMigrationTest extends TestCase
{
    public function testACappedListStillReportsTheRealTotal(): void
    {
        $record = new AbandonedMigration('2026-01-01 00:00:00', ['A', 'B'], 320);

        $this->assertSame(320, $record->failureCount());
        $this->assertTrue($record->isTruncated());

        $back = AbandonedMigration::fromJson((string) json_encode($record->toArray()));
        $this->assertNotNull($back);
        $this->assertSame(['A', 'B'], $back->failedStatements);
        $this->assertSame(320, $back->failureCount());
        $this->assertTrue($back->isTruncated());
    }

    public function testACompleteListIsNotTruncated(): void
    {
        $record = new AbandonedMigration('2026-01-01 00:00:00', ['A', 'B']);

        $this->assertSame(2, $record->failureCount());
        $this->assertFalse($record->isTruncated());
    }

    /**
     * A row written before the total was recorded has no `total_failures`;
     * its list was never capped, so its length is the count.
     */
    public function testARowWithoutATotalFallsBackToTheListLength(): void
    {
        $record = AbandonedMigration::fromJson(
            '{"at":"2026-01-01 00:00:00","failed_statements":["A","B","C"]}'
        );

        $this->assertNotNull($record);
        $this->assertSame(3, $record->failureCount());
        $this->assertFalse($record->isTruncated());
    }

    public function testATotalSmallerThanTheListNeverHidesStatements(): void
    {
        $record = new AbandonedMigration('2026-01-01 00:00:00', ['A', 'B', 'C'], 1);

        $this->assertSame(3, $record->failureCount());
    }
}
