<?php

declare(strict_types=1);

namespace Tests\Core\Geo;

use Core\Geo\GeoPoint;
use Core\Geo\GeoPointStore;
use PHPUnit\Framework\TestCase;

/**
 * The manual lock, against a table of its own — the store knows nothing of
 * camps or carpools, only the four columns every table that carries a point
 * declares.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GeoPointStoreTest extends TestCase
{
    private \PDO $pdo;
    private GeoPointStore $store;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE pins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            latitude REAL NULL,
            longitude REAL NULL,
            coordinates_are_manual INTEGER NOT NULL DEFAULT 0,
            geocoded_at TEXT NULL,
            geocoding_revision INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->pdo->exec('INSERT INTO pins (id) VALUES (1)');
        $this->store = new GeoPointStore($this->pdo, 'pins');
    }

    /**
     * @return array{latitude: mixed, longitude: mixed, coordinates_are_manual: mixed, geocoded_at: mixed}
     */
    private function row(): array
    {
        /** @var array{latitude: mixed, longitude: mixed, coordinates_are_manual: mixed, geocoded_at: mixed} $row */
        $row = $this->pdo->query('SELECT * FROM pins WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);

        return $row;
    }

    public function testAFoundPointIsRecordedAndStamped(): void
    {
        $this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-09-24 10:00'));

        $this->assertEqualsWithDelta(50.44, (float) $this->row()['latitude'], 0.000001);
        $this->assertSame('2026-09-24 10:00:00', $this->row()['geocoded_at']);
    }

    /**
     * Issue #1701: the answer to a lookup that was in flight while the row
     * changed belongs to an address the row no longer has.
     */
    public function testAnAnswerForARowChangedSinceItWasReadIsNotRecorded(): void
    {
        $this->pdo->exec("UPDATE pins SET updated_at = '2026-01-01 00:00:00' WHERE id = 1");

        // The task read the row here; the address is then changed, which
        // puts the row back in the queue.
        $this->store->forgetGeocoding(1);
        $recorded = $this->store->recordGeocoding(
            1,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        );

        $this->assertFalse($recorded);
        $this->assertNull($this->row()['latitude']);
        // Not stamped either: the row stays in the queue, and the next pass
        // looks up the address it holds now.
        $this->assertNull($this->row()['geocoded_at']);
    }

    public function testAnAnswerForAnUnchangedRowIsRecorded(): void
    {
        $this->pdo->exec("UPDATE pins SET updated_at = '2026-01-01 00:00:00' WHERE id = 1");

        $recorded = $this->store->recordGeocoding(
            1,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        );

        $this->assertTrue($recorded);
        $this->assertSame('2026-09-24 10:00:00', $this->row()['geocoded_at']);
    }

    /**
     * Every write that changes what a row means moves `updated_at`, so the
     * fence does not depend on a caller remembering to move it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('writesThatInvalidateAnInFlightLookup')]
    public function testEveryWriteThatChangesTheRowFencesAnInFlightAnswer(\Closure $write): void
    {
        $this->pdo->exec("UPDATE pins SET updated_at = '2026-01-01 00:00:00' WHERE id = 1");

        $write($this->store);

        $this->assertFalse($this->store->recordGeocoding(
            1,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00'
        ));
    }

    /** @return array<string, array{\Closure}> */
    public static function writesThatInvalidateAnInFlightLookup(): array
    {
        $at = new \DateTimeImmutable('2026-09-24 09:00');

        return [
            'the address changed' => [static fn(GeoPointStore $s) => $s->forgetGeocoding(1)],
            'a point reset to the address' => [static fn(GeoPointStore $s) => $s->release(1, null, $at)],
            'a point placed by hand' => [static fn(GeoPointStore $s) => $s->setManual(1, new GeoPoint(50.0, 4.0), $at)],
            'a point copied over' => [static fn(GeoPointStore $s) => $s->copy(1, new GeoPoint(50.0, 4.0), false, $at)],
        ];
    }

    /**
     * Issue #1911: `updated_at` is to the second and the modules' own saves
     * set it to the clock, so a save in the second the task read the row in
     * leaves the very value the task holds. The revision is what moves.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('writesThatInvalidateAnInFlightLookup')]
    public function testAWriteInTheSecondTheRowWasReadStillFencesTheAnswer(\Closure $write): void
    {
        $read = date('Y-m-d H:i:s');
        $this->pdo->exec("UPDATE pins SET updated_at = '{$read}' WHERE id = 1");
        $revision = $this->revision();

        $write($this->store);
        // The module's own save then writes the clock again: the very value the task read.
        $this->pdo->exec("UPDATE pins SET updated_at = '{$read}' WHERE id = 1");

        $this->assertFalse($this->store->recordGeocoding(
            1,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            $read,
            $revision
        ));
        $this->assertNotSame(50.44, (float) $this->row()['latitude']);
    }

    public function testTheRevisionOnlyMovesWithTheWritesThatChangeTheRow(): void
    {
        $before = $this->revision();

        $this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-09-24 10:00'));
        $this->pdo->exec("UPDATE pins SET updated_at = '2026-10-01 00:00:00' WHERE id = 1");
        $this->assertSame($before, $this->revision(), 'recording an answer, or a module save, does not move it');

        $this->store->forgetGeocoding(1);
        $this->assertSame($before + 1, $this->revision());
    }

    public function testAnAnswerForAnUnmovedRevisionIsRecorded(): void
    {
        $this->pdo->exec("UPDATE pins SET updated_at = '2026-01-01 00:00:00' WHERE id = 1");

        $this->assertTrue($this->store->recordGeocoding(
            1,
            new GeoPoint(50.44, 5.0),
            new \DateTimeImmutable('2026-09-24 10:00'),
            '2026-01-01 00:00:00',
            $this->revision()
        ));
    }

    public function testTheModificationTimeIsNeverPushedAhead(): void
    {
        $this->pdo->exec("UPDATE pins SET updated_at = '2026-01-01 00:00:00' WHERE id = 1");

        $this->store->copy(1, new GeoPoint(50.0, 4.0), false, new \DateTimeImmutable('2026-01-01 00:00:00'));

        $this->assertSame(
            '2026-01-01 00:00:00',
            $this->pdo->query('SELECT updated_at FROM pins WHERE id = 1')->fetchColumn(),
            'merging two places and the ICS feeds read updated_at as a time'
        );
    }

    private function revision(): int
    {
        return (int) $this->pdo->query('SELECT geocoding_revision FROM pins WHERE id = 1')->fetchColumn();
    }

    public function testARowPlacedByHandDuringTheLookupIsNotOverwrittenEvenWithoutAFence(): void
    {
        $this->store->setManual(1, new GeoPoint(50.0, 4.0), new \DateTimeImmutable('2026-09-24 09:00'));

        $this->assertFalse($this->store->recordGeocoding(1, new GeoPoint(51.0, 5.0), new \DateTimeImmutable('2026-09-24 10:00')));
        $this->assertEqualsWithDelta(50.0, (float) $this->row()['latitude'], 0.000001);
    }

    public function testAFormSavingTheFoundPointDoesNotNeedTheFence(): void
    {
        // The form is the one writing the row: no `updated_at` to hand back.
        $this->assertTrue($this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-09-24 10:00')));
    }

    public function testAFailedLookupIsStampedWithoutErasingAnExistingPoint(): void
    {
        $this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-09-01'));

        $this->store->recordGeocoding(1, null, new \DateTimeImmutable('2026-09-24 10:00'));

        // Stamped: without it the row is retried on every run for ever
        // and blocks the one-at-a-time queue behind it.
        $this->assertSame('2026-09-24 10:00:00', $this->row()['geocoded_at']);
        // And no answer is not an answer of « nowhere ».
        $this->assertEqualsWithDelta(50.44, (float) $this->row()['latitude'], 0.000001);
        $this->assertEqualsWithDelta(5.0, (float) $this->row()['longitude'], 0.000001);
    }

    public function testForgettingDropsTheAutomaticPointFoundForTheOldAddress(): void
    {
        $this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-09-01'));

        $this->store->forgetGeocoding(1);
        // The new address means nothing to the gazetteer.
        $this->store->recordGeocoding(1, null, new \DateTimeImmutable('2026-09-24 10:00'));

        // No pin left at a place the row no longer describes.
        $this->assertNull($this->row()['latitude']);
        $this->assertNull($this->row()['longitude']);
        $this->assertSame('2026-09-24 10:00:00', $this->row()['geocoded_at']);
    }

    public function testForgettingKeepsAManualPoint(): void
    {
        $this->store->setManual(1, new GeoPoint(50.7, 4.6), new \DateTimeImmutable());

        $this->store->forgetGeocoding(1);

        $this->assertEqualsWithDelta(50.7, (float) $this->row()['latitude'], 0.000001);
    }

    public function testAManualPointIsNeverOverwrittenByGeocoding(): void
    {
        $this->store->setManual(1, new GeoPoint(50.720100, 4.641200), new \DateTimeImmutable());

        $this->store->recordGeocoding(1, new GeoPoint(0.0, 0.0), new \DateTimeImmutable());

        $this->assertEqualsWithDelta(50.7201, (float) $this->row()['latitude'], 0.000001);
        $this->assertSame(1, (int) $this->row()['coordinates_are_manual']);
        $this->assertNull($this->row()['geocoded_at']);
    }

    public function testForgettingDoesNotRequeueAManualPoint(): void
    {
        $this->store->recordGeocoding(1, null, new \DateTimeImmutable('2026-09-01'));
        $this->store->setManual(1, new GeoPoint(50.7, 4.6), new \DateTimeImmutable());

        $this->store->forgetGeocoding(1);

        $this->assertSame('2026-09-01 00:00:00', $this->row()['geocoded_at']);
    }

    public function testRemovingAPointByHandStillLocksTheRow(): void
    {
        // Somebody who removed a wrong pin said « no point here »; the next
        // run must not put the wrong one back.
        $this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable());
        $this->store->setManual(1, null, new \DateTimeImmutable());

        $this->assertNull($this->row()['latitude']);
        $this->assertSame(1, (int) $this->row()['coordinates_are_manual']);
    }

    /** « Réinitialiser » with the address's point (#1678): unlocked, stamped, the point written. */
    public function testReleasingWithAFoundPointUnlocksAndStampsTheRow(): void
    {
        $this->store->setManual(1, new GeoPoint(50.7, 4.6), new \DateTimeImmutable());

        $this->store->release(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-12-06 10:00'));

        $this->assertSame(0, (int) $this->row()['coordinates_are_manual']);
        $this->assertEqualsWithDelta(50.44, (float) $this->row()['latitude'], 0.000001);
        $this->assertSame('2026-12-06 10:00:00', $this->row()['geocoded_at']);

        $this->store->recordGeocoding(1, new GeoPoint(50.5, 5.1), new \DateTimeImmutable('2026-12-07'));
        $this->assertEqualsWithDelta(50.5, (float) $this->row()['latitude'], 0.000001, 'automatic again');
    }

    /** « Réinitialiser » without a point: unlocked, emptied, back in the geocoding queue. */
    public function testReleasingWithoutAPointPutsTheRowBackInTheQueue(): void
    {
        $this->store->recordGeocoding(1, new GeoPoint(50.44, 5.0), new \DateTimeImmutable('2026-09-01'));
        $this->store->setManual(1, new GeoPoint(50.7, 4.6), new \DateTimeImmutable());

        $this->store->release(1, null, new \DateTimeImmutable('2026-12-06 10:00'));

        $this->assertSame(0, (int) $this->row()['coordinates_are_manual']);
        $this->assertNull($this->row()['latitude']);
        $this->assertNull($this->row()['longitude']);
        $this->assertNull($this->row()['geocoded_at'], 'not tried: the task looks the address up');
    }

    public function testCopyingAnAutomaticPointNeverUnlocksAManualRow(): void
    {
        $this->store->setManual(1, null, new \DateTimeImmutable());

        $this->store->copy(1, new GeoPoint(50.1, 4.1), false, new \DateTimeImmutable());

        $this->assertSame(1, (int) $this->row()['coordinates_are_manual']);
        $this->assertEqualsWithDelta(50.1, (float) $this->row()['latitude'], 0.000001);
    }

    public function testCopyingAManualPointLocksTheRow(): void
    {
        $this->store->copy(1, new GeoPoint(50.1, 4.1), true, new \DateTimeImmutable());

        $this->assertSame(1, (int) $this->row()['coordinates_are_manual']);
    }

    public function testATableNameIsCheckedBeforeItReachesAStatement(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new GeoPointStore($this->pdo, 'pins; DROP TABLE pins');
    }

    /**
     * The one-off reprise of issue #1491: a row stamped without a point may
     * have been an outage rather than an unknown address, and goes back in
     * the queue — but a found point, a manual row and a row never tried are
     * left exactly as they are. Run twice, it changes nothing more.
     */
    public function testRequeuePointlessPutsBackOnlyAutomaticRowsStampedWithoutAPoint(): void
    {
        $this->pdo->exec("INSERT INTO pins (id) VALUES (2), (3), (4)");
        $at = new \DateTimeImmutable('2026-11-20 10:00');
        $this->store->recordGeocoding(1, null, $at);                       // stamped, no point: requeued
        $this->store->recordGeocoding(2, new GeoPoint(50.44, 5.0), $at);   // found: kept
        $this->store->setManual(3, null, $at);                             // a human's « no point »: kept
        $this->pdo->exec("UPDATE pins SET geocoded_at = '2026-11-20 10:00:00' WHERE id = 3");
        // 4: never tried, stays pending.

        $this->store->requeuePointless();
        $this->store->requeuePointless();

        $rows = $this->pdo->query('SELECT id, latitude, geocoded_at FROM pins ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNull($rows[0]['geocoded_at']);
        $this->assertSame('2026-11-20 10:00:00', $rows[1]['geocoded_at']);
        $this->assertEqualsWithDelta(50.44, (float) $rows[1]['latitude'], 0.000001);
        $this->assertSame('2026-11-20 10:00:00', $rows[2]['geocoded_at']);
        $this->assertNull($rows[3]['geocoded_at']);
    }
}
