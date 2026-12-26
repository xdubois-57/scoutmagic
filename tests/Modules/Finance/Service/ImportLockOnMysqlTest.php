<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Security\EncryptionService;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * Two people typing a balance for the same account on the same day (issue
 * #2113): the second import waits for the first, or each would find no
 * balance there and leave two. On the production engine because SQLite has
 * no row lock.
 */
#[Group('database')]
final class ImportLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testAnImportWaitsForTheOneWritingTheSameAccount(): void
    {
        $pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        FinanceTestHelper::createScoutYear($pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $accounts = new AccountRepository($pdo, $encryption);
        $id = $accounts->create('Compte', Account::TYPE_BANK, null, 'BE00000000000001', 'Unité', 'intendant');
        $accounts->updateStatus($id, Account::STATUS_ACTIVE);
        $checkpoints = new BalanceCheckpointRepository($pdo);

        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $theirs = FinanceTestHelper::bnpImportService($other, $encryption);
        $import = static function (float $balance) use ($theirs): void {
            // The import deletes the file it read.
            $path = (string) tempnam(sys_get_temp_dir(), 'finance_lock_');
            copy(dirname(__DIR__, 3) . '/fixtures/finance/bnp_statement_sample.csv', $path);
            $theirs->import('bnp', $path, 'releve.csv', $balance, null, static fn (): bool => true);
        };

        // What an import still open holds once it wrote a movement: the
        // foreign key takes a shared lock on the account, which lets another
        // import write beside it.
        $pdo->beginTransaction();
        $pdo->prepare('SELECT id FROM finance_accounts WHERE id = ? LOCK IN SHARE MODE')->execute([$id]);
        $blocked = false;
        try {
            $import(1000.0);
        } catch (\PDOException) {
            $blocked = true;
        }
        $pdo->rollBack();

        $this->assertTrue($blocked, 'the second import ran while the first was still writing');
        $this->assertSame([], $checkpoints->findByAccountId($id));

        $import(1000.0);
        $import(990.0);

        $found = array_map(
            static fn (BalanceCheckpoint $c): array => [$c->balance, $c->source],
            $checkpoints->findByAccountId($id)
        );
        $this->assertSame([[990.0, 'typed']], array_values($found));
    }
}
