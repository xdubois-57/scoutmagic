<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Geo;

use Core\Geo\GeoPoint;
use Core\Geo\GeoPointStore;
use Modules\Covoiturage\Repository\CarpoolRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * « Did the answer get recorded? » against the REAL engine (#1701).
 *
 * `GeoPointStore::recordGeocoding()` returns whether it wrote, and it decides
 * from `rowCount()` — which is rows MATCHED on SQLite, where `GeoPointStoreTest`
 * runs, and rows CHANGED on MySQL and MariaDB, because this application does
 * not set `PDO::MYSQL_ATTR_FOUND_ROWS`. The two agree only because the queue
 * hands a task rows whose `geocoded_at` is empty, so a recorded answer always
 * changes something. That reasoning is asserted here rather than believed.
 *
 * The table is a real one — `carpools`, as the migration builds it — written
 * through the store with the connection `Core\Database\Connection` opens, via
 * `Tests\UsesProductionEngine`.
 */
#[Group('database')]
class GeoPointStoreOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private GeoPointStore $store;
    private int $id;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->store = new GeoPointStore($this->pdo, 'carpools');
        $this->id = (new CarpoolRepository($this->pdo))
            ->create('Rue des Grottes 12, Han-sur-Lesse', date('Y-m-d', strtotime('+10 days')), null, null, null);
        $this->pdo->exec("UPDATE carpools SET updated_at = '2026-01-01 00:00:00'");
    }

    public function testThisEngineReportsChangedRowsRatherThanMatchedOnes(): void
    {
        $update = $this->pdo->prepare('UPDATE carpools SET updated_at = ? WHERE id = ?');
        $update->execute(['2026-01-01 00:00:00', $this->id]);

        $this->assertSame(
            0,
            $update->rowCount(),
            'if this ever reports 1, FOUND_ROWS got turned on and the reasoning in GeoPointStore::recordGeocoding() changes with it.'
        );
    }

    public function testAFoundPointForAQueuedRowIsReportedAsRecorded(): void
    {
        $recorded = $this->store->recordGeocoding(
            $this->id,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        );

        $this->assertTrue($recorded);
    }

    public function testAnAnswerWithoutAPointForAQueuedRowIsStillReportedAsRecorded(): void
    {
        // « Unknown »: no coordinate changes, only the stamp does — and the
        // stamp going from empty to a date is a change on this engine too.
        $recorded = $this->store->recordGeocoding(
            $this->id,
            null,
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        );

        $this->assertTrue($recorded);
        $stamp = $this->pdo->query("SELECT geocoded_at FROM carpools WHERE id = {$this->id}")->fetchColumn();
        $this->assertSame('2026-09-24 10:00:00', $stamp);
    }

    public function testAnAnswerForARowChangedSinceItWasReadIsNotRecorded(): void
    {
        $this->store->forgetGeocoding($this->id);

        $recorded = $this->store->recordGeocoding(
            $this->id,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        );

        $this->assertFalse($recorded);
        $row = $this->pdo->query("SELECT latitude, geocoded_at FROM carpools WHERE id = {$this->id}")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['latitude']);
        $this->assertNull($row['geocoded_at']);
    }

    /**
     * Issue #1911 on the real engine: the `+ INTERVAL 1 SECOND` branch is
     * MySQL's own syntax, which the SQLite test cannot run.
     */
    public function testAWriteInTheSecondTheRowWasReadStillFencesTheAnswer(): void
    {
        $read = date('Y-m-d H:i:s');
        $this->pdo->exec("UPDATE carpools SET updated_at = '{$read}'");

        $this->store->forgetGeocoding($this->id);

        $this->assertFalse($this->store->recordGeocoding(
            $this->id,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            $read
        ));
        $moved = (string) $this->pdo->query("SELECT updated_at FROM carpools WHERE id = {$this->id}")->fetchColumn();
        $this->assertGreaterThan($read, $moved);
    }

    public function testAWriteAfterTheStoredSecondStampsItsOwnTime(): void
    {
        $this->store->copy($this->id, new GeoPoint(50.0, 4.0), false, new \DateTimeImmutable('2026-09-24 09:00:00'));

        $this->assertSame(
            '2026-09-24 09:00:00',
            $this->pdo->query("SELECT updated_at FROM carpools WHERE id = {$this->id}")->fetchColumn()
        );
    }

    public function testAHandPlacedRowIsNotRecordedEvenWithTheRightToken(): void
    {
        $this->pdo->exec("UPDATE carpools SET coordinates_are_manual = 1 WHERE id = {$this->id}");

        $this->assertFalse($this->store->recordGeocoding(
            $this->id,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        ));
    }

    /**
     * The limit of the reasoning above, stated so nobody mistakes it for a
     * bug: recording the very same answer a second time changes nothing, and
     * this engine says so. The queue never hands a task a row it has already
     * stamped, so a task cannot reach this case.
     */
    public function testRecordingTheSameAnswerTwiceReportsNothingTheSecondTime(): void
    {
        $at = new \DateTimeImmutable('2026-09-24 10:00');
        $point = new GeoPoint(50.44, 5.0);

        $this->assertTrue($this->store->recordGeocoding($this->id, $point, $at));
        $this->assertFalse($this->store->recordGeocoding($this->id, $point, $at));
    }
}
