<?php

declare(strict_types=1);

namespace Tests\Modules\SupportDashboard;

use Modules\SupportDashboard\Service\SupportIntakeGuard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The per-address counters of the support intake count a client, not the
 * one address it uses for this request: an IPv6 client by its /64 (#1536).
 */
#[Group('database')]
final class SupportIntakeGuardTest extends TestCase
{
    private SupportIntakeGuard $guard;

    protected function setUp(): void
    {
        SupportDashboardTestHelper::ensureAutoloadable();
        $pdo = DatabaseTestHelper::createTestDatabase();
        SupportDashboardTestHelper::createTables($pdo);
        $this->guard = SupportDashboardTestHelper::intakeGuard($pdo);
    }

    public function testRequestsFromOneIpv6SlashSixtyFourShareOneAllowance(): void
    {
        for ($i = 1; $i <= SupportIntakeGuard::REQUESTS_PER_ADDRESS; $i++) {
            $this->assertTrue($this->guard->admitRequest('2001:db8:a:b::' . dechex($i)));
        }

        $this->assertFalse($this->guard->admitRequest('2001:db8:a:b::ffff'));
        $this->assertTrue($this->guard->admitRequest('2001:db8:a:c::1'));
    }

    public function testRefusalsFromOneIpv6SlashSixtyFourShareOneJournalCap(): void
    {
        for ($i = 1; $i <= SupportIntakeGuard::REFUSAL_JOURNAL_LIMIT; $i++) {
            $this->assertTrue($this->guard->mayJournalRefusal('2001:db8:a:b::' . dechex($i)));
        }

        $this->assertFalse($this->guard->mayJournalRefusal('2001:db8:a:b::ffff'));
    }

    public function testIpv4NeighboursKeepTheirOwnAllowance(): void
    {
        for ($i = 1; $i <= SupportIntakeGuard::REQUESTS_PER_ADDRESS; $i++) {
            $this->guard->admitRequest('203.0.113.5');
        }

        $this->assertFalse($this->guard->admitRequest('203.0.113.5'));
        $this->assertTrue($this->guard->admitRequest('203.0.113.6'));
    }
}
