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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * An update of an account's payment details under its row lock (issue
 * #1544), on the engine that takes `FOR UPDATE`: what the work writes is
 * kept when it returns, undone when it throws, and no transaction is left
 * open either way.
 */
#[Group('database')]
final class AccountLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const IBAN = 'BE68539007547034';
    private const OTHER_IBAN = 'BE71096123456769';

    private \PDO $pdo;
    private AccountRepository $accounts;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new AccountRepository($this->pdo, $encryption);
        $this->accountId = $this->accounts->create(
            'Compte unité',
            Account::TYPE_BANK,
            null,
            self::IBAN,
            'Unité',
            'intendant'
        );
    }

    public function testWhatTheWorkWritesIsKept(): void
    {
        $result = $this->accounts->withAccountLocked($this->accountId, function (): string {
            $this->rewriteIban();

            return 'fait';
        });

        $this->assertSame('fait', $result);
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(self::OTHER_IBAN, $this->accounts->findById($this->accountId)?->iban);
    }

    public function testAFailureUndoesWhatTheWorkWrote(): void
    {
        try {
            $this->accounts->withAccountLocked($this->accountId, function (): never {
                $this->rewriteIban();

                throw new \RuntimeException('journal indisponible');
            });
            $this->fail('the failure reaches the caller');
        } catch (\RuntimeException) {
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(self::IBAN, $this->accounts->findById($this->accountId)?->iban);
    }

    private function rewriteIban(): void
    {
        $this->accounts->update(
            $this->accountId,
            'Compte unité',
            Account::TYPE_BANK,
            null,
            self::OTHER_IBAN,
            'Unité',
            'intendant'
        );
    }
}
