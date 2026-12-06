<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Camps\Repository;

use Core\Security\EncryptionService;
use Modules\Camps\Repository\PlaceRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * A camp place's street address is encrypted, and an upgraded
 * installation's plaintext column is carried over and emptied — on the
 * engine production runs, over the schema the real migration builds.
 *
 * The migrated schema no longer has `camp_places.address`; an installation
 * upgraded from the release before still does, because MigrationRunner
 * never drops a column. So each test that needs it adds it, as the
 * upgraded database has it, and removes it afterwards.
 */
#[Group('database')]
final class PlaceAddressCarryOverOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private PlaceRepository $places;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        self::resetCarryOver();
        $this->places = new PlaceRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
    }

    protected function tearDown(): void
    {
        // A test skipped for want of a server never assigned the connection.
        if (isset($this->pdo) && $this->hasLegacyColumn()) {
            $this->pdo->exec('ALTER TABLE camp_places DROP COLUMN address');
        }
        self::resetCarryOver();
    }

    public function testTheMigratedSchemaStoresNoClearStreetAndStillSearchesIt(): void
    {
        $this->assertFalse($this->hasLegacyColumn(), 'the migrated schema still declares the plaintext column');

        $id = $this->places->create('Le pré', 'Chaussée de Waterloo 12', '1640', 'Rhode', null, null);

        $this->assertSame('Chaussée de Waterloo 12', $this->places->findById($id)?->address);
        $this->assertSame([$id], array_map(static fn($p): int => $p->id, $this->places->search('chaussee de waterloo')));
        $this->assertNothingReadable($id, 'Waterloo');
    }

    public function testAClearAddressIsCarriedOverWithoutMovingUpdatedAt(): void
    {
        $this->addLegacyColumn();
        $id = $this->legacyPlace('Rue du Tronquoy 4');

        $this->assertSame('Rue du Tronquoy 4', $this->places->findById($id)?->address);

        $row = $this->row($id);
        $this->assertNull($row['address'], 'the clear address is still on disk');
        $this->assertNotNull($row['address_encrypted']);
        $this->assertSame('2020-01-01 00:00:00', $row['updated_at']);
        $this->assertNothingReadable($id, 'Tronquoy');
    }

    /**
     * Interrupted after one row and run again: the row already carried is
     * left as it is, the other is carried, and a third pass changes nothing.
     */
    public function testTheCarryOverCanBeInterruptedAndRunAgain(): void
    {
        $this->addLegacyColumn();
        $first = $this->legacyPlace('Rue du Moulin 1');
        $second = $this->legacyPlace('Rue du Moulin 2');

        // What a pass that stopped after the first row leaves behind.
        $this->places->findById($first);
        $this->pdo->prepare('UPDATE camp_places SET address = ?, address_encrypted = NULL WHERE id = ?')
            ->execute(['Rue du Moulin 2', $second]);
        $carried = $this->row($first)['address_encrypted'];

        self::resetCarryOver();
        $this->places->findMappable();
        $afterSecondPass = [$this->row($first), $this->row($second)];

        self::resetCarryOver();
        $this->places->findMappable();

        $this->assertSame($carried, $afterSecondPass[0]['address_encrypted']);
        $this->assertEquals($afterSecondPass, [$this->row($first), $this->row($second)]);
        $this->assertSame('Rue du Moulin 2', $this->places->findById($second)?->address);
        $this->assertNull($afterSecondPass[1]['address']);
    }

    /**
     * A row a save has already written is never the carry-over's business,
     * and a save that CLEARS the address empties the old column in the same
     * statement, so a later pass has nothing to restore.
     */
    public function testASaveIsNeverRevertedByTheCarryOver(): void
    {
        $this->addLegacyColumn();
        $written = $this->legacyPlace('Ancienne adresse 1');
        $cleared = $this->legacyPlace('Ancienne adresse 2');
        $this->places->findById($written);

        // A stale clear value left beside each, as a crashed writer could.
        $this->pdo->prepare('UPDATE camp_places SET address = ? WHERE id = ?')->execute(['Ancienne adresse 1', $written]);
        $this->pdo->prepare('UPDATE camp_places SET address = ? WHERE id = ?')->execute(['Ancienne adresse 2', $cleared]);
        $this->places->update($cleared, 'Le pré', null, null, null, null, null);
        self::resetCarryOver();

        $this->assertSame('Ancienne adresse 1', $this->places->findById($written)?->address);
        $this->assertNull($this->row($written)['address'], 'a stale clear value stayed on disk');
        $this->assertNull($this->places->findById($cleared)?->address);
        $this->assertNull($this->row($cleared)['address']);
        $this->assertNull($this->row($cleared)['address_encrypted']);
    }

    public function testAWriteWithoutThePlaintextColumnLatchesItsAbsence(): void
    {
        $id = $this->places->create('Le pré', null, null, null, null, null);

        $this->places->update($id, 'Le pré', 'Rue Neuve 5', null, null, null, null);

        $this->assertSame('Rue Neuve 5', $this->places->findById($id)?->address);
        $this->assertFalse(
            (new \ReflectionProperty(PlaceRepository::class, 'legacyAddressColumnPresent'))->getValue()
        );
    }

    private function legacyPlace(string $address): int
    {
        $id = $this->places->create('Le pré', null, '5340', 'Mozet', null, null);
        $this->pdo->prepare('UPDATE camp_places SET address = ?, updated_at = ? WHERE id = ?')
            ->execute([$address, '2020-01-01 00:00:00', $id]);

        return $id;
    }

    private function addLegacyColumn(): void
    {
        $this->pdo->exec('ALTER TABLE camp_places ADD COLUMN address VARCHAR(255) NULL');
    }

    private function hasLegacyColumn(): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $stmt->execute(['camp_places', 'address']);

        return (int) $stmt->fetchColumn() > 0;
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
    }
}
