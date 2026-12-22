<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\Role;
use Modules\Calendar\Api\EventAudienceLookupInterface as Levels;
use Modules\Calendar\Api\EventSummary;
use Modules\Covoiturage\Controller\CarpoolController;
use Modules\Covoiturage\Controller\CarpoolOrganizerController;
use Modules\Covoiturage\Repository\CarpoolEvent;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Repository\OfferRepository;
use Modules\Covoiturage\Repository\SeatRequestRepository;
use Modules\Covoiturage\Service\CarpoolAttentionProvider;
use Modules\Covoiturage\Service\CarpoolAudience;
use Modules\Covoiturage\Service\CarpoolBoard;
use Modules\Covoiturage\Service\CarpoolService;
use Modules\Covoiturage\Service\CarpoolViewerResolver;
use Modules\Covoiturage\Service\OfferService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Covoiturage\CovoiturageTestHelper as H;
use Tests\Modules\Covoiturage\FakeCalendar;
use Tests\Modules\Covoiturage\FakeEventAudience;
use Tests\TestTwig;

/**
 * Issue #1893 through the real Router: a carpool linked to the Louveteaux'
 * party is opened by the Louveteaux families, its managers and those
 * already on it — and by nobody else, by NO route: the list, the page, the
 * forms, the offers, the requests and the travel lookup all answer
 * « introuvable » to a Baladins family, as for an id that never existed.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class CarpoolAudienceRoutesTest extends TestCase
{
    private const LOUVETEAUX = 'louveteaux@test.be';
    private const BALADINS = 'baladins@test.be';
    private const EVENT = 801;
    private const CHIEFS_EVENT = 802;

    private \PDO $pdo;
    private int $louveteauxParent;
    private int $baladinsParent;
    private int $driver;
    private int $carpoolId;
    private int $offerId;
    private int $requestId;
    private FakeEventAudience $calendar;
    private ?\Tests\Modules\Covoiturage\FakeEventLocationWriter $locationWriter = null;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        H::createTables($this->pdo);
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2026-2027', '2026-09-01', '2027-08-31', 1)");
        $this->louveteauxParent = $this->account(self::LOUVETEAUX);
        $this->baladinsParent = $this->account(self::BALADINS);
        $this->driver = $this->account('conducteur@test.be');

        $this->carpoolId = H::carpool($this->pdo, 10, 11, [new CarpoolEvent(self::EVENT, 'Fête — Louveteaux', 20, 'Louveteaux')]);
        $this->offerId = H::offer($this->pdo, $this->carpoolId, $this->driver);
        $this->requestId = H::request($this->pdo, $this->offerId, $this->louveteauxParent, ['Tom Leroy']);

        $this->calendar = new FakeEventAudience(
            [self::EVENT => Levels::LEVEL_PUBLIC, self::CHIEFS_EVENT => Levels::LEVEL_CHIEF],
            [self::LOUVETEAUX => [self::EVENT], 'conducteur@test.be' => [self::EVENT]]
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    /**
     * Every route that reaches a carpool, by its own id or through an offer
     * or a request.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function memberRoutes(): array
    {
        return [
            'page' => ['GET', '/covoiturage/{id}', 'show', 'carpool'],
            'offer form' => ['GET', '/covoiturage/{id}/proposer', 'offerForm', 'carpool'],
            'offer' => ['POST', '/covoiturage/{id}/proposer', 'storeOffer', 'carpool'],
            'travel' => ['GET', '/covoiturage/{id}/trajet', 'travel', 'carpool'],
            'edit car' => ['GET', '/covoiturage/voitures/{id}/modifier', 'editOffer', 'offer'],
            'update car' => ['POST', '/covoiturage/voitures/{id}/modifier', 'updateOffer', 'offer'],
            'cancel car' => ['POST', '/covoiturage/voitures/{id}/retirer', 'cancelOffer', 'offer'],
            'ask a seat' => ['POST', '/covoiturage/voitures/{id}/demander', 'requestSeats', 'offer'],
            'accept' => ['POST', '/covoiturage/demandes/{id}/accepter', 'accept', 'request'],
            'refuse' => ['POST', '/covoiturage/demandes/{id}/refuser', 'refuse', 'request'],
            'revoke' => ['POST', '/covoiturage/demandes/{id}/retirer-la-place', 'revoke', 'request'],
            'withdraw' => ['POST', '/covoiturage/demandes/{id}/annuler', 'withdraw', 'request'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('memberRoutes')]
    public function testAFamilyOfAnotherSectionFindsNothingByAnyRoute(string $method, string $path, string $action, string $target): void
    {
        AuthSession::login($this->baladinsParent, self::BALADINS, Role::IDENTIFIED->value);

        $response = $this->handle($method, $path, $action, $target);

        $this->assertSame(404, $response->getStatusCode(), "{$method} {$path}");
        $this->assertStringNotContainsString('Fête', $response->getBody());
        $this->assertStringNotContainsString('Sophie Martin', $response->getBody());
    }

    public function testTheListShowsTheCarpoolToItsFamiliesOnly(): void
    {
        AuthSession::login($this->baladinsParent, self::BALADINS, Role::IDENTIFIED->value);
        $this->assertStringNotContainsString('Fête — Louveteaux', $this->handle('GET', '/covoiturage', 'index')->getBody());

        // A trip without an event stays everybody's.
        H::carpool($this->pdo, 12, null, [], null, 'Gare de Wavre');
        $this->assertStringContainsString('Gare de Wavre', $this->handle('GET', '/covoiturage', 'index')->getBody());

        AuthSession::login($this->account('autre-louveteaux@test.be'), 'autre-louveteaux@test.be', Role::IDENTIFIED->value);
        $this->calendar = new FakeEventAudience(
            [self::EVENT => Levels::LEVEL_PUBLIC],
            ['autre-louveteaux@test.be' => [self::EVENT]]
        );
        $this->assertStringContainsString('Fête — Louveteaux', $this->handle('GET', '/covoiturage', 'index')->getBody());
        $this->assertSame(200, $this->handle('GET', '/covoiturage/{id}', 'show', 'carpool')->getStatusCode());
    }

    /**
     * The maintainer's decision on #1893: a family already on the trip keeps
     * it when it leaves the audience — here, its event moved to a calendar
     * reserved to the animateurs — and can still withdraw.
     */
    public function testAFamilyAlreadyOnTheTripKeepsItAndCanWithdraw(): void
    {
        $this->calendar = new FakeEventAudience([self::EVENT => Levels::LEVEL_CHIEF], []);
        AuthSession::login($this->louveteauxParent, self::LOUVETEAUX, Role::IDENTIFIED->value);

        $this->assertSame(200, $this->handle('GET', '/covoiturage/{id}', 'show', 'carpool')->getStatusCode());
        $this->assertStringContainsString('Fête — Louveteaux', $this->handle('GET', '/covoiturage', 'index')->getBody());

        $response = $this->handle('POST', '/covoiturage/demandes/{id}/annuler', 'withdraw', 'request');
        $this->assertNotSame(404, $response->getStatusCode());
        // Nothing keeps the carpool open to them now: back to the list, not
        // to a page that would answer « introuvable ».
        $this->assertSame('/covoiturage', $response->getHeaders()['Location'] ?? null);
        // A withdrawn request is deleted, not kept with a status.
        $this->assertSame(0, $this->rowsWhere('SELECT COUNT(*) FROM carpool_requests WHERE id = ?', $this->requestId));
    }

    public function testTheDriverKeepsTheCarpoolOfTheirCar(): void
    {
        $this->calendar = new FakeEventAudience([], []);
        AuthSession::login($this->driver, 'conducteur@test.be', Role::IDENTIFIED->value);

        $this->assertSame(200, $this->handle('GET', '/covoiturage/{id}', 'show', 'carpool')->getStatusCode());
        $this->assertSame(200, $this->handle('GET', '/covoiturage/voitures/{id}/modifier', 'editOffer', 'offer')->getStatusCode());
    }

    public function testAChiefOfAnotherSectionNeitherSeesNorEditsIt(): void
    {
        $chief = $this->account('chef-baladins@test.be');
        AuthSession::login($chief, 'chef-baladins@test.be', Role::CHIEF->value);

        $this->assertStringNotContainsString('Fête — Louveteaux', $this->handle('GET', '/covoiturage/organiser', 'index')->getBody());
        foreach (
            [
                ['GET', '/covoiturage/organiser/{id}/modifier', 'edit'],
                ['POST', '/covoiturage/organiser/{id}/modifier', 'update'],
                ['POST', '/covoiturage/organiser/{id}/supprimer', 'delete'],
            ] as [$method, $path, $action]
        ) {
            $this->assertSame(404, $this->handle($method, $path, $action, 'carpool')->getStatusCode(), "{$method} {$path}");
        }
        $this->assertSame(1, $this->rowsWhere('SELECT COUNT(*) FROM carpools WHERE id = ?', $this->carpoolId));
    }

    /**
     * The event of another section is offered to a chief, and its carpool
     * already exists: the refusal must not send them to a page that answers
     * « introuvable » — it says why it cannot be joined instead. Whoever
     * may open it still gets the link.
     */
    public function testADuplicateTheChiefCannotOpenIsNamedWithoutALink(): void
    {
        $chief = $this->account('chef-baladins@test.be');
        AuthSession::login($chief, 'chef-baladins@test.be', Role::CHIEF->value);
        $body = ['event_ids' => [self::EVENT], 'address' => 'Plaine de Basse-Wavre', 'outbound_date' => H::day(10)];

        $page = $this->handle('POST', '/covoiturage/organiser/nouveau', 'store', 'carpool', $body)->getBody();
        $this->assertStringContainsString('Un covoiturage existe déjà', $page);
        $this->assertStringNotContainsString('href="/covoiturage/' . $this->carpoolId . '"', $page);
        $this->assertStringContainsString('Vous ne pouvez pas l\'ouvrir', $page);

        AuthSession::login($chief, self::LOUVETEAUX, Role::CHIEF->value);
        $page = $this->handle('POST', '/covoiturage/organiser/nouveau', 'store', 'carpool', $body)->getBody();
        $this->assertStringContainsString('href="/covoiturage/' . $this->carpoolId . '"', $page);
        $this->assertStringNotContainsString('Vous ne pouvez pas l\'ouvrir', $page);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM carpools')->fetchColumn());
    }

    /**
     * A carpool whose events are of different levels is closed to its
     * families; its organiser keeps it, and is told why — on their list, on
     * the form, and the Staff d'U on « Points d'attention ».
     */
    public function testAMixedCarpoolIsClosedToFamiliesAndItsOrganiserIsTold(): void
    {
        (new CarpoolRepository($this->pdo))->replaceEvents($this->carpoolId, [
            new CarpoolEvent(self::EVENT, 'Fête — Louveteaux', 20, 'Louveteaux'),
            new CarpoolEvent(self::CHIEFS_EVENT, 'Réunion des animateurs', null, null),
        ]);
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);

        $family = $this->account('famille@test.be');
        $this->calendar = new FakeEventAudience(
            [self::EVENT => Levels::LEVEL_PUBLIC, self::CHIEFS_EVENT => Levels::LEVEL_CHIEF],
            ['famille@test.be' => [self::EVENT]]
        );
        AuthSession::login($family, 'famille@test.be', Role::IDENTIFIED->value);
        $this->assertSame(404, $this->handle('GET', '/covoiturage/{id}', 'show', 'carpool')->getStatusCode());

        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $warning = 'calendriers de visibilités différentes';
        $this->assertStringContainsString($warning, html_entity_decode($this->handle('GET', '/covoiturage/organiser', 'index')->getBody(), ENT_QUOTES));
        $form = $this->handle('GET', '/covoiturage/organiser/{id}/modifier', 'edit', 'carpool');
        $this->assertSame(200, $form->getStatusCode());
        $this->assertStringContainsString($warning, html_entity_decode($form->getBody(), ENT_QUOTES));

        $points = (new CarpoolAttentionProvider(new CarpoolRepository($this->pdo), new CarpoolAudience($this->calendar)))
            ->collect(1);
        $this->assertCount(1, $points);
        $this->assertStringContainsString('est masqué aux familles', $points[0]->title);
        $this->assertSame('/covoiturage/organiser/' . $this->carpoolId . '/modifier', $points[0]->actionUrl);
    }

    public function testASoundCarpoolRaisesNoAttentionPoint(): void
    {
        $points = (new CarpoolAttentionProvider(new CarpoolRepository($this->pdo), new CarpoolAudience($this->calendar)))
            ->collect(1);

        $this->assertSame([], $points);
    }

    /**
     * Saving a carpool without its events opens it to the whole unit: the
     * organiser is asked first, and nothing changes until they confirm.
     */
    public function testDroppingEveryEventAsksForAnExplicitConfirmation(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $body = [
            'address' => 'Plaine de Basse-Wavre',
            'outbound_date' => H::day(10),
            'return_date' => H::day(11),
        ];

        $refused = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', $body);
        $this->assertSame(200, $refused->getStatusCode());
        $this->assertStringContainsString('confirm_free_trip', $refused->getBody());
        $this->assertSame(1, $this->rowsWhere('SELECT COUNT(*) FROM carpool_events WHERE carpool_id = ?', $this->carpoolId));

        // Confirmed, but refused for another field: the box stays, ticked.
        $again = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', ['outbound_date' => ''] + $body + ['confirm_free_trip' => '1']);
        $this->assertSame(200, $again->getStatusCode());
        $this->assertMatchesRegularExpression('/name="confirm_free_trip"[^>]*checked/', $again->getBody());
        $this->assertSame(1, $this->rowsWhere('SELECT COUNT(*) FROM carpool_events WHERE carpool_id = ?', $this->carpoolId));

        $saved = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', $body + ['confirm_free_trip' => '1']);
        $this->assertSame(302, $saved->getStatusCode());
        $this->assertSame(0, $this->rowsWhere('SELECT COUNT(*) FROM carpool_events WHERE carpool_id = ?', $this->carpoolId));
    }

    /**
     * #1905: the form carries what it was opened on. Sent after somebody else
     * saved, nothing is written and the form shows the carpool as it now is.
     */
    public function testAnOvertakenFormIsDrawnAgainOnTheCurrentCarpool(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $form = $this->handle('GET', '/covoiturage/organiser/{id}/modifier', 'edit')->getBody();
        $this->assertSame(1, preg_match('/name="version" value="([0-9a-f]{64})"/', $form, $match));

        $this->pdo->exec("UPDATE carpools SET address = 'Gare de Wavre'");
        $response = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', [
            'version' => $match[1],
            'address' => 'Ailleurs',
            'event_ids' => [self::EVENT],
            'outbound_date' => H::day(10),
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('a été modifié pendant', $response->getBody());
        $this->assertStringContainsString('Gare de Wavre', $response->getBody());
        $this->assertStringNotContainsString('Ailleurs', $response->getBody());
        $this->assertStringNotContainsString('value="' . $match[1] . '"', $response->getBody());
        $this->assertSame(1, $this->rowsWhere(
            "SELECT COUNT(*) FROM carpools WHERE address = 'Gare de Wavre' AND id = ?",
            $this->carpoolId
        ));
    }

    /** #1905: leaving the field out is not a way past the comparison. */
    public function testASaveWithoutAVersionIsRefused(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);

        $response = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', [
            'version' => null,
            'address' => 'Ailleurs',
            'event_ids' => [self::EVENT],
            'outbound_date' => H::day(10),
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('a été modifié pendant', $response->getBody());
        $this->assertSame(0, $this->rowsWhere(
            "SELECT COUNT(*) FROM carpools WHERE address = 'Ailleurs' AND id = ?",
            $this->carpoolId
        ));
    }

    public function testEventsOfDifferentLevelsAreRefusedWhenSaving(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);

        $response = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', [
            'event_ids' => [self::EVENT, self::CHIEFS_EVENT],
            'address' => 'Plaine de Basse-Wavre',
            'outbound_date' => H::day(10),
            'return_date' => H::day(11),
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('calendriers de visibilités différentes', html_entity_decode($response->getBody(), ENT_QUOTES));
        $this->assertSame(1, $this->rowsWhere('SELECT COUNT(*) FROM carpool_events WHERE carpool_id = ?', $this->carpoolId));
    }

    /**
     * One event, whose section has since been hidden: the calendar gives it
     * no level. The organiser is told so — not that their events mix levels.
     */
    public function testAnEventWithoutALevelIsRefusedWithItsOwnReason(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $this->calendar = new FakeEventAudience([self::CHIEFS_EVENT => Levels::LEVEL_CHIEF], []);

        $response = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', [
            'event_ids' => [self::EVENT],
            'address' => 'Plaine de Basse-Wavre',
            'outbound_date' => H::day(10),
            'return_date' => H::day(11),
        ]);

        $body = html_entity_decode($response->getBody(), ENT_QUOTES);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('sa section a été masquée ou désactivée', $body);
        $this->assertStringNotContainsString('calendriers de visibilités différentes', $body);
    }

    /**
     * #1894: the edit form opens on the place zone the save would apply —
     * the event whose place is not the carpool's, the box unchecked.
     */
    public function testTheEditFormNamesTheEventWhosePlaceDiffers(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $this->locationWriter = new \Tests\Modules\Covoiturage\FakeEventLocationWriter();

        $body = html_entity_decode(
            $this->handle('GET', '/covoiturage/organiser/{id}/modifier', 'edit')->getBody(),
            ENT_QUOTES
        );

        $this->assertMatchesRegularExpression('/<div class="\s*" data-carpool-divergence>/', $body);
        $this->assertStringContainsString('« Fête — Louveteaux » (Plaine de Basse-Wavre)', $body);
        $this->assertStringContainsString('Mettre à jour la localisation des évènements associés avec celle du covoiturage.', $body);
        $this->assertDoesNotMatchRegularExpression('/id="carpool-sync-events"[^>]*checked/', $body);
        $this->assertDoesNotMatchRegularExpression('/id="carpool-sync-events"[^>]*disabled/', $body);
    }

    public function testAnOrganiserWithoutCalendarRightsIsToldWhyAndMayStillSave(): void
    {
        $creator = $this->account('createur@test.be');
        $this->pdo->prepare('UPDATE carpools SET created_by_user_account_id = ?')->execute([$creator]);
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $this->locationWriter = new \Tests\Modules\Covoiturage\FakeEventLocationWriter([]);

        $body = html_entity_decode(
            $this->handle('GET', '/covoiturage/organiser/{id}/modifier', 'edit')->getBody(),
            ENT_QUOTES
        );
        $this->assertMatchesRegularExpression('/id="carpool-sync-events"[^>]*disabled/', $body);
        $this->assertStringContainsString('Vous ne pouvez pas modifier cet évènement dans le calendrier : « Fête — Louveteaux »', $body);

        $saved = $this->handle('POST', '/covoiturage/organiser/{id}/modifier', 'update', 'carpool', [
            'event_ids' => [self::EVENT],
            'address' => 'Gîte de Han',
            'outbound_date' => H::day(10),
            'return_date' => H::day(11),
        ]);
        $this->assertSame(302, $saved->getStatusCode());
        $this->assertSame([], $this->locationWriter->relocated);
    }

    public function testThePlaceRouteComparesTheAddressAsTyped(): void
    {
        $creator = $this->account('createur@test.be');
        AuthSession::login($creator, 'createur@test.be', Role::CHIEF->value);
        $this->locationWriter = new \Tests\Modules\Covoiturage\FakeEventLocationWriter();
        $controller = $this->organizer();

        $differs = json_decode($controller->eventLocations(new Request('GET', '/covoiturage/organiser/lieux', [
            'ids' => (string) self::EVENT, 'address' => 'Gîte de Han', 'latitude' => '', 'longitude' => '',
        ], [], [], []), [])->getBody(), true);
        $same = json_decode($controller->eventLocations(new Request('GET', '/covoiturage/organiser/lieux', [
            'ids' => (string) self::EVENT, 'address' => 'plaine de basse-wavre', 'latitude' => 'x', 'longitude' => '',
        ], [], [], []), [])->getBody(), true);

        $this->assertSame([self::EVENT], array_column($differs['diverging'], 'id'));
        $this->assertSame([], $differs['blocked']);
        $this->assertSame('', $differs['blocked_message']);
        $this->assertSame([], $same['diverging'], 'formatting alone; and a half-typed point is no point yet');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handle(string $method, string $path, string $action, string $target = 'carpool', array $body = []): Response
    {
        $id = match ($target) {
            'offer' => $this->offerId,
            'request' => $this->requestId,
            default => $this->carpoolId,
        };
        $isOrganizer = str_starts_with($path, '/covoiturage/organiser');
        $class = $isOrganizer ? CarpoolOrganizerController::class : CarpoolController::class;
        $floor = $isOrganizer ? 'chief' : 'identified';

        $router = new Router();
        $router->addRoute($method, $path, $class, $action, $floor);
        $configFile = sys_get_temp_dir() . '/test_covoiturage_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, $this->twig(), new AppConfig($configFile));
        $front->registerController($class, $isOrganizer ? $this->organizer() : $this->members());

        // A save of the organising form carries what it was opened on: the
        // carpool as it is, unless the test says otherwise (null: left out).
        if ($action === 'update') {
            $body += ['version' => (new CarpoolRepository($this->pdo))->findById($this->carpoolId)?->formVersion()];
            $body = array_filter($body, static fn(mixed $value): bool => $value !== null);
        }

        if ($method === 'POST') {
            $body['_csrf_token'] = \Core\Security\CsrfGuard::generateToken();
        }

        return $front->handle(new Request($method, str_replace('{id}', (string) $id, $path), [], $body, [], []));
    }

    /** A bound count: one row id, never concatenated into the SQL. */
    private function rowsWhere(string $sql, int $id): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);

        return (int) $stmt->fetchColumn();
    }

    private function members(): CarpoolController
    {
        return new CarpoolController(
            $this->twig(),
            new CarpoolRepository($this->pdo),
            new OfferRepository($this->pdo, H::encryption()),
            new SeatRequestRepository($this->pdo, H::encryption()),
            $this->board(),
            new OfferService(new OfferRepository($this->pdo, H::encryption()), new SeatRequestRepository($this->pdo, H::encryption()), $this->pdo),
            $this->viewers()
        );
    }

    private function organizer(): CarpoolOrganizerController
    {
        $audience = new CarpoolAudience($this->calendar);

        return new CarpoolOrganizerController(
            $this->twig(),
            new CarpoolRepository($this->pdo),
            new CarpoolService(
                new CarpoolRepository($this->pdo),
                new OfferRepository($this->pdo, H::encryption()),
                H::sections($this->pdo),
                H::members($this->pdo),
                new FakeCalendar([
                    new EventSummary(self::EVENT, 'Fête — Louveteaux', 'Louveteaux', H::day(10), H::day(10), null, 'Plaine de Basse-Wavre', 20, 'Louveteaux'),
                    new EventSummary(self::CHIEFS_EVENT, 'Réunion des animateurs', 'Animateurs', H::day(10), H::day(10), null, 'Plaine de Basse-Wavre'),
                ]),
                $audience,
                $this->locationWriter
            ),
            $this->board(),
            H::sections($this->pdo),
            $this->viewers()
        );
    }

    private function board(): CarpoolBoard
    {
        return new CarpoolBoard(
            new CarpoolRepository($this->pdo),
            new OfferRepository($this->pdo, H::encryption()),
            new SeatRequestRepository($this->pdo, H::encryption()),
            new SettingService(new SettingRepository($this->pdo)),
            H::sections($this->pdo),
            null,
            null,
            new CarpoolAudience($this->calendar)
        );
    }

    private function viewers(): CarpoolViewerResolver
    {
        return new CarpoolViewerResolver(new ScoutYearResolver(
            new ScoutYearService($this->pdo),
            new SettingService(new SettingRepository($this->pdo)),
            new MemberYearRepository($this->pdo)
        ));
    }

    private function twig(): \Twig\Environment
    {
        $twig = TestTwig::create(
            ['covoiturage' => dirname(__DIR__, 4) . '/modules/covoiturage/views'],
            ['param' => static fn(string $key): string => 'Test Unit']
        );
        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'identified');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/');

        return $twig;
    }

    private function account(string $email): int
    {
        $encryption = H::encryption();
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute([$encryption->encrypt($email, 'user_accounts.email'), $encryption->blindIndex($email, 'email')]);

        return (int) $this->pdo->lastInsertId();
    }
}
