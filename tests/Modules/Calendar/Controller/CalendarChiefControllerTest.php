<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Config\UnitAddresses;
use Core\Database\Connection;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\MemberEmailRepository;
use Core\Member\SectionService;
use Core\Member\SectionStaffAuthorizationService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\View\MonthGrid\MonthGridBuilder;
use Modules\Calendar\Controller\CalendarChiefController;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarEventService;
use Modules\Calendar\Service\CalendarNotificationService;
use Modules\Calendar\Service\CalendarPickerService;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Service\PersonalFeedService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Tests\TestTwig;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CalendarChiefControllerTest extends TestCase
{
    private \PDO $pdo;
    private CalendarChiefController $controller;
    private \Twig\Environment $twig;
    private CalendarService $calendarService;
    private CalendarEventRepository $eventRepository;
    private CalendarRepository $calendarRepository;
    private int $scoutYearId;
    private SettingService $settingService;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->calendarRepository = new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->eventRepository = new CalendarEventRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $this->calendarService = new CalendarService(
            $this->calendarRepository,
            $this->eventRepository,
            $sectionService,
            new CalendarUnitFeedTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)))
        );
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register('notify_multiday_events_enabled', '0', 'boolean', 'Rappels', 'desc', 'calendar');
        $settingService->register('notify_multiday_events_days_before', '14', 'text', 'Délai', 'desc', 'calendar');
        $notificationService = new CalendarNotificationService(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $settingService,
            $this->calendarService,
            $this->eventRepository
        );
        $calendarEventService = new CalendarEventService($this->eventRepository, $this->calendarService, $notificationService);

        $memberYearRepo = new MemberYearRepository($this->pdo);
        $memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $encryption)
);
        $scoutYearService = new ScoutYearService($this->pdo);
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepo);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $roleResolver = new RoleResolver($memberYearRepo, $encryption, $this->pdo);
        $userAccountRepository = new UserAccountRepository($this->pdo, $encryption);
        $personalFeedService = new PersonalFeedService(
            new CalendarPersonalTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            $this->calendarService,
            $this->eventRepository,
            $roleResolver,
            $memberService,
            $userAccountRepository,
            $sectionService
        );

        $settingService->register('event_default_title', 'Réunion', 'text', 'Nom par défaut', 'desc', 'calendar');
        $settingService->register('event_default_start_time', '14:00', 'text', 'Heure début', 'desc', 'calendar');
        $settingService->register('event_default_end_time', '16:00', 'text', 'Heure fin', 'desc', 'calendar');
        $settingService->register('event_default_location', '', 'text', 'Lieu', 'desc', 'calendar');
        UnitAddresses::register($settingService);
        $this->settingService = $settingService;

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $moduleViews = dirname(__DIR__, 4) . '/modules/calendar/views';
        $twig = TestTwig::create(['calendar' => $moduleViews]);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'chief@test.be');
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/chefs/calendar');
        $twig->addGlobal('route_breadcrumb', ['label' => 'Calendrier', 'parents' => ['Espace animateurs']]);
        $twig->addGlobal('csp_nonce', 'test-nonce');
        $this->twig = $twig;

        $calendarPickerService = new CalendarPickerService($this->calendarService, $personalFeedService);

        $moduleManager = $this->createStub(\Core\Module\ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn([]);

        $this->controller = new CalendarChiefController(
            $twig,
            $this->calendarService,
            $calendarPickerService,
            new MonthGridBuilder(),
            $calendarEventService,
            $sectionService,
            $memberService,
            $scoutYearResolver,
            $journalService,
            $settingService,
            $moduleManager,
            new SectionStaffAuthorizationService(
    new \Core\Member\Repository\StaffedSectionRepository($connection, $encryption, new MemberEmailRepository($this->pdo, $encryption)),
    $sectionService
),
            creations: new \Core\Creation\CreationGuard(new \Core\Creation\CreationClaimRepository($this->pdo))
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'chief@test.be', 'chief');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function createSection(string $deskCode, string $name): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $deskCode, 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Gives $email a chief-role Desk function on $sectionId, which is the
     * only thing that makes Core\Member\SectionStaffAuthorizationService
     * treat the account as an animateur of it — and therefore the only
     * thing that lets the writes below through since IT-02.
     */
    private function makeAnimateurOf(int $sectionId, string $email = 'chief@test.be', ?int $scoutYearId = null): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId ?? $this->scoutYearId,
            // Really encrypted, not a placeholder: "Mes évènements" walks
            // MemberService::getLinkedMembers(), which decrypts these.
            $encryption->encrypt('Alice', 'member_years.first_name'),
            $encryption->encrypt('Dupont', 'member_years.last_name'),
            $encryption->blindIndex(strtolower($email), 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role) VALUES ('chief', 'Animateur', 'chief')");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'chief'")->fetchColumn();

        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)');
        $stmt->execute([$memberYearId, $functionId, $sectionId]);
    }

    public function testIndexRendersPage(): void
    {
        $request = new Request('GET', '/chefs/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Calendrier', $response->getBody());
    }

    /** #1511: the dialog's fields say their limit, the columns' own. */
    public function testTheEventDialogCarriesTheColumnsLengths(): void
    {
        $body = (string) $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();

        $this->assertMatchesRegularExpression(
            '/id="event-title"[^>]*maxlength="200"|maxlength="200"[^>]*id="event-title"/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="event-location"[^>]*maxlength="255"|maxlength="255"[^>]*id="event-location"/',
            $body
        );
    }

    // ── The default location (issue #497) ───────────────────────────────

    private function defaultLocationOnThePage(): string
    {
        $body = (string) $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();
        $this->assertSame(1, preg_match('/"defaultLocation":("(?:[^"\\\\]|\\\\.)*")/', $body, $match), 'no defaultLocation in the page data');

        return (string) json_decode($match[1]);
    }

    public function testWithNothingConfiguredANewEventStartsAtTheLocal(): void
    {
        $this->assertSame('Local', $this->defaultLocationOnThePage());
    }

    public function testTheUnitsPremisesBecomeTheDefaultLocation(): void
    {
        $this->settingService->set(UnitAddresses::PREMISES_ADDRESS, "Rue du Local 1,\n1000 Bruxelles");

        $this->assertSame('Rue du Local 1, 1000 Bruxelles', $this->defaultLocationOnThePage());
    }

    /**
     * Every site that enabled the calendar before 1.10.0 still stores the
     * old default « Local »: `register()` does not move a text setting's
     * value along with its default. That value must not hide the premises,
     * or the change reaches new installations only.
     */
    public function testTheOldStoredDefaultGivesWayToThePremises(): void
    {
        $this->settingService->set('event_default_location', 'Local', 'calendar');
        $this->settingService->set(UnitAddresses::PREMISES_ADDRESS, 'Rue du Local 1, 1000 Bruxelles');

        $this->assertSame('Rue du Local 1, 1000 Bruxelles', $this->defaultLocationOnThePage());
    }

    /** A place the calendar's own setting names still wins: it was chosen. */
    public function testALocationWrittenForTheCalendarWinsOverThePremises(): void
    {
        $this->settingService->set(UnitAddresses::PREMISES_ADDRESS, 'Rue du Local 1, 1000 Bruxelles');
        $this->settingService->set('event_default_location', 'Terrain des Cèdres', 'calendar');

        $this->assertSame('Terrain des Cèdres', $this->defaultLocationOnThePage());
    }

    public function testEventFormStaysInsideTheModalBodySoTheScrollableLayoutWorks(): void
    {
        // Historical bug, now structurally impossible: .modal-dialog-scrollable
        // relies on .modal-body/.modal-footer being direct flex children of
        // .modal-content. The shared partials/modal.html.twig embed renders
        // them that way, the whole #event-form lives inside .modal-body, and
        // the footer's submit button reaches it through form="event-form".
        $request = new Request('GET', '/chefs/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);
        $body = $response->getBody();

        $this->assertStringContainsString('<form id="event-form">', $body);
        $this->assertStringContainsString('form="event-form"', $body);
        $this->assertStringContainsString('modal-dialog-scrollable', $body);
        // The embed's title contract, which calendar-chief.js targets.
        $this->assertStringContainsString('id="eventModal-title"', $body);
    }

    public function testIndexPrefillsFormWithConfiguredDefaults(): void
    {
        $request = new Request('GET', '/chefs/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        // The defaults reach public/assets/js/calendar-chief.js through the
        // `calendar-chief-data` JSON island the template renders (they used
        // to be bare `const`s in an inline script).
        $this->assertStringContainsString('"defaultStartTime":"14:00"', $response->getBody());
        $this->assertStringContainsString('"defaultEndTime":"16:00"', $response->getBody());
    }

    public function testIndexRendersMonthGridWithCalendarPicker(): void
    {
        $request = new Request('GET', '/chefs/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('calendar-picker', $response->getBody());
        $this->assertStringContainsString('Mes évènements', $response->getBody());
        $this->assertStringContainsString('calendar-week', $response->getBody());
    }

    public function testIndexSelectedCalendarOnlyShowsThatCalendarsEvents(): void
    {
        $sectionA = $this->createSection('BAL01', 'Renards');
        $sectionB = $this->createSection('LOU01', 'Meute');
        $this->calendarService->ensureSectionCalendars();
        $calendarA = $this->calendarRepository->findBySectionId($sectionA);
        $calendarB = $this->calendarRepository->findBySectionId($sectionB);
        $this->eventRepository->create($calendarA->id, 'Réunion renards', '2099-01-01', null, null, null, null, null, null);
        $this->eventRepository->create($calendarB->id, 'Réunion louveteaux', '2099-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/chefs/calendar', ['calendar' => (string) $calendarA->id, 'month' => '2099-01'], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('Réunion renards', $response->getBody());
        $this->assertStringNotContainsString('Réunion louveteaux', $response->getBody());
        $this->assertStringContainsString('calendar-event-bar--clickable', $response->getBody());
    }

    public function testClickableDayCellsAndEventBarsAreRealButtons(): void
    {
        // Not cosmetic. A clickable cell used to be a div carrying
        // tabindex="0" and role="button", with Enter/Space wired up in the
        // page's own script. A real button is focusable, is announced as a
        // button, and activates on Enter and Space with no script at all —
        // which matters here because this site's CSP
        // (Core\Http\Response::buildCsp() sends script-src 'self'
        // 'nonce-…', with neither 'unsafe-inline' nor 'unsafe-hashes')
        // would refuse to run the inline onKeyDown attribute a div would
        // otherwise need. partials/month_grid.html.twig picks the element
        // from days_clickable / events_clickable.
        $section = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($section);
        $this->eventRepository->create($calendar->id, 'Réunion renards', '2099-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/chefs/calendar', ['calendar' => (string) $calendar->id, 'month' => '2099-01'], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertMatchesRegularExpression('/<button class="calendar-day-cell calendar-day-cell--clickable/', $body);
        $this->assertMatchesRegularExpression('/<button class="calendar-event-bar calendar-event-bar--clickable/', $body);
        $this->assertStringNotContainsString('role="button"', $body);
        $this->assertStringNotContainsString('tabindex="0"', $body);
    }

    public function testIndexBreadcrumbReflectsTheSelectedCalendar(): void
    {
        // The calendar picker changes what this page shows without changing
        // its URL — the breadcrumb's own active segment must reflect the
        // currently selected calendar, not just the static "Calendrier"
        // label.
        $sectionA = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        $calendarA = $this->calendarRepository->findBySectionId($sectionA);

        $request = new Request('GET', '/chefs/calendar', ['calendar' => (string) $calendarA->id], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertMatchesRegularExpression(
            '/aria-current="page">\s*Calendrier · Renards\s*</',
            $response->getBody()
        );
    }

    public function testIndexBreadcrumbFallsBackToTheStaticLabelForMesEvenements(): void
    {
        // No calendar selected ("Mes évènements", the sentinel default) —
        // still a real, matched picker option, so it still shows.
        $request = new Request('GET', '/chefs/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertMatchesRegularExpression(
            '/aria-current="page">\s*Calendrier · Mes évènements\s*</',
            $response->getBody()
        );
    }

    public function testIndexAddModalDefaultsToTheSelectedPickerCalendar(): void
    {
        $sectionA = $this->createSection('BAL01', 'Renards');
        $sectionB = $this->createSection('LOU01', 'Meute');
        $this->calendarService->ensureSectionCalendars();
        $calendarA = $this->calendarRepository->findBySectionId($sectionA);
        $calendarB = $this->calendarRepository->findBySectionId($sectionB);

        // Selecting calendar B in the picker must default the add-modal to
        // calendar B, even though the chief's own linked section (if any)
        // would otherwise point elsewhere — matches whatever is currently
        // being viewed, unambiguous, no need to fall back to linked members.
        $request = new Request('GET', '/chefs/calendar', ['calendar' => (string) $calendarB->id], [], [], []);
        $response = $this->controller->index($request, []);

        // The closing brace ends the JSON island's last property, so an id
        // that merely starts with another one cannot match it.
        $this->assertStringContainsString("\"defaultCalendarId\":{$calendarB->id}}", $response->getBody());
        $this->assertStringNotContainsString("\"defaultCalendarId\":{$calendarA->id}}", $response->getBody());
    }

    public function testIndexDefaultMyEventsExcludesEventsFromUnlinkedSection(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $this->eventRepository->create($calendar->id, 'Réunion section', '2099-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/chefs/calendar', ['month' => '2099-01'], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringNotContainsString('Réunion section', $response->getBody());
    }

    public function testCreateEventSucceeds(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest([
            'calendar_id' => $calendar->id,
            'title' => 'Réunion',
            'start_date' => '2026-03-15',
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->createEvent($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertTrue($this->eventRepository->calendarHasEvents($calendar->id));
    }

    public function testCreateEventValidatesCsrf(): void
    {
        $request = $this->createJsonRequest(['calendar_id' => 1, 'title' => 'X', 'start_date' => '2026-01-01', '_csrf_token' => 'bad']);
        $response = $this->controller->createEvent($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testCreateEventRejectsInvalidData(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => 9999, 'title' => 'X', 'start_date' => '2026-01-01', '_csrf_token' => $token]);
        $response = $this->controller->createEvent($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testUpdateEventSucceeds(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $eventId = $this->eventRepository->create($calendar->id, 'Old', '2026-01-01', null, null, null, null, null, null);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest([
            'event_id' => $eventId,
            'calendar_id' => $calendar->id,
            'title' => 'New',
            'start_date' => '2026-01-02',
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->updateEvent($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('New', $this->eventRepository->findById($eventId)->title);
    }

    public function testDeleteEventSucceeds(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $eventId = $this->eventRepository->create($calendar->id, 'Title', '2026-01-01', null, null, null, null, null, null);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['event_id' => $eventId, '_csrf_token' => $token]);
        $response = $this->controller->deleteEvent($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNull($this->eventRepository->findById($eventId));
    }

    // --- IT-02: the page SHOWS the whole unit, the dialog and the three
    // writes are narrowed to the sections this account animates ---

    public function testTheGridAndPickerStillShowASectionTheChiefDoesNotAnimate(): void
    {
        $mine = $this->createSection('BAL01', 'Renards');
        $this->createSection('ECL01', 'Éclaireurs');
        $this->makeAnimateurOf($mine);
        $this->calendarService->ensureSectionCalendars();

        $body = $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();

        // Narrowing the WRITE must never narrow the READ: the whole point of
        // this page is that an animateur follows what the unit is doing.
        $this->assertStringContainsString('Éclaireurs', $body);
        $this->assertStringContainsString('Renards', $body);
    }

    public function testTheDialogOnlyOffersTheSectionsTheChiefAnimates(): void
    {
        $mine = $this->createSection('BAL01', 'Renards');
        $theirs = $this->createSection('ECL01', 'Éclaireurs');
        $this->makeAnimateurOf($mine);
        $this->calendarService->ensureSectionCalendars();
        $mineCalendar = $this->calendarRepository->findBySectionId($mine);
        $theirsCalendar = $this->calendarRepository->findBySectionId($theirs);

        $body = $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();

        // Scoped to the DIALOG's select on purpose: the page's own calendar
        // picker above it lists the other section too, and must keep doing
        // so — that is the read side, which this iteration does not touch.
        $dialogSelect = $this->dialogCalendarSelect($body);
        $this->assertStringContainsString('value="' . $mineCalendar->id . '"', $dialogSelect);
        $this->assertStringNotContainsString('value="' . $theirsCalendar->id . '"', $dialogSelect);

        // The same write set reaches the script that gates the dialog. It
        // also carries the section-less "Animateurs" calendar, which is
        // open to every chief — so assert on membership, not on the whole
        // list.
        $editableIds = $this->editableCalendarIdsFrom($body);
        $this->assertContains($mineCalendar->id, $editableIds);
        $this->assertNotContains($theirsCalendar->id, $editableIds);
    }

    public function testAnAnimateurWithNoSectionIsToldWhyNothingIsEditable(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        // chief@test.be is deliberately not linked to any Desk function.

        $body = $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('aucune fonction d\'animateur ne vous est rattachée', $body);

        // Not "nothing is editable": the supplementary "Animateurs"
        // calendar has no section, so it stays open to them. What they lose
        // is every SECTION calendar.
        $sectionCalendar = $this->calendarRepository->findBySectionId($sectionId);
        $this->assertNotContains($sectionCalendar->id, $this->editableCalendarIdsFrom($body));
    }

    public function testCreateEventInAnotherSectionsCalendarIsRefused(): void
    {
        $mine = $this->createSection('BAL01', 'Renards');
        $theirs = $this->createSection('ECL01', 'Éclaireurs');
        $this->makeAnimateurOf($mine);
        $this->calendarService->ensureSectionCalendars();
        $theirsCalendar = $this->calendarRepository->findBySectionId($theirs);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        // The dialog never offers this calendar — the only way this request
        // exists is forged, and the server refuses it on its own.
        $request = $this->createJsonRequest([
            'calendar_id' => $theirsCalendar->id,
            'title' => 'Intrus',
            'start_date' => '2026-03-15',
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->createEvent($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertFalse($this->eventRepository->calendarHasEvents($theirsCalendar->id));
    }

    /**
     * Issue #1124: a chief who animated the Éclaireurs in 2019-2020 and
     * previews that year gets no write on the Éclaireurs' calendar back —
     * the sections a write is allowed on are the ones animated in the
     * authorization year, never in the year the chief chose to look at.
     */
    public function testPreviewingAYearTheAccountAnimatedAnotherSectionGrantsNoWriteOnItsCalendar(): void
    {
        $mine = $this->createSection('BAL01', 'Renards');
        $theirs = $this->createSection('ECL01', 'Éclaireurs');
        $this->makeAnimateurOf($mine);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $pastYearId = (int) $this->pdo->lastInsertId();
        $this->makeAnimateurOf($theirs, 'chief@test.be', $pastYearId);
        $this->calendarService->ensureSectionCalendars();
        $theirsCalendar = $this->calendarRepository->findBySectionId($theirs);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        ScoutYearSession::setPreview($pastYearId);
        try {
            $body = (string) $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();
            $response = $this->controller->createEvent($this->createJsonRequest([
                'calendar_id' => $theirsCalendar->id,
                'title' => 'Intrus',
                'start_date' => '2026-03-15',
                '_csrf_token' => $token,
            ]), []);
        } finally {
            ScoutYearSession::clear();
        }

        $this->assertNotContains($theirsCalendar->id, $this->editableCalendarIdsFrom($body));
        $this->assertFalse(json_decode($response->getBody(), true)['success']);
        $this->assertFalse($this->eventRepository->calendarHasEvents($theirsCalendar->id));
    }

    public function testDeletingAnEventOfAnotherSectionIsRefused(): void
    {
        $mine = $this->createSection('BAL01', 'Renards');
        $theirs = $this->createSection('ECL01', 'Éclaireurs');
        $this->makeAnimateurOf($mine);
        $this->calendarService->ensureSectionCalendars();
        $theirsCalendar = $this->calendarRepository->findBySectionId($theirs);
        $eventId = $this->eventRepository->create($theirsCalendar->id, 'Leur réunion', '2026-01-01', null, null, null, null, null, null);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $response = $this->controller->deleteEvent($this->createJsonRequest(['event_id' => $eventId, '_csrf_token' => $token]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertNotNull($this->eventRepository->findById($eventId));
    }

    public function testAnEventCannotBeMovedIntoTheChiefsOwnSection(): void
    {
        $mine = $this->createSection('BAL01', 'Renards');
        $theirs = $this->createSection('ECL01', 'Éclaireurs');
        $this->makeAnimateurOf($mine);
        $this->calendarService->ensureSectionCalendars();
        $mineCalendar = $this->calendarRepository->findBySectionId($mine);
        $theirsCalendar = $this->calendarRepository->findBySectionId($theirs);
        $eventId = $this->eventRepository->create($theirsCalendar->id, 'Leur réunion', '2026-01-01', null, null, null, null, null, null);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        // Both ends of the move are checked, so owning the DESTINATION is
        // not enough to drag an event out of a section that isn't ours.
        $response = $this->controller->updateEvent($this->createJsonRequest([
            'event_id' => $eventId,
            'calendar_id' => $mineCalendar->id,
            'title' => 'Détourné',
            'start_date' => '2026-01-02',
            '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertSame($theirsCalendar->id, $this->eventRepository->findById($eventId)->calendarId);
    }

    public function testAChefDUniteWritesInEverySection(): void
    {
        AuthSession::login(2, 'cu@test.be', 'admin');
        $theirs = $this->createSection('ECL01', 'Éclaireurs');
        $this->calendarService->ensureSectionCalendars();
        $theirsCalendar = $this->calendarRepository->findBySectionId($theirs);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $response = $this->controller->createEvent($this->createJsonRequest([
            'calendar_id' => $theirsCalendar->id,
            'title' => 'Réunion d\'unité',
            'start_date' => '2026-03-15',
            '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success'], 'admin/superadmin get every section from the service itself');
    }

    /**
     * The add/edit dialog's own calendar <select>, isolated from the page's
     * calendar picker — two different lists with two different rules.
     */
    /**
     * #1894: the map button right of « Localisation », and the map dialog it
     * opens — a <template> the script clones at each opening. No lookup
     * route without geocoding: the map still takes a point by hand.
     */
    public function testTheDialogOffersTheMapNextToTheLocation(): void
    {
        $body = $this->controller->index(new Request('GET', '/chefs/calendar', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('id="event-location-map"', $body);
        $this->assertStringContainsString('aria-label="Placer la localisation sur la carte"', $body);
        $this->assertStringContainsString('id="eventMapModal"', $body);
        $this->assertMatchesRegularExpression('/<template id="event-map-template">\s*<fieldset[^>]*data-point-picker/', $body);
        $this->assertStringContainsString('data-address-field="event-map-location"', $body);
        $this->assertStringNotContainsString('data-locate-url', $body);
        $this->assertStringContainsString('/assets/js/point-picker.js', $body);
        $this->assertStringContainsString('/assets/vendor/leaflet/leaflet.js', $body);
    }

    public function testTheEditDialogReopensOnTheSavedPoint(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $eventId = $this->eventRepository->create($calendar->id, 'Sortie', '2099-01-10', null, null, null, 'Ohain', null, null);
        $this->eventRepository->points()->setManual($eventId, new \Core\Geo\GeoPoint(50.704128, 4.452134), new \DateTimeImmutable());

        $body = $this->controller->index(
            new Request('GET', '/chefs/calendar', ['calendar' => (string) $calendar->id, 'month' => '2099-01'], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('data-latitude="50.704128"', $body);
        $this->assertStringContainsString('data-longitude="4.452134"', $body);
        $this->assertStringContainsString('data-point-manual="1"', $body);
    }

    public function testCreateEventSavesThePointPlacedOnTheMap(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $response = $this->controller->createEvent($this->createJsonRequest([
            'calendar_id' => $calendar->id,
            'title' => 'Sortie',
            'start_date' => '2099-03-15',
            'location' => 'Ohain',
            'latitude' => '50.704128',
            'longitude' => '4,452134',
            'point_automatic' => '0',
            'point_address' => '',
            'point_manual' => '1',
            'point_reset' => '0',
            '_csrf_token' => $token,
        ]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $event = $this->eventRepository->findById((int) $decoded['event_id']);
        $this->assertSame('50.704128, 4.452134', $event?->point?->line());
        $this->assertTrue($event?->pointIsManual);
    }

    /** Coordinates are checked on the server: bounds, and both or neither. */
    public function testCoordinatesThatAreNotAPointAreRefusedAndNothingIsCreated(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        foreach ([['95', '4.4'], ['50.7', ''], ['nord', '4.4']] as [$latitude, $longitude]) {
            $response = $this->controller->createEvent($this->createJsonRequest([
                'calendar_id' => $calendar->id,
                'title' => 'Sortie',
                'start_date' => '2099-03-15',
                'latitude' => $latitude,
                'longitude' => $longitude,
                'point_manual' => '1',
                '_csrf_token' => $token,
            ]), []);

            $this->assertSame(400, $response->getStatusCode(), $latitude . ';' . $longitude);
            $this->assertNotSame('', (string) json_decode($response->getBody(), true)['error']);
        }
        $this->assertFalse($this->eventRepository->calendarHasEvents($calendar->id));
    }

    /**
     * Through the router, at the route's own role_min (module.json): a chief
     * is answered, an intendant — one level below — is refused.
     */
    public function testTheAddressLookupWithoutGeocodingSaysItIsUnavailable(): void
    {
        AuthSession::login(1, 'chief@test.be', 'chief');

        $response = $this->addressFrontController()->handle(new Request('GET', '/chefs/calendar/adresse', ['q' => 'Ohain'], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['success' => true, 'found' => false, 'reason' => \Core\Geo\AddressLookup::UNAVAILABLE],
            json_decode($response->getBody(), true)
        );
    }

    public function testTheAddressLookupIsRefusedBelowChief(): void
    {
        AuthSession::login(1, 'intendant@test.be', 'intendant');

        $response = $this->addressFrontController()->handle(new Request('GET', '/chefs/calendar/adresse', ['q' => 'Ohain'], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    private function addressFrontController(): \Core\Http\FrontController
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/calendar/module.json'), true);
        $route = array_values(array_filter(
            $manifest['routes'],
            static fn(array $r): bool => $r['path'] === '/chefs/calendar/adresse'
        ))[0];
        $router = new \Core\Http\Router();
        $router->addRoute('GET', $route['path'], CalendarChiefController::class, 'locateAddress', $route['role_min']);
        $configFile = sys_get_temp_dir() . '/test_calendar_chief_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $frontController = new \Core\Http\FrontController($router, $this->twig, new \Core\Config\AppConfig($configFile));
        $frontController->registerController(CalendarChiefController::class, $this->controller);

        return $frontController;
    }

    private function dialogCalendarSelect(string $body): string
    {
        $start = strpos($body, 'id="event-calendar"');
        self::assertNotFalse($start, 'the dialog must render its calendar select');
        $end = strpos($body, '</select>', $start);
        self::assertNotFalse($end);

        return substr($body, $start, $end - $start);
    }

    /**
     * The editableCalendarIds the page hands calendar-chief.js, read back
     * out of its JSON island.
     *
     * @return int[]
     */
    private function editableCalendarIdsFrom(string $body): array
    {
        self::assertMatchesRegularExpression('/"editableCalendarIds":\[[0-9,]*\]/', $body);
        preg_match('/"editableCalendarIds":\[([0-9,]*)\]/', $body, $matches);

        return $matches[1] === '' ? [] : array_map('intval', explode(',', $matches[1]));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createJsonRequest(array $data): Request
    {
        $request = new RequestWithInput('POST', '/chefs/calendar/event-create', [], [], [], [], json_encode($data));

        return $request;
    }

    /** Issue #2144: a double tap is one event; a refused one is corrected and sent again. */
    public function testTheSameSendTwiceIsOneEventAndAnswersIt(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->makeAnimateurOf($sectionId);
        $this->calendarService->ensureSectionCalendars();
        $csrf = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $csrf;
        $body = [
            'calendar_id' => $this->calendarRepository->findBySectionId($sectionId)->id,
            'start_date' => '2026-03-15',
            '_csrf_token' => $csrf,
            'creation_token' => \Core\Creation\CreationToken::draw(),
        ];
        $send = fn (string $title): array => json_decode(
            $this->controller->createEvent($this->createJsonRequest($body + ['title' => $title]), [])->getBody(),
            true
        );

        $this->assertFalse($send('')['success']);
        $first = $send('Réunion');
        $this->assertTrue($first['success']);
        $this->assertSame($first, $send('Réunion'));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM calendar_events')->fetchColumn());
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'event_created'")->fetchColumn()
        );
    }
}
