<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Modules\Rental\Repository\RentalPaymentRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The lock behind the transfer search's hourly budget (issue #1930), on the
 * engine that has `GET_LOCK()`: two connections of one account cannot both
 * count the journal and write their entry at once, and another account is
 * not held back.
 */
#[Group('database')]
final class RentalTransferBudgetLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private RentalPaymentRepository $first;
    private RentalPaymentRepository $second;

    protected function setUp(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $pdo = $this->productionEngine();
        // The lock's name is scoped to the database: the second connection is to this class's own.
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->first = new RentalPaymentRepository($pdo, $encryption);
        $this->second = new RentalPaymentRepository(
            self::productionEngineConnection($database)->getPdo(),
            $encryption
        );
    }

    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->productionEngine()->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testASecondConnectionOfTheSameAccountCannotHaveTheLockUntilItIsReleased(): void
    {
        $this->assertTrue($this->first->lockTransferBudget(7));
        try {
            $this->assertFalse($this->second->lockTransferBudget(7));
        } finally {
            $this->first->unlockTransferBudget(7);
        }

        $this->assertTrue($this->second->lockTransferBudget(7));
        $this->second->unlockTransferBudget(7);
    }

    public function testAnotherAccountIsNotHeldBack(): void
    {
        $this->assertTrue($this->first->lockTransferBudget(7));
        try {
            $this->assertTrue($this->second->lockTransferBudget(8));
            $this->second->unlockTransferBudget(8);
        } finally {
            $this->first->unlockTransferBudget(7);
        }
    }
}
