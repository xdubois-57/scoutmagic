<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\FrontController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\SosStaff\Controller\SosAdminController;
use Modules\SosStaff\Repository\ExcludedSectionRepository;
use Modules\SosStaff\Repository\OnCallAssignment;
use Modules\SosStaff\Repository\OnCallRepository;
use Modules\SosStaff\Repository\ProviderCredentialRepository;
use Modules\SosStaff\Repository\SosSettingsRepository;
use Modules\SosStaff\Service\OnCallService;
use Modules\SosStaff\Service\ProviderConfigService;
use Modules\SosStaff\Service\RedirectService;
use Modules\SosStaff\Service\SosSettingsService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\SosStaff\SosStaffTestHelper;
use Tests\TestTwig;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SosAdminControllerTest extends TestCase
{
    private \PDO $pdo;
    private SosAdminController $controller;
    private Environment $twig;
    private OnCallRepository $onCallRepository;
    private SchedulerRepository $schedulerRepository;
    private SosSettingsService $settingsService;
    private \Modules\SosStaff\Service\RedirectService $redirectService;
    private int $scoutYearId;
    private ?\DateTimeImmutable $now = null;
    private ScoutYearResolver $scoutYearResolver;
    private SettingService $settingService;
    /**
     * What the stubbed provider configuration answers: a provider by
     * default (the page's ordinary state), null for « nothing configured ».
     */
    private ?\Modules\SosStaff\Api\PhoneProviderInterface $activeProvider = null;
    private \Modules\SosStaff\Api\ForwardingState|\Modules\SosStaff\Api\ProviderException $forwarding;
    /**
     * What the stubbed RedirectService was asked to apply (issue #1026):
     * the member the calls go to, the one they leave, and the scout year.
     *
     * @var array<int, array{0: ?int, 1: ?int, 2: int}>
     */
    private array $applyCalls = [];
    /** A refusal for the stubbed apply() to throw, or null for a change that goes through. */
    private ?\Modules\SosStaff\Service\SosException $applyFailure = null;
    /** False: apply() answers without having changed anything at the provider. */
    private bool $applyChangesTheProvider = true;
    /** True: neither a duty nor the default number gives a destination. */
    private bool $noDestination = false;
    private bool $simulatedProvider = false;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SosStaffTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $memberYearRepository = new MemberYearRepository($this->pdo);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register('transition_hour', '10:00', 'text', 'Heure', 'desc', 'sos_staff');
        $settingService->register('email_notifications_enabled', '1', 'boolean', 'Emails', 'desc', 'sos_staff');

        $this->settingsService = new SosSettingsService(
            new ExcludedSectionRepository($this->pdo),
            new SosSettingsRepository($this->pdo),
            $sectionService,
            $memberYearRepository,
            new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo)),
            $settingService
        );

        $this->onCallRepository = new OnCallRepository($this->pdo);
        $this->schedulerRepository = new SchedulerRepository($this->pdo);
        $schedulerService = new SchedulerService($this->schedulerRepository);
        $onCallService = new OnCallService(
            $this->onCallRepository,
            $schedulerService,
            $this->settingsService,
            fn(): \DateTimeImmutable => $this->now ?? new \DateTimeImmutable()
        );

        // A stubbed configuration with a provider whose state each test
        // can choose (issue #750): the real one would need OVH
        // credentials, and the live state would be a network call.
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);
        $provider = $this->createStub(\Modules\SosStaff\Api\PhoneProviderInterface::class);
        $provider->method('readForwardingState')->willReturnCallback(function () {
            if ($this->forwarding instanceof \Modules\SosStaff\Api\ProviderException) {
                throw $this->forwarding;
            }

            return $this->forwarding;
        });
        $this->activeProvider = $provider;
        $providerConfigService = $this->createStub(ProviderConfigService::class);
        $providerConfigService->method('getActiveProvider')->willReturnCallback(fn() => $this->activeProvider);
        $providerConfigService->method('getSosNumber')->willReturn('+32 2 000 00 00');
        $providerConfigService->method('isSimulatedProviderActive')
            ->willReturnCallback(fn() => $this->simulatedProvider);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        // The two RedirectService calls the page makes (issue #1026): which
        // number a redirection means — the member's mobile, else the default
        // number, as the real service resolves it — and the change itself,
        // which here moves the stubbed provider the way a real one would.
        $this->redirectService = $this->createStub(RedirectService::class);
        $this->redirectService->method('resolveNumber')->willReturnCallback(
            fn(?int $memberId, int $scoutYearId): ?string => $this->stubbedNumber($memberId, $scoutYearId)
        );
        // The one the reconciler asks since #1260: the number, and who the
        // calls could not follow — resolved as the real service does.
        $this->redirectService->method('resolveDestination')->willReturnCallback(
            fn(?int $memberId, int $scoutYearId): array => $this->stubbedDestination($memberId, $scoutYearId)
        );
        $this->redirectService->method('apply')->willReturnCallback(
            function (?int $newMemberId, ?int $previousMemberId, int $scoutYearId): void {
                $this->applyCalls[] = [$newMemberId, $previousMemberId, $scoutYearId];
                if ($this->applyFailure !== null) {
                    throw $this->applyFailure;
                }
                if ($this->applyChangesTheProvider) {
                    $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(
                        true,
                        $this->stubbedNumber($newMemberId, $scoutYearId)
                    );
                }
            }
        );

        $scoutYearService = new ScoutYearService($this->pdo);
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepository);
        $this->scoutYearResolver = $scoutYearResolver;
        $this->settingService = $settingService;

        $moduleViews = dirname(__DIR__, 4) . '/modules/sos_staff/views';
        $this->twig = TestTwig::create(['sos_staff' => $moduleViews]);
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_email', 'admin@test.be');
        $this->twig->addGlobal('current_user_role', 'admin');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new SosAdminController(
            $this->twig,
            $providerConfigService,
            $this->settingsService,
            $onCallService,
            $this->redirectService,
            $sectionService,
            $schedulerService,
            $scoutYearResolver,
            $journalService,
            null,
            fn(): \DateTimeImmutable => $this->now ?? new \DateTimeImmutable()
        );

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'admin@test.be', 'admin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonRequest(array $data, string $path = '/admin/sos/x'): Request
    {
        // A planning save carries the version of the month it replaces
        // (issue #1520). Saves written as « the page as just loaded » get
        // the month's current one; the tests of a stale page pass their own.
        if (array_key_exists('cells', $data) && !array_key_exists('version', $data)
            && is_int($data['month'] ?? null) && $data['month'] >= 1 && $data['month'] <= 12
            && is_int($data['year'] ?? null) && $data['year'] >= 1 && $data['year'] <= 9999
        ) {
            $data['version'] = $this->monthVersion($data['year'], $data['month']);
        }
        $request = new RequestWithInput('POST', $path, [], [], [], [], json_encode($data));
        return $request;
    }

    private function monthVersion(int $year, int $month): string
    {
        $first = sprintf('%04d-%02d-01', $year, $month);

        return OnCallService::versionOf(
            $this->onCallRepository->findForRange($first, (new \DateTimeImmutable($first))->format('Y-m-t'))
        );
    }

    private function stubbedNumber(?int $memberId, int $scoutYearId): ?string
    {
        return $this->stubbedDestination($memberId, $scoutYearId)['number'];
    }

    /**
     * What RedirectService::resolveDestination() answers: the member's mobile
     * when it is a phone number, else the default number — and, for a mobile
     * that is there but no number, the member the calls could not follow.
     *
     * @return array{number: ?string, unreachable_member_id: ?int}
     */
    private function stubbedDestination(?int $memberId, int $scoutYearId): array
    {
        if ($this->noDestination) {
            return ['number' => null, 'unreachable_member_id' => null];
        }
        $unreachable = null;
        if ($memberId !== null) {
            foreach ($this->settingsService->getStaffOptions($scoutYearId) as $option) {
                if ((int) $option['member_id'] === $memberId) {
                    if (\Modules\SosStaff\Service\PhoneNumber::normalize($option['mobile']) !== null) {
                        return ['number' => $option['mobile'], 'unreachable_member_id' => null];
                    }
                    $unreachable = $memberId;
                }
            }
        }

        return ['number' => $this->settingsService->getDefaultNumber($scoutYearId), 'unreachable_member_id' => $unreachable];
    }

    /**
     * Puts $memberId on duty for yesterday AND today, so that the expected
     * destination is theirs whichever side of the changeover hour the test
     * happens to run on.
     */
    private function putOnDuty(int $memberId): void
    {
        foreach (['yesterday', 'today'] as $day) {
            $date = (new \DateTimeImmutable($day))->format('Y-m-d');
            $this->onCallRepository->replaceRange($date, $date, [
                new OnCallAssignment($memberId, $date, OnCallAssignment::STATE_ONCALL),
            ]);
        }
    }

    /**
     * The three sub-pages (issue #1026), each rendered through its own
     * action — what the router would do for its own path.
     *
     * @param array<string, string> $query
     */
    private function dashboard(array $query = []): string
    {
        return $this->controller->index(new Request('GET', '/admin/sos', $query, [], [], []), [])->getBody();
    }

    /**
     * @param array<string, string> $query
     */
    private function planning(array $query = []): string
    {
        return $this->controller->planning(new Request('GET', '/admin/sos/planning', $query, [], [], []), [])->getBody();
    }

    private function settingsPage(): string
    {
        return $this->controller->settings(new Request('GET', '/admin/sos/reglages', [], [], [], []), [])->getBody();
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    /**
     * @return int member_id (persistent identity)
     */
    private function createStaffduMember(
        string $totem,
        string $mobile,
        string $firstName = 'Jean',
        string $lastName = 'Dupont'
    ): int
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $staffduId = (new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo)))->ensureSection();

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted, mobile_encrypted)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $encryption->encrypt($firstName, 'member_years.first_name'),
            $encryption->encrypt($lastName, 'member_years.last_name'),
            $encryption->encrypt($totem, 'member_years.totem'), $encryption->encrypt($mobile, 'member_years.mobile'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES ('CU', 'Chef Unité', 'admin', 1)");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'CU'")->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $staffduId]);

        return $memberId;
    }

    public function testSimulationIsNamedOnEverySosPage(): void
    {
        $this->simulatedProvider = true;

        foreach ([$this->dashboard(), $this->planning(), $this->settingsPage()] as $body) {
            self::assertStringContainsString('Opérateur simulé', $body);
            self::assertStringContainsString("la vraie ligne n'est pas pilotée", $body);
        }
    }

    public function testInactiveSimulationScopesTheNoRedirectionMessageToTheSimulation(): void
    {
        $this->simulatedProvider = true;
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        self::assertStringContainsString('Dans la simulation, les appels', $this->dashboard());
    }

    public function testSimulationStillNamesAnOnCallMemberWithAnUnusableNumber(): void
    {
        $this->simulatedProvider = true;
        $this->now = new \DateTimeImmutable('2026-08-12 12:00:00');
        $member = $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');
        $default = $this->createStaffduMember('Chil', '+32470000039');
        $this->settingsService->setDefaultNumberFromMember($default);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000039');

        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 8,
                'cells' => [
                    ['member_id' => $member, 'date' => '2026-08-12', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        self::assertStringContainsString(
            "Opérateur simulé : la vraie ligne n'est pas pilotée. Attention : le GSM de Baloo (Paul Martin)",
            $decoded['message']
        );
    }

    public function testIndexRendersPage(): void
    {
        $response = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString("Gérer le téléphone d&#039;urgence", $response->getBody());
    }

    /**
     * Issue #1520: the dashboard says when the scheduler last checked the
     * line, and says loudly when it stopped.
     */
    public function testTheDashboardShowsTheLastCheckAndWhenItStopped(): void
    {
        $this->settingService->register('redirect_last_check_at', '', 'text', 'Contrôle', 'desc', 'sos_staff');
        $this->now = new \DateTimeImmutable('2026-12-14 12:00:00');

        $never = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();
        self::assertStringContainsString("Aucun contrôle automatique de la redirection n'a encore eu lieu.", $never);
        self::assertStringNotContainsString('sos-line-check-stale', $never, 'no hourly run is overdue');

        $this->settingService->setInternal('redirect_last_check_at', '2026-12-14 11:15:00', 'sos_staff');
        $fresh = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();
        self::assertStringContainsString('Dernier contrôle automatique de la redirection : le 14/12/2026 à 11:15.', $fresh);
        self::assertStringNotContainsString('sos-line-check-stale', $fresh);

        $this->settingService->setInternal('redirect_last_check_at', '2026-12-14 07:00:00', 'sos_staff');
        $stale = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();
        self::assertStringContainsString('id="sos-line-check-stale"', $stale);
        self::assertStringContainsString('Les changements de garde ne sont plus appliqués.', $stale);
        self::assertStringContainsString('date du 14/12/2026 à 07:00', $stale);
    }

    public function testWithoutAProviderEachSubPageIsOneWarningAndNothingElse(): void
    {
        $this->activeProvider = null;

        foreach (['dashboard' => $this->dashboard(), 'planning' => $this->planning(), 'settings' => $this->settingsPage()] as $page => $body) {
            $this->assertSame(1, substr_count($body, 'class="alert alert-warning"'), "{$page}: one warning, not two");
            $this->assertStringContainsString("La téléphonie n'est pas encore configurée", $body);
            $this->assertStringNotContainsString('Aucun fournisseur de téléphonie actif configuré', $body);
            foreach ([
                'sos-grid', 'sos-day-list', 'planned-transitions-list', 'sos-settings', 'sos-admin.js',
                'sos-status-banner', 'sos-page-picker',
            ] as $absent) {
                $this->assertStringNotContainsString($absent, $body, "{$page}: {$absent} has no use without a provider");
            }
        }
    }

    public function testThePageLinksToTheConfigurationOnlyForWhoeverCanOpenIt(): void
    {
        $this->activeProvider = null;

        \Core\Security\AuthSession::login(1, 'super@test.be', 'superadmin');
        foreach ([$this->dashboard(), $this->planning(), $this->settingsPage()] as $body) {
            $this->assertStringContainsString('href="/config/sos"', $body);
        }

        \Core\Security\AuthSession::login(1, 'admin@test.be', 'admin');
        foreach ([$this->dashboard(), $this->planning(), $this->settingsPage()] as $body) {
            $this->assertStringNotContainsString('href="/config/sos"', $body);
        }
    }

    public function testTheBannerSaysWhereTheCallsReallyGoToAKnownMember(): void
    {
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, $this->firstStaffMobile());

        $body = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Redirection active chez le fournisseur', $body);
        $this->assertMatchesRegularExpression(
            '/redirigés vers\s*<strong>[^<]+ — ' . preg_quote($this->firstStaffMobile(), '/') . '<\/strong>/',
            $body
        );
    }

    public function testAnUnknownNumberIsShownWithoutAnInventedName(): void
    {
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32 499 99 99 99');

        $body = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('<strong>+32 499 99 99 99</strong>', $body);
    }

    public function testAnInactiveRedirectionAndAReadErrorAreTwoDistinctStates(): void
    {
        $inactive = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('Redirection inactive chez le fournisseur', $inactive);

        $this->forwarding = new \Modules\SosStaff\Api\ProviderException('Le fournisseur ne répond pas.');
        $error = $this->controller->index(new Request('GET', '/admin/sos', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('État de la redirection illisible chez le fournisseur', $error);
        $this->assertStringContainsString('Le fournisseur ne répond pas.', $error);
        $this->assertStringNotContainsString('Redirection inactive', $error);
    }

    public function testAShortSentenceExplainsTheDefaultNumberBeforeThePlanning(): void
    {
        $body = $this->planning();

        $this->assertStringContainsString('id="sos-planning-explanation"', $body);
        $this->assertStringContainsString('sauf les jours où quelqu\'un', html_entity_decode($body, ENT_QUOTES));
        // The default number lives in Réglages now: the sentence says where.
        $this->assertStringContainsString('<a href="/admin/sos/reglages">Réglages</a>', $body);
    }

    public function testTheSettingsAreInPlainSightAndTheNotificationSwitchHasItsLabel(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $body = $this->settingsPage();

        $this->assertStringNotContainsString('accordion', $body);
        $this->assertStringContainsString('id="sos-settings"', $body);
        // The three controls, each in its place.
        $this->assertStringContainsString('id="default-number-member"', $body);
        $this->assertStringContainsString('id="default-number-save"', $body);
        $this->assertStringContainsString('id="transition-hour"', $body);
        // The switch and its label share one .form-check — the shape that
        // drew the switch over the start of the sentence put the label
        // outside it, with nothing beside the input.
        $this->assertMatchesRegularExpression(
            '/<div class="form-check form-switch">\s*<input[^>]+id="email-notifications-toggle"[^>]*>\s*'
                . '<label class="form-check-label[^"]*" for="email-notifications-toggle">Notifications de garde<\/label>/s',
            $body
        );
        $this->assertStringContainsString('quand sa garde commence', $body);
    }

    public function testThePhoneTableHasTwoColumnsAndNoSectionColumn(): void
    {
        $body = $this->planning();

        $this->assertMatchesRegularExpression(
            '/<table[^>]+id="sos-day-list"[^>]*>\s*<thead>\s*<tr>\s*<th scope="col">Date<\/th>\s*'
                . '<th scope="col">Personne de garde<\/th>\s*<\/tr>/s',
            $body
        );
    }

    public function testTheDaySheetHasAPlaceForTheDaysEventsAndThreeStatesPerMember(): void
    {
        $body = $this->planning();

        $this->assertStringContainsString('Événements ce jour-là', $body);
        $this->assertStringContainsString('id="sos-day-sheet-activity-list"', $body);
    }

    private function firstStaffMobile(): string
    {
        $options = $this->settingsService->getStaffOptions($this->scoutYearId);
        if ($options === []) {
            $this->createStaffduMember('Akela', '+32470000001');
            $options = $this->settingsService->getStaffOptions($this->scoutYearId);
        }

        return $options[0]['mobile'];
    }

    public function testThePlanningRendersSectionActivityFromTheCalendarReadApi(): void
    {
        // A regular animés section, so it survives the excluded-sections
        // filter (Staff d'U never would).
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['BAL', 'Baladins', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['BAL', $branchId, 'Baladins']);
        $sectionId = (int) $this->pdo->lastInsertId();

        // The calendar module's read Api (§7.5), stubbed at the contract:
        // the controller must render whatever activity the Api hands back,
        // without ever touching the calendar module's own classes.
        $firstOfMonth = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $lookup = new class ($sectionId, $firstOfMonth) implements \Modules\Calendar\Api\CalendarEventLookupInterface {
            public function __construct(private readonly int $sectionId, private readonly string $day)
            {
            }

            public function findEventsInWindow(
                \DateTimeInterface $windowStart,
                \DateTimeInterface $windowEnd,
                ?int $sectionId,
                \Core\Security\Role $viewerRole
            ): array {
                return [];
            }

            public function findEventById(int $eventId, \Core\Security\Role $viewerRole): ?\Modules\Calendar\Api\EventSummary
            {
                return null;
            }

            public function sectionActivityForMonth(int $year, int $month, \Core\Security\Role $viewerRole): array
            {
                return [$this->sectionId => new \Modules\Calendar\Api\SectionMonthActivity(
                    sectionId: $this->sectionId,
                    color: '#123456',
                    eventTitlesByDay: [$this->day => ['Fête des Baladins']]
                )];
            }

            public function searchUpcomingEvents(string $query, \Core\Security\Role $viewerRole, int $limit = 20): array
            {
                return [];
            }
        };
        $property = new \ReflectionProperty(SosAdminController::class, 'calendarEvents');
        $property->setValue($this->controller, $lookup);

        $body = $this->planning();

        $this->assertStringContainsString('Baladins', $body);
        $this->assertStringContainsString('Fête des Baladins', $body);
    }

    public function testUpdateDefaultNumberValidatesCsrf(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470123456');
        $response = $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $memberId, '_csrf_token' => 'bad']),
            []
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUpdateDefaultNumberPersistsMemberChoice(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470123456');
        $token = $this->csrfToken();
        $response = $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $memberId, '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('+32470123456', $this->settingsService->getDefaultNumber($this->scoutYearId));
        // Issue #2039: who was chosen before and after, never the number.
        $this->assertSame(
            [
                'previous_member_id' => null,
                'previous_effective_member_id' => $memberId,
                'new_member_id' => $memberId,
            ],
            $this->lastJournalContext('default_number_updated')
        );

        $second = $this->createStaffduMember('Baloo', '+32470123457');
        $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $second, '_csrf_token' => $token]),
            []
        );
        $this->assertSame(
            [
                'previous_member_id' => $memberId,
                'previous_effective_member_id' => $memberId,
                'new_member_id' => $second,
            ],
            $this->lastJournalContext('default_number_updated')
        );
    }

    /** Nobody chosen: the line says who the site had resolved, the one the calls leave. */
    public function testTheFirstChoiceNamesWhoReceivedTheCallsUntilThen(): void
    {
        $resolved = $this->createStaffduMember('Akela', '+32470123456');
        $chosen = $this->createStaffduMember('Baloo', '+32470123457');
        $this->assertSame($resolved, $this->settingsService->resolveDefaultNumberMemberId($this->scoutYearId));

        $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $chosen, '_csrf_token' => $this->csrfToken()]),
            []
        );

        $this->assertSame(
            ['previous_member_id' => null, 'previous_effective_member_id' => $resolved, 'new_member_id' => $chosen],
            $this->lastJournalContext('default_number_updated')
        );
    }

    /** @return array<string, mixed>|null */
    private function lastJournalContext(string $eventType): ?array
    {
        $stmt = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$eventType]);
        $context = $stmt->fetchColumn();

        return is_string($context) ? json_decode($context, true) : null;
    }

    public function testSavingTheDefaultNumberInSimulationDoesNotConfirmTheRealLine(): void
    {
        $this->simulatedProvider = true;
        $memberId = $this->createStaffduMember('Akela', '+32470123456');
        $response = $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $memberId, '_csrf_token' => $this->csrfToken()]),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        self::assertTrue($decoded['success']);
        self::assertFalse($decoded['line_ok']);
        self::assertStringContainsString('Opérateur simulé', $decoded['message']);
    }

    public function testUpdateDefaultNumberRejectsMissingMember(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->updateDefaultNumber(
            $this->jsonRequest(['_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    /**
     * getDefaultNumber() resolves whatever is stored here into the live
     * redirect target of the PUBLIC SOS line, so the member id has to be one
     * the picker actually offers — a Staff d'U member with a known mobile.
     * Unvalidated, an admin could point the unit's emergency number at any
     * member's personal phone.
     */
    public function testUpdateDefaultNumberRejectsAMemberOutsideTheStaffRoster(): void
    {
        $rosterMemberId = $this->createStaffduMember('Akela', '+32470123456');
        $token = $this->csrfToken();
        $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $rosterMemberId, '_csrf_token' => $token]),
            []
        );

        // A member with no Staff d'U function at all.
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_OUTSIDER')");
        $outsiderId = (int) $this->pdo->lastInsertId();

        $token = $this->csrfToken();
        $response = $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $outsiderId, '_csrf_token' => $token]),
            []
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getBody(), true)['success']);
        $this->assertSame(
            '+32470123456',
            $this->settingsService->getDefaultNumber($this->scoutYearId),
            'the live SOS redirect must be unchanged'
        );
    }

    public function testUpdateSettingsPersistsTransitionHour(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->updateSettings(
            $this->jsonRequest(['transition_hour' => '08:30', '_csrf_token' => $token]),
            []
        );

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $this->assertSame('08:30', $this->settingsService->getTransitionHour());
        $this->assertSame(
            ['transition_hour' => ['before' => '10:00', 'after' => '08:30']],
            $this->lastJournalContext('settings_updated')
        );
    }

    /**
     * An hour that is no hour is refused with the format to type, the
     * stored hour stays, and no settings change is journaled.
     */
    public function testUpdateSettingsRefusesAnHourThatIsNoHour(): void
    {
        $before = $this->settingsService->getTransitionHour();
        $token = $this->csrfToken();

        $response = $this->controller->updateSettings(
            $this->jsonRequest(['transition_hour' => '25:00', '_csrf_token' => $token]),
            []
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Heure invalide — format HH:MM attendu (ex : 10:00).'],
            json_decode($response->getBody(), true)
        );
        $this->assertSame($before, $this->settingsService->getTransitionHour());
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute(['settings_updated']);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testUpdateSettingsPersistsEmailToggle(): void
    {
        $token = $this->csrfToken();
        $this->controller->updateSettings(
            $this->jsonRequest(['email_notifications_enabled' => false, '_csrf_token' => $token]),
            []
        );

        $this->assertFalse($this->settingsService->isEmailNotificationsEnabled());
        $this->assertSame(
            ['email_notifications_enabled' => ['before' => true, 'after' => false]],
            $this->lastJournalContext('settings_updated')
        );
    }

    /** Nothing posted, nothing changed: no journal line saying otherwise. */
    public function testUpdateSettingsWithNothingToChangeJournalsNothing(): void
    {
        $response = $this->controller->updateSettings(
            $this->jsonRequest(['_csrf_token' => $this->csrfToken()]),
            []
        );

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $this->assertNull($this->lastJournalContext('settings_updated'));
    }

    public function testSaveOnCallPersistsAssignmentsAndSchedulesTransitions(): void
    {
        // resolveTarget() only "sees" a member marked oncall if they're
        // part of the roster order (getStaffOptions(), i.e. a real Staff
        // d'U member with a known mobile) — an arbitrary member_id with no
        // such row is silently ignored for transition purposes.
        // Before the month planned: only a transition still to come is
        // scheduled (issue #1102).
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        $token = $this->csrfToken();
        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => $memberId, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $token,
            ]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);

        $found = $this->onCallRepository->findForDate('2026-07-05');
        $this->assertCount(1, $found);
        $this->assertSame($memberId, $found[0]->memberId);

        $scheduled = $this->schedulerRepository->findByModuleAndTaskKey(OnCallService::MODULE_ID, OnCallService::TASK_KEY);
        $this->assertNotEmpty($scheduled);
    }

    /**
     * Review of #1194: a Staff d'U member whose Desk GSM is no phone number
     * stays in the grid, and saving the month keeps their duties — the save
     * rewrites the whole month from the roster, so dropping them from it
     * would delete what was recorded for them without a word.
     */
    public function testSavingTheMonthKeepsTheDutiesOfAMemberWithAnUnusableGsm(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');

        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                    ['member_id' => $baloo, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $kept = $this->onCallRepository->findForDate('2026-07-06');
        $this->assertCount(1, $kept);
        $this->assertSame($baloo, $kept[0]->memberId);
    }

    /**
     * Issue #1520: a member who left the list — here, Desk has no GSM for
     * them any more — keeps the duty already recorded when the month is
     * saved again; it used to be dropped from the posted cells and deleted
     * without a word. A day never recorded for them is not given them.
     */
    public function testSavingTheMonthKeepsTheRecordedDutyOfAMemberWhoLeftTheList(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '');
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment($baloo, '2026-07-06', OnCallAssignment::STATE_ONCALL),
        ]);

        $response = $this->saveJuly([
            ['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => $baloo, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => $baloo, 'date' => '2026-07-07', 'state' => OnCallAssignment::STATE_ONCALL],
        ]);

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $kept = $this->onCallRepository->findForDate('2026-07-06');
        $this->assertCount(1, $kept);
        $this->assertSame($baloo, $kept[0]->memberId);
        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-07'), 'never given a new duty');
    }

    /**
     * A day recorded « indisponible » for them is no way in either: posted
     * back as « de garde », the cell is dropped, not turned into a duty.
     */
    public function testAnUnavailableDayOfAMemberWhoLeftTheListIsNotTurnedIntoADuty(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '');
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment($baloo, '2026-07-06', OnCallAssignment::STATE_UNAVAILABLE),
            new OnCallAssignment($baloo, '2026-07-07', OnCallAssignment::STATE_UNAVAILABLE),
        ]);

        $this->saveJuly([
            ['member_id' => $baloo, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => $baloo, 'date' => '2026-07-07', 'state' => OnCallAssignment::STATE_UNAVAILABLE],
        ]);

        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-06'), 'never given a duty');
        $kept = $this->onCallRepository->findForDate('2026-07-07');
        $this->assertCount(1, $kept);
        $this->assertSame(OnCallAssignment::STATE_UNAVAILABLE, $kept[0]->state);
    }

    /** …and the duty is removed when the page no longer posts it — the chief's explicit choice. */
    public function testTheDutyOfAMemberWhoLeftTheListCanBeRemoved(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '');
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment($baloo, '2026-07-06', OnCallAssignment::STATE_ONCALL),
        ]);

        $this->saveJuly([
            ['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ]);

        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-06'));
    }

    /**
     * The planning shows the duty as not covered: a warning naming the
     * member, a « hors liste » column whose cells can only be emptied, the
     * day row says « Garde non assurée », and the island lists them — by id.
     */
    public function testThePlanningShowsTheDutyOfAMemberWhoLeftTheListAsNotCovered(): void
    {
        $this->now = new \DateTimeImmutable('2026-07-01 08:00:00');
        $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '', 'Paul', 'Martin');
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment($baloo, '2026-07-06', OnCallAssignment::STATE_ONCALL),
        ]);

        $body = $this->planning(['month' => '2026-07']);

        $this->assertMatchesRegularExpression('/id="sos-planning-unlisted"[^>]*>.*Baloo \(Paul Martin\)/s', $body);
        $this->assertStringContainsString('Baloo (Paul Martin) (hors liste)', $body);
        $this->assertMatchesRegularExpression(
            '/data-member-id="' . $baloo . '" data-date="2026-07-06" data-unlisted/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="sos-day-2026-07-06".*?Garde non assurée — Baloo \(Paul Martin\)/s',
            $body
        );
        $this->assertStringContainsString('"unlistedMemberIds":[' . $baloo . ']', $body);
    }

    /**
     * A member who left the list with « indisponible » days only has a
     * column, to empty it, but no duty to hand over: no warning names them.
     */
    public function testAMemberWhoLeftTheListWithUnavailableDaysOnlyIsNotWarnedAbout(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '', 'Paul', 'Martin');
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment($baloo, '2026-07-06', OnCallAssignment::STATE_UNAVAILABLE),
        ]);

        $body = $this->planning(['month' => '2026-07']);

        $this->assertStringNotContainsString('id="sos-planning-unlisted"', $body);
        $this->assertStringContainsString('Baloo (Paul Martin) (hors liste)', $body, 'the column stays, to empty it');
    }

    /** @param list<array{member_id: int, date: string, state: string}> $cells */
    private function saveJuly(array $cells): \Core\Http\Response
    {
        return $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => $cells,
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );
    }

    public function testThePlanningNamesAMemberWhoseGsmIsNoNumber(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');

        $body = $this->planning();

        $this->assertMatchesRegularExpression(
            '/id="sos-planning-unusable-mobiles"[^>]*>.*Baloo \(Paul Martin\)/s',
            $body
        );
    }

    public function testResavingTheGridDoesNotAccumulateStaleEntriesInThePlannedList(): void
    {
        // Re-saving cancels the previous month's pending transitions
        // (Service\OnCallService::cancelPendingTransitionsInRange()) but
        // that's a soft cancel (status='canceled', row kept for audit) —
        // the planned-transitions list must filter those out, or every
        // re-save appears to leave duplicate/stale rows behind.
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $token = $this->csrfToken();

        for ($i = 0; $i < 3; $i++) {
            $this->controller->saveOnCall(
                $this->jsonRequest([
                    'year' => 2026,
                    'month' => 7,
                    'cells' => [
                        ['member_id' => $memberId, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                    ],
                    '_csrf_token' => $token,
                ]),
                []
            );
        }

        // Use the transitions-only fragment, not index()'s full page — the
        // default-number dropdown also renders "Akela" once, which would
        // otherwise pollute a whole-page substring count.
        $response = $this->controller->plannedTransitions(new Request('GET', '/admin/sos/transitions', ['month' => '2026-07'], [], [], []), []);
        $body = $response->getBody();

        // Only one active pair of transitions (into Akela on the 5th, back
        // to default on the 6th) should be visible, not one pair per save.
        $this->assertSame(1, substr_count($body, 'Akela'));
    }

    /**
     * Issue #1520: a page drawn before somebody else changed the month is
     * refused, writes nothing and leaves the line alone — its month would
     * have wiped the other change out.
     */
    public function testASaveFromAPageDrawnBeforeAnotherChangeIsRefused(): void
    {
        $this->now = new \DateTimeImmutable('2026-07-05 12:00:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $drawn = $this->monthVersion(2026, 7);

        // Another tab gives the 5th to Akela.
        $this->assertTrue(json_decode($this->saveJuly([
            ['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ])->getBody(), true)['success']);
        $this->applyCalls = [];
        $journalLines = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'oncall_saved'")
            ->fetchColumn();

        // The stale tab, which never saw it, gives the 6th to Baloo.
        $response = $this->controller->saveOnCall($this->jsonRequest([
            'year' => 2026,
            'month' => 7,
            'version' => $drawn,
            'cells' => [['member_id' => $baloo, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL]],
            '_csrf_token' => $this->csrfToken(),
        ]), []);

        self::assertSame(409, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertFalse($decoded['success']);
        self::assertTrue($decoded['stale']);
        self::assertStringContainsString('modifié ailleurs entre-temps : rechargez la page', $decoded['error']);
        self::assertSame($akela, $this->onCallRepository->findForDate('2026-07-05')[0]->memberId);
        self::assertSame([], $this->onCallRepository->findForDate('2026-07-06'));
        self::assertSame([], $this->applyCalls, 'a refused save never moves the line');
        self::assertSame($journalLines, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'oncall_saved'"
        )->fetchColumn());
    }

    /** A page older than the check sends no version: it is stale too. */
    public function testASaveWithoutAVersionIsRefused(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');

        $response = $this->controller->saveOnCall($this->jsonRequest([
            'year' => 2026,
            'month' => 7,
            'version' => null,
            'cells' => [['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL]],
            '_csrf_token' => $this->csrfToken(),
        ]), []);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame([], $this->onCallRepository->findForDate('2026-07-05'));
    }

    /**
     * The answer brings the version of the month just saved — what the
     * page sends with its next save — and the page itself carries the
     * version it was drawn from.
     */
    public function testASavedMonthAnswersWithItsNewVersion(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        self::assertStringContainsString(
            '"version":"' . $this->monthVersion(2026, 7) . '"',
            $this->planning(['month' => '2026-07'])
        );

        $first = json_decode($this->saveJuly([
            ['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ])->getBody(), true);
        self::assertSame($this->monthVersion(2026, 7), $first['version']);

        $second = $this->controller->saveOnCall($this->jsonRequest([
            'year' => 2026,
            'month' => 7,
            'version' => $first['version'],
            'cells' => [],
            '_csrf_token' => $this->csrfToken(),
        ]), []);
        self::assertSame(200, $second->getStatusCode());
        self::assertSame([], $this->onCallRepository->findForDate('2026-07-05'));
    }

    /**
     * A month reaching back more than a year loses its oldest days to the
     * cleanup that follows the save: the version answered is the one of what
     * is left, so the page's next save goes through.
     */
    public function testAMonthPartlyPastTheRetentionAnswersWithTheVersionOfWhatIsLeft(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $cutoff = new \DateTimeImmutable('-1 year');
        $expired = $cutoff->modify('-1 day');
        $year = (int) $expired->format('Y');
        $month = (int) $expired->format('n');

        $first = json_decode($this->controller->saveOnCall($this->jsonRequest([
            'year' => $year,
            'month' => $month,
            'cells' => [['member_id' => $akela, 'date' => $expired->format('Y-m-d'), 'state' => OnCallAssignment::STATE_ONCALL]],
            '_csrf_token' => $this->csrfToken(),
        ]), [])->getBody(), true);
        self::assertSame([], $this->onCallRepository->findForDate($expired->format('Y-m-d')));
        self::assertSame($this->monthVersion($year, $month), $first['version']);

        $second = $this->controller->saveOnCall($this->jsonRequest([
            'year' => $year,
            'month' => $month,
            'version' => $first['version'],
            'cells' => [],
            '_csrf_token' => $this->csrfToken(),
        ]), []);
        self::assertSame(200, $second->getStatusCode());
    }

    /**
     * The journal says, for each day a save changed, who was on call before
     * and after — member ids only, never a name or a number.
     */
    public function testTheJournalKeepsWhoWasOnCallBeforeAndAfterEachChangedDay(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->saveJuly([
            ['member_id' => $akela, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => $akela, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL],
        ]);

        $this->saveJuly([
            ['member_id' => $baloo, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => $akela, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => $baloo, 'date' => '2026-07-07', 'state' => OnCallAssignment::STATE_UNAVAILABLE],
        ]);

        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'oncall_saved' ORDER BY id DESC LIMIT 1"
        )->fetchColumn(), true);
        self::assertSame(
            [['date' => '2026-07-05', 'before' => [$akela], 'after' => [$baloo]]],
            $context['changes'],
            'the 6th did not change, and a day marked unavailable is no duty'
        );
        self::assertStringNotContainsString('+3247', json_encode($context));
    }

    public function testSaveOnCallRejectsInvalidMonth(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->saveOnCall(
            $this->jsonRequest(['year' => 2026, 'month' => 13, 'cells' => [], '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testSaveOnCallIgnoresCellsWithInvalidState(): void
    {
        $token = $this->csrfToken();
        $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => 1, 'date' => '2026-07-05', 'state' => 'bogus'],
                ],
                '_csrf_token' => $token,
            ]),
            []
        );

        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-05'));
    }

    /**
     * `member_id` is a foreign key, so an id that is merely well formed
     * still reaches MySQL as an integrity violation and — before
     * SECURITY.md § 35 — an uncaught PDOException and a 500. The roster
     * this page is displaying is already in hand, and checking against
     * it is both stricter and cheaper than checking the id is a number.
     */
    public function testSaveOnCallIgnoresAMemberWhoIsNotOnTheRoster(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $token = $this->csrfToken();
        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => 999999, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $token,
            ]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success'], 'the save itself succeeds; the unknown cell is simply not in it');
        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-05'));
    }

    /**
     * A number wider than `member_id`'s INT UNSIGNED column, which is
     * what a long digit string in the grid produced.
     */
    public function testSaveOnCallIgnoresAMemberIdNoColumnCouldHold(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $token = $this->csrfToken();
        $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => '99999999999999999999', 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $token,
            ]),
            []
        );

        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-05'));
    }

    /**
     * `assignment_date` is a DATE column and took whatever the grid sent.
     * A scan put a path-traversal payload in it; MySQL refused it as an
     * uncaught exception.
     */
    public function testSaveOnCallIgnoresACellWhoseDateIsNotADate(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        $token = $this->csrfToken();
        $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => $memberId, 'date' => '../../../../etc/passwd', 'state' => OnCallAssignment::STATE_ONCALL],
                    // A NUL *inside* the value, which is what made
                    // createFromFormat raise rather than return false. A
                    // trailing one is a different case: trim() removes it,
                    // and what is left is a date (Core\Service\DateInput).
                    ['member_id' => $memberId, 'date' => "2026-07\0-05", 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $token,
            ]),
            []
        );

        $this->assertSame([], $this->onCallRepository->findForDate('2026-07-05'));
    }

    /**
     * saveMonth() replaces the whole month in one transaction: it DELETEs
     * the range, then inserts these rows. A row dated outside that range
     * would be written once and never cleared by any later save.
     */
    public function testSaveOnCallIgnoresACellOutsideTheMonthBeingSaved(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        $token = $this->csrfToken();
        $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => $memberId, 'date' => '2026-08-05', 'state' => OnCallAssignment::STATE_ONCALL],
                    ['member_id' => $memberId, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $token,
            ]),
            []
        );

        $this->assertCount(1, $this->onCallRepository->findForDate('2026-07-05'));
        $this->assertSame([], $this->onCallRepository->findForDate('2026-08-05'));
    }

    /**
     * OnCallService::saveMonth() composes the month with sprintf and used
     * to hand the result to `new DateTimeImmutable()`, which throws on
     * what a year of 99999999999 formats into.
     */
    public function testSaveOnCallRejectsAYearNoCalendarHas(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->saveOnCall(
            $this->jsonRequest(['year' => 99999999999, 'month' => 7, 'cells' => [], '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testPlannedTransitionsSortedFutureFirstWithNextHighlighted(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $schedulerService = new SchedulerService($this->schedulerRepository);
        $now = new \DateTimeImmutable();
        $today = $now->format('Y-m-d');

        $past = $now->modify('-2 hours');
        $near = $now->modify('+2 hours');
        $far = $now->modify('+4 hours');
        $schedulerService->schedule(OnCallService::MODULE_ID, OnCallService::TASK_KEY, $past, ['member_id' => $memberId], $today);
        $schedulerService->schedule(OnCallService::MODULE_ID, OnCallService::TASK_KEY, $near, ['member_id' => $memberId], $today);
        $schedulerService->schedule(OnCallService::MODULE_ID, OnCallService::TASK_KEY, $far, ['member_id' => $memberId], $today);

        $body = $this->dashboard();

        $posFar = strpos($body, $far->format('d/m/Y H:i'));
        $posNear = strpos($body, $near->format('d/m/Y H:i'));
        $posPast = strpos($body, $past->format('d/m/Y H:i'));
        $this->assertNotFalse($posFar);
        $this->assertNotFalse($posNear);
        $this->assertNotFalse($posPast);
        $this->assertLessThan($posFar, $posNear, 'the next handover must precede later handovers');
        $this->assertLessThan($posPast, $posFar, 'future entries should render above past ones');

        // Only the single nearest upcoming transition gets highlighted.
        $this->assertSame(1, substr_count($body, 'Prochain changement'));
        $highlightPos = strpos($body, 'Prochain changement');
        $this->assertGreaterThan($posNear, $highlightPos);
        $this->assertLessThan($posFar, $highlightPos);
    }

    /**
     * The list is about what is still to come: a handover scheduled for the
     * 1st of next month is the NEXT one on the 31st, and the dashboard — which
     * has no month to browse — must show it, highlighted.
     */
    public function testTheDashboardListsTheNextMonthsTransitionsToo(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $schedulerService = new SchedulerService($this->schedulerRepository);
        $nextMonth = new \DateTimeImmutable('first day of next month 10:00');
        $schedulerService->schedule(
            OnCallService::MODULE_ID,
            OnCallService::TASK_KEY,
            $nextMonth,
            ['member_id' => $memberId],
            $nextMonth->format('Y-m-d')
        );

        // Keep the dashboard's two-month window instead of loading an
        // entire term's handovers just to display its first page.
        $farAway = new \DateTimeImmutable('first day of +3 months 10:00');
        $schedulerService->schedule(
            OnCallService::MODULE_ID,
            OnCallService::TASK_KEY,
            $farAway,
            ['member_id' => $memberId],
            $farAway->format('Y-m-d')
        );

        $body = $this->dashboard();

        $this->assertStringContainsString($nextMonth->format('d/m/Y H:i'), $body);
        $this->assertStringNotContainsString($farAway->format('d/m/Y H:i'), $body);
        $this->assertSame(1, substr_count($body, 'Prochain changement'));
        $this->assertStringNotContainsString('Aucune redirection planifiée', $body);
    }

    public function testTheNextTransitionRowKeepsItsHighlightRuleInTheStylesheet(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/public/assets/css/app.css');

        $this->assertMatchesRegularExpression('/\.sos-next-transition\s*\{[^}]*background-color/', $css);
        $this->assertMatchesRegularExpression('/\.sos-next-transition\s*\{[^}]*border-left/', $css);

        // At the top level: inside an @media block it would apply on some
        // devices only (it once landed in the touch-only block). Counting
        // braces up to the rule gives its depth.
        $before = substr($css, 0, (int) strpos($css, '.sos-next-transition {'));
        $before = (string) preg_replace('~/\*.*?\*/~s', '', $before);
        $this->assertSame(
            substr_count($before, '{'),
            substr_count($before, '}'),
            '.sos-next-transition must not sit inside an @media block'
        );
    }

    /**
     * Issue #2039: the list was cut at 500 rows, canceled ones included, so
     * re-saving a distant month emptied the dashboard of the coming ones.
     */
    public function testThePlannedTransitionsAreFoundBehindHundredsOfCanceledOnes(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $soon = (new \DateTimeImmutable())->modify('+2 hours');
        $payload = (string) json_encode(['member_id' => $memberId]);
        $create = fn(\DateTimeImmutable $at): int => $this->schedulerRepository->create(
            OnCallService::MODULE_ID,
            OnCallService::TASK_KEY,
            $at->format('Y-m-d H:i:s'),
            $payload,
            $at->format('Y-m-d')
        );
        $create($soon);
        $far = new \DateTimeImmutable('first day of +7 months 10:00');
        $this->pdo->beginTransaction();
        for ($i = 0; $i < 600; $i++) {
            $this->schedulerRepository->cancel($create($far));
        }
        $this->pdo->commit();

        $body = $this->dashboard();

        $this->assertStringContainsString($soon->format('d/m/Y H:i'), $body);
        $this->assertSame(1, substr_count($body, 'Prochain changement'));
    }

    public function testPlannedTransitionsPaginateBeyondTenEntries(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $schedulerService = new SchedulerService($this->schedulerRepository);
        $now = new \DateTimeImmutable();
        $today = $now->format('Y-m-d');

        for ($i = 0; $i < 12; $i++) {
            $schedulerService->schedule(
                OnCallService::MODULE_ID,
                OnCallService::TASK_KEY,
                $now->modify("+{$i} hours"),
                ['member_id' => $memberId],
                $today
            );
        }

        $page1 = $this->dashboard();
        $this->assertStringContainsString('pagination', $page1);

        $page2 = $this->dashboard(['transitions_page' => '2']);
        $this->assertStringContainsString('pagination', $page2);
        $this->assertNotSame($page1, $page2);
    }

    public function testPlannedTransitionsAjaxEndpointRendersSamePartialAsIndex(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $schedulerService = new SchedulerService($this->schedulerRepository);
        $now = new \DateTimeImmutable();
        $today = $now->format('Y-m-d');

        for ($i = 0; $i < 12; $i++) {
            $schedulerService->schedule(
                OnCallService::MODULE_ID,
                OnCallService::TASK_KEY,
                $now->modify("+{$i} hours"),
                ['member_id' => $memberId],
                $today
            );
        }

        $response = $this->controller->plannedTransitions(
            new Request('GET', '/admin/sos/transitions', ['month' => $now->format('Y-m'), 'transitions_page' => '2'], [], [], []),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('list-group', $response->getBody());
        $this->assertStringContainsString('pagination', $response->getBody());
        // A bare fragment — no page chrome.
        $this->assertStringNotContainsString('SOS Staff', $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clockMonthRequests')]
    public function testTheClockControlsThePlanningMonthAndToday(array $query, array $expected): void
    {
        $this->now = new \DateTimeImmutable('2001-02-03 12:00:00');
        $dom = \Dom\HTMLDocument::createFromString($this->planning($query), LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS);
        $xpath = new \Dom\XPath($dom);
        $data = json_decode($xpath->evaluate('string(//*[@id="sos-admin-data"])'), true);
        $mobileToday = [];
        foreach ($xpath->query('//*[@id="sos-day-list"]/tbody/tr[contains(@class,"table-warning")]') as $row) {
            $mobileToday[] = $row->getAttribute('data-date');
        }
        $desktopToday = [];
        foreach ($xpath->query('//table[@class="sos-grid"]/tbody/tr[contains(@class,"is-today")]/td[1]') as $cell) {
            $desktopToday[] = trim($cell->textContent);
        }

        self::assertSame($expected, [
            $data['monthParam'], $xpath->evaluate('string(//*[@id="sos-day-list"]/tbody/tr[1]/@data-date)'),
            $mobileToday, $desktopToday,
        ]);
    }

    /** @return iterable<string, array{array<string, string>, array{string, string, list<string>, list<string>}}> */
    public static function clockMonthRequests(): iterable
    {
        $current = ['2001-02', '2001-02-03', ['2001-02-03'], ['Sam 3']];
        yield 'missing month' => [[], $current];
        yield 'invalid month' => [['month' => '2001-13'], $current];
        yield 'explicit month' => [['month' => '2001-03'], ['2001-03', '2001-03-01', [], []]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clockChangeoverTimes')]
    public function testTheClockControlsTheExpectedDestination(string $time, string $expectedNumber): void
    {
        $this->now = new \DateTimeImmutable('2001-02-03 ' . $time);
        $before = $this->createStaffduMember('Akela', '+32470000011');
        $after = $this->createStaffduMember('Baloo', '+32470000012');
        $default = $this->createStaffduMember('Chil', '+32470000013');
        $this->settingsService->setDefaultNumberFromMember($default);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000013');
        $this->onCallRepository->replaceRange('2001-02-01', '2001-02-28', [
            new OnCallAssignment($before, '2001-02-02', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment($after, '2001-02-03', OnCallAssignment::STATE_ONCALL),
        ]);
        $dom = \Dom\HTMLDocument::createFromString($this->dashboard(), LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS);
        $xpath = new \Dom\XPath($dom);
        preg_match('/\+32\d+/', $xpath->evaluate('string(//*[@id="sos-redirect-expected"]/strong)'), $number);

        self::assertSame([$expectedNumber, 'resync'], [
            $number[0] ?? null, $xpath->evaluate('string(//*[@id="sos-redirect-sync"]/@data-redirect-action)'),
        ]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function clockChangeoverTimes(): iterable
    {
        yield 'before changeover' => ['09:59:59', '+32470000011'];
        yield 'at changeover' => ['10:00:00', '+32470000012'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clockDutyStates')]
    public function testTheClockControlsTheDefaultWarningAndImmediateApplication(bool $onDuty): void
    {
        $this->now = new \DateTimeImmutable('2001-02-03 12:00:00');
        $member = $this->createStaffduMember('Akela', '+32470000021');
        // The real day deliberately has the opposite duty state.
        $date = $onDuty ? $this->now->format('Y-m-d') : (new \DateTimeImmutable())->format('Y-m-d');
        $this->onCallRepository->replaceRange($date, $date, [
            new OnCallAssignment($member, $date, OnCallAssignment::STATE_ONCALL),
        ]);
        if ($onDuty) {
            // The line already rings for the person on duty: changing the
            // default number has nothing to move (the check after the save
            // reads it, issue #1102).
            $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000021');
        }
        $body = $this->settingsPage();
        $response = $this->controller->updateDefaultNumber(
            $this->jsonRequest(['member_id' => $member, '_csrf_token' => $this->csrfToken()]), []
        );

        self::assertSame([!$onDuty, $onDuty ? [] : [[null, null, $this->scoutYearId]], true], [
            str_contains($body, 'id="default-number-immediate-warning"'), $this->applyCalls,
            json_decode($response->getBody(), true)['success'],
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function clockDutyStates(): iterable
    {
        yield 'on duty' => [true];
        yield 'default number' => [false];
    }

    public function testDashboardAndAjaxShowTheNextHandoverFirst(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-09 12:00:00');
        $this->scheduleTransitionTimes(['2026-11-13 10:00:00', '2026-11-10 10:00:00', '2026-11-12 10:00:00']);
        $expected = [[
            ['10/11/2026 10:00', 'à venir', true],
            ['12/11/2026 10:00', 'à venir', false],
            ['13/11/2026 10:00', 'à venir', false],
        ], false];
        $ajax = $this->controller->plannedTransitions(
            new Request('GET', '/admin/sos/transitions', ['month' => '2026-11'], [], [], []), [],
        );

        self::assertSame([$expected, $expected], [
            $this->transitionState($this->dashboard()), $this->transitionState($ajax->getBody()),
        ]);
    }

    public function testTransitionsAreOrderedBeforeAjaxPagination(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-09 12:00:00');
        $times = ['2026-11-07 10:00:00', '2026-11-08 10:00:00'];
        for ($day = 10; $day <= 22; $day++) {
            $times[] = sprintf('2026-11-%02d 10:00:00', $day);
        }
        $this->scheduleTransitionTimes(array_reverse($times));
        $second = $this->controller->plannedTransitions(
            new Request('GET', '/admin/sos/transitions', ['month' => '2026-11', 'transitions_page' => '2'], [], [], []), [],
        );
        $firstPage = [];
        for ($day = 10; $day <= 19; $day++) {
            $firstPage[] = [sprintf('%02d/11/2026 10:00', $day), 'à venir', $day === 10];
        }

        self::assertSame([[$firstPage, false], [[
            ['20/11/2026 10:00', 'à venir', false],
            ['21/11/2026 10:00', 'à venir', false],
            ['22/11/2026 10:00', 'à venir', false],
            ['08/11/2026 10:00', 'actif', false],
            ['07/11/2026 10:00', 'exécuté', false],
        ], false]], [
            $this->transitionState($this->dashboard()), $this->transitionState($second->getBody()),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transitionBoundaries')]
    public function testTransitionOrderAndBadgesAtCalendarBoundaries(string $now, array $times, array $expected): void
    {
        $this->now = new \DateTimeImmutable($now);
        $this->scheduleTransitionTimes($times);
        $ajax = $this->controller->plannedTransitions(
            new Request('GET', '/admin/sos/transitions', ['month' => $this->now->format('Y-m')], [], [], []), [],
        );

        self::assertSame([$expected, $expected], [
            $this->transitionState($this->dashboard()), $this->transitionState($ajax->getBody()),
        ]);
    }

    /** @return iterable<string, array{string, list<string>, array{list<array{string, string, bool}>, bool}}> */
    public static function transitionBoundaries(): iterable
    {
        yield 'empty' => ['2026-11-09 12:00:00', [], [[], true]];
        yield 'only past' => ['2026-11-09 12:00:00', ['2026-11-07 10:00:00', '2026-11-08 10:00:00'], [[
            ['08/11/2026 10:00', 'actif', false], ['07/11/2026 10:00', 'exécuté', false],
        ], false]];
        yield 'exact changeover time' => ['2026-11-10 10:00:00', ['2026-11-10 10:00:00', '2026-11-12 10:00:00'], [[
            ['12/11/2026 10:00', 'à venir', true], ['10/11/2026 10:00', 'actif', false],
        ], false]];
        yield 'next month' => ['2026-11-30 23:00:00', ['2026-12-02 10:00:00', '2026-11-29 10:00:00', '2026-12-01 10:00:00'], [[
            ['01/12/2026 10:00', 'à venir', true], ['02/12/2026 10:00', 'à venir', false],
            ['29/11/2026 10:00', 'actif', false],
        ], false]];
        yield 'next year' => ['2026-12-31 23:00:00', ['2027-01-02 10:00:00', '2026-12-30 10:00:00', '2027-01-01 10:00:00'], [[
            ['01/01/2027 10:00', 'à venir', true], ['02/01/2027 10:00', 'à venir', false],
            ['30/12/2026 10:00', 'actif', false],
        ], false]];
    }

    /** @param list<string> $times */
    private function scheduleTransitionTimes(array $times): void
    {
        $scheduler = new SchedulerService($this->schedulerRepository);
        foreach ($times as $time) {
            $at = new \DateTimeImmutable($time);
            $scheduler->schedule(OnCallService::MODULE_ID, OnCallService::TASK_KEY, $at, ['member_id' => null], $at->format('Y-m-d'));
        }
    }

    /** @return array{list<array{string, string, bool}>, bool} */
    private function transitionState(string $html): array
    {
        $dom = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS);
        $xpath = new \Dom\XPath($dom);
        $root = $xpath->query('//*[@id="planned-transitions-list"]')->item(0) ?? $dom;
        $rows = [];
        foreach ($xpath->query('.//ul[contains(@class,"list-group")]/li', $root) as $row) {
            $rows[] = [
                trim($xpath->evaluate('string(./div/span[contains(@class,"fw-semibold")])', $row)),
                trim($xpath->evaluate('string(./span[contains(@class,"badge")])', $row)),
                $xpath->evaluate('boolean(./div/span[normalize-space(.)="Prochain changement"])', $row),
            ];
        }

        return [$rows, str_contains($html, 'Aucune redirection planifiée.')];
    }

    // ------------------------------------------------------------------
    // The phone layout (spec §3): a day list naming who really takes the
    // calls, one edit sheet for the whole month, and the « Ma
    // disponibilité » tab.
    // ------------------------------------------------------------------

    public function testSharedTotemsAreDistinguishedInServerRenderedPlanningAndSettings(): void
    {
        $first = $this->createStaffduMember('Fennec', '+32470000001');
        $second = $this->createStaffduMember('Fennec', '+32470000002', 'Pierre', 'Martin');
        $third = $this->createStaffduMember('', '+32470000003', 'Élie', 'Wathelet');
        $this->settingsService->setDefaultNumberFromMember($first);
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $this->onCallRepository->replaceRange($today, $today, [
            new OnCallAssignment($second, $today, OnCallAssignment::STATE_ONCALL),
        ]);
        $body = $this->planning();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $body);
        $xpath = new \DOMXPath($dom);
        $labels = [$first => 'Fennec (Jean Dupont)', $second => 'Fennec (Pierre Martin)', $third => 'Élie Wathelet'];
        foreach ($labels as $id => $label) {
            $this->assertSame($label, trim($xpath->evaluate(
                'string(//*[@data-sheet-member-id="' . $id . '"]//*[@data-member-name])'
            )));
            $this->assertSame('État de ' . $label, $xpath->evaluate(
                'string(//*[@data-sheet-member-id="' . $id . '"]//fieldset/legend)'
            ));
        }
        $headers = $xpath->query('//th[contains(@class,"sos-col-header")]/span');
        $this->assertEqualsCanonicalizing(array_values($labels), array_map(
            static fn(\DOMNode $node): string => trim($node->textContent), iterator_to_array($headers)
        ));
        $this->assertSame('Fennec (Pierre Martin)', trim($xpath->evaluate(
            'string(//*[@id="sos-day-' . $today . '"]//*[@data-day-target])'
        )));
        $this->assertStringContainsString('Par défaut — Fennec (Jean Dupont)', $body);
        $settings = $this->settingsPage();
        $this->assertMatchesRegularExpression(
            '/id="default-number-preview"[^>]*>Fennec \(Jean Dupont\) \(\+32470000001\)<\/output>/',
            $settings
        );
        foreach ($labels as $label) {
            $this->assertStringContainsString($label . ' (+3247000000', $settings);
        }
        // Check the dashboard's fallback label independently of today's duty assignment.
        $this->onCallRepository->replaceRange($today, $today, []);
        $this->assertStringContainsString('Fennec (Jean Dupont)', $this->dashboard());
    }

    /**
     * Issue #1125: a stored choice that no longer holds is set aside — the
     * page shows the fallback the line now uses, says why, and lets
     * « Enregistrer » confirm it (the saved value is still the old choice).
     */
    public function testAStoredChoiceNoLongerOfferedShowsTheFallbackAndSaysWhy(): void
    {
        $former = $this->createStaffduMember('Fennec', '+32470000001');
        $fallback = $this->createStaffduMember('Fennec', '+32470000002', 'Pierre', 'Martin');
        $this->settingsService->setDefaultNumberFromMember($former);
        $stmt = $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = NULL WHERE member_id = ?');
        $stmt->execute([$former]);

        $body = $this->settingsPage();
        preg_match('/id="default-number-preview"[^>]*>(.*?)<\/output>/s', $body, $preview);
        $this->assertSame('Fennec (Pierre Martin) (+32470000002)', $preview[1] ?? '');
        $this->assertStringContainsString('id="default-number-stale-warning"', $body);
        $this->assertMatchesRegularExpression('/data-saved-value="' . $former . '"/', $body);
        $this->assertSame($fallback, $this->settingsService->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    /**
     * Issue #1125: a Staff d'U member whose Desk GSM is no phone number is
     * named on the settings page, and offered nowhere.
     */
    public function testTheSettingsPageNamesAGsmThatIsNoNumber(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');

        $body = $this->settingsPage();

        $this->assertMatchesRegularExpression('/id="sos-unusable-mobiles"[^>]*>.*Baloo \(Paul Martin\)/s', $body);
        $this->assertStringNotContainsString('0470 12 34', $body);
    }

    /**
     * Review of #1194: every Staff d'U GSM is unusable and a default had
     * been chosen. The page says the numbers are invalid, not missing, and
     * still says the stored choice no longer holds — the urgent attention
     * point sends the chef d'unité here.
     */
    public function testWhenEveryGsmIsUnusableTheSettingsPageSaysSoAndKeepsTheStaleWarning(): void
    {
        $baloo = $this->createStaffduMember('Baloo', '+32470000002', 'Paul', 'Martin');
        $this->settingsService->setDefaultNumberFromMember($baloo);
        $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = ? WHERE member_id = ?')
            ->execute([(new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)))->encrypt('0470 12 34', 'member_years.mobile'), $baloo]);

        $body = $this->settingsPage();

        $this->assertMatchesRegularExpression('/id="default-number-none"[^>]*>.*GSM valide dans Desk/s', $body);
        $this->assertStringNotContainsString("n'a de numéro de mobile enregistré", $body);
        $this->assertStringContainsString('id="default-number-stale-warning"', $body);
    }

    public function testThePlanningNamesThePersonWhoActuallyReceivesTheCallsOnADay(): void
    {
        // After the changeover hour, so today's duty is the one in force
        // (before it, yesterday's is — see the morning test below).
        $this->now = new \DateTimeImmutable('today 12:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $today = $this->now->format('Y-m-d');
        $this->onCallRepository->replaceRange($today, $today, [
            new OnCallAssignment($akela, $today, OnCallAssignment::STATE_ONCALL),
        ]);

        $body = $this->planning();

        $this->assertStringContainsString('sos-day-list', $body);
        $this->assertStringContainsString('data-date="' . $today . '"', $body);
        $this->assertStringContainsString('Akela', $body);
    }

    /**
     * Module spec §2.6: several people can be marked on call the same day
     * and the ROSTER ORDER decides who receives the calls. The page must
     * name that person and flag the day, never name whoever was clicked
     * last — the resolution lives in OnCallService, not in the template.
     */
    public function testThePlanningFlagsADayWithSeveralPeopleMarkedOnCall(): void
    {
        $first = $this->createStaffduMember('Akela', '+32470000001');
        $second = $this->createStaffduMember('Baloo', '+32470000002');
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $this->onCallRepository->replaceRange($today, $today, [
            new OnCallAssignment($second, $today, OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment($first, $today, OnCallAssignment::STATE_ONCALL),
        ]);

        $body = $this->planning();

        // The flag is drawn on every row and hidden with `d-none` — a
        // visible one is the one without it.
        $this->assertStringContainsString('class="bi bi-people"', $body);
        // The roster sorts Akela before Baloo, and the FIRST one is who
        // the calls actually reach.
        $this->assertMatchesRegularExpression(
            '/data-date="' . preg_quote($today, '/') . '"[^>]*>.*?data-day-target>\\s*Akela/s',
            $body
        );
    }

    public function testThePlanningDoesNotFlagADayWithASingleOnCall(): void
    {
        // After the changeover hour, so today's duty is the one in force
        // (before it, yesterday's is — see the morning test below).
        $this->now = new \DateTimeImmutable('today 12:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $today = $this->now->format('Y-m-d');
        $this->onCallRepository->replaceRange($today, $today, [
            new OnCallAssignment($akela, $today, OnCallAssignment::STATE_ONCALL),
        ]);

        $body = $this->planning();

        $this->assertStringNotContainsString('class="bi bi-people"', $body);
        $this->assertStringContainsString('class="bi bi-people d-none"', $body);
    }

    public function testThePlanningShowsTheDefaultNumberHolderOnADayWithNoOnCall(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $body = $this->planning();

        $this->assertStringContainsString('Par défaut — Akela', $body);
    }

    /**
     * The running month starts at today: past days are not editable in
     * practice and pushing the useful part of the list off the first two
     * screens is the defect this layout exists to fix. Only the phone
     * layout is trimmed — the desktop grid still renders the whole month.
     */
    public function testThePlanningStartsTheCurrentMonthAtTodayOnThePhoneLayoutOnly(): void
    {
        $now = new \DateTimeImmutable();
        if ((int) $now->format('j') < 3) {
            $this->markTestSkipped('No past day in the current month to assert on.');
        }
        // A roster member, so the desktop grid actually has cells to
        // compare the trimmed phone list against.
        $this->createStaffduMember('Akela', '+32470000001');
        $firstOfMonth = $now->format('Y-m-01');

        $body = $this->planning();

        $this->assertStringNotContainsString('id="sos-day-' . $firstOfMonth . '"', $body);
        // The desktop grid is untouched: it still carries a cell for the
        // first of the month.
        $this->assertStringContainsString('data-date="' . $firstOfMonth . '"', $body);
    }

    public function testThePlanningShowsAnotherMonthWhole(): void
    {
        $other = (new \DateTimeImmutable())->modify('first day of next month');

        $body = $this->planning(['month' => $other->format('Y-m')]);

        $this->assertStringContainsString('id="sos-day-' . $other->format('Y-m-d') . '"', $body);
    }

    /**
     * Issue #1024: on a phone the day sheet is the whole screen, not
     * Bootstrap's 30vh strip. The rule is a stylesheet's and the browser
     * scenario measures it; these two keep it from being unwired on every
     * push: the sheet asks for the class, the class exists, and the day
     * and the way back sit in the header, outside the scrolling body.
     */
    public function testTheDaySheetAsksForTheFullScreenHeightAndKeepsTheDayAndTheWayBackInView(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $body = $this->planning();

        $this->assertMatchesRegularExpression(
            '/<div class="offcanvas offcanvas-bottom sos-day-sheet d-md-none"[^>]*id="sos-day-sheet"/',
            $body
        );
        $this->assertSame(
            1,
            preg_match(
                '/<div class="offcanvas-header[^"]*">(.*?)<\/div>\s*<div class="offcanvas-body">/s',
                $body,
                $header
            ),
            'the header closes before the scrolling body opens'
        );
        $this->assertStringContainsString('id="sos-day-sheet-title"', $header[1]);
        $this->assertMatchesRegularExpression('/<button[^>]*data-bs-dismiss="offcanvas"[^>]*>.*?Fermer\s*<\/button>/s', $header[1]);
        // Bootstrap pushes only its own .btn-close to the far edge of the
        // header: a labelled button has to ask for it, or it sits against the
        // title instead of at the right (seen on a phone).
        $this->assertMatchesRegularExpression('/<button[^>]*class="[^"]*\bms-auto\b[^"]*"[^>]*data-bs-dismiss/', $header[1]);
    }

    /**
     * Today's row on the phone list: Bootstrap's `.table-warning` is a pale
     * yellow with black text in EVERY theme, while the row's « Par défaut —
     * … » line is `text-body-secondary`, light grey in the dark theme — light
     * grey on pale yellow, unreadable. The row takes the theme's own subtle
     * warning colours, so they change together. (The browser scenario
     * measures the contrast; this keeps the rule from being dropped.)
     */
    public function testTodaysRowTakesTheThemesOwnWarningColoursNotBootstrapsFixedYellow(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/public/assets/css/app.css');

        $this->assertSame(1, preg_match('/\.sos-day-row\.table-warning\s*\{([^}]*)\}/', $css, $rule));
        $this->assertMatchesRegularExpression('/--bs-table-bg:\s*var\(--bs-warning-bg-subtle\)/', $rule[1]);
        $this->assertMatchesRegularExpression('/--bs-table-color:\s*var\(--bs-body-color\)/', $rule[1]);
        // Still marked the way the script and the scenarios look for it.
        $this->createStaffduMember('Akela', '+32470000001');
        $this->assertStringContainsString('table-warning', $this->planning());
    }

    public function testTheFullScreenRuleOfTheDaySheetIsInTheStylesheet(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/public/assets/css/app.css');

        $this->assertMatchesRegularExpression('/\.sos-day-sheet\s*\{[^}]*--bs-offcanvas-height:\s*100%/', $css);
        $this->assertMatchesRegularExpression(
            '/@supports \(height: 100dvh\)\s*\{\s*\.sos-day-sheet\s*\{[^}]*--bs-offcanvas-height:\s*100dvh/',
            $css
        );
    }

    public function testThePlanningRendersOneEditSheetForTheWholeMonth(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $body = $this->planning();

        $this->assertSame(1, substr_count($body, 'id="sos-day-sheet"'));
        $this->assertSame(1, substr_count($body, 'data-sheet-member-id="'));
        // Three states, named in words rather than ✓ / ✗ / —.
        $this->assertStringContainsString('>Garde</button>', $body);
        $this->assertStringContainsString('>Indispo</button>', $body);
        $this->assertStringContainsString('>Rien</button>', $body);
    }

    /**
     * The day button is named by what it shows — who receives the calls —
     * never by an aria-label that would hide it from a screen reader; the
     * row header already says which day it is.
     */
    public function testADayButtonIsNamedByItsRecipientNotByADateLabel(): void
    {
        $body = $this->planning();

        $this->assertSame(1, preg_match('/<tr class="sos-day-row[^"]*".*?<button[^>]*>(.*?)<\/button>/s', $body, $m));
        $this->assertStringNotContainsString('Modifier les gardes du', $body);
        $this->assertStringContainsString('data-day-target', $m[1]);
        $this->assertStringContainsString('<span class="visually-hidden">— modifier les gardes</span>', $m[1]);
    }

    /**
     * « Ma disponibilité » is gone (issue #1026): it was never a rule, the
     * planning edits everybody, and it does not become a fourth sub-page.
     * A bookmark that still says `?tab=me` simply opens the planning.
     */
    public function testThereIsNoMyAvailabilityViewAnyMore(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        foreach ([$this->planning(), $this->planning(['tab' => 'me'])] as $body) {
            $this->assertStringNotContainsString('Ma disponibilité', $body);
            $this->assertStringNotContainsString('id="sos-my-availability"', $body);
            $this->assertStringNotContainsString('id="sos-mobile-tabs"', $body);
        }
    }

    /**
     * One legend, since the dots now mean one thing: who receives the
     * calls — including the default number, the most common day.
     */
    public function testThePlanningLegendExplainsTheDots(): void
    {
        $body = $this->planning();
        $this->assertSame(1, preg_match('/<p[^>]+id="sos-legend"[^>]*>(.*?)<\/p>/s', $body, $m));

        $this->assertSame(
            "quelqu'un de garde numéro par défaut aucun numéro",
            trim((string) preg_replace('/\s+/', ' ', strip_tags($m[1])))
        );
    }

    /**
     * The JSON island carries dates, member ids and duty states — never a
     * phone number, and never a name either (AGENTS.md § Security
     * checklist). The names the phone layout shows are rendered
     * server-side, and read back out of the DOM by sos-admin.js.
     */
    public function testTheJsonIslandCarriesNoPhoneNumberAndNoName(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470111222');
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $this->onCallRepository->replaceRange($today, $today, [
            new OnCallAssignment($akela, $today, OnCallAssignment::STATE_ONCALL),
        ]);

        $body = $this->planning();

        $start = strpos($body, 'id="sos-admin-data"');
        $this->assertNotFalse($start);
        $island = substr($body, $start, strpos($body, '</script>', $start) - $start);

        $this->assertStringNotContainsString('+32470111222', $island);
        $this->assertStringNotContainsString('Akela', $island);
        $this->assertStringContainsString('orderedMemberIds', $island);
    }

    // ------------------------------------------------------------------
    // §4b — the default-number warning is conditional.
    // ------------------------------------------------------------------

    public function testDefaultNumberWarningIsShownWhenTodayHasNoOnCall(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $body = $this->settingsPage();

        $this->assertStringContainsString('default-number-immediate-warning', $body);
        $this->assertStringContainsString("Aujourd'hui n'a pas de garde attribuée", $body);
    }

    /**
     * The person on duty today has a Desk GSM that is no phone number: the
     * default number governs, so saving a new one moves the line at once and
     * the warning must say so — « personne de garde » is not enough to hide it
     * (issue #1260, review of #1375).
     */
    public function testDefaultNumberWarningIsShownWhenTheOnCallHasAnUnusableGsm(): void
    {
        $this->now = new \DateTimeImmutable('today 12:00');
        $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34');
        $this->putOnDuty($baloo);

        $body = $this->settingsPage();

        $this->assertStringContainsString('default-number-immediate-warning', $body);
    }

    public function testDefaultNumberWarningIsHiddenWhenTodayHasAnOnCall(): void
    {
        // After the changeover hour, so today's duty is the one in force
        // (before it, yesterday's is — see the morning test below).
        $this->now = new \DateTimeImmutable('today 12:00');
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $today = $this->now->format('Y-m-d');
        $this->onCallRepository->replaceRange($today, $today, [
            new OnCallAssignment($akela, $today, OnCallAssignment::STATE_ONCALL),
        ]);

        $body = $this->settingsPage();

        $this->assertStringNotContainsString('default-number-immediate-warning', $body);
    }

    // ------------------------------------------------------------------
    // Issue #1026 — three sub-pages.
    // ------------------------------------------------------------------

    /**
     * @return array<int, array{href: string, selected: bool}>
     */
    private function railOf(string $body): array
    {
        $this->assertSame(1, preg_match('/<nav class="nav-rail" id="sos-page-picker".*?<\/nav>/s', $body, $nav));
        preg_match_all('/<a href="([^"]+)"[^>]*data-selected="(true|false)"/s', $nav[0], $links, PREG_SET_ORDER);

        return array_map(
            static fn(array $link) => ['href' => $link[1], 'selected' => $link[2] === 'true'],
            $links
        );
    }

    public function testEverySubPageOffersTheThreeSubPagesInOrderAndMarksItsOwn(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        foreach ([
            0 => $this->dashboard(),
            1 => $this->planning(),
            2 => $this->settingsPage(),
        ] as $current => $body) {
            $rail = $this->railOf($body);

            $this->assertSame(
                ['/admin/sos', '/admin/sos/planning', '/admin/sos/reglages'],
                array_column($rail, 'href')
            );
            $this->assertSame(
                [$current === 0, $current === 1, $current === 2],
                array_column($rail, 'selected'),
                'only the page being drawn is selected'
            );
            $this->assertMatchesRegularExpression(
                '/Tableau de bord<\/span>.*Planning<\/span>.*Réglages<\/span>/s',
                $body
            );
        }
    }

    public function testTheDashboardShowsTheCurrentRedirectionThenThePlannedOnesAndNothingElse(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $body = $this->dashboard();

        $banner = strpos($body, 'id="sos-status-banner"');
        $planned = strpos($body, 'id="planned-transitions-list"');
        $this->assertNotFalse($banner);
        $this->assertNotFalse($planned);
        $this->assertLessThan($planned, $banner, '« Redirection actuelle » comes first');
        $this->assertStringContainsString('Redirections planifiées', $body);

        foreach (['sos-day-list', 'sos-grid', 'sos-day-sheet', 'sos-settings', 'default-number-member'] as $elsewhere) {
            $this->assertStringNotContainsString($elsewhere, $body, "{$elsewhere} lives on another sub-page");
        }
    }

    public function testThePlanningAndTheSettingsKeepTheirOwnBlocksOnly(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $planning = $this->planning();
        $settings = $this->settingsPage();

        foreach (['sos-day-list', 'sos-grid', 'sos-day-sheet', 'oncall-save-status'] as $present) {
            $this->assertStringContainsString($present, $planning);
            $this->assertStringNotContainsString($present, $settings);
        }
        foreach (['sos-status-banner', 'planned-transitions-list', 'default-number-member', 'sos-settings'] as $absent) {
            $this->assertStringNotContainsString($absent, $planning, "{$absent} is not the planning's");
        }
        foreach (['sos-status-banner', 'planned-transitions-list'] as $absent) {
            $this->assertStringNotContainsString($absent, $settings, "{$absent} is not the settings'");
        }
    }

    public function testTheOldAddressWithAMonthStillLandsOnThatMonthOfThePlanning(): void
    {
        $response = $this->controller->index(
            new Request('GET', '/admin/sos', ['month' => '2026-11'], [], [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/sos/planning?month=2026-11', $response->getHeaders()['Location'] ?? null);
    }

    public function testTheMonthNavigationStaysOnThePlanning(): void
    {
        $body = $this->planning(['month' => '2026-11']);

        $this->assertStringContainsString('href="/admin/sos/planning?month=2026-10"', $body);
        $this->assertStringContainsString('href="/admin/sos/planning?month=2026-12"', $body);
    }

    // ------------------------------------------------------------------
    // Issue #1026 — « Redirection actuelle » and its one correction.
    // ------------------------------------------------------------------

    public function testAnInactiveRedirectionWithAnExpectedDestinationOffersToReactivateIt(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $body = $this->dashboard();

        $this->assertStringContainsString('Réactiver la redirection', $body);
        $this->assertStringContainsString('data-redirect-action="reactivate"', $body);
        $this->assertStringNotContainsString('Resynchroniser la redirection', $body);
        $this->assertStringContainsString('+32470000001', $body, 'the expected destination is named');
    }

    public function testARedirectionOnAnotherNumberOffersToResynchronizeIt(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32 499 99 99 99');

        $body = $this->dashboard();

        $this->assertStringContainsString('Resynchroniser la redirection', $body);
        $this->assertStringContainsString('data-redirect-action="resync"', $body);
        $this->assertStringNotContainsString('Réactiver la redirection', $body);
    }

    public function testAConformRedirectionHasNoCorrectionButton(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001');

        $body = $this->dashboard();

        $this->assertStringContainsString('Redirection active chez le fournisseur', $body);
        $this->assertStringNotContainsString('sos-redirect-sync', $body);
        $this->assertStringNotContainsString('sos-redirect-expected', $body);
    }

    public function testAnUnreadableProviderIsNotPresentedAsACorrectableMisalignment(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ProviderException('Le fournisseur ne répond pas.');

        $body = $this->dashboard();

        $this->assertStringContainsString('État de la redirection illisible', $body);
        $this->assertStringNotContainsString('sos-redirect-sync', $body);
        $this->assertStringNotContainsString('sos-redirect-no-destination', $body);
    }

    public function testWithNoValidDestinationThePageSaysSoInsteadOfOfferingACorrection(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->noDestination = true;
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $body = $this->dashboard();

        $this->assertStringNotContainsString('sos-redirect-sync', $body);
        $this->assertStringContainsString('id="sos-redirect-no-destination"', $body);
    }

    public function testTheExpectedDestinationIsTheMemberOnDutyThenTheDefaultNumber(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000009');

        // Nobody on duty: the default number (the roster's first member).
        $this->assertMatchesRegularExpression(
            '/id="sos-redirect-expected".*?<strong>[^<]*\+32470000001<\/strong>/s',
            $this->dashboard()
        );

        // An explicit duty wins over the default number.
        $this->putOnDuty($baloo);
        $this->assertMatchesRegularExpression(
            '/id="sos-redirect-expected".*?<strong>[^<]*\+32470000002<\/strong>/s',
            $this->dashboard()
        );

        // And the duty holder's own number is conform: no button.
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000002');
        $this->assertStringNotContainsString('sos-redirect-sync', $this->dashboard());
        $this->assertNotSame(0, $akela);
    }

    // ------------------------------------------------------------------
    // Issue #1026 — the correction itself.
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $extra whatever else a hostile client might send
     * @return array<string, mixed> the decoded answer, status code under `_status`
     */
    private function resynchronize(array $extra = [], ?string $token = null): array
    {
        $response = $this->controller->resynchronizeRedirect(
            $this->jsonRequest($extra + ['_csrf_token' => $token ?? $this->csrfToken()], '/admin/sos/redirection'),
            []
        );

        return json_decode($response->getBody(), true) + ['_status' => $response->getStatusCode()];
    }

    public function testTheCorrectionRefusesARequestWithoutAValidCsrfToken(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $answer = $this->resynchronize([], 'bad');

        $this->assertSame(403, $answer['_status']);
        $this->assertSame([], $this->applyCalls);
    }

    public function testReactivatingAnInactiveRedirectionIsAnnouncedOnlyOnceTheProviderReadsBackRight(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $answer = $this->resynchronize();

        $this->assertSame(200, $answer['_status']);
        $this->assertTrue($answer['success']);
        $this->assertSame('Redirection réactivée et vérifiée.', $answer['message']);
        $this->assertCount(1, $this->applyCalls);
        // The block comes back drawn from what the provider NOW says, with
        // no correction left to offer.
        $this->assertStringContainsString('Redirection active chez le fournisseur', $answer['html']);
        $this->assertStringContainsString('+32470000001', $answer['html']);
        $this->assertStringNotContainsString('sos-redirect-sync', $answer['html']);
    }

    public function testResynchronizingAWrongNumberSaysSo(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000009');

        $answer = $this->resynchronize();

        $this->assertTrue($answer['success']);
        $this->assertSame('Redirection resynchronisée et vérifiée.', $answer['message']);
    }

    public function testTheDestinationComesFromTheServerNeverFromTheRequest(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);
        $this->putOnDuty($akela);

        // A hostile body: a number, a member, a month, an action.
        $answer = $this->resynchronize([
            'number' => '+32400000000',
            'member_id' => $baloo,
            'month' => '2030-01',
            'action' => 'resync',
        ]);

        $this->assertTrue($answer['success']);
        $this->assertCount(1, $this->applyCalls);
        $this->assertSame($akela, $this->applyCalls[0][0], 'the duty holder, as the planning says');
        $this->assertEquals(
            new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001'),
            $this->forwarding
        );
    }

    public function testTheDefaultNumberIsTheDestinationWhenNobodyIsOnDuty(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000009');

        $answer = $this->resynchronize();

        $this->assertTrue($answer['success']);
        $this->assertNull($this->applyCalls[0][0], 'no member: apply() resolves the default number');
        $this->assertEquals(new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001'), $this->forwarding);
    }

    public function testTheMemberTheLineIsLeavingIsPassedOnSoTheyAreToldTheirDutyEnded(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->putOnDuty($baloo);
        // The line is still on Akela's phone.
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001');

        $this->resynchronize();

        $this->assertSame([[$baloo, $akela, $this->scoutYearId]], $this->applyCalls);
    }

    public function testSimulationNeverReturnsARealLineConformanceMessage(): void
    {
        $this->simulatedProvider = true;
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001');

        $answer = $this->resynchronize();

        self::assertTrue($answer['success']);
        self::assertStringContainsString('Opérateur simulé', $answer['message']);
        self::assertStringNotContainsString('conforme', $answer['message']);
        self::assertStringContainsString('Redirection simulée active', $answer['html']);
        self::assertSame([], $this->applyCalls);
    }

    public function testNothingIsDoneWhenTheRedirectionIsAlreadyConform(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001');

        $answer = $this->resynchronize();

        $this->assertTrue($answer['success']);
        $this->assertSame('La redirection est déjà conforme.', $answer['message']);
        $this->assertSame([], $this->applyCalls);
    }

    /**
     * Issue #1125 (review of #1194): the operator spells the number its own
     * way and Desk another — the same number is no misalignment, neither on
     * the dashboard nor for « Resynchroniser ».
     */
    public function testTheSameNumberInAnotherSpellingIsAlreadyConform(): void
    {
        $this->createStaffduMember('Akela', '0470 00 00 01');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '0032470000001');

        $body = $this->dashboard();
        $answer = $this->resynchronize();

        $this->assertStringNotContainsString('data-redirect-action="resync"', $body);
        $this->assertTrue($answer['success']);
        $this->assertSame('La redirection est déjà conforme.', $answer['message']);
        $this->assertSame([], $this->applyCalls);
    }

    /**
     * Issue #1260 (which replaces the #1194 rule that offered no correction):
     * the member on duty has a Desk GSM that is no phone number. The calls
     * are due on the DEFAULT number, so the dashboard offers to put the line
     * there — and says whose GSM to correct, never the number.
     */
    public function testAnUnusableGsmOnDutyPutsTheCallsOnTheDefaultNumberAndNamesWhoseGsmToCorrect(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');
        $this->putOnDuty($baloo);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000009');

        $body = $this->dashboard();
        $answer = $this->resynchronize();

        $this->assertStringContainsString('data-redirect-action="resync"', $body);
        $this->assertMatchesRegularExpression('/id="sos-redirect-unreachable"[^>]*>.*Baloo \(Paul Martin\)/s', $body);
        $this->assertDoesNotMatchRegularExpression('/id="sos-redirect-expected"[^>]*>.*Baloo/s', $body);
        $this->assertStringNotContainsString('0470 12 34', $body);
        $this->assertTrue($answer['success']);
        $this->assertCount(1, $this->applyCalls, 'The line is put on the number the planning means, not left alone.');
    }

    /** Nothing to correct, and the page still says why the duty phone is not ringing. */
    public function testAnUnusableGsmOnDutyIsStillNamedWhenTheLineAlreadySitsOnTheDefaultNumber(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');
        $this->putOnDuty($baloo);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000001');

        $body = $this->dashboard();

        $this->assertStringNotContainsString('data-redirect-action=', $body);
        $this->assertMatchesRegularExpression('/id="sos-redirect-unreachable"[^>]*>.*Baloo \(Paul Martin\)/s', $body);
        $this->assertStringNotContainsString('0470 12 34', $body);
    }

    public function testAnUnreadableProviderRefusesTheCorrectionRatherThanGuessing(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ProviderException('Le fournisseur ne répond pas.');

        $answer = $this->resynchronize();

        $this->assertSame(409, $answer['_status']);
        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('Le fournisseur ne répond pas.', $answer['error']);
        $this->assertSame([], $this->applyCalls);
    }

    public function testNoValidDestinationRefusesTheCorrection(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->noDestination = true;
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $answer = $this->resynchronize();

        $this->assertSame(409, $answer['_status']);
        $this->assertFalse($answer['success']);
        $this->assertSame([], $this->applyCalls);
    }

    /**
     * Someone IS on duty, their Desk GSM is no phone number and no member can
     * stand in as the default number: the answer names whose GSM to correct
     * instead of claiming nobody is on duty (issue #1260, review of #1375).
     */
    public function testAnUnusableGsmWithNoDefaultNumberNamesWhoseGsmToCorrectInsteadOfSayingNobodyIsOnDuty(): void
    {
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');
        $this->putOnDuty($baloo);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $answer = $this->resynchronize();

        $this->assertSame(409, $answer['_status']);
        $this->assertStringContainsString('Baloo (Paul Martin)', $answer['error']);
        $this->assertStringContainsString('Corrigez le GSM dans Desk', $answer['error']);
        $this->assertStringNotContainsString("ni garde aujourd'hui", $answer['error']);
        $this->assertStringNotContainsString('0470 12 34', $answer['error']);
        $this->assertSame([], $this->applyCalls);
    }

    public function testTheSaveAnswerNamesWhoseGsmToCorrectWhenNobodyCanTakeTheCalls(): void
    {
        $this->now = new \DateTimeImmutable('2026-08-12 12:00:00');
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34', 'Paul', 'Martin');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 8,
                'cells' => [['member_id' => $baloo, 'date' => '2026-08-12', 'state' => OnCallAssignment::STATE_ONCALL]],
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        self::assertTrue($decoded['success'], 'the planning itself is saved');
        self::assertStringContainsString('Baloo (Paul Martin)', $decoded['message']);
        self::assertStringContainsString('aucun numéro par défaut', $decoded['message']);
        self::assertStringNotContainsString("personne n'est de garde", $decoded['message']);
        self::assertStringNotContainsString('0470 12 34', $decoded['message']);
    }

    public function testNoProviderRefusesTheCorrection(): void
    {
        $this->activeProvider = null;

        $answer = $this->resynchronize();

        $this->assertSame(409, $answer['_status']);
        $this->assertFalse($answer['success']);
        $this->assertSame([], $this->applyCalls);
    }

    public function testAFailedChangeIsNeverAnnouncedAsASuccess(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);
        $this->applyFailure = new \Modules\SosStaff\Service\SosException('Le changement de redirection du numéro SOS a échoué.');

        $answer = $this->resynchronize();

        $this->assertSame(502, $answer['_status']);
        $this->assertFalse($answer['success']);
        $this->assertSame('Le changement de redirection du numéro SOS a échoué.', $answer['error']);
        $this->assertArrayNotHasKey('message', $answer);
    }

    public function testAnAcknowledgedChangeThatTheProviderDoesNotReflectIsNotASuccess(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);
        // apply() returns without error, and the provider still says « inactive ».
        $this->applyChangesTheProvider = false;

        $answer = $this->resynchronize();

        $this->assertSame(502, $answer['_status']);
        $this->assertFalse($answer['success']);
        $this->assertStringContainsString("n'a pas pu être vérifiée", $answer['error']);
        $this->assertArrayNotHasKey('html', $answer, 'the block on screen is left as it was');
    }

    public function testTheCorrectionNeitherRewritesThePlanningNorMovesScheduledTransitions(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->putOnDuty($baloo);
        $this->schedulerRepository->create(
            OnCallService::MODULE_ID,
            OnCallService::TASK_KEY,
            (new \DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'),
            json_encode(['member_id' => $akela]) ?: null,
            (new \DateTimeImmutable('+2 days'))->format('Y-m-d')
        );
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);
        $before = $this->schedulerRepository->findByModuleAndTaskKey(OnCallService::MODULE_ID, OnCallService::TASK_KEY);
        $duties = $this->onCallRepository->findForRange(
            (new \DateTimeImmutable('yesterday'))->format('Y-m-d'),
            (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')
        );

        $this->assertTrue($this->resynchronize()['success']);

        $this->assertEquals(
            $before,
            $this->schedulerRepository->findByModuleAndTaskKey(OnCallService::MODULE_ID, OnCallService::TASK_KEY)
        );
        $this->assertEquals(
            $duties,
            $this->onCallRepository->findForRange(
                (new \DateTimeImmutable('yesterday'))->format('Y-m-d'),
                (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')
            )
        );
    }

    public function testTheManualRequestIsJournaled(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(false, null);

        $this->resynchronize();

        $rows = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE category = 'sos_staff' AND event_type = 'redirect_manual_requested'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('Réactivation manuelle de la redirection demandée', $rows[0]['description']);
        // A member id, never a phone number (SECURITY.md §11).
        $this->assertSame(['member_id' => null], json_decode((string) $rows[0]['context'], true));
        $this->assertStringNotContainsString('+32470000001', (string) $rows[0]['context']);
        $this->assertNotSame(0, $akela);
    }

    /**
     * RBAC boundary for /admin/sos (Espace chefs d'U, role_min admin):
     * admin -> 200, intendant -> 403.
     */
    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/admin/sos', SosAdminController::class, 'index', 'admin');
        $router->addRoute('GET', '/admin/sos/planning', SosAdminController::class, 'planning', 'admin');
        $router->addRoute('GET', '/admin/sos/reglages', SosAdminController::class, 'settings', 'admin');
        $router->addRoute('POST', '/admin/sos/redirection', SosAdminController::class, 'resynchronizeRedirect', 'admin');

        $configFile = sys_get_temp_dir() . '/test_sos_admin_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, $this->twig, $config);
        $fc->registerController(SosAdminController::class, $this->controller);

        return $fc;
    }

    public function testAdminGetsPage(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');

        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/sos', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testIntendantIsDenied(): void
    {
        AuthSession::login(1, 'intendant@test.be', 'intendant');

        $response = $this->buildFrontController()->handle(new Request('GET', '/admin/sos', [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * The permissions are the ones the single page had: every sub-page, and
     * the correction, are for the chef d'unité and above.
     */
    public function testEverySubPageAndTheCorrectionKeepTheSamePermissions(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');
        foreach (['/admin/sos/planning', '/admin/sos/reglages'] as $path) {
            $this->assertSame(
                200,
                $this->buildFrontController()->handle(new Request('GET', $path, [], [], [], []))->getStatusCode(),
                $path
            );
        }

        AuthSession::login(1, 'intendant@test.be', 'intendant');
        foreach (['GET' => ['/admin/sos/planning', '/admin/sos/reglages'], 'POST' => ['/admin/sos/redirection']] as $method => $paths) {
            foreach ($paths as $path) {
                $this->assertSame(
                    403,
                    $this->buildFrontController()->handle(new Request($method, $path, [], [], [], []))->getStatusCode(),
                    "{$method} {$path}"
                );
            }
        }
    }

    /**
     * Issue #1102, case 1, reproduced: Alice's duty began this morning and
     * the line went to her; the chef then takes her off today. No
     * transition is implied (yesterday and today are both « nobody »), and
     * the line used to stay on Alice indefinitely. Saving now puts it back
     * on the default number at once, and the answer says so.
     */
    public function testRemovingADutyAlreadyInForceTodayPutsTheLineBackAtOnce(): void
    {
        $this->now = new \DateTimeImmutable('2026-08-12 12:00:00');
        $alice = $this->createStaffduMember('Alice', '+32470000031');
        $default = $this->createStaffduMember('Chil', '+32470000039');
        $this->settingsService->setDefaultNumberFromMember($default);
        $this->onCallRepository->replaceRange('2026-08-12', '2026-08-12', [
            new OnCallAssignment($alice, '2026-08-12', OnCallAssignment::STATE_ONCALL),
        ]);
        // This morning's handover happened.
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000031');

        $response = $this->controller->saveOnCall(
            $this->jsonRequest(['year' => 2026, 'month' => 8, 'cells' => [], '_csrf_token' => $this->csrfToken()]),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        self::assertSame([[null, $alice, $this->scoutYearId]], $this->applyCalls);
        self::assertSame('+32470000039', $this->forwarding->number);
        self::assertTrue($decoded['line_ok']);
        self::assertStringContainsString(
            'Les appels arrivent maintenant chez le numéro par défaut (redirection modifiée).',
            $decoded['message']
        );
    }

    /**
     * The next handover is named by the rule that routes the calls: a person
     * whose Desk GSM is no phone number is not where they will go, so the
     * answer does not promise them (issue #1260, review of #1375).
     */
    public function testTheSaveAnswerDoesNotNameANextHandoverToAnUnreachablePerson(): void
    {
        $this->now = new \DateTimeImmutable('2026-08-12 12:00:00');
        $alice = $this->createStaffduMember('Alice', '0470 12 34', 'Alice', 'Martin');
        $default = $this->createStaffduMember('Chil', '+32470000039');
        $this->settingsService->setDefaultNumberFromMember($default);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000039');

        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 8,
                'cells' => [['member_id' => $alice, 'date' => '2026-08-20', 'state' => OnCallAssignment::STATE_ONCALL]],
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        self::assertTrue($decoded['success']);
        self::assertStringContainsString('Prochaine bascule le 20/08/2026 à 10:00 vers', $decoded['message']);
        self::assertStringNotContainsString('Alice', $decoded['message']);
    }

    /**
     * The save answers with where the calls go now and the next change, as
     * read after the save — and says plainly when the line could not be
     * moved, instead of « Enregistré » alone.
     */
    public function testTheSaveAnswerNamesTheNextHandoverAndWarnsWhenTheLineCouldNotMove(): void
    {
        $this->now = new \DateTimeImmutable('2026-08-12 12:00:00');
        $alice = $this->createStaffduMember('Alice', '+32470000031', 'Alice', 'Martin');
        $default = $this->createStaffduMember('Chil', '+32470000039');
        $this->settingsService->setDefaultNumberFromMember($default);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000031');
        $this->applyFailure = new \Modules\SosStaff\Service\SosException('refusé');

        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 8,
                'cells' => [['member_id' => $alice, 'date' => '2026-08-20', 'state' => OnCallAssignment::STATE_ONCALL]],
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        self::assertTrue($decoded['success'], 'the planning itself is saved');
        self::assertFalse($decoded['line_ok']);
        self::assertStringContainsString("la redirection n'a pas pu être modifiée", $decoded['message']);
        self::assertStringContainsString('Prochaine bascule le 20/08/2026 à 10:00 vers', $decoded['message']);
        self::assertStringContainsString('Alice', $decoded['message']);
        // And the quick retries are armed, as for a failed scheduled
        // transition — not left to the next hourly check (review of #1135).
        $retries = array_values(array_filter(
            $this->schedulerRepository->findByModuleAndTaskKey('sos_staff', 'reconcile_redirect'),
            static fn(array $row): bool => $row['status'] === 'pending' && $row['reference'] === 'retry'
        ));
        self::assertCount(1, $retries);
    }

    /**
     * The line sits on the default number, which is some Staff d'U
     * member's own mobile. Moving it to the person on duty must not tell
     * that member their duty ended: they were never on duty (review of
     * #1135).
     */
    public function testLeavingTheDefaultNumberTellsNobodyTheirDutyEnded(): void
    {
        $this->now = new \DateTimeImmutable('2026-08-12 12:00:00');
        $alice = $this->createStaffduMember('Alice', '+32470000031');
        $default = $this->createStaffduMember('Chil', '+32470000039');
        $this->settingsService->setDefaultNumberFromMember($default);
        $this->onCallRepository->replaceRange('2026-08-12', '2026-08-12', [
            new OnCallAssignment($alice, '2026-08-12', OnCallAssignment::STATE_ONCALL),
        ]);
        $this->forwarding = new \Modules\SosStaff\Api\ForwardingState(true, '+32470000039');

        $this->controller->saveOnCall(
            $this->jsonRequest(['year' => 2026, 'month' => 8, 'cells' => [
                ['member_id' => $alice, 'date' => '2026-08-12', 'state' => OnCallAssignment::STATE_ONCALL],
            ], '_csrf_token' => $this->csrfToken()]),
            []
        );

        self::assertSame([[$alice, null, $this->scoutYearId]], $this->applyCalls);
    }

    /**
     * Issue #1102, part 3: a previewed year decides nothing here. Saving
     * while previewing a year whose roster lacks the current Staff d'U
     * used to drop their duties silently.
     */
    public function testAPreviewedYearChangesNeitherTheRosterNorTheWrites(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $alice = $this->createStaffduMember('Alice', '+32470000031');
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('2099-2100', '2099-09-01', '2100-08-31', 0)"
        );
        \Core\ScoutYear\ScoutYearSession::setPreview((int) $this->pdo->lastInsertId());

        try {
            $response = $this->controller->saveOnCall(
                $this->jsonRequest([
                    'year' => 2026,
                    'month' => 7,
                    'cells' => [
                        ['member_id' => $alice, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                    ],
                    '_csrf_token' => $this->csrfToken(),
                ]),
                []
            );
            $page = $this->controller->planning(
                new Request('GET', '/admin/sos/planning', ['month' => '2026-07'], [], [], []),
                []
            );
        } finally {
            \Core\ScoutYear\ScoutYearSession::clear();
        }

        self::assertTrue(json_decode($response->getBody(), true)['success']);
        self::assertCount(1, $this->onCallRepository->findForDate('2026-07-05'));
        $payloads = array_map(
            static fn(array $row): array => json_decode((string) $row['payload'], true),
            $this->schedulerRepository->findByModuleAndTaskKey(OnCallService::MODULE_ID, OnCallService::TASK_KEY)
        );
        self::assertSame([$this->scoutYearId], array_values(array_unique(array_column($payloads, 'scout_year_id'))));
        self::assertStringContainsString(
            "Vous prévisualisez l'année 2099-2100",
            html_entity_decode($page->getBody(), ENT_QUOTES | ENT_HTML5)
        );
    }

    /**
     * Before the changeover hour the line is still yesterday's, and the
     * save reconciles against exactly that — so the warning that saving
     * will move the line follows the same rule, not « today's » duty
     * (review of #1135).
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function morningDuties(): iterable
    {
        // [yesterday on duty, today on duty] => warning shown?
        yield 'yesterday on duty, not today' => [true, false];
        yield 'today on duty, not yesterday' => [false, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('morningDuties')]
    public function testBeforeTheChangeoverTheDefaultWarningFollowsYesterdaysDuty(bool $yesterday, bool $today): void
    {
        $this->now = new \DateTimeImmutable('2001-02-03 08:00:00');
        $member = $this->createStaffduMember('Akela', '+32470000021');
        $date = $yesterday ? '2001-02-02' : '2001-02-03';
        $this->onCallRepository->replaceRange($date, $date, [
            new OnCallAssignment($member, $date, OnCallAssignment::STATE_ONCALL),
        ]);

        self::assertSame($today, str_contains($this->settingsPage(), 'id="default-number-immediate-warning"'));
    }

    /**
     * During the passage an eligible chief is served next year's STAFF
     * year everywhere else; the SOS pages stay on the public year, which is
     * also the one the session-less hourly check resolves (review of
     * #1135) — one line, one roster.
     */
    public function testAStaffYearOverrideDoesNotMoveThePagesOffThePublicYear(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-15 08:00:00');
        $alice = $this->createStaffduMember('Alice', '+32470000031');
        [$nextLabel, $nextStart, $nextEnd] = DatabaseTestHelper::scoutYear(1);
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('{$nextLabel}', '{$nextStart}', '{$nextEnd}', 0)"
        );
        $nextYear = (int) $this->pdo->lastInsertId();
        $this->settingService->register(
            ScoutYearResolver::SETTING_STAFF_YEAR,
            (string) $nextYear,
            'text',
            'Année',
            'desc'
        );
        $this->scoutYearResolver->setStaffYearEligibility(static fn(int $yearId): bool => true);
        self::assertSame($nextYear, $this->scoutYearResolver->getAuthorizationYear()->id, 'the override is live');

        $response = $this->controller->saveOnCall(
            $this->jsonRequest([
                'year' => 2026,
                'month' => 7,
                'cells' => [
                    ['member_id' => $alice, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
                ],
                '_csrf_token' => $this->csrfToken(),
            ]),
            []
        );

        self::assertTrue(json_decode($response->getBody(), true)['success']);
        self::assertCount(1, $this->onCallRepository->findForDate('2026-07-05'));
        self::assertStringNotContainsString('prévisualisez', $this->settingsPage());
    }
}
