<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Camps\Repository;

use Core\Database\MigrationRunner;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Core\Security\EncryptionService;
use Modules\Camps\Repository\CampsPrivacyRepository;
use Modules\Camps\Repository\PlaceRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * A camp place's name is encrypted, and an upgraded installation's clear
 * names are carried over and emptied — on the engine production runs, over
 * the schema the real migration builds.
 *
 * `camp_places.name` was `NOT NULL` without a default, and MySQL's strict
 * mode refuses an INSERT that leaves such a column out: the migration must
 * relax it, which is why schema.sql still declares it, nullable.
 */
#[Group('database')]
final class PlaceNameCarryOverOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private PlaceRepository $places;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        self::resetCarryOver();
        $this->places = new PlaceRepository($this->pdo, $this->encryption);
    }

    protected function tearDown(): void
    {
        // The schema is shared by the class's tests: a test that stopped
        // half-way through rebuilding the table must not break the next.
        if (isset($this->pdo) && $this->nullability('name_encrypted') === null) {
            $this->migrate();
        }
        self::resetCarryOver();
    }

    public function testTheMigratedSchemaStoresNoClearNameAndStillSearchesAndSortsIt(): void
    {
        $this->assertSame('YES', $this->nullability('name'));

        $second = $this->places->create('Ferme Zéphyrin', null, '1640', 'Rhode', null, null);
        $first = $this->places->create('ancien moulin', null, '1640', 'Rhode', null, null);

        $this->assertSame([$first, $second], array_map(static fn($p): int => $p->id, $this->places->findAllVisible()));
        $this->assertSame([$second], array_map(static fn($p): int => $p->id, $this->places->search('zephyrin')));
        $this->assertNothingReadable($second, 'Zéphyrin');
    }

    /**
     * The release before: `name` NOT NULL and no encrypted column. The
     * migration relaxes `name` and adds `name_encrypted`; a new place is
     * accepted; the first read carries every old name over, `updated_at`
     * left alone; the RGPD copy names the place from either column.
     */
    public function testAnUpgradedDatabaseIsMigratedThenCarriedOver(): void
    {
        $this->pdo->exec('ALTER TABLE camp_places DROP COLUMN name_encrypted');
        $this->pdo->exec('ALTER TABLE camp_places MODIFY COLUMN name VARCHAR(150) NOT NULL');
        $this->pdo->exec(
            "INSERT INTO camp_places (name, created_at, updated_at)
             VALUES ('Ferme Ancienne', '2020-01-01 00:00:00', '2020-01-01 00:00:00')"
        );
        $old = (int) $this->pdo->lastInsertId();
        // A member long gone from the roster: the stay keeps the id.
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->pdo->prepare(
                "INSERT INTO camp_camps (place_id, start_date, end_date, status, booked_by_member_id)
                 VALUES (?, '2020-07-01', '2020-07-15', 'confirmed', 7)"
            )->execute([$old]);
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $result = $this->migrate();
        $this->assertSame([], $result->warnings);
        $this->assertSame('YES', $this->nullability('name'));

        // Read before any carry-over: the RGPD copy finds the clear name.
        (new \ReflectionProperty(PlaceRepository::class, 'clearNamesCarriedOver'))->setValue(null, true);
        $this->assertSame(
            ['Ferme Ancienne'],
            array_column((new CampsPrivacyRepository($this->pdo, $this->encryption))->bookingsOf([7]), 'place')
        );
        self::resetCarryOver();

        $new = $this->places->create('Nouvelle prairie', null, null, null, null, null);

        $this->assertSame('Ferme Ancienne', $this->places->findById($old)?->name);
        $this->assertSame('Nouvelle prairie', $this->places->findById($new)?->name);
        $row = $this->row($old);
        $this->assertNull($row['name'], 'the clear name is still on disk');
        $this->assertSame('2020-01-01 00:00:00', $row['updated_at']);
        $this->assertNothingReadable($old, 'Ancienne');
        $this->assertNull($this->row($new)['name']);
        $this->assertSame(
            ['Ferme Ancienne'],
            array_column((new CampsPrivacyRepository($this->pdo, $this->encryption))->bookingsOf([7]), 'place')
        );

        $this->assertSame([], $this->migrate()->executedStatements, 'a second migration still had work');
    }

    /**
     * A save after the carry-over is never reverted by a stale clear name,
     * which the save itself empties.
     */
    public function testASaveIsNeverRevertedByTheCarryOver(): void
    {
        $id = $this->places->create('Le pré', null, null, null, null, null);
        $this->pdo->prepare('UPDATE camp_places SET name = ? WHERE id = ?')->execute(['Ancien nom', $id]);
        $this->places->update($id, 'Nouveau nom', null, null, null, null, null);
        self::resetCarryOver();

        $this->assertSame('Nouveau nom', $this->places->findById($id)?->name);
        $this->assertNull($this->row($id)['name']);
    }

    /**
     * The flag lives in the process, so every request makes a pass: once
     * the names are done it is one SELECT, and no UPDATE — an UPDATE over
     * the whole table would lock every place on every request. A stale
     * clear name still goes, by its id.
     */
    public function testAPassWithNothingLeftToDoWritesNothing(): void
    {
        $id = $this->places->create('Le pré', null, null, null, null, null);
        $this->places->findAllVisible();
        self::resetCarryOver();

        $before = $this->updatesRun();
        $this->places->findAllVisible();
        $this->assertSame(0, $this->updatesRun() - $before, 'a pass with nothing to do ran an UPDATE');

        $this->pdo->prepare('UPDATE camp_places SET name = ? WHERE id = ?')->execute(['Ancien nom', $id]);
        self::resetCarryOver();
        $this->assertSame('Le pré', $this->places->findById($id)?->name);
        $this->assertNull($this->row($id)['name'], 'a stale clear name stayed on disk');
    }

    /** UPDATE statements this session has run (MySQL and MariaDB alike). */
    private function updatesRun(): int
    {
        $row = $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_update'")->fetch(\PDO::FETCH_NUM);

        return (int) ($row[1] ?? 0);
    }

    private function migrate(): \Core\Database\MigrationResult
    {
        $connection = $this->productionEngineSchemaConnection();

        return (new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser()
        ))->migrate([dirname(__DIR__, 4) . '/modules/camps/schema.sql']);
    }

    private function nullability(string $column): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT is_nullable FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $stmt->execute(['camp_places', $column]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM camp_places WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    private function assertNothingReadable(int $id, string $needle): void
    {
        foreach ($this->row($id) as $column => $value) {
            $this->assertStringNotContainsStringIgnoringCase($needle, (string) $value, $column);
        }
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(PlaceRepository::class, 'clearAddressesCarriedOver'))->setValue(null, false);
        (new \ReflectionProperty(PlaceRepository::class, 'legacyAddressColumnPresent'))->setValue(null, null);
        (new \ReflectionProperty(PlaceRepository::class, 'clearNamesCarriedOver'))->setValue(null, false);
    }
}
