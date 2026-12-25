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
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * What a corrected date reads before it writes (issue #2073), on the engine
 * production runs: the typed opening balance, found by nested subqueries
 * over server-side timestamps, and the movement under its row lock.
 */
#[Group('database')]
final class CorrectedDateOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private BalanceCheckpointRepository $checkpoints;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->checkpoints = new BalanceCheckpointRepository($this->pdo);
        $this->accountId = (new AccountRepository($this->pdo, $this->encryption))
            ->create('Camps', Account::TYPE_BANK, null, 'BE00000000000001', 'Unité', 'intendant');
    }

    public function testTheTypedOpeningIsFoundAndStaysTheOneAfterLaterImports(): void
    {
        $opening = $this->checkpoint('2026-10-02', 1000.0);
        $this->imported('bnp');
        $this->checkpoint('2026-10-31', 1200.0);
        $this->imported('coda');
        $this->imported('bnp');

        $this->assertSame($opening, $this->checkpoints->findTypedOpening($this->accountId, 'bnp')?->id);

        $this->checkpoints->adjust($opening, -95.5);
        $this->assertSame(904.5, $this->checkpoints->findTypedOpening($this->accountId, 'bnp')?->balance);
    }

    public function testABalanceStatedByACodaFileIsNotATypedOpening(): void
    {
        $this->checkpoint('2026-10-02', 1000.0);
        $this->imported('coda');
        $this->assertNull($this->checkpoints->findTypedOpening($this->accountId, 'bnp'));

        $this->imported('bnp');
        $this->assertNull($this->checkpoints->findTypedOpening($this->accountId, 'bnp'));
    }

    /**
     * The second of two imports opened its transaction before the first one
     * committed: a plain read would still give it the old date, and it
     * would move the amount a second time.
     */
    public function testTheLockedReadSeesTheDateAnotherImportJustWrote(): void
    {
        $yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $transactions = new TransactionRepository($this->pdo, $this->encryption);
        $id = $transactions->create(
            $this->accountId,
            $yearId,
            '2612010000000042',
            '2026-10-03',
            'x',
            95.0,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            null
        );
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = new TransactionRepository(
            self::productionEngineConnection($database)->getPdo(),
            $this->encryption
        );

        $this->pdo->beginTransaction();
        try {
            $this->assertSame('2026-10-03', $transactions->findById($id)?->transactionDate);
            $other->changeDate($id, '2026-10-02', $yearId, false);

            $this->assertSame('2026-10-02', $transactions->lockKnown($id)?->transactionDate);
        } finally {
            $this->pdo->rollBack();
        }
    }

    /** MySQL assigns left to right: the mark compares with the year before. */
    public function testOnlyAYearThatChangesIsMarkedAsChosenByHand(): void
    {
        $year = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $other = FinanceTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $transactions = new TransactionRepository($this->pdo, $this->encryption);
        $source = Transaction::SOURCE_IMPORT;
        $id = $transactions->create($this->accountId, $year, '1', '2026-10-03', 'x', 9.0, null, null, $source, null);

        $transactions->updateEditableFields($id, null, 'un commentaire', $year);
        $this->assertFalse($transactions->lockKnown($id)?->fiscalYearByHand);

        $transactions->updateEditableFields($id, null, 'un commentaire', $other);
        $this->assertTrue($transactions->lockKnown($id)?->fiscalYearByHand);

        $transactions->updateEditableFields($id, null, 'un autre', $other);
        $this->assertTrue($transactions->lockKnown($id)?->fiscalYearByHand, 'a later edit keeps it');
    }

    private function checkpoint(string $date, float $balance): int
    {
        return $this->checkpoints->create($this->accountId, $date, $balance, BalanceCheckpoint::SOURCE_IMPORT);
    }

    private function imported(string $bankCode): void
    {
        (new StatementImportRepository($this->pdo))->create($this->accountId, $bankCode, 'x', 1, 1, 0, null);
    }
}
