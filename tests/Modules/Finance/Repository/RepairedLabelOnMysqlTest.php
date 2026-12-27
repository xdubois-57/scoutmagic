<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Repository;

use Core\Security\EncryptionService;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * Issue #2159 — the label a spreadsheet rounded is read under its row lock
 * before the bank's original repairs it, on the engine production runs:
 * two imports of one file at once repair it once, the second reading what
 * the first wrote.
 */
#[Group('database')]
final class RepairedLabelOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private TransactionRepository $transactions;
    private int $id;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $accountId = (new AccountRepository($this->pdo, $this->encryption))
            ->create('Camps', Account::TYPE_BANK, null, 'BE00000000000001', 'Unité', 'intendant');
        $yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->id = $this->transactions->create(
            $accountId,
            $yearId,
            '2611200000000060',
            '2026-11-20',
            '1,03195E+11',
            45.0,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            null
        );
    }

    /** The premise: a lock is only taken off SQLite, so this must not be SQLite. */
    public function testThisRunsOnTheProductionEngine(): void
    {
        $this->assertContains($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME), ['mysql']);
    }

    /** A second import waits on the first one's lock rather than repairing alongside it. */
    public function testASecondRepairWaitsForTheFirstOnesLock(): void
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $theirs = new TransactionRepository($other, $this->encryption);

        $this->pdo->beginTransaction();
        try {
            $this->assertSame('1,03195E+11', $this->transactions->lockLabel($this->id));
            $other->beginTransaction();
            try {
                $theirs->lockLabel($this->id);
                $this->fail('the second import read the label while the first held it');
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            } finally {
                $other->rollBack();
            }
            $this->transactions->repairLabel($this->id, '103195123456');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->assertSame('103195123456', $theirs->lockLabel($this->id), 'the second reads the repaired label');
    }

    /** The locked read sees a repair another import just committed, not the label its own snapshot had. */
    public function testTheLockedReadSeesTheLabelAnotherImportJustRepaired(): void
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $theirs = new TransactionRepository(self::productionEngineConnection($database)->getPdo(), $this->encryption);

        $this->pdo->beginTransaction();
        try {
            $this->assertSame('1,03195E+11', $this->transactions->findById($this->id)?->label);
            $theirs->repairLabel($this->id, '103195123456');

            $this->assertSame('103195123456', $this->transactions->lockLabel($this->id));
        } finally {
            $this->pdo->rollBack();
        }
    }
}
