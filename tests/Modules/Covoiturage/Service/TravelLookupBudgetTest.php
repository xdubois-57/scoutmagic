<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Core\Geo\AddressLocator;
use Core\Geo\GeocodingService;
use Core\Geo\GeocodingThrottle;
use Core\Geo\GeoPoint;
use Core\Geo\RoutingService;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Modules\Covoiturage\Repository\Carpool;
use Modules\Covoiturage\Service\DeparturePlanner;
use Modules\Covoiturage\Service\TravelLookupBudget;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * An account's live travel lookups are budgeted before any site-wide slot
 * is asked for (issue #1536).
 */
#[Group('database')]
final class TravelLookupBudgetTest extends TestCase
{
    private \PDO $pdo;
    private TravelLookupBudget $budget;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->budget = new TravelLookupBudget(
            $this->pdo,
            new HumanCheckRateLimitRepository($this->pdo),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    public function testAnAccountGetsItsBudgetAndNoMore(): void
    {
        for ($i = 0; $i < TravelLookupBudget::LIMIT; $i++) {
            $this->assertTrue($this->budget->admit(7));
        }

        $this->assertFalse($this->budget->admit(7));
        $this->assertTrue($this->budget->admit(8), 'Another account keeps its own budget.');
    }

    public function testLookupsOlderThanTheWindowNoLongerCount(): void
    {
        for ($i = 0; $i < TravelLookupBudget::LIMIT; $i++) {
            $this->budget->admit(7);
        }
        $old = (new \DateTimeImmutable('-' . (TravelLookupBudget::WINDOW_MINUTES + 1) . ' minutes'))
            ->format('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE human_check_rate_limits SET created_at = ?')->execute([$old]);

        $this->assertTrue($this->budget->admit(7));
    }

    public function testTheAccountIsNeverStoredInClear(): void
    {
        $this->budget->admit(4242);

        $stored = (string) $this->pdo->query('SELECT ip_hash FROM human_check_rate_limits')->fetchColumn();
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('4242', $stored);
    }

    /**
     * The lookup past the budget is refused without asking for either slot:
     * nothing is geocoded, nothing is routed, no lookup is queued.
     */
    public function testALookupPastTheBudgetTouchesNoSlot(): void
    {
        for ($i = 0; $i < TravelLookupBudget::LIMIT; $i++) {
            $this->budget->admit(7);
        }
        $routed = [];
        $planner = new DeparturePlanner(
            null,
            new AddressLocator($this->pdo, new GeocodingService()),
            new RoutingService('', static function (string $url) use (&$routed): ?string {
                $routed[] = $url;

                return null;
            }),
            new GeocodingThrottle($this->pdo, null, null, GeocodingThrottle::ROUTING_LOCK_NAME),
            $this->budget
        );
        $carpool = new Carpool(1, 'Plaine', new GeoPoint(50.71, 4.61), false, '2027-03-13', null, null, null, []);

        $this->assertNull($planner->travelMinutes($carpool, 'Parking des locaux, Wavre', 7));
        $this->assertSame([], $routed);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM geocoding_lookups')->fetchColumn());
    }
}
