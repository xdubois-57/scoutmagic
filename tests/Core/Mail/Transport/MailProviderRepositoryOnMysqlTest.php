<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Mail\Transport\MailProviderRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * `stopDelegating()` against the engine an installation runs: it decides on
 * `rowCount()`, which counts rows changed on MySQL and MariaDB and rows
 * matched on SQLite (issue #1965).
 */
#[Group('database')]
final class MailProviderRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private MailProviderRepository $providers;

    protected function setUp(): void
    {
        $this->providers = new MailProviderRepository($this->productionEngine());
    }

    public function testOnlyARemovalThatHappenedIsReported(): void
    {
        $id = $this->providers->create('Brevo', null, 50, 10, dkimDelegated: true);

        $this->assertTrue($this->providers->stopDelegating($id));
        $this->assertFalse($this->providers->findById($id)['dkim_delegated'] ?? null);
        $this->assertFalse($this->providers->stopDelegating($id));
        $this->assertFalse($this->providers->stopDelegating($id + 1));
    }
}
