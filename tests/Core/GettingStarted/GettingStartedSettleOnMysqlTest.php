<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\GettingStarted;

use Core\GettingStarted\GettingStartedRepository;
use Core\GettingStarted\GettingStartedStep;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * GettingStartedRepository on the engine production runs (#1812): the
 * upsert is spelled differently there than on SQLite, and the table and
 * the column come from schema/core.sql itself rather than from the test
 * helper's copy.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GettingStartedSettleOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private int $accountId = 0;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['x', str_repeat('a', 64)]);
        $this->accountId = (int) $this->pdo->lastInsertId();
    }

    public function testSettlingTwiceIsANoOpRatherThanAPrimaryKeyError(): void
    {
        $repository = new GettingStartedRepository($this->pdo);

        $repository->settle($this->accountId, GettingStartedStep::Calendar);
        $repository->settle($this->accountId, GettingStartedStep::Calendar);
        $repository->settle($this->accountId, GettingStartedStep::FamilyEmail);

        $settled = array_map(static fn (GettingStartedStep $step): string => $step->value, $repository->settledSteps($this->accountId));
        sort($settled);
        $this->assertSame(['calendar', 'family_email'], $settled);
    }

    public function testTheHiddenColumnRoundTripsOnThisEngine(): void
    {
        $repository = new GettingStartedRepository($this->pdo);

        $this->assertFalse($repository->isHidden($this->accountId));
        $repository->hide($this->accountId);
        $this->assertTrue($repository->isHidden($this->accountId));
    }

    public function testTheMarksGoWithTheAccount(): void
    {
        (new GettingStartedRepository($this->pdo))->settle($this->accountId, GettingStartedStep::Calendar);

        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$this->accountId]);

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM getting_started_settled_steps WHERE user_account_id = ?');
        $stmt->execute([$this->accountId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }
}
