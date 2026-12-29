<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\Registration\Controller\ForecastController;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\SectionTransferRepository;
use Modules\Registration\Repository\SlotCapacityRepository;
use Modules\Registration\Service\ForecastService;
use Modules\Registration\Service\PassageService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ForecastControllerTest extends TestCase
{
    private \PDO $pdo;
    private ForecastController $controller;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $currentYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$', null, false);
        $settingService->register(ScoutYearResolver::SETTING_STAFF_YEAR, '0', 'number', 'Staff', 'desc', null, '^[0-9]+$', null, false);
        $settingService->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $currentYearId);

        $scoutYearService = new ScoutYearService($this->pdo);
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, new \Core\Import\MemberYearRepository($this->pdo));

        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
);

        $requestRepository = new RegistrationRequestRepository($this->pdo, $encryption);
        $ageBracketRepository = new AgeBracketRepository($this->pdo);
        $slotService = RegistrationTestHelper::slotService($this->pdo, $encryption, $settingService);
        $transferRepository = new SectionTransferRepository($this->pdo);
        $passageService = new PassageService(new \Modules\Registration\Repository\PassageRosterRepository($this->pdo, $encryption), $encryption, $sectionService, $transferRepository, $requestRepository, $ageBracketRepository);
        $forecastService = new ForecastService(new \Modules\Registration\Repository\PassageRosterRepository($this->pdo, $encryption), $encryption, $sectionService, $passageService);

        $templateDir = dirname(__DIR__, 4) . '/core/View/templates';
        $moduleViews = dirname(__DIR__, 4) . '/modules/registration/views';
        $twig = TwigFactory::create($templateDir, false, ['registration' => $moduleViews]);
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/previsions');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new ForecastController($twig, $forecastService, $scoutYearResolver, $scoutYearService, $slotService);
    }

    public function testIndexRendersWithEmptyData(): void
    {
        $response = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Prévisions d&#039;effectifs', $response->getBody());
        $this->assertStringContainsString('2027-2028', $response->getBody()); // target year label
    }

    /**
     * The year the projection is FOR belongs in the page header, beside
     * the title — the figures below mean nothing until a reader knows it,
     * and it used to be readable only mid-subtitle.
     */
    public function testThePageHeaderNamesTheProjectedYear(): void
    {
        $body = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), [])->getBody();

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>Prévisions d&\#039;effectifs</h1>\s*<span class="badge text-bg-secondary">2027-2028</span>#',
            $body
        );
    }

    public function testIndexDistinguishesCertainFromHypothesis(): void
    {
        $response = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), []);

        $body = $response->getBody();
        $this->assertStringContainsString('Certain', $body);
        $this->assertStringContainsString('Prévisionnel', $body);
    }

    public function testIndexShowsUnassignedLinkToPassage(): void
    {
        $response = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), []);

        $this->assertStringContainsString('/passage', $response->getBody());
    }

    public function testIndexShowsTheCapacityChartAboveUnassigned(): void
    {
        $body = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), [])->getBody();

        $chartPos = strpos($body, 'Effectifs prévisionnels par année du parcours scout');
        $unassignedPos = strpos($body, 'Non attribués');
        $this->assertNotFalse($chartPos);
        $this->assertNotFalse($unassignedPos);
        $this->assertLessThan($unassignedPos, $chartPos);
        $this->assertStringContainsString('Aucune capacité configurée.', $body);
    }

    /**
     * One row per case the card has to tell apart. Nobody is enrolled: the
     * figures come from accepted requests alone.
     */
    public function testEachSlotShowsItsHeadcountAgainstItsCapacity(): void
    {
        $branchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'LOU', 'Louveteaux', 20);
        $capacities = new SlotCapacityRepository($this->pdo);
        $capacities->upsert($branchId, 1, 30);
        $capacities->upsert($branchId, 2, 0);
        $capacities->upsert($branchId, 3, null);
        $capacities->upsert($branchId, 4, 1);

        $body = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), [])->getBody();
        preg_match_all('#<li class="capacity-row">.*?</li>#s', $body, $found);
        $rows = array_map(
            static fn(string $row): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($row))),
            $found[0]
        );

        $this->assertCount(4, $rows);
        // Born in target year minus the age: 2027 - 8 for the first year.
        $this->assertStringContainsString('1re année, nés en 2019', $rows[0]);
        $this->assertStringContainsString('Effectif 0 / maximum 30 30 libres Disponible', $rows[0]);
        $this->assertStringContainsString('2e année, nés en 2018', $rows[1]);
        $this->assertStringContainsString('Effectif 0 / maximum 0 0 libre Complet', $rows[1]);
        $this->assertStringContainsString('Effectif 0 / maximum — Sans limite Disponible', $rows[2]);
        $this->assertStringContainsString('1 libre Disponible', $rows[3]);
        // Zero is a capacity, drawn at zero; no capacity is no mark at all.
        $this->assertStringContainsString('class="capacity-mark"', $found[0][1]);
        $this->assertStringContainsString('left: 0%', $found[0][1]);
        $this->assertStringNotContainsString('capacity-mark', $found[0][2]);
    }

    /**
     * The variation has to be explainable from the cards next to it, so
     * "Fin de parcours" (members leaving the animés population by age —
     * last-year Pionniers, mostly) sits alongside "Départs annoncés"
     * rather than being an unexplained hole in the total.
     */
    public function testIndexShowsBothDepartureAndEndOfJourneyFigures(): void
    {
        $body = $this->controller->index(new Request('GET', '/previsions', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Départs annoncés', $body);
        $this->assertStringContainsString('Fin de parcours', $body);
    }
}
