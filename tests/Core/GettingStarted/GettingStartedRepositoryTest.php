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
use Tests\DatabaseTestHelper;

/**
 * The stored half of the « Bien démarrer dans votre unité » card
 * (ARCHITECTURE.md §8.131, #1812): « Ne plus afficher » on the account,
 * and the steps it marked « C'est fait » / « Pas utile ». Both are the
 * account's alone — one account's answers never reach another's.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GettingStartedRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private GettingStartedRepository $repository;
    private int $accountId;
    private int $otherAccountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repository = new GettingStartedRepository($this->pdo);
        $this->accountId = $this->account('parent@test.be');
        $this->otherAccountId = $this->account('autre@test.be');
    }

    private function account(string $email): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$email, hash('sha256', $email)]);

        return (int) $this->pdo->lastInsertId();
    }

    public function testANewAccountHasNotHiddenTheCard(): void
    {
        $this->assertFalse($this->repository->isHidden($this->accountId));
    }

    public function testHidingTheCardHidesItForThatAccountOnly(): void
    {
        $this->repository->hide($this->accountId);

        $this->assertTrue($this->repository->isHidden($this->accountId));
        $this->assertFalse($this->repository->isHidden($this->otherAccountId));
    }

    public function testAnEmptyColumnReadsAsNeverHidden(): void
    {
        $this->pdo->prepare("UPDATE user_accounts SET getting_started_hidden_at = '' WHERE id = ?")
            ->execute([$this->accountId]);

        $this->assertFalse($this->repository->isHidden($this->accountId));
    }

    public function testNothingIsSettledAtFirst(): void
    {
        $this->assertSame([], $this->repository->settledSteps($this->accountId));
    }

    public function testASettledStepIsReadBackForThatAccountOnly(): void
    {
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $this->assertSame([GettingStartedStep::Calendar], $this->repository->settledSteps($this->accountId));
        $this->assertSame([], $this->repository->settledSteps($this->otherAccountId));
    }

    public function testSettlingTwiceIsNotAnErrorAndKeepsOneRow(): void
    {
        $this->repository->settle($this->accountId, GettingStartedStep::FamilyEmail);
        $this->repository->settle($this->accountId, GettingStartedStep::FamilyEmail);

        $this->assertSame([GettingStartedStep::FamilyEmail], $this->repository->settledSteps($this->accountId));
    }

    public function testACodeNoLongerKnownIsSkippedRatherThanFailingThePage(): void
    {
        $this->pdo->prepare('INSERT INTO getting_started_settled_steps (user_account_id, step) VALUES (?, ?)')
            ->execute([$this->accountId, 'a_step_since_removed']);
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $this->assertSame([GettingStartedStep::Calendar], $this->repository->settledSteps($this->accountId));
    }

    public function testTheMarksGoWithTheAccount(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);

        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$this->accountId]);

        $count = $this->pdo->query('SELECT COUNT(*) FROM getting_started_settled_steps')->fetchColumn();
        $this->assertSame(0, (int) $count);
    }

    public function testThereIsNothingToResetUntilTheCardIsHiddenOrAStepSettled(): void
    {
        $this->assertFalse($this->repository->hasAnythingToReset($this->accountId));

        $this->repository->settle($this->accountId, GettingStartedStep::FamilyEmail);
        $this->assertTrue($this->repository->hasAnythingToReset($this->accountId));
        $this->assertFalse($this->repository->hasAnythingToReset($this->otherAccountId));

        $this->repository->reset($this->accountId);
        $this->repository->hide($this->accountId);
        $this->assertTrue($this->repository->hasAnythingToReset($this->accountId));
    }

    public function testTheResetGivesBackThatAccountsCardOnlyAndCanBeRepeated(): void
    {
        $this->repository->hide($this->accountId);
        $this->repository->settle($this->accountId, GettingStartedStep::Calendar);
        $this->repository->hide($this->otherAccountId);
        $this->repository->settle($this->otherAccountId, GettingStartedStep::Calendar);

        $this->repository->reset($this->accountId);
        $this->repository->reset($this->accountId);

        $this->assertFalse($this->repository->isHidden($this->accountId));
        $this->assertSame([], $this->repository->settledSteps($this->accountId));
        $this->assertTrue($this->repository->isHidden($this->otherAccountId));
        $this->assertSame([GettingStartedStep::Calendar], $this->repository->settledSteps($this->otherAccountId));
    }
}
