<?php

declare(strict_types=1);

namespace Tests\Core\Member\Household;

use PHPUnit\Framework\Attributes\Group;
use Tests\UsesProductionEngine;

/** HouseholdRepositoryTest's cases on the engine the site runs on, subquery included. */
#[Group('database')]
final class HouseholdRepositoryOnMysqlTest extends HouseholdRepositoryTest
{
    use UsesProductionEngine;

    protected function database(): \PDO
    {
        return $this->productionEngine();
    }
}
