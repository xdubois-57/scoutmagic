<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\LoginRequestThrottleRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1458 on the engine production runs: the « one line per address and
 * per hour » of a refused sign-in request is decided by an UPDATE's
 * rowCount() and a unique-index refusal, both of which the engine answers —
 * the second claim from another connection, as another request would make
 * it, must lose.
 */
#[Group('database')]
final class LoginRequestThrottleOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testANoticeIsClaimedOnceAcrossRequestsAndAgainOnceItsHourIsOver(): void
    {
        $pdo = $this->productionEngine();
        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $index = str_repeat('d', 64);

        $this->assertTrue((new LoginRequestThrottleRepository($pdo))->claimNotice('magic_link', $index));
        $this->assertFalse((new LoginRequestThrottleRepository($other))->claimNotice('magic_link', $index));
        $this->assertTrue((new LoginRequestThrottleRepository($other))->claimNotice('password_reset', $index));

        $pdo->prepare('UPDATE login_request_throttle_notices SET noticed_at = ? WHERE mechanism = ?')
            ->execute([(new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'), 'magic_link']);

        $this->assertTrue((new LoginRequestThrottleRepository($other))->claimNotice('magic_link', $index));
        $this->assertFalse((new LoginRequestThrottleRepository($pdo))->claimNotice('magic_link', $index));

        $this->assertSame(0, (new LoginRequestThrottleRepository($pdo))->deleteOlderThan());
        $pdo->exec("UPDATE login_request_throttle_notices SET noticed_at = '2000-01-01 00:00:00'");
        $this->assertSame(2, (new LoginRequestThrottleRepository($pdo))->deleteOlderThan());
    }
}
