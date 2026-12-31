<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\View\MonthGrid\MonthGridBuilder;
use Modules\Calendar\Controller\CalendarPublicController;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarPickerService;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Service\IcsBuilder;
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
class CalendarPublicControllerTest extends TestCase
{
    private \PDO $pdo;
    private CalendarPublicController $controller;
    private CalendarService $calendarService;
    private CalendarEventRepository $eventRepository;
    private CalendarRepository $calendarRepository;
    private PersonalFeedService $personalFeedService;
    private EncryptionService $encryption;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->calendarRepository = new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->eventRepository = new CalendarEventRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository)
);
        $this->calendarService = new CalendarService(
            $this->calendarRepository,
            $this->eventRepository,
            $sectionService,
            new CalendarUnitFeedTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)))
        );

        $memberYearRepo = new MemberYearRepository($this->pdo);
        $roleResolver = new RoleResolver($memberYearRepo, $this->encryption, $this->pdo);
        $memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
);
        $userAccountRepository = new UserAccountRepository($this->pdo, $this->encryption);
        $this->personalFeedService = new PersonalFeedService(
            new CalendarPersonalTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            $this->calendarService,
            $this->eventRepository,
            $roleResolver,
            $memberService,
            $userAccountRepository,
            $sectionService
        );

        $scoutYearService = new ScoutYearService($this->pdo);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepo);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $moduleViews = dirname(__DIR__, 4) . '/modules/calendar/views';
        $twig = TestTwig::create(['calendar' => $moduleViews], ['param' => fn(string $k) => 'https://example.test']);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('current_user_role', 'public');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/calendar');
        $twig->addGlobal('route_breadcrumb', ['label' => 'Calendrier', 'parents' => ['Notre unité']]);
        $twig->addGlobal('csp_nonce', 'test-nonce');
        $twig->addGlobal('_editable_content_service', null);

        $calendarPickerService = new CalendarPickerService($this->calendarService, $this->personalFeedService);

        $this->controller = new CalendarPublicController(
            $twig,
            $this->calendarService,
            $calendarPickerService,
            new MonthGridBuilder(),
            $this->personalFeedService,
            new IcsBuilder(),
            new \Modules\Calendar\Service\CalendarFeedLabelService(
                $this->calendarService,
                new \Modules\Calendar\Repository\CalendarFeedLabelRepository($this->pdo)
            ),
            $scoutYearResolver,
            $journalService
        );
        $this->rebuildWithRetro = function (\Modules\Retro\Api\RetroEventLinkLookupInterface $lookup) use (
            $twig,
            $sectionService,
            $scoutYearResolver,
            $journalService
        ): CalendarPublicController {
            $calendarService = new CalendarService(
                $this->calendarRepository,
                $this->eventRepository,
                $sectionService,
                new CalendarUnitFeedTokenRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
                $lookup
            );

            return new CalendarPublicController(
                $twig,
                $calendarService,
                new CalendarPickerService($calendarService, $this->personalFeedService),
                new MonthGridBuilder(),
                $this->personalFeedService,
                new IcsBuilder(),
                new \Modules\Calendar\Service\CalendarFeedLabelService(
                    $calendarService,
                    new \Modules\Calendar\Repository\CalendarFeedLabelRepository($this->pdo)
                ),
                $scoutYearResolver,
                $journalService
            );
        };
    }

    /** @var \Closure(\Modules\Retro\Api\RetroEventLinkLookupInterface): CalendarPublicController */
    private \Closure $rebuildWithRetro;

    /**
     * Issue #833: « Notre unité » now hands the reader to the retro lookup,
     * as the chiefs' page always did — the link reached nobody here before,
     * not even a chief. An anonymous visitor is still handed to nobody.
     */
    public function testTheLinkedRetrospectiveReachesTheReaderItsAccessModeLetsIn(): void
    {
        $calendar = $this->calendarService->addCalendar('Unité', 'public');
        $this->eventRepository->create($calendar->id, 'Grand jeu', '2099-01-01', null, null, null, null, null, null);
        $lookup = new class implements \Modules\Retro\Api\RetroEventLinkLookupInterface {
            public function findLinkedBoardLink(int $eventId, \Core\Security\Role $viewerRole, ?string $viewerEmail, ?int $scoutYearId): ?\Modules\Retro\Api\RetroLinkSummary
            {
                return $viewerRole->hasAccess(\Core\Security\Role::INTENDANT)
                    ? new \Modules\Retro\Api\RetroLinkSummary('https://example.test/s/retro1', 'Rétro du grand jeu')
                    : null;
            }

            public function hasLinkedBoard(int $eventId): bool
            {
                return true;
            }
        };
        $controller = ($this->rebuildWithRetro)($lookup);
        $request = new Request('GET', '/calendar', ['month' => '2099-01'], [], [], []);

        $anonymous = $controller->index($request, [])->getBody();
        $this->assertStringNotContainsString('https://example.test/s/retro1', $anonymous);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'chief@test.be', 'chief');
        try {
            $chief = $controller->index($request, [])->getBody();
        } finally {
            AuthSession::logout();
        }
        $this->assertStringContainsString('data-retro-link="https://example.test/s/retro1"', $chief);
        $this->assertStringContainsString('id="event-details-retro-link"', $chief);
    }

    /**
     * Whether an event HAS a board is the chiefs' edit modal's business,
     * and it is not gated by the board's access mode: on this reader page
     * a parent must not learn that an animators-only retrospective exists,
     * even with its link withheld.
     */
    public function testAReaderPageNeverSaysAnEventHasARetrospective(): void
    {
        $calendar = $this->calendarService->addCalendar('Unité', 'public');
        $this->eventRepository->create($calendar->id, 'Grand jeu', '2099-01-01', null, null, null, null, null, null);
        $lookup = new class implements \Modules\Retro\Api\RetroEventLinkLookupInterface {
            public function findLinkedBoardLink(int $eventId, \Core\Security\Role $viewerRole, ?string $viewerEmail, ?int $scoutYearId): ?\Modules\Retro\Api\RetroLinkSummary
            {
                return null;
            }

            public function hasLinkedBoard(int $eventId): bool
            {
                return true;
            }
        };
        $controller = ($this->rebuildWithRetro)($lookup);
        $request = new Request('GET', '/calendar', ['month' => '2099-01'], [], [], []);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(9, 'parent@test.be', 'identified');
        try {
            $parent = $controller->index($request, [])->getBody();
        } finally {
            AuthSession::logout();
        }

        $this->assertStringContainsString('Grand jeu', $parent);
        $this->assertStringNotContainsString('data-has-linked-retro', $parent);
        $this->assertStringNotContainsString('data-auto-create-retro', $parent);
        $this->assertStringContainsString('data-retro-link=""', $parent);
    }

    public function testIndexRendersPageWithMonthGrid(): void
    {
        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Calendrier', $response->getBody());
    }

    public function testIndexShowsUpcomingEventInSelectedSection(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['BAL', 'Baladins', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['BAL01', $branchId, 'Renards']);

        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findAll()[0];
        $this->eventRepository->create($calendar->id, 'Grand jeu', '2099-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('Grand jeu', $response->getBody());
    }

    public function testIndexShowsCalendarLabelInUpcomingEventsList(): void
    {
        $calendar = $this->calendarService->addCalendar('Anniversaires', 'public');
        $this->eventRepository->create($calendar->id, 'Grand jeu', '2099-01-01', null, '14:00:00', null, 'Local scout', null, null);

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Grand jeu', $body);
        $this->assertStringContainsString('Anniversaires', $body);
        $this->assertStringContainsString('14:00', $body);
        $this->assertStringContainsString('Local scout', $body);
    }

    public function testIndexEventBarsAreClickableWithDetailDataAttributes(): void
    {
        $calendar = $this->calendarService->addCalendar('Anniversaires', 'public');
        $this->eventRepository->create($calendar->id, 'Réunion mensuelle', '2026-03-11', null, null, null, null, null, null);

        $request = new Request('GET', '/calendar', ['month' => '2026-03'], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('calendar-event-bar--clickable', $body);
        $this->assertStringContainsString('data-calendar-label="Anniversaires"', $body);
        $this->assertStringContainsString('eventDetailsModal', $body);
    }

    public function testIndexRendersEventBarInsideTheMonthGrid(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $this->eventRepository->create($calendar->id, 'Réunion mensuelle', '2026-03-11', null, null, null, null, null, null);

        $request = new Request('GET', '/calendar', ['month' => '2026-03'], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('calendar-event-bar', $body);
        $this->assertStringContainsString('Réunion mensuelle', $body);
        $this->assertStringContainsString('calendar-day-number', $body);
    }

    public function testIndexRendersMultiDayEventAsASpanningBar(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $this->eventRepository->create($calendar->id, 'Camp', '2026-03-11', '2026-03-13', null, null, null, null, null);

        $request = new Request('GET', '/calendar', ['month' => '2026-03'], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertMatchesRegularExpression('/grid-column:\s*3\s*\/\s*span\s*3/', $response->getBody());
    }

    public function testMonthGridRowHeightUsesTheSharedCssVariableNotAHardcodedValue(): void
    {
        // Real bug: month_grid.html.twig hardcoded 1.35rem for the grid row
        // height while components.css grew the bar to 44px on touch devices
        // — the two drifted apart and bars overflowed their track. Both now
        // read the same --calendar-bar-height custom property.
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $this->eventRepository->create($calendar->id, 'Réunion', '2026-03-11', null, null, null, null, null, null);

        $request = new Request('GET', '/calendar', ['month' => '2026-03'], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertMatchesRegularExpression(
            '/grid-template-rows:\s*auto repeat\(\d+,\s*var\(--calendar-bar-height\)\);/',
            $body
        );
        $this->assertStringNotContainsString('1.35rem', $body);
    }

    public function testMonthGridShowsOverflowBadgeWhenADayExceedsTheRowCap(): void
    {
        // MonthGridBuilder caps visible rows at 3 (DEFAULT_MAX_VISIBLE_ROWS)
        // regardless of any CSS/viewport value — 5 same-day events means 2
        // hidden behind the "+2" overflow badge.
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        for ($i = 1; $i <= 5; $i++) {
            $this->eventRepository->create($calendar->id, "Event {$i}", '2026-03-11', null, null, null, null, null, null);
        }

        $request = new Request('GET', '/calendar', ['month' => '2026-03'], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('calendar-day-overflow', $body);
        $this->assertStringContainsString('+2', $body);
    }

    public function testUpcomingEventListItemsCarryTheSameDataAttributesAsGridBars(): void
    {
        // Real bug: the "Prochains évènements" list items had no data-*
        // attributes and no click handler at all, so clicking one did
        // nothing — the modal only ever opened from a grid bar. Both now
        // emit the identical data-* bag (color included, since a list item
        // has no colored background to read it back off of like a bar does).
        //
        // The data-* bag lives on the trigger, and the trigger is a real
        // <button>: a list item holding block-level content cannot be one
        // itself, and must not fake it with role/tabindex — the keyboard
        // handler that needs is an inline attribute this site's CSP
        // (Core\Http\Response::buildCsp()) refuses to run.
        $calendar = $this->calendarService->addCalendar('Anniversaires', 'public');
        $this->eventRepository->create($calendar->id, 'Grand jeu', '2099-01-01', null, '14:00:00', '16:00:00', 'Local scout', 'Une belle description', null);

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('calendar-upcoming-event-item', $body);
        $this->assertMatchesRegularExpression(
            '/<button type="button" class="calendar-upcoming-event-trigger stretched-link"/',
            $body
        );
        // No fake button left behind anywhere on this page.
        $this->assertStringNotContainsString('role="button"', $body);
        $this->assertStringContainsString('data-title="Grand jeu"', $body);
        $this->assertStringContainsString('data-calendar-label="Anniversaires"', $body);
        $this->assertStringContainsString('data-start-time="14:00"', $body);
        $this->assertStringContainsString('data-end-time="16:00"', $body);
        $this->assertStringContainsString('data-location="Local scout"', $body);
        $this->assertStringContainsString('data-description="Une belle description"', $body);
        $this->assertMatchesRegularExpression('/data-color="#?[0-9a-fA-F]{3,6}"/', $body);
    }

    public function testUpcomingEventListItemLeavesTimeAndLocationDataAttributesEmptyWhenAbsent(): void
    {
        $calendar = $this->calendarService->addCalendar('Anniversaires', 'public');
        $this->eventRepository->create($calendar->id, 'Réunion silencieuse', '2099-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('data-start-time=""', $body);
        $this->assertStringContainsString('data-location=""', $body);
    }

    public function testEventDetailsModalJsIsSharedByGridBarsAndUpcomingEventItems(): void
    {
        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        // The behaviour lives in a file now (public/assets/js/calendar-public.js,
        // spec tests/js/calendar-public.test.js) — the page's job is to load
        // it and to carry no script of its own.
        $this->assertStringContainsString('/assets/js/calendar-public.js', $body);
        $this->assertStringNotContainsString('function showEventDetails(', $body);
        // Both triggers are real buttons, so Enter and Space activate them
        // with no script: the page must carry no keyboard handler of its own
        // for them (it used to, and an inline attribute could never work
        // under this site's CSP anyway).
        $this->assertStringNotContainsString("e.key === 'Enter'", $body);

        $js = (string) file_get_contents(
            dirname(__DIR__, 4) . '/public/assets/js/calendar-public.js'
        );
        // One fill function, one query selecting both trigger sources — not
        // two copies of the modal-filling logic.
        $this->assertSame(1, substr_count($js, 'showEventDetails = function ('));
        $this->assertStringContainsString(
            "'.calendar-event-bar--clickable, .calendar-upcoming-event-trigger'",
            $js
        );
        $this->assertStringContainsString('data.color', $js);
    }

    public function testIndexDoesNotShowChiefOnlyCalendarToPublicVisitor(): void
    {
        $calendar = $this->calendarService->addCalendar('Réservé', 'chief');
        $this->eventRepository->create($calendar->id, 'Réunion chefs', '2099-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringNotContainsString('Réunion chefs', $response->getBody());
    }

    /**
     * Issue #1124: « Mes évènements » holds the calendars of the sections the
     * account animates in the authorization year. A chief who animated the
     * Éclaireurs in 2019-2020 and previews that year does not get their
     * calendar back in it.
     */
    public function testMyEventsIsNotBuiltInThePreviewedYear(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['ECL', 'Éclaireurs', 30]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['ECL01', $branchId, 'Éclaireurs']);
        $sectionId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2019-2020', '2019-09-01', '2020-08-31')");
        $pastYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_PAST')");
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_blind_index)'
            . ' VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $pastYearId,
            $this->encryption->encrypt('Alice', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->blindIndex('chief@test.be', 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role) VALUES ('chief', 'Animateur', 'chief')");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'chief'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)')
            ->execute([$memberYearId, $functionId, $sectionId]);

        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $this->eventRepository->create($calendar->id, 'Hike des Éclaireurs', '2099-01-01', null, null, null, null, null, null);

        AuthSession::login(1, 'chief@test.be', 'chief');
        \Core\ScoutYear\ScoutYearSession::setPreview($pastYearId);
        try {
            $body = (string) $this->controller->index(new Request('GET', '/calendar', ['calendar' => '0'], [], [], []), [])->getBody();
        } finally {
            \Core\ScoutYear\ScoutYearSession::clear();
            AuthSession::logout();
        }

        $this->assertStringNotContainsString('Hike des Éclaireurs', $body);
    }

    public function testIndexShowsPersonalLinkOnlyWhenAuthenticated(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'member@test.be', 'identified');

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('personal-ics-link', $response->getBody());
        AuthSession::logout();
    }

    public function testIndexHidesPersonalLinkWhenNotAuthenticated(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::logout();

        $request = new Request('GET', '/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringNotContainsString('personal-ics-link', $response->getBody());
        $this->assertStringContainsString('Connectez-vous', $response->getBody());
    }

    /**
     * Member page "Link to Calendrier filtered on that section" (§3) —
     * ?section={id} pre-selects that section's own calendar.
     */
    public function testIndexPreselectsTheCalendarForAValidSectionQueryParam(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['BAL', 'Baladins', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['BAL01', $branchId, 'Renards']);
        $sectionId = (int) $this->pdo->lastInsertId();

        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = $this->calendarRepository->findAll()[0];

        $request = new Request('GET', '/calendar', ['section' => (string) $sectionId], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertMatchesRegularExpression(
            '/href="\/calendar\?calendar=' . $sectionCalendar->id . '[^"]*"[^>]*aria-current="true"/',
            $response->getBody()
        );
    }

    /**
     * @return array{0: int, 1: int} [section id, its calendar id], the calendar holding one
     *                               event, « Réunion du staff », and set to $visibility
     */
    private function sectionCalendarWithAnEvent(string $visibility): array
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['STF', 'Staff', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['STF01', $branchId, 'Staff']);
        $sectionId = (int) $this->pdo->lastInsertId();

        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findAll()[0];
        // Written by the repository: a calendar set to « Les chefs d'unité » before
        // issue #2034 keeps it, and the service no longer offers it.
        $this->calendarRepository->updateVisibility($calendar->id, $visibility);
        $this->eventRepository->create(
            $calendar->id,
            'Réunion du staff',
            '2099-01-01',
            endDate: null,
            startTime: null,
            endTime: null,
            location: 'Chez Alex',
            description: 'Ordre du jour confidentiel',
            createdBy: null
        );

        return [$sectionId, $calendar->id];
    }

    /**
     * Issue #1928: ?section= was resolved among every section calendar, so
     * an anonymous visitor read a calendar reserved to the animateurs —
     * title, place and description — by trying small section ids.
     *
     * @return array<string, array{string}>
     */
    public static function reservedVisibilities(): array
    {
        return [
            'reserved to the animateurs' => ['chief'],
            'reserved to the chefs d\'unité' => ['admin'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedVisibilities')]
    public function testAnAnonymousVisitorGetsNothingOfAReservedSectionCalendarBySectionParam(string $visibility): void
    {
        [$sectionId, $calendarId] = $this->sectionCalendarWithAnEvent($visibility);

        $queries = [
            ['section' => (string) $sectionId],
            ['section' => (string) $sectionId, 'month' => '2099-01'],
        ];
        foreach ($queries as $query) {
            $body = $this->controller->index(new Request('GET', '/calendar', $query, [], [], []), [])->getBody();

            $this->assertStringNotContainsString('Réunion du staff', $body);
            $this->assertStringNotContainsString('Chez Alex', $body);
            $this->assertStringNotContainsString('Ordre du jour confidentiel', $body);
            $this->assertStringNotContainsString('calendar=' . $calendarId, $body, 'not even offered in the picker');
        }
    }

    /**
     * The witness: the same calendar is read by the role it is reserved to,
     * place and description included.
     *
     * @return array<string, array{string, string}> [visibility, role of the reader]
     */
    public static function reservedCalendarAndItsReader(): array
    {
        return [
            'animateur reads a calendar reserved to the animateurs' => ['chief', 'chief'],
            'chef d\'unité reads a calendar reserved to the chefs d\'unité' => ['admin', 'admin'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedCalendarAndItsReader')]
    public function testTheRoleACalendarIsReservedToReadsItBySectionParam(string $visibility, string $role): void
    {
        [$sectionId] = $this->sectionCalendarWithAnEvent($visibility);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, $role . '@test.be', $role);
        try {
            $body = $this->controller->index(
                new Request('GET', '/calendar', ['section' => (string) $sectionId], [], [], []),
                []
            )->getBody();
        } finally {
            AuthSession::logout();
        }

        $this->assertStringContainsString('Réunion du staff', $body);
        $this->assertStringContainsString('Chez Alex', $body, 'the place is rendered, so its absence means something');
    }

    public function testAVisitorStillReadsAPublicSectionCalendarBySectionParam(): void
    {
        [$sectionId] = $this->sectionCalendarWithAnEvent('public');

        $body = $this->controller->index(
            new Request('GET', '/calendar', ['section' => (string) $sectionId], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('Réunion du staff', $body);
    }

    public function testIndexBreadcrumbReflectsTheSelectedCalendar(): void
    {
        // The calendar picker changes what this page shows without changing
        // its URL — the breadcrumb's own active segment must reflect the
        // currently selected calendar, not just the static "Calendrier"
        // label.
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['BAL', 'Baladins', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['BAL01', $branchId, 'Renards']);
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = $this->calendarRepository->findAll()[0];

        $request = new Request('GET', '/calendar', ['calendar' => (string) $sectionCalendar->id], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertMatchesRegularExpression(
            '/aria-current="page">\s*Calendrier · Renards\s*</',
            $response->getBody()
        );
    }

    /**
     * An unknown/bogus section id is silently ignored (same treatment as
     * an unknown ?calendar= id) rather than trusted or erroring.
     */
    public function testIndexIgnoresAnUnknownSectionQueryParam(): void
    {
        $request = new Request('GET', '/calendar', ['section' => '999999'], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testCalendarFeedReturnsIcsContentType(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $this->eventRepository->create($calendar->id, 'Réunion', '2026-03-15', null, null, null, null, null, null);

        $request = new Request('GET', "/calendar/feed/{$calendar->icsToken}.ics", [], [], [], []);
        $response = $this->controller->calendarFeed($request, ['token' => $calendar->icsToken]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/calendar; charset=utf-8', $response->getHeaders()['Content-Type']);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $response->getBody());
        $this->assertStringContainsString('Réunion', $response->getBody());
    }

    public function testCalendarFeedReturns404ForUnknownToken(): void
    {
        $request = new Request('GET', '/calendar/feed/nope.ics', [], [], [], []);
        $response = $this->controller->calendarFeed($request, ['token' => 'nope']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testCalendarFeedIsReachableRegardlessOfVisibility(): void
    {
        // Visibility restricts display on the public page only, not the ICS
        // link itself (see module spec §2).
        $calendar = $this->calendarService->addCalendar('Réservé', 'admin');
        $this->eventRepository->create($calendar->id, 'Secret', '2026-03-15', null, null, null, null, null, null);

        $request = new Request('GET', "/calendar/feed/{$calendar->icsToken}.ics", [], [], [], []);
        $response = $this->controller->calendarFeed($request, ['token' => $calendar->icsToken]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Secret', $response->getBody());
    }

    public function testUnitFeedAggregatesAllCalendars(): void
    {
        $calendarA = $this->calendarService->addCalendar('A', 'public');
        $calendarB = $this->calendarService->addCalendar('B', 'admin');
        $this->eventRepository->create($calendarA->id, 'Event A', '2026-01-01', null, null, null, null, null, null);
        $this->eventRepository->create($calendarB->id, 'Event B', '2026-01-01', null, null, null, null, null, null);

        $token = $this->calendarService->getOrCreateUnitFeedToken();
        $request = new Request('GET', "/calendar/feed/unit/{$token}.ics", [], [], [], []);
        $response = $this->controller->unitFeed($request, ['token' => $token]);

        $this->assertStringContainsString('Event A', $response->getBody());
        $this->assertStringContainsString('Event B', $response->getBody());
    }

    public function testUnitFeedReturns404ForInvalidToken(): void
    {
        $request = new Request('GET', '/calendar/feed/unit/bad.ics', [], [], [], []);
        $response = $this->controller->unitFeed($request, ['token' => 'bad']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testPersonalFeedReturnsEmptyValidCalendarForUnknownToken(): void
    {
        $request = new Request('GET', '/calendar/feed/personal/nope.ics', [], [], [], []);
        $response = $this->controller->personalFeed($request, ['token' => 'nope']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('BEGIN:VCALENDAR', $response->getBody());
        $this->assertStringContainsString('END:VCALENDAR', $response->getBody());
        $this->assertStringNotContainsString('BEGIN:VEVENT', $response->getBody());
    }

    // ---- the fetches that presume a subscription (#1867) ----

    /** @return array{0: int, 1: string} an account and its personal link's token */
    private function accountWithAPersonalLink(): array
    {
        $accountId = (new UserAccountRepository($this->pdo, $this->encryption))->create('feed@test.be')->id;

        return [$accountId, $this->personalFeedService->getOrCreateToken($accountId)];
    }

    /** @return array{first_fetched_at: ?string, last_fetched_at: ?string} */
    private function fetchesOf(int $accountId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT first_fetched_at, last_fetched_at FROM calendar_personal_tokens WHERE user_account_id = ?'
        );
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        \assert(is_array($row));

        return ['first_fetched_at' => $row['first_fetched_at'], 'last_fetched_at' => $row['last_fetched_at']];
    }

    public function testServingAPersonalFeedRecordsItsFetchEvenWithNoEventInIt(): void
    {
        [$accountId, $token] = $this->accountWithAPersonalLink();

        $response = $this->controller->personalFeed(
            new Request('GET', '/calendar/feed/personal/' . $token . '.ics', [], [], [], []),
            ['token' => $token]
        );

        $this->assertStringNotContainsString('BEGIN:VEVENT', $response->getBody());
        $this->assertNotNull($this->fetchesOf($accountId)['first_fetched_at']);
    }

    public function testOpeningTheCalendarPageIsNoFetchOfTheFeed(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        [$accountId] = $this->accountWithAPersonalLink();
        AuthSession::login($accountId, 'feed@test.be', 'identified');

        try {
            $this->controller->index(new Request('GET', '/calendar', [], [], [], []), []);
        } finally {
            AuthSession::logout();
        }

        $this->assertSame(['first_fetched_at' => null, 'last_fetched_at' => null], $this->fetchesOf($accountId));
    }

    public function testAnUnknownTokenAndTheOtherFeedsRecordNothing(): void
    {
        [$accountId] = $this->accountWithAPersonalLink();
        $unitToken = $this->calendarService->getOrCreateUnitFeedToken();

        $this->controller->personalFeed(
            new Request('GET', '/calendar/feed/personal/nope.ics', [], [], [], []),
            ['token' => 'nope']
        );
        $this->controller->unitFeed(
            new Request('GET', '/calendar/feed/unit/x.ics', [], [], [], []),
            ['token' => $unitToken]
        );

        $this->assertSame(['first_fetched_at' => null, 'last_fetched_at' => null], $this->fetchesOf($accountId));
    }

    public function testAFeedWhoseAccountIsGoneRecordsNothing(): void
    {
        [$accountId, $token] = $this->accountWithAPersonalLink();
        // The cascade would delete the row with the account; SQLite in the
        // tests does not enforce it, which leaves exactly the orphan link
        // the service must not count.
        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$accountId]);

        $this->controller->personalFeed(
            new Request('GET', '/calendar/feed/personal/' . $token . '.ics', [], [], [], []),
            ['token' => $token]
        );

        $this->assertSame(['first_fetched_at' => null, 'last_fetched_at' => null], $this->fetchesOf($accountId));
    }

    // ---- the calendar's name in front of each title (#2264) ----

    /** @return list<string> the SUMMARY lines, sorted */
    private static function summaries(\Core\Http\Response $response): array
    {
        preg_match_all('/^SUMMARY:(.*)$/m', str_replace("\r", '', self::unfolded($response->getBody())), $matches);
        sort($matches[1]);

        return $matches[1];
    }

    /** The three feeds say the same thing of the same event, whatever the feed is called. */
    public function testEveryFeedPrefixesATitleWithItsOwnCalendarsName(): void
    {
        [, $staffCalendar] = $this->sectionCalendarWithAnEvent('public');
        $camps = $this->calendarService->addCalendar('Camps', 'public');
        $this->eventRepository->create($camps->id, 'Grand camp', '2099-07-01', null, null, null, null, null, null);
        [, $token] = $this->accountWithAPersonalLink();
        $unit = $this->calendarService->getOrCreateUnitFeedToken();
        $get = static fn(string $path): Request => new Request('GET', $path, [], [], [], []);

        $this->assertSame(
            ['[Camps] Grand camp', '[Staff] Réunion du staff'],
            self::summaries($this->controller->unitFeed($get('/unit.ics'), ['token' => $unit]))
        );
        $this->assertSame(
            ['[Camps] Grand camp'],
            self::summaries($this->controller->calendarFeed($get('/camps.ics'), ['token' => (string) $camps->icsToken]))
        );
        $this->assertSame(
            ['[Camps] Grand camp'],
            self::summaries($this->controller->personalFeed($get('/personal.ics'), ['token' => $token]))
        );
        $this->assertSame(
            'Réunion du staff',
            $this->eventRepository->findByCalendarId($staffCalendar)[0]->title,
            'nothing of it is stored'
        );
    }

    /** A family with a child in each of two sections: one subscription, two names. */
    public function testAFamilySeesWhichSectionEachMeetingIsFor(): void
    {
        $email = 'feed@test.be';
        $yearId = (int) (new ScoutYearService($this->pdo))->getCurrentYear()['id'];
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 20)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES ('anime', 'Animé', 'identified', 1)");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'anime'")->fetchColumn();
        foreach (['LOU1' => 'Dauphins', 'LOU2' => 'Otaries'] as $code => $name) {
            $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
                ->execute([$code, $branchId, $name]);
            $sectionId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['DESK_' . $code]);
            $memberId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare(
                'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, '
                    . 'email_blind_index) VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $memberId,
                $yearId,
                $this->encryption->encrypt('Alex', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $this->encryption->blindIndex($email, 'email'),
            ]);
            $this->pdo->prepare(
                'INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)'
            )->execute([(int) $this->pdo->lastInsertId(), $functionId, $sectionId]);
        }
        $this->calendarService->ensureSectionCalendars();
        foreach ($this->calendarRepository->findAll() as $calendar) {
            $this->eventRepository->create($calendar->id, 'Réunion', '2099-01-01', null, null, null, null, null, null);
        }
        [, $token] = $this->accountWithAPersonalLink();
        $feed = fn(): \Core\Http\Response => $this->controller->personalFeed(
            new Request('GET', '/personal.ics', [], [], [], []),
            ['token' => $token]
        );

        $before = $feed();
        $this->assertSame(['[Dauphins] Réunion', '[Otaries] Réunion'], self::summaries($before));

        $this->pdo->exec("UPDATE sections SET name = 'Dauphins bleus' WHERE desk_code = 'LOU1'");
        $after = $feed();
        $this->assertSame(['[Dauphins bleus] Réunion', '[Otaries] Réunion'], self::summaries($after));
        $values = static function (string $property, \Core\Http\Response $response): array {
            preg_match_all('/^' . $property . ':(.*?)\r$/m', $response->getBody(), $matches);

            return $matches[1];
        };
        $this->assertSame($values('UID', $before), $values('UID', $after), 'the same events, updated in place');
        $this->assertSame(['1', '1'], $values('SEQUENCE', $before));
        $this->assertSame(['2', '2'], $values('SEQUENCE', $after));
    }

    // ---- the name a calendar app shows for the subscription (#1344) ----

    private const LONG_UNIT_NAME = 'Unité Saint-Georges, Les Aigles de la Vallée — Compagnie du Haut-Pays et de la Rivière';

    /** The controller a site with a configured unit name builds (public/index.php). */
    private function controllerForUnit(string $unitName): CalendarPublicController
    {
        $reflection = new \ReflectionClass(CalendarPublicController::class);
        $twig = (new \ReflectionProperty(CalendarPublicController::class, 'twig'))->getValue($this->controller);

        return $reflection->newInstance(
            $twig,
            $this->calendarService,
            new CalendarPickerService($this->calendarService, $this->personalFeedService),
            new MonthGridBuilder(),
            $this->personalFeedService,
            new IcsBuilder(),
            new \Modules\Calendar\Service\CalendarFeedLabelService(
                $this->calendarService,
                new \Modules\Calendar\Repository\CalendarFeedLabelRepository($this->pdo)
            ),
            (new \ReflectionProperty(CalendarPublicController::class, 'scoutYearResolver'))->getValue($this->controller),
            (new \ReflectionProperty(CalendarPublicController::class, 'journalService'))->getValue($this->controller),
            null,
            $unitName
        );
    }

    /** The ICS content lines, with RFC 5545's folding (CRLF + one space) undone. */
    private static function unfolded(string $ics): string
    {
        return str_replace("\r\n ", '', $ics);
    }

    public function testThePersonalFeedIsNamedAfterTheUnit(): void
    {
        $response = $this->controllerForUnit(self::LONG_UNIT_NAME)->personalFeed(
            new Request('GET', '/calendar/feed/personal/nope.ics', [], [], [], []),
            ['token' => 'nope']
        );

        $ics = self::unfolded($response->getBody());
        // The comma is escaped by IcsBuilder, as in any ICS text value.
        $this->assertStringContainsString(
            'X-WR-CALNAME:Unité Saint-Georges\\, Les Aigles de la Vallée — Compagnie du Haut-Pays et de la Rivière',
            $ics
        );
        $this->assertStringNotContainsString('Mon calendrier', $ics);
    }

    /** More than 75 octets, accents included: the line is folded and still reads back whole. */
    public function testALongAccentedUnitNameIsFoldedAndReadsBackWhole(): void
    {
        $this->assertGreaterThan(75, strlen(self::LONG_UNIT_NAME));

        $ics = $this->controllerForUnit(self::LONG_UNIT_NAME)->personalFeed(
            new Request('GET', '/calendar/feed/personal/nope.ics', [], [], [], []),
            ['token' => 'nope']
        )->getBody();

        $this->assertStringContainsString("\r\n ", $ics, 'the long line is folded');
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), 'no physical line past 75 octets: ' . $line);
        }
    }

    public function testTheUnitFeedSaysItIsTheWholeUnit(): void
    {
        $this->calendarService->addCalendar('A', 'public');
        $token = $this->calendarService->getOrCreateUnitFeedToken();

        $ics = self::unfolded($this->controllerForUnit('Unité Saint-Georges')->unitFeed(
            new Request('GET', "/calendar/feed/unit/{$token}.ics", [], [], [], []),
            ['token' => $token]
        )->getBody());

        $this->assertStringContainsString('X-WR-CALNAME:Unité Saint-Georges — Unité complète', $ics);
    }

    /** One specific calendar keeps its own name. */
    public function testASpecificCalendarFeedKeepsTheCalendarsName(): void
    {
        $calendar = $this->calendarService->addCalendar('Calendrier des camps', 'public');

        $ics = self::unfolded($this->controllerForUnit('Unité Saint-Georges')->calendarFeed(
            new Request('GET', "/calendar/feed/{$calendar->icsToken}.ics", [], [], [], []),
            ['token' => $calendar->icsToken]
        )->getBody());

        $this->assertStringContainsString('X-WR-CALNAME:Calendrier des camps', $ics);
        $this->assertStringNotContainsString('Unité Saint-Georges', $ics);
    }

    /** A site that has configured no name still has one: the fallback every page uses. */
    public function testWithoutAConfiguredNameTheFeedsUseTheUsualFallback(): void
    {
        $ics = self::unfolded($this->controller->personalFeed(
            new Request('GET', '/calendar/feed/personal/nope.ics', [], [], [], []),
            ['token' => 'nope']
        )->getBody());

        $this->assertStringContainsString('X-WR-CALNAME:Unité scoute', $ics);
    }

    /** The subscription's address, token and events are what they were. */
    public function testTheNameDoesNotChangeWhatTheFeedCarries(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $this->eventRepository->create($calendar->id, 'Réunion', '2026-03-15', null, null, null, null, null, null);
        $token = $this->calendarService->getOrCreateUnitFeedToken();

        $named = $this->controllerForUnit('Unité Saint-Georges')->unitFeed(
            new Request('GET', "/calendar/feed/unit/{$token}.ics", [], [], [], []),
            ['token' => $token]
        );

        $this->assertSame(200, $named->getStatusCode());
        $this->assertSame('text/calendar; charset=utf-8', $named->getHeaders()['Content-Type']);
        $this->assertStringContainsString('SUMMARY:[Test] Réunion', self::unfolded($named->getBody()));
    }

    /** The composition root hands the controller the configured name — without it the feeds would all say « Unité scoute ». */
    public function testTheCompositionRootPassesTheConfiguredUnitName(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');

        $this->assertMatchesRegularExpression(
            "/new \\\\Modules\\\\Calendar\\\\Controller\\\\CalendarPublicController\\((?:(?!\\n        \\)).)*\\\$settingService->get\\('site_name'\\)/s",
            $source
        );
    }

    public function testRegeneratePersonalTokenRequiresAuthentication(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::logout();
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['_csrf_token' => $token]);
        $response = $this->controller->regeneratePersonalToken($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testRegeneratePersonalTokenValidatesCsrf(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'member@test.be', 'identified');

        $request = $this->createJsonRequest(['_csrf_token' => 'bad']);
        $response = $this->controller->regeneratePersonalToken($request, []);

        $this->assertSame(403, $response->getStatusCode());
        AuthSession::logout();
    }

    public function testRegeneratePersonalTokenSucceedsForAuthenticatedUser(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $csrfToken = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $csrfToken;
        AuthSession::login(1, 'member@test.be', 'identified');

        $request = $this->createJsonRequest(['_csrf_token' => $csrfToken]);
        $response = $this->controller->regeneratePersonalToken($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNotEmpty($decoded['token']);
        AuthSession::logout();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createJsonRequest(array $data): Request
    {
        $request = new RequestWithInput('POST', '/calendar/personal-token/regenerate', [], [], [], [], json_encode($data));

        return $request;
    }
}
