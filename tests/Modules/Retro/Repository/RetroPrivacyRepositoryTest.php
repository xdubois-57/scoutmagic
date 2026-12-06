<?php

declare(strict_types=1);

namespace Tests\Modules\Retro\Repository;

use Core\Security\EncryptionService;
use Modules\Retro\Repository\NotifyAddressCarryOver;
use Modules\Retro\Repository\RetroPrivacyRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Retro\RetroTestHelper;

/**
 * The RGPD lookup of the boards whose closing notice goes to an address,
 * while an upgraded installation still carries the retired clear column
 * and its carry-over does not go to plan: a probe that fails this time, a
 * carry-over that cannot write, another request carrying a row over
 * between two reads. None of them may make the lookup miss a board.
 */
#[Group('database')]
final class RetroPrivacyRepositoryTest extends TestCase
{
    private ScriptedRetroPdo $pdo;
    private EncryptionService $encryption;
    private RetroPrivacyRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = new ScriptedRetroPdo('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        RetroTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new RetroPrivacyRepository($this->pdo, $this->encryption);
        self::resetCarryOver();
    }

    protected function tearDown(): void
    {
        self::resetCarryOver();
    }

    /**
     * A probe that failed says nothing about the column: the clear read is
     * still tried, and finds the board.
     */
    public function testAFailedProbeIsNotTakenForAnAbsentColumn(): void
    {
        $this->addLegacyColumn();
        $id = $this->legacyBoard('Ancien camp', 'chef@example.org');
        $this->pdo->failProbes = 1;

        $this->assertSame([['id' => $id, 'title' => 'Ancien camp']], $this->repository->notifiedBoardsOf(['chef@example.org']));
    }

    /** And where the column really is gone, the same failed probe costs nothing. */
    public function testAFailedProbeWithoutTheColumnStillAnswers(): void
    {
        $id = $this->board('Camp', 'chef@example.org');
        $this->pdo->failProbes = 1;

        $this->assertSame([['id' => $id, 'title' => 'Camp']], $this->repository->notifiedBoardsOf(['chef@example.org']));
    }

    /**
     * The carry-over of this request could not write, and another request
     * carries the row over between the two reads. Reading the clear column
     * first, then the blind index, the row is in the second read; the
     * other way round it would be in neither.
     */
    public function testARowCarriedOverBetweenTheTwoReadsIsStillFound(): void
    {
        $this->addLegacyColumn();
        $id = $this->legacyBoard('Ancien camp', 'chef@example.org');
        $this->pdo->failCarryOverWrite = true;
        $this->pdo->beforeLegacyRead = function (\PDO $pdo) use ($id): void {
            [$encrypted, $index] = (new NotifyAddressCarryOver($pdo, $this->encryption))->seal('chef@example.org');
            $pdo->prepare(
                'UPDATE retro_boards SET close_notify_email_encrypted = ?, close_notify_email_blind_index = ?,
                        close_notify_email = NULL WHERE id = ?'
            )->execute([$encrypted, $index, $id]);
        };

        $this->assertSame([['id' => $id, 'title' => 'Ancien camp']], $this->repository->notifiedBoardsOf(['chef@example.org']));
        $this->assertNull($this->pdo->beforeLegacyRead, 'the clear column was never read');
    }

    private function board(string $title, ?string $notify): int
    {
        [$encrypted, $index] = (new NotifyAddressCarryOver($this->pdo, $this->encryption))->seal($notify);
        $token = bin2hex(random_bytes(8));
        $this->pdo->prepare(
            "INSERT INTO retro_boards (title, board_date, token_encrypted, token_blind_index,
                                       close_notify_email_encrypted, close_notify_email_blind_index)
             VALUES (?, '2026-10-10', ?, ?, ?, ?)"
        )->execute([$title, $this->encryption->encrypt($token, 'retro_boards.token'), hash('sha256', $token), $encrypted, $index]);

        return (int) $this->pdo->lastInsertId();
    }

    private function legacyBoard(string $title, string $address): int
    {
        $id = $this->board($title, null);
        $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = ? WHERE id = ?')->execute([$address, $id]);

        return $id;
    }

    private function addLegacyColumn(): void
    {
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN close_notify_email VARCHAR(255) NULL');
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(NotifyAddressCarryOver::class, 'carriedOver'))->setValue(null, false);
        (new \ReflectionProperty(NotifyAddressCarryOver::class, 'legacyColumnPresent'))->setValue(null, null);
    }
}

/**
 * SQLite, with the failures a busy MySQL server produces scripted in: the
 * carry-over's probe failing, its write refused, another request acting
 * just before the clear column is read.
 */
final class ScriptedRetroPdo extends \PDO
{
    public int $failProbes = 0;
    public bool $failCarryOverWrite = false;
    public ?\Closure $beforeLegacyRead = null;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        if ($this->failProbes > 0 && str_contains($query, 'SELECT id, close_notify_email FROM')) {
            $this->failProbes--;
            throw new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
        }

        if ($this->beforeLegacyRead !== null && str_contains($query, 'SELECT id, title, close_notify_email FROM')) {
            $hook = $this->beforeLegacyRead;
            $this->beforeLegacyRead = null;
            $hook($this);
        }

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    /** @param array<int|string, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->failCarryOverWrite && str_contains($query, 'AND close_notify_email_encrypted IS NULL')) {
            throw new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
        }

        return parent::prepare($query, $options);
    }
}
