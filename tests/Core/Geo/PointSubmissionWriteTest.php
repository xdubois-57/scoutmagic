<?php

declare(strict_types=1);

namespace Tests\Core\Geo;

use Core\Geo\GeoPoint;
use Core\Geo\GeoPointStore;
use Core\Geo\PointSubmission;
use PHPUnit\Framework\TestCase;

/**
 * PointSubmission::writeTo(): the store call each answer of the form means
 * — the carpool's rules, shared with the calendar's events since #1894.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class PointSubmissionWriteTest extends TestCase
{
    private const ADDRESS = 'Rue des Grottes 12, Han';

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
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pins WHERE id = ?');
        $stmt->execute([1]);
        /** @var array<string, mixed> $row */
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row;
    }

    /**
     * @param array<string, string> $input
     */
    private function write(array $input): void
    {
        PointSubmission::fromInput($input, self::ADDRESS)
            ->writeTo($this->store, 1, new \DateTimeImmutable('2026-12-20 10:00'));
    }

    public function testAHumansPointLocksTheRow(): void
    {
        $this->write(['latitude' => '50.1', 'longitude' => '5.2', 'point_manual' => '1']);

        $this->assertSame(1, (int) $this->row()['coordinates_are_manual']);
        $this->assertEqualsWithDelta(50.1, (float) $this->row()['latitude'], 0.000001);
    }

    public function testAnAutomaticPinIsRecordedAsTheTaskWouldAndLocksNothing(): void
    {
        $this->write([
            'latitude' => '50.1', 'longitude' => '5.2',
            'point_automatic' => '1', 'point_address' => self::ADDRESS,
        ]);

        $this->assertSame(0, (int) $this->row()['coordinates_are_manual']);
        $this->assertSame('2026-12-20 10:00:00', $this->row()['geocoded_at']);
    }

    public function testAnAutomaticPinNeverOverwritesAHumansPoint(): void
    {
        $this->store->setManual(1, new GeoPoint(49.0, 4.0), new \DateTimeImmutable());

        $this->write([
            'latitude' => '50.1', 'longitude' => '5.2',
            'point_automatic' => '1', 'point_address' => self::ADDRESS,
        ]);

        $this->assertEqualsWithDelta(49.0, (float) $this->row()['latitude'], 0.000001);
    }

    public function testResetLiftsTheLockAndLeavesTheAddressToTheTask(): void
    {
        $this->store->setManual(1, new GeoPoint(49.0, 4.0), new \DateTimeImmutable());

        $this->write(['latitude' => '', 'longitude' => '', 'point_reset' => '1']);

        $this->assertSame(0, (int) $this->row()['coordinates_are_manual']);
        $this->assertNull($this->row()['latitude']);
        $this->assertNull($this->row()['geocoded_at'], 'unstamped: the geocoding task looks the address up');
    }

    public function testNoPointAtAllWritesNothing(): void
    {
        $this->write(['latitude' => '', 'longitude' => '', 'point_automatic' => '1']);

        $this->assertSame(0, (int) $this->row()['coordinates_are_manual']);
        $this->assertNull($this->row()['geocoded_at']);
    }
}
