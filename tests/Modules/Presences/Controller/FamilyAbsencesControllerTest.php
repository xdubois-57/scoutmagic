<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Controller;

use Core\Config\AppConfig;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\ScoutYear\EffectiveScoutYear;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Modules\Presences\Controller\FamilyAbsencesController;
use Modules\Presences\Family\FamilyChangeNotifier;
use Modules\Presences\Repository\FamilyNoteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Presences\Family\FamilyAbsenceFixture;
use Tests\RequestWithInput;
use Tests\TestTwig;
use Twig\Environment;

/**
 * The families' routes end to end (#1713): the RBAC floor the router
 * enforces (`role_min: identified`, refused one step below — anonymous),
 * and the boundary the controller adds on every call — a child who is not
 * the account's, a meeting of another section, both 404 — through the
 * page, its search and its two writes. The deadlines of D5 are checked
 * through the endpoints, at a fixed moment of the mock-up's week.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyAbsencesControllerTest extends TestCase
{
    private FamilyAbsenceFixture $unit;
    private Environment $twig;
    private string $configFile = '';
    private string $now = '2026-12-08 10:00';
    private ?FamilyChangeNotifier $lateChanges = null;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        $this->twig = TestTwig::create(['presences'], ['param' => static fn (string $key, $default = '') => 'Test']);
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_email', FamilyAbsenceFixture::PARENT);
        $this->twig->addGlobal('current_user_role', 'identified');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'n');

        $this->configFile = sys_get_temp_dir() . '/test_family_absences_' . uniqid() . '.php';
        file_put_contents($this->configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $this->unit = new FamilyAbsenceFixture();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (is_file($this->configFile)) {
            unlink($this->configFile);
        }
    }

    /**
     * Every route of the page, with a request that would succeed for the
     * parent — so a 302 below means the router refused it, nothing else.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function familyRoutes(): array
    {
        return [
            'la page' => ['GET', '/presences/absences'],
            'la recherche' => ['GET', '/presences/absences/recherche'],
            'l\'excuse' => ['POST', '/presences/absences/excuse'],
            'le mot' => ['POST', '/presences/absences/mot'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('familyRoutes')]
    public function testEveryRouteSendsAnAnonymousVisitorToTheLoginPage(string $method, string $path): void
    {
        $response = $this->handle(new Request($method, $path, [], [], [], []));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaders()['Location'] ?? null);
    }

    public function testAnIdentifiedParentSeesTheirChildrenAndNobodyElses(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->handle(new Request('GET', '/presences/absences', [], [], [], []));
        $body = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1', $body);
        self::assertStringContainsString('Absences', $body);
        self::assertStringContainsString('Léa Dupont', $body);
        self::assertStringContainsString('Frère gris (Hugo Dupont)', $body);
        self::assertStringContainsString('Absent (excusé)', $body);
        self::assertStringContainsString('Mot pour le staff', $body);
        self::assertStringContainsString('Les deux prochaines réunions de chaque enfant.', $body);
        self::assertStringNotContainsString('Rolin', $body);
        self::assertStringNotContainsString('Goûter des Lutins', $body);
    }

    public function testAnAccountWithoutChildrenGetsAnExplicitEmptyState(): void
    {
        $this->signIn(FamilyAbsenceFixture::STAFF_ONLY);

        $response = $this->handle(new Request('GET', '/presences/absences', [], [], [], []));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Aucun animé lié à votre compte.', $response->getBody());
        self::assertStringNotContainsString('absences-search-input', $response->getBody());
    }

    public function testTheAgendasLinkOpensThePageOnItsMeeting(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $body = $this->handle(
            new Request('GET', '/presences/absences', ['evenement' => (string) $this->unit->veillee], [], [], [])
        )->getBody();

        self::assertStringContainsString('Veillée de Noël', $body);
        self::assertStringNotContainsString('Jeux de Noël', $body);
        self::assertStringContainsString('Retirer le filtre', $body);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function foreignFilters(): array
    {
        return [
            'une réunion d\'une autre section' => ['evenement', 'lutinsMeeting'],
            'un enfant d\'une autre famille' => ['enfant', 'stranger'],
            'une section sans enfant du compte' => ['section', 'lutins'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignFilters')]
    public function testThePageFilteredOnSomethingNotTheAccountsIsNotFound(string $kind, string $target): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->handle(new Request(
            'GET',
            '/presences/absences',
            [$kind => (string) $this->unit->{$target}],
            [],
            [],
            []
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testTheSearchAnswersWithTheAccountsOwnChildrenOnly(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $data = $this->json($this->handle(
            new Request('GET', '/presences/absences/recherche', ['q' => 'Dupont'], [], [], [])
        ));

        self::assertTrue($data['success']);
        self::assertSame(
            ['Frère gris (Hugo Dupont)', 'Léa Dupont', 'Tom Dupont'],
            array_column($data['children'], 'label')
        );

        $other = $this->json($this->handle(
            new Request('GET', '/presences/absences/recherche', ['q' => 'Rolin'], [], [], [])
        ));
        self::assertSame([], $other['children'], 'another family\'s child is never found');
    }

    public function testExcusingBeforeTheDeadlineSavesAndAnswersTheRealRow(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->postLea('excuse', ['excused' => true]);
        $data = $this->json($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($data['success']);
        self::assertSame('Léa Dupont : absence signalée.', $data['message']);
        self::assertTrue($data['row']['excused']);
        self::assertStringStartsWith('Excusé par Marie Dupont le ', (string) $data['row']['excuse_meta']);
        self::assertTrue($this->stored()?->excused);
        self::assertSame($this->unit->parentAccount, $this->stored()?->excusedBy);
    }

    public function testWithdrawingSaysSo(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $this->postLea('excuse', ['excused' => true]);

        $data = $this->json(
            $this->postLea('excuse', ['excused' => false])
        );

        self::assertSame('Léa Dupont : excuse retirée.', $data['message']);
        self::assertNull($this->stored());
    }

    /** D14: a second toast, only when the section's staff was actually told. */
    public function testALateChangeTheStaffWasToldOfSaysSo(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $notifier = $this->createStub(FamilyChangeNotifier::class);
        $notifier->method('notify')->willReturn(true);
        $this->lateChanges = $notifier;
        // Within the 24 h notice threshold, still before the start.
        $this->now = '2026-12-12 10:00';

        $data = $this->json($this->postLea('mot', ['comment' => 'Je viens à 16 h']));

        self::assertSame('Mot enregistré.', $data['message']);
        self::assertSame('Changement tardif : le staff de la section est notifié.', $data['notice']);
    }

    public function testAChangeNobodyWasToldOfHasNoNotice(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $notifier = $this->createStub(FamilyChangeNotifier::class);
        $notifier->method('notify')->willReturn(false);
        $this->lateChanges = $notifier;
        $this->now = '2026-12-12 10:00';

        self::assertNull($this->json($this->postLea('mot', ['comment' => 'Je viens à 16 h']))['notice']);

        $this->lateChanges = null;
        $this->now = '2026-12-08 10:00';
        self::assertNull($this->json($this->postLea('excuse', ['excused' => true]))['notice']);
    }

    public function testExcusingPastTheDeadlineIsRefusedAndTheRowPutBack(): void
    {
        $this->now = '2026-12-11 20:00';
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->postLea('excuse', ['excused' => true]);
        $data = $this->json($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertFalse($data['success']);
        self::assertSame('Trop tard pour excuser en ligne : le délai est passé.', $data['error']);
        self::assertFalse($data['row']['excused']);
        self::assertTrue($data['row']['excuse_locked']);
        self::assertStringContainsString('Prévenez le staff : meute@example.org', (string) $data['row']['warning']);
        self::assertNull($this->stored(), 'the server applies the deadline, whatever the page sent');
    }

    public function testOnceTheMeetingHasStartedTheExcuseCannotBeWithdrawn(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $this->postLea('excuse', ['excused' => true]);
        $this->now = '2026-12-12 15:00';

        $response = $this->postLea('excuse', ['excused' => false]);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('La réunion a commencé : l\'excuse ne peut plus changer.', $this->json($response)['error']);
        self::assertTrue($this->json($response)['row']['excused']);
        self::assertTrue($this->stored()?->excused);
    }

    public function testTheWordIsSavedDuringTheMeetingAndRefusedAfterIt(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $this->now = '2026-12-12 15:00';

        $saved = $this->postLea('mot', ['comment' => 'Je viens à 16 h']);
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame('Mot enregistré.', $this->json($saved)['message']);
        self::assertSame('Je viens à 16 h', $this->stored()?->comment);

        $this->now = '2026-12-12 18:00';
        $late = $this->postLea('mot', ['comment' => 'Trop tard']);
        self::assertSame(409, $late->getStatusCode());
        self::assertSame('La réunion est terminée : plus rien ne peut changer.', $this->json($late)['error']);
        self::assertSame('Je viens à 16 h', $this->json($late)['row']['comment']);
        self::assertTrue($this->json($late)['row']['comment_locked']);
    }

    /**
     * Only a blank word deletes it: a body that forgets the field is a
     * malformed request, not a deletion.
     */
    public function testAWriteWithoutTheWordIsABadRequestAndKeepsIt(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $this->postLea('mot', ['comment' => 'Un mot']);

        $response = $this->postLea('mot', []);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Un mot', $this->stored()?->comment);
    }

    public function testABlankWordDeletesIt(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);
        $this->postLea('mot', ['comment' => 'Un mot']);

        $data = $this->json($this->postLea('mot', ['comment' => ' ']));

        self::assertSame('Mot supprimé.', $data['message']);
        self::assertNull($this->stored());
    }

    /**
     * Per object, on both writes: another family's child at the right
     * meeting, the account's own child at another section's meeting.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>}>
     */
    public static function foreignWrites(): array
    {
        return [
            'excuser l\'enfant d\'une autre famille' => ['excuse', 'jeux', 'stranger', ['excused' => true]],
            'excuser à une réunion d\'une autre section' => ['excuse', 'lutinsMeeting', 'lea', ['excused' => true]],
            'écrire pour l\'enfant d\'une autre famille' => ['mot', 'jeux', 'stranger', ['comment' => 'Coucou']],
            'écrire à une réunion d\'une autre section' => ['mot', 'hike', 'lea', ['comment' => 'Coucou']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignWrites')]
    public function testAWriteForSomethingNotTheAccountsIsNotFound(
        string $action,
        string $event,
        string $member,
        array $body
    ): void {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->post(
            '/presences/absences/' . $action,
            $this->unit->{$event},
            $this->unit->{$member},
            $body
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertArrayNotHasKey('row', $this->json($response));
        $count = (int) $this->unit->pdo->query('SELECT COUNT(*) FROM presences_family_notes')->fetchColumn();
        self::assertSame(0, $count);
    }

    public function testAWriteWithoutItsCsrfTokenIsRefused(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->handle(new RequestWithInput(
            'POST',
            '/presences/absences/excuse',
            [],
            [],
            [],
            [],
            (string) json_encode(['event_id' => $this->unit->jeux, 'member_id' => $this->unit->lea, 'excused' => true])
        ));

        self::assertSame(403, $response->getStatusCode());
        self::assertNull($this->stored());
    }

    public function testAMalformedWriteIsABadRequest(): void
    {
        $this->signIn(FamilyAbsenceFixture::PARENT);

        $response = $this->postLea('excuse', ['excused' => 'oui']);

        self::assertSame(400, $response->getStatusCode());
        self::assertNull($this->stored());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, int $eventId, int $memberId, array $body): Response
    {
        return $this->handle(new RequestWithInput('POST', $path, [], [], [], [], (string) json_encode([
            'event_id' => $eventId,
            'member_id' => $memberId,
            '_csrf_token' => CsrfGuard::generateToken(),
            ...$body,
        ])));
    }

    /**
     * A write about Léa at the Jeux de Noël — the pair most tests are about.
     *
     * @param array<string, mixed> $body
     */
    private function postLea(string $action, array $body): Response
    {
        return $this->post('/presences/absences/' . $action, $this->unit->jeux, $this->unit->lea, $body);
    }

    private function stored(): ?\Modules\Presences\Repository\FamilyNote
    {
        return (new FamilyNoteRepository($this->unit->pdo, $this->unit->encryption))
            ->find($this->unit->jeux, $this->unit->lea);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $data = json_decode($response->getBody(), true);
        self::assertIsArray($data);

        return $data;
    }

    private function handle(Request $request): Response
    {
        $router = new Router();
        // Read from modules/presences/module.json, floors included: a
        // route whose role_min changes there changes here too, and the
        // anonymous-visitor test sees it.
        $controller = FamilyAbsencesController::class;
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/presences/module.json'),
            true
        );
        self::assertIsArray($manifest);
        $declared = 0;
        foreach ($manifest['routes'] as $route) {
            if ($route['controller'] !== $controller) {
                continue;
            }
            $router->addRoute($route['method'], $route['path'], $controller, $route['action'], $route['role_min']);
            $declared++;
        }
        self::assertSame(count(self::familyRoutes()), $declared, 'every route of the page is tested');

        $absences = $this->unit->absences($this->lateChanges);
        $now = FamilyAbsenceFixture::at($this->now);
        $front = new FrontController($router, $this->twig, new AppConfig($this->configFile));
        $front->registerController($controller, new FamilyAbsencesController(
            $this->twig,
            $absences,
            $this->unit->pageService($absences),
            $this->stubResolver(),
            static fn(): \DateTimeImmutable => $now
        ));

        return $front->handle($request);
    }

    private function stubResolver(): ScoutYearResolver
    {
        return new class ($this->unit->year) extends ScoutYearResolver {
            public function __construct(private int $scoutYearId)
            {
                // No settings table in this test.
            }

            public function getEffectiveYear(
                ?int $sessionOverrideId,
                Role $role,
                ?callable $staffYearEligibility = null
            ): EffectiveScoutYear {
                return new EffectiveScoutYear($this->scoutYearId, '2026-2027', null);
            }
        };
    }

    private function signIn(string $email): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $accountId = $email === FamilyAbsenceFixture::PARENT ? $this->unit->parentAccount : 99;
        AuthSession::login($accountId, $email, 'identified');
    }
}
