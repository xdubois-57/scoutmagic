<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\AppConfig;
use Core\Config\SettingException;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Exception\UserFacingMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Calendar\Controller\CalendarConfigController;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarEmptyingRegistry;
use Modules\Calendar\Service\CalendarEmptyingService;
use Modules\Calendar\Service\CalendarEventService;
use Modules\Calendar\Service\CalendarNotificationService;
use Modules\Calendar\Service\CalendarService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;
use Tests\TestTwig;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CalendarConfigControllerTest extends TestCase
{
    private \PDO $pdo;
    private CalendarConfigController $controller;
    private CalendarService $calendarService;
    private CalendarEventRepository $eventRepository;
    private CalendarRepository $calendarRepository;
    private SettingService $settingService;
    private SectionService $sectionService;
    private JournalService $journalService;
    private CalendarNotificationService $notificationService;
    private Environment $twig;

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
        $this->sectionService = $sectionService;
        $this->calendarService = new CalendarService(
            $this->calendarRepository,
            $this->eventRepository,
            $sectionService,
            new CalendarUnitFeedTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)))
        );

        $this->settingService = new SettingService(new SettingRepository($this->pdo));
        $this->settingService->register('event_default_title', 'Réunion', 'text', 'Nom par défaut', 'desc', 'calendar');
        $this->settingService->register('event_default_start_time', '14:00', 'text', 'Heure début', 'desc', 'calendar');
        $this->settingService->register('event_default_end_time', '16:00', 'text', 'Heure fin', 'desc', 'calendar');
        $this->settingService->register('event_default_location', '', 'text', 'Lieu', 'desc', 'calendar');
        $this->settingService->register('notify_multiday_events_enabled', '0', 'boolean', 'Rappels', 'desc', 'calendar');
        $this->settingService->register('notify_multiday_events_days_before', '14', 'text', 'Délai', 'desc', 'calendar');
        $this->notificationService = new CalendarNotificationService(
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->settingService,
            $this->calendarService,
            $this->eventRepository
        );

        $journalService = new JournalService(new JournalRepository($this->pdo));
        $this->journalService = $journalService;

        $moduleViews = dirname(__DIR__, 4) . '/modules/calendar/views';
        $twig = TestTwig::create(['calendar' => $moduleViews], ['param' => fn(string $k) => 'https://example.test']);
        $this->twig = $twig;
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'superadmin@test.be');
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new CalendarConfigController(
            $twig,
            $this->calendarService,
            $sectionService,
            $this->settingService,
            $journalService,
            $this->notificationService,
            $this->emptyingService()
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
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

    public function testIndexRendersPageWithDefaultsSectionsAndUnitLink(): void
    {
        $this->createSection('BAL01', 'Renards');

        $request = new Request('GET', '/config/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('Réunion', $body);
        $this->assertStringContainsString('Renards', $body);
        $this->assertStringContainsString('Animateurs', $body);
        $this->assertStringContainsString('Unité complète', $body);
        $this->assertStringContainsString('Notifications', $body);
        $this->assertStringContainsString('notify-days-before', $body);
    }

    /**
     * The rule for an empty location is said under the form, where it stays
     * visible: a placeholder would never show on the sites that still store
     * the old default « Local » (issue #497).
     */
    public function testTheEmptyLocationRuleIsWrittenUnderTheForm(): void
    {
        $this->settingService->set('event_default_location', 'Local', 'calendar');

        $body = $this->controller->index(new Request('GET', '/config/calendar', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('value="Local"', $body);
        $this->assertStringContainsString("pour proposer l'adresse des locaux de", $body);
    }

    public function testIndexShowsNonSupprimableForSectionCalendars(): void
    {
        $this->createSection('BAL01', 'Renards');

        $request = new Request('GET', '/config/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('Non supprimable', $response->getBody());
    }

    /**
     * Both lists render the SAME row partial, so the pair of permission
     * selects is identical for a section calendar and a supplementary one
     * — labelled, and stacking on a phone instead of being squeezed onto
     * one flex line. Asserted through the labelled ids the partial emits
     * for each calendar id.
     */
    public function testIndexRendersTheSamePermissionControlsForBothKindsOfCalendar(): void
    {
        $this->createSection('BAL01', 'Renards');

        $request = new Request('GET', '/config/calendar', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $sectionCalendar = $this->calendarService->getSectionCalendars()[0];
        $supplementary = $this->calendarService->getSupplementaryCalendars()[0];

        foreach ([$sectionCalendar->id, $supplementary->id] as $calendarId) {
            $this->assertStringContainsString('id="calendar-visibility-' . $calendarId . '"', $body);
            $this->assertStringContainsString('id="calendar-edit-role-' . $calendarId . '"', $body);
        }
        $this->assertStringContainsString('>Vu par<', $body);
        $this->assertStringContainsString('>Modifié par<', $body);
    }

    /**
     * The ICS caveat used to sit above the supplementary list only, as if
     * a section calendar's events never left the site — they travel in the
     * unit feed and in every member's personal feed. It is now stated once,
     * before the first list.
     */
    public function testIndexStatesTheIcsCaveatBeforeBothCalendarLists(): void
    {
        $this->createSection('BAL01', 'Renards');

        $request = new Request('GET', '/config/calendar', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $warningAt = strpos($body, "elle ne restreint jamais l'accès aux");
        $sectionsAt = strpos($body, 'Calendriers de section');
        $this->assertNotFalse($warningAt);
        $this->assertNotFalse($sectionsAt);
        $this->assertLessThan($sectionsAt, $warningAt);
    }

    /**
     * The permission selects save on change (calendar-config.js), like
     * every other single independent control on the site — the page says
     * so rather than leaving an admin hunting for a « Enregistrer » button
     * that does not exist.
     */
    public function testIndexSaysThePermissionSelectsSaveOnTheirOwn(): void
    {
        $request = new Request('GET', '/config/calendar', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringContainsString('il n\'y a pas de bouton', $body);
    }

    public function testIndexDisablesDeleteButtonForCalendarWithEvents(): void
    {
        $calendar = $this->calendarService->addCalendar('Anniversaires', 'public');
        $this->eventRepository->create($calendar->id, 'Event', '2026-01-01', null, null, null, null, null, null);

        $request = new Request('GET', '/config/calendar', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertMatchesRegularExpression(
            '/data-calendar-id="' . $calendar->id . '".*?disabled/s',
            $response->getBody()
        );
    }

    public function testUpdateDefaultsChangesSettings(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest([
            'event_default_title' => 'Activité',
            'event_default_start_time' => '10:00',
            'event_default_end_time' => '12:00',
            'event_default_location' => 'Local Scout',
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->updateDefaults($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('Activité', $this->settingService->get('event_default_title', 'calendar'));
    }

    /**
     * Core\Config\SettingException is being made French and user-facing in a
     * separate change, so this pins the ROUTING rather than one of the two
     * outcomes: whatever the JSON says must be what
     * Core\Exception\UserFacingMessage decides — the exception's own message
     * once it is marked, the sentence written here while it is not. The one
     * thing it can never be is `$e->getMessage()` unconditionally.
     */
    public function testUpdateDefaultsShowsAFailureOnlyThroughTheUserFacingHelper(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $failure = new SettingException("Setting 'event_default_title' is not editable.");
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('set')->willThrowException($failure);
        $controller = new CalendarConfigController(
            $this->twig, $this->calendarService, $this->sectionService,
            $settingService, $this->journalService, $this->notificationService, $this->emptyingService()
        );

        $response = $controller->updateDefaults(
            $this->createJsonRequest(['event_default_title' => 'X', '_csrf_token' => $token]),
            []
        );

        $this->assertSame(400, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertSame(
            UserFacingMessage::from(
                $failure,
                "Cette valeur par défaut n'a pas pu être enregistrée — vérifiez la valeur saisie, puis réessayez."
            ),
            $decoded['error']
        );

        // And, whichever side of the marker it lands on, the technical text
        // is never the thing shown unless someone claimed it was fit to be.
        if (!$failure instanceof \Core\Exception\UserFacingException) {
            $this->assertStringNotContainsString('not editable', $decoded['error']);
        }

        // A default that was not saved stays unsaved until somebody tries
        // again: `error`, never `info` (issue #1450).
        $this->assertSame(
            ['error'],
            $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'defaults_update_failed'")
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    public function testUpdateDefaultsValidatesCsrf(): void
    {
        $request = $this->createJsonRequest(['event_default_title' => 'X', '_csrf_token' => 'bad']);
        $response = $this->controller->updateDefaults($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUpdateNotificationSettingsPersistsBothValues(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['enabled' => true, 'days_before' => 21, '_csrf_token' => $token]);
        $response = $this->controller->updateNotificationSettings($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertTrue($this->notificationService->isEnabled());
        $this->assertSame(21, $this->notificationService->getDaysBefore());
    }

    public function testUpdateNotificationSettingsRejectsOutOfRangeDaysBefore(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['days_before' => 0, '_csrf_token' => $token]);
        $response = $this->controller->updateNotificationSettings($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testUpdateNotificationSettingsValidatesCsrf(): void
    {
        $request = $this->createJsonRequest(['enabled' => true, '_csrf_token' => 'bad']);
        $response = $this->controller->updateNotificationSettings($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUpdateVisibilityChangesCalendarVisibility(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, 'visibility' => 'admin', '_csrf_token' => $token]);
        $response = $this->controller->updateVisibility($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('admin', $this->calendarRepository->findById($calendar->id)->visibility);
    }

    private function sectionCalendar(): \Modules\Calendar\Repository\Calendar
    {
        $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();

        return $this->calendarService->getSectionCalendars()[0];
    }

    private function postVisibility(int $calendarId, string $visibility): \Core\Http\Response
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $this->controller->updateVisibility($this->createJsonRequest([
            'calendar_id' => $calendarId,
            'visibility' => $visibility,
            '_csrf_token' => $token,
        ]), []);
    }

    /** The « Vu par » select of one calendar, as rendered. */
    private function visibilitySelect(int $calendarId): string
    {
        $body = $this->controller->index(new Request('GET', '/config/calendar', [], [], [], []), [])->getBody();
        $pattern = '/<select[^>]*id="calendar-visibility-' . $calendarId . '".*?<\/select>/s';
        $this->assertSame(1, preg_match($pattern, $body, $match));

        return $match[0];
    }

    /**
     * Issue #2034: the presence pages and the multi-day reminder answer to
     * the section's staff, so a section calendar reserved to the chefs
     * d'unité would still reach them.
     */
    public function testASectionCalendarCannotBeReservedToTheChefsDUnite(): void
    {
        $calendar = $this->sectionCalendar();
        $this->assertStringNotContainsString('value="admin"', $this->visibilitySelect($calendar->id));

        $response = $this->postVisibility($calendar->id, 'admin');

        $this->assertSame(400, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('Un calendrier de section ne peut pas être réservé', $decoded['error']);
        $stored = $this->calendarRepository->findById($calendar->id);
        $this->assertSame($calendar->visibility, $stored->visibility);
        $this->assertSame($calendar->editRoleMin, $stored->editRoleMin);
        $this->assertSame(0, $this->journalCount('visibility_changed'));
    }

    /**
     * One set so before is shown as it is, cannot be chosen again, says why,
     * and leaves it only when somebody picks something else.
     */
    public function testASectionCalendarAlreadyReservedKeepsItUntilChanged(): void
    {
        $calendar = $this->sectionCalendar();
        $this->calendarRepository->updateVisibility($calendar->id, 'admin');

        $select = $this->visibilitySelect($calendar->id);
        $this->assertMatchesRegularExpression('/<option value="admin" selected disabled/', $select);
        $body = $this->controller->index(new Request('GET', '/config/calendar', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('id="calendar-visibility-' . $calendar->id . '-help"', $body);
        $this->assertStringContainsString('Cet ancien réglage reste en place', $body);

        $refused = $this->postVisibility($calendar->id, 'admin');
        $this->assertSame(400, $refused->getStatusCode());
        $this->assertStringContainsString('Choisissez « Tous »', json_decode($refused->getBody(), true)['error']);
        $this->assertSame('admin', $this->calendarRepository->findById($calendar->id)->visibility);

        $this->assertSame(200, $this->postVisibility($calendar->id, 'chief')->getStatusCode());
        $this->assertSame('chief', $this->calendarRepository->findById($calendar->id)->visibility);
        $this->assertStringNotContainsString('value="admin"', $this->visibilitySelect($calendar->id));
    }

    /**
     * Staff d'U is a section, and its staff are the chefs d'unité: reserving
     * its calendar to them hides nothing from anybody who would still get it.
     */
    public function testTheStaffDUniteCalendarCanBeReservedToTheChefsDUnite(): void
    {
        $sectionId = $this->createSection('STAFFDU', "Staff d'U");
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);

        $select = $this->visibilitySelect($calendar->id);
        $this->assertStringContainsString('value="admin"', $select);
        $this->assertStringNotContainsString('disabled', $select);

        $this->assertSame(200, $this->postVisibility($calendar->id, 'admin')->getStatusCode());
        $this->assertSame('admin', $this->calendarRepository->findById($calendar->id)->visibility);
        $this->assertStringNotContainsString('disabled', $this->visibilitySelect($calendar->id));
    }

    public function testACalendarWithoutASectionStillOffersTheChefsDUnite(): void
    {
        $calendar = $this->calendarService->addCalendar('Staff', 'chief');

        $this->assertStringContainsString('value="admin"', $this->visibilitySelect($calendar->id));
        $this->assertSame(200, $this->postVisibility($calendar->id, 'admin')->getStatusCode());
        $this->assertSame('admin', $this->calendarRepository->findById($calendar->id)->visibility);
    }

    public function testUpdateVisibilityRefusesAnUnknownValueAndWritesNothing(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest([
            'calendar_id' => $calendar->id,
            'visibility' => 'everyone',
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->updateVisibility($request, []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Visibilité invalide.'],
            json_decode($response->getBody(), true)
        );
        $this->assertSame('public', $this->calendarRepository->findById($calendar->id)->visibility);
        $this->assertSame(0, $this->journalCount('visibility_changed'));
    }

    public function testAddCalendarCreatesCustomCalendar(): void
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['name' => 'Anniversaires', 'visibility' => 'public', '_csrf_token' => $token]);
        $response = $this->controller->addCalendar($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNotNull($this->calendarRepository->findById($decoded['calendar_id']));
    }

    public function testAddCalendarRejectsDuplicateName(): void
    {
        $this->calendarService->addCalendar('Anniversaires', 'public');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['name' => 'Anniversaires', 'visibility' => 'public', '_csrf_token' => $token]);
        $response = $this->controller->addCalendar($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testRegenerateTokenChangesIcsToken(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $oldToken = $calendar->icsToken;
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, '_csrf_token' => $token]);
        $response = $this->controller->regenerateToken($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNotSame($oldToken, $decoded['ics_token']);
    }

    public function testRegenerateTokenRefusesASectionCalendarAndKeepsItsToken(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $this->assertNotNull($calendar);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, '_csrf_token' => $token]);
        $response = $this->controller->regenerateToken($request, []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => "Un calendrier de section n'a pas de lien ICS individuel."],
            json_decode($response->getBody(), true)
        );
        $this->assertSame($calendar->icsToken, $this->calendarRepository->findById($calendar->id)->icsToken);
        $this->assertSame(0, $this->journalCount('token_regenerated'));
    }

    public function testDeleteCalendarRemovesUnusedCustomCalendar(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, '_csrf_token' => $token]);
        $response = $this->controller->deleteCalendar($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNull($this->calendarRepository->findById($calendar->id));
    }

    public function testDeleteCalendarRejectsCalendarWithEvents(): void
    {
        $calendar = $this->calendarService->addCalendar('Test', 'public');
        $this->eventRepository->create($calendar->id, 'Event', '2026-01-01', null, null, null, null, null, null);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, '_csrf_token' => $token]);
        $response = $this->controller->deleteCalendar($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertNotNull($this->calendarRepository->findById($calendar->id));
    }

    public function testDeleteCalendarRejectsSectionCalendar(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, '_csrf_token' => $token]);
        $response = $this->controller->deleteCalendar($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testRegenerateUnitTokenChangesToken(): void
    {
        $oldToken = $this->calendarService->getOrCreateUnitFeedToken();
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['_csrf_token' => $token]);
        $response = $this->controller->regenerateUnitToken($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertNotSame($oldToken, $decoded['token']);
    }

    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/config/calendar', CalendarConfigController::class, 'index', 'superadmin');
        $router->addRoute(
            'POST',
            '/config/calendar/empty',
            CalendarConfigController::class,
            'emptyCalendar',
            'superadmin'
        );

        $configFile = sys_get_temp_dir() . '/test_calendar_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, $this->twig, $config);
        $fc->registerController(
            CalendarConfigController::class,
            new CalendarConfigController(
                $this->twig,
                $this->calendarService,
                $this->sectionService,
                $this->settingService,
                $this->journalService,
                $this->notificationService,
                $this->emptyingService()
            )
        );

        return $fc;
    }

    /**
     * RBAC boundary for /config/calendar: superadmin -> 200, admin
     * ("Chef d'Unité") -> 403.
     *
     * IT-03 wanted to open this screen to admin so a chef d'unité could set
     * "Qui peut modifier les évènements" themselves. That is not reachable
     * for a MODULE route: Core\Module\ModuleManifest refuses a role_min
     * more permissive than its menu's, and the Configuration menu is
     * superadmin. A manifest that tries it is rejected at load and the
     * module simply stops existing. The setting therefore lives at
     * superadmin like the rest of this screen.
     */
    public function testSuperadminGetsPage(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $response = $this->buildFrontController()->handle(new Request('GET', '/config/calendar', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Calendrier', $response->getBody());
    }

    public function testAdminIsDenied(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');

        $response = $this->buildFrontController()->handle(new Request('GET', '/config/calendar', [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * The manifest itself must stay loadable. A module route declared more
     * permissively than its menu is not a soft warning: ModuleManifest
     * throws, ModuleManager drops the module, and the calendar disappears
     * from the site with no other symptom than an "Inactif" badge.
     */
    public function testTheManifestStillLoadsWithTheseRoleMins(): void
    {
        $raw = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/calendar/module.json'), true);

        $manifest = \Core\Module\ModuleManifest::fromArray($raw);

        $this->assertSame('calendar', $manifest->id);
    }

    // --- IT-03: "Qui peut modifier les évènements" ---

    public function testUpdateEditRoleChangesTheWriteRole(): void
    {
        $calendar = $this->calendarService->addCalendar('Animateurs', 'chief');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, 'edit_role_min' => 'admin', '_csrf_token' => $token]);
        $response = $this->controller->updateEditRole($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('admin', $this->calendarRepository->findById($calendar->id)->editRoleMin);
        // The audience is untouched: that is the whole point of the pair.
        $this->assertSame('chief', $this->calendarRepository->findById($calendar->id)->visibility);
    }

    public function testUpdateEditRoleRefusesACombinationTheAudienceContradicts(): void
    {
        $calendar = $this->calendarService->addCalendar('Réservé', 'admin');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, 'edit_role_min' => 'chief', '_csrf_token' => $token]);
        $response = $this->controller->updateEditRole($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertSame('admin', $this->calendarRepository->findById($calendar->id)->editRoleMin);
    }

    public function testUpdateEditRoleValidatesCsrf(): void
    {
        $calendar = $this->calendarService->addCalendar('Animateurs', 'chief');

        $request = $this->createJsonRequest(['calendar_id' => $calendar->id, 'edit_role_min' => 'admin', '_csrf_token' => 'bad']);
        $response = $this->controller->updateEditRole($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    // --- « Supprimer tous les évènements » (issue #2112) ---

    private function emptyingService(): CalendarEmptyingService
    {
        return new CalendarEmptyingService(
            $this->eventRepository,
            $this->calendarService,
            new CalendarEventService($this->eventRepository, $this->calendarService, $this->notificationService),
            new CalendarEmptyingRegistry(),
            $this->pdo
        );
    }

    public function testEveryRealCalendarOffersToBeEmptiedAndTheUnitFeedDoesNot(): void
    {
        $this->createSection('BAL01', 'Renards');
        $filled = $this->calendarService->addCalendar('Camps', 'public')->id;
        $this->eventRepository->create($filled, 'Camp', '2020-07-01', null, null, null, null, null, null);
        $this->eventRepository->create($filled, 'Camp', '2999-07-01', null, null, null, null, null, null);

        $body = $this->controller->index(new Request('GET', '/config/calendar', [], [], [], []), [])->getBody();

        // Renards, « Animateurs » and « Camps » — not « Unité complète ».
        $this->assertSame(3, substr_count($body, 'empty-calendar-btn'));
        $row = $this->emptyButton($body, $filled);
        $this->assertStringContainsString('data-calendar-name="Camps"', $row);
        $this->assertStringContainsString('data-past="1" data-upcoming="1"', $row);
        $this->assertStringContainsString($this->emptyingService()->contents()[$filled]->fingerprint, $row);
        $this->assertStringNotContainsString(' disabled', $row);
        foreach ($this->calendarService->getSectionCalendars() as $calendar) {
            $this->assertStringContainsString(' disabled', $this->emptyButton($body, $calendar->id));
        }
    }

    public function testEmptyCalendarDeletesTheEventsKeepsTheCalendarAndIsJournalled(): void
    {
        $calendarId = $this->calendarService->addCalendar('Camps', 'public')->id;
        $this->eventRepository->create($calendarId, 'Camp', '2999-07-01', null, null, null, null, null, null);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $response = $this->controller->emptyCalendar($this->createJsonRequest([
            'calendar_id' => $calendarId,
            'fingerprint' => $this->emptyingService()->contents()[$calendarId]->fingerprint,
            '_csrf_token' => $token,
        ]), []);

        $this->assertSame(['success' => true, 'deleted' => 1], json_decode($response->getBody(), true));
        $this->assertSame([], $this->eventRepository->findByCalendarId($calendarId));
        $this->assertNotNull($this->calendarRepository->findById($calendarId));
        $context = (string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'calendar_emptied'"
        )->fetchColumn();
        $this->assertSame(['calendar_id' => $calendarId, 'deleted_events' => 1], json_decode($context, true));
    }

    /** @return array<string, array{mixed}> */
    public static function wrongFingerprints(): array
    {
        return ['absent' => [null], 'not a string' => [['x']], 'another calendar' => ['abc']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrongFingerprints')]
    public function testEmptyCalendarRefusesWhatWasNotConfirmed(mixed $fingerprint): void
    {
        $calendarId = $this->calendarService->addCalendar('Camps', 'public')->id;
        $this->eventRepository->create($calendarId, 'Camp', '2999-07-01', null, null, null, null, null, null);
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $response = $this->controller->emptyCalendar($this->createJsonRequest([
            'calendar_id' => $calendarId, 'fingerprint' => $fingerprint, '_csrf_token' => $token,
        ]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertCount(1, $this->eventRepository->findByCalendarId($calendarId));
        $this->assertSame(0, $this->journalCount('calendar_emptied'));
    }

    public function testEmptyCalendarValidatesCsrfAndIsClosedToAChefDUnite(): void
    {
        $calendarId = $this->calendarService->addCalendar('Camps', 'public')->id;
        $this->eventRepository->create($calendarId, 'Camp', '2999-07-01', null, null, null, null, null, null);
        $data = [
            'calendar_id' => $calendarId,
            'fingerprint' => $this->emptyingService()->contents()[$calendarId]->fingerprint,
            '_csrf_token' => 'bad',
        ];

        $this->assertSame(403, $this->controller->emptyCalendar($this->createJsonRequest($data), [])->getStatusCode());

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        AuthSession::login(1, 'admin@test.be', 'admin');
        $request = new RequestWithInput(
            'POST',
            '/config/calendar/empty',
            [],
            [],
            [],
            [],
            json_encode(['_csrf_token' => $token] + $data)
        );
        $this->assertSame(403, $this->buildFrontController()->handle($request)->getStatusCode());
        $this->assertCount(1, $this->eventRepository->findByCalendarId($calendarId));
    }

    private function emptyButton(string $body, int $calendarId): string
    {
        $found = preg_match(
            '/<button[^>]*empty-calendar-btn[^>]*data-calendar-id="' . $calendarId . '"[^>]*>/',
            $body,
            $match
        );
        $this->assertSame(1, $found, 'No button for calendar ' . $calendarId);

        return $match[0];
    }

    private function journalCount(string $eventType): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE category = ? AND event_type = ?');
        $stmt->execute(['calendar', $eventType]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createJsonRequest(array $data): Request
    {
        $request = new RequestWithInput('POST', '/config/calendar/defaults', [], [], [], [], json_encode($data));

        return $request;
    }
}
