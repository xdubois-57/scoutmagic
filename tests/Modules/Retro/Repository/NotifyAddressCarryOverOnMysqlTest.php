<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Retro\Repository;

use Core\Security\EncryptionService;
use Modules\Retro\Repository\BoardRepository;
use Modules\Retro\Repository\NotifyAddressCarryOver;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The closing address of a retrospective is encrypted, and an upgraded
 * installation's plaintext column is carried over and emptied — on the
 * engine production runs, over the schema the real migration builds.
 *
 * The migrated schema no longer has `retro_boards.close_notify_email`;
 * an installation upgraded from the release before still does, because
 * MigrationRunner never drops a column. So each test that needs it adds
 * it, as the upgraded database has it, and removes it afterwards.
 */
#[Group('database')]
final class NotifyAddressCarryOverOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private BoardRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        self::resetCarryOver();
        $this->repository = new BoardRepository($this->pdo, $this->encryption);
    }

    protected function tearDown(): void
    {
        // A test skipped for want of a server never assigned the connection.
        if (isset($this->pdo) && $this->hasLegacyColumn()) {
            $this->pdo->exec('ALTER TABLE retro_boards DROP COLUMN close_notify_email');
        }
        self::resetCarryOver();
    }

    public function testTheMigratedSchemaHasNoPlaintextColumnAndStoresNoClearAddress(): void
    {
        $this->assertFalse($this->hasLegacyColumn(), 'the migrated schema still declares the plaintext column');

        $id = $this->createBoard('chef@example.org');

        $this->assertSame('chef@example.org', $this->repository->findById($id)?->closeNotifyEmail);
        $this->assertNothingReadable($id, 'chef@example.org');
    }

    public function testAClearValueIsCarriedOverAndEmptied(): void
    {
        $this->addLegacyColumn();
        $id = $this->legacyBoard('Chef@Example.org');

        $this->assertSame('Chef@Example.org', $this->repository->findById($id)?->closeNotifyEmail);

        $row = $this->row($id);
        $this->assertNull($row['close_notify_email'], 'the clear address is still on disk');
        $this->assertSame(
            $this->encryption->blindIndex('chef@example.org', NotifyAddressCarryOver::BLIND_INDEX_PURPOSE),
            $row['close_notify_email_blind_index']
        );
        $this->assertNothingReadable($id, 'example.org');
    }

    /**
     * Interrupted after one row and run again: the row already carried is
     * left as it is (same ciphertext), the other is carried, and a third
     * pass changes nothing.
     */
    public function testTheCarryOverCanBeInterruptedAndRunAgain(): void
    {
        $this->addLegacyColumn();
        $first = $this->legacyBoard('premier@example.org');
        $second = $this->legacyBoard('second@example.org');

        // What a pass that stopped after the first row leaves behind.
        [$encrypted, $index] = (new NotifyAddressCarryOver($this->pdo, $this->encryption))->seal('premier@example.org');
        $this->pdo->prepare(
            'UPDATE retro_boards SET close_notify_email_encrypted = ?, close_notify_email_blind_index = ?,
                    close_notify_email = NULL WHERE id = ?'
        )->execute([$encrypted, $index, $first]);

        $this->repository->findOpen();
        $afterSecondPass = [$this->row($first), $this->row($second)];

        self::resetCarryOver();
        $this->repository->findOpen();

        $this->assertSame($encrypted, $afterSecondPass[0]['close_notify_email_encrypted']);
        $this->assertEquals($afterSecondPass, [$this->row($first), $this->row($second)]);
        $this->assertSame('second@example.org', $this->repository->findById($second)?->closeNotifyEmail);
        $this->assertNull($afterSecondPass[1]['close_notify_email']);
    }

    /**
     * A row a save has already written is never the carry-over's business,
     * whatever the old column still says — and a save that CLEARS the
     * address empties the old column in the same statement, so a later
     * pass has nothing to restore.
     */
    public function testASaveIsNeverRevertedByTheCarryOver(): void
    {
        $this->addLegacyColumn();
        $id = $this->legacyBoard('ancien@example.org');
        $this->repository->findById($id);
        $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = ? WHERE id = ?')
            ->execute(['ancien@example.org', $id]);
        $board = $this->repository->findById($id);
        $this->assertNotNull($board);

        $kept = $this->legacyBoard('garde@example.org');
        $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = NULL WHERE id = ?')->execute([$kept]);
        $this->repository->update(
            $kept, $board->title, $board->boardDate, null, $board->accessMode, $board->voteMode, $board->voteBudget,
            $board->votesVisible, $board->maxCommentLength, $board->autoCloseDelay, null, true, 'garde@example.org'
        );
        $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = ? WHERE id = ?')
            ->execute(['ancienne@example.org', $kept]);

        $this->repository->update(
            $id, $board->title, $board->boardDate, null, $board->accessMode, $board->voteMode, $board->voteBudget,
            $board->votesVisible, $board->maxCommentLength, $board->autoCloseDelay, null, true, null
        );
        self::resetCarryOver();

        $this->assertSame('garde@example.org', $this->repository->findById($kept)?->closeNotifyEmail);
        $this->assertNull($this->row($kept)['close_notify_email'], 'a stale clear value stayed on disk');

        $this->assertNull($this->repository->findById($id)?->closeNotifyEmail);
        $row = $this->row($id);
        $this->assertNull($row['close_notify_email']);
        $this->assertNull($row['close_notify_email_encrypted']);
    }

    /**
     * The write itself recovers from a column it does not know to be gone:
     * the flags are reset right before update(), so it first names the
     * plaintext column, is refused, latches its absence and writes again.
     */
    public function testAWriteWithoutThePlaintextColumnLatchesItsAbsence(): void
    {
        $id = $this->createBoard(null);
        $board = $this->repository->findById($id);
        $this->assertNotNull($board);

        self::resetCarryOver();
        $this->repository->update(
            $id, $board->title, $board->boardDate, null, $board->accessMode, $board->voteMode, $board->voteBudget,
            $board->votesVisible, $board->maxCommentLength, $board->autoCloseDelay, null, true, 'staff@example.org'
        );

        $this->assertFalse(
            (new \ReflectionProperty(NotifyAddressCarryOver::class, 'legacyColumnPresent'))->getValue(),
            'the write did not latch the absence of the column'
        );
        $this->assertSame('staff@example.org', $this->repository->findById($id)?->closeNotifyEmail);
    }

    private function createBoard(?string $address): int
    {
        return $this->repository->create(
            'Camp', '2026-07-01', null, bin2hex(random_bytes(8)), null, 'animators', 'unlimited', 5, true, 140,
            '7d', null, null, true, $address
        );
    }

    private function legacyBoard(string $address): int
    {
        $id = $this->createBoard(null);
        $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = ? WHERE id = ?')->execute([$address, $id]);

        return $id;
    }

    private function addLegacyColumn(): void
    {
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN close_notify_email VARCHAR(255) NULL');
    }

    private function hasLegacyColumn(): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $stmt->execute(['retro_boards', 'close_notify_email']);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM retro_boards WHERE id = ?');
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
        (new \ReflectionProperty(NotifyAddressCarryOver::class, 'carriedOver'))->setValue(null, false);
        (new \ReflectionProperty(NotifyAddressCarryOver::class, 'legacyColumnPresent'))->setValue(null, null);
    }
}
