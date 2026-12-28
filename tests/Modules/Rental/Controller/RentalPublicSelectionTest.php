<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\MonthGrid\DayStateGridBuilder;
use Core\View\TwigFactory;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Availability\AvailabilityCalculator;
use Modules\Rental\Availability\BookingConstraints;
use Modules\Rental\Controller\RentalPublicController;
use Modules\Rental\Pricing\RentalPricingEngine;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalConditionsVersionRepository;
use Modules\Rental\Repository\RentalConstraintsRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalAvailabilityService;
use Modules\Rental\Service\RentalConditionsService;
use Modules\Rental\Service\RentalPricingService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * Issue #1538: the public page of an asset takes its dates, its head count
 * and its quantity from the query string, without an account. A stay is
 * checked day by day, so they are bounded before anything is computed from
 * them — seven centuries answer with the maximum duration, in no time.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RentalPublicSelectionTest extends TestCase
{
    private RentalPublicController $controller;
    private RentalAvailabilityService $availabilityService;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $pdo = $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settingService = new SettingService(new SettingRepository($pdo));
        $scoutYearResolver = new ScoutYearResolver(
            new ScoutYearService($pdo),
            $settingService,
            new MemberYearRepository($pdo)
        );
        $assetRepository = new RentalAssetRepository($pdo, $encryption);
        $journal = new JournalService(new JournalRepository($pdo));
        $this->availabilityService = new RentalAvailabilityService(
            new AvailabilityCalculator(),
            new RentalConstraintsRepository($pdo),
            []
        );

        $twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views']
        );
        foreach (
            [
                'site_name' => 'Unité Test',
                'is_authenticated' => false,
                'current_user_role' => 'public',
                'config_mode' => false,
                'cookie_consent_given' => true,
                'menus' => null,
                'current_path' => '/locations/local',
                'csp_nonce' => 'test-nonce',
            ] as $name => $value
        ) {
            $twig->addGlobal($name, $value);
        }

        $this->controller = new RentalPublicController(
            $twig,
            $assetRepository,
            new RentalAuthorizationService(
                new MemberService(
                    new MemberYearRepository($pdo),
                    new MemberProfileRepository(Connection::withPdo($pdo), $encryption)
                ),
                $assetRepository,
                new RentalAssetManagerRepository($pdo)
            ),
            $scoutYearResolver,
            $this->availabilityService,
            new RentalPricingService(new RentalPricingRepository($pdo), new RentalPricingEngine(), $journal),
            new DayStateGridBuilder(),
            new RentalConditionsService(
                new RentalConditionsVersionRepository($pdo),
                new EditableContentService(new EditableContentRepository($pdo))
            )
        );

        $assetId = $assetRepository->create('Local', 'Local', 'local', null, 1, null, null, null, true);
        $this->availabilityService->saveConstraints($assetId, 0, 30, 0, 0, [], null, 0);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::logout();
    }

    /** @param array<string, string> $query */
    private function page(string $action, array $query): Response
    {
        $_GET = $query;
        $path = $action === 'fragment' ? '/locations/local/apercu' : '/locations/local';

        return $this->controller->{$action}(new Request('GET', $path, $query, [], [], []), ['slug' => 'local']);
    }

    private function body(Response $response): string
    {
        $body = (string) $response->getBody();
        $json = json_decode($body, true);

        return is_array($json) ? implode("\n", array_map('strval', $json)) : $body;
    }

    private static function date(string $modifier): string
    {
        return (new \DateTimeImmutable('today'))->modify($modifier)->format('Y-m-d');
    }

    /** @return array<string, array{string}> */
    public static function actions(): array
    {
        return ['page' => ['show'], 'fragment' => ['fragment']];
    }

    /**
     * The page must not allocate in proportion to the nights asked for.
     * Measured on a second rendering of the same request, from the memory
     * in use when it starts: the first one loads and compiles the
     * templates and the classes, a one-time cost whose size depends on
     * what the process already holds — in the full suite, with coverage,
     * the tables of everything loaded before (CI saw 21 MB there and
     * 4 MB alone) —, never on the request.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function testSevenCenturiesAnswerWithTheMaximumDurationInNoTime(string $action): void
    {
        $query = [
            'arrival' => self::date('+10 days'),
            'departure' => '9999-12-31',
            'estimate' => '1',
        ];
        $this->page($action, $query);

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $started = microtime(true);
        $response = $this->page($action, $query);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('La durée maximum est de 30 nuits.', $this->body($response));
        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function testAnArrivalCenturiesAgoIsDroppedWithItsReason(string $action): void
    {
        $response = $this->page($action, ['arrival' => '1300-01-01', 'departure' => '2027-01-05']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Cette date est déjà passée.', $this->body($response));
        $this->assertStringNotContainsString('value="1300-01-01"', $this->body($response));
    }

    public function testAnArrivalPastTheCalendarIsDroppedWithItsReason(): void
    {
        $response = $this->page('show', ['arrival' => '9999-01-01']);

        $this->assertStringContainsString(
            'Cette date est trop lointaine pour être réservée dès maintenant.',
            $this->body($response)
        );
    }

    /** An asset with no maximum still has the form's own ceiling. */
    public function testAnAssetWithNoMaximumStopsAtTheFormsCeiling(): void
    {
        $this->availabilityService->saveConstraints(1, 0, 0, 0, 0, [], null, 0);

        $response = $this->page('show', [
            'arrival' => self::date('+10 days'),
            'departure' => self::date('+' . (10 + BookingConstraints::MAX_STAY_NIGHTS + 1) . ' days'),
        ]);

        $this->assertStringContainsString(
            'La durée maximum est de ' . BookingConstraints::MAX_STAY_NIGHTS . ' nuits.',
            $this->body($response)
        );
    }

    /** Issue #2151: the visitor's estimate bills each item of a countable stock. */
    #[\PHPUnit\Framework\Attributes\TestWith(['1', '1 pièce × 3 jours', '120,00'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['3', '3 pièces × 3 jours', '360,00'])]
    public function testTheEstimateBillsTheAskedQuantityPerItemAndDay(string $units, string $label, string $total): void
    {
        $this->pdo->prepare('UPDATE rental_assets SET quantity = ?')->execute([8]);
        (new RentalPricingRepository($this->pdo))->saveAssetPricing(1, BillingUnit::PER_ITEM_DAY, 4000, null, null);

        $body = $this->body($this->page('show', [
            'arrival' => self::date('+10 days'),
            'departure' => self::date('+12 days'),
            'units' => $units,
            'estimate' => '1',
        ]));

        $this->assertStringContainsString($label, $body);
        $this->assertStringContainsString($total, $body);
    }

    /** A head count or a quantity beyond any bound reads as none, never as a price that overflows. */
    public function testAnUnboundedHeadCountOrQuantityIsNotPriced(): void
    {
        $response = $this->page('show', [
            'arrival' => self::date('+10 days'),
            'departure' => self::date('+12 days'),
            'persons' => '99999999999999999999',
            'units' => '-5',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('99999999999999999999', $this->body($response));
    }
}
