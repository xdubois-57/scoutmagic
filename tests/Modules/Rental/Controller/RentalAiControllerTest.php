<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmResponse;
use Modules\LlmConnector\Api\LlmTier;
use Modules\Rental\Ai\RentalAiAssistant;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Controller\RentalAiController;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalPricingRepository;
use Modules\Rental\Service\RentalAiAdvisor;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalCommunicationService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\InMemoryTriageMail;
use Tests\Modules\Rental\RentalTestHelper;
use Twig\Environment;

/**
 * The three AI helpers of a booking's managers (#1836): they propose and
 * store nothing, answer `{success: false}` with no detail when the model has
 * nothing, and send the provider no more than `PRIVACY.md` lists.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalAiControllerTest extends TestCase
{
    /** 1×1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private \PDO $pdo;
    private Environment $twig;
    private EncryptionService $encryption;
    private RentalAssetRepository $assets;
    private RentalAssetManagerRepository $managers;
    private RentalBookingRepository $bookings;
    private RentalAuthorizationService $authorization;
    private \Core\ScoutYear\ScoutYearResolver $years;
    private int $scoutYearId;
    private int $assetId;
    private int $otherAssetId;
    private string $tempFile = '';

    /** @var list<LlmRequest> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settings = new SettingService(new SettingRepository($this->pdo));
        $scoutYears = new ScoutYearService($this->pdo);
        $this->scoutYearId = $scoutYears->getCurrentYear()['id'];
        $this->years = new \Core\ScoutYear\ScoutYearResolver($scoutYears, $settings, new MemberYearRepository($this->pdo));

        $this->assets = new RentalAssetRepository($this->pdo, $this->encryption);
        $this->managers = new RentalAssetManagerRepository($this->pdo);
        $this->bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->authorization = new RentalAuthorizationService(
            new MemberService(
                new MemberYearRepository($this->pdo),
                new MemberProfileRepository(Connection::withPdo($this->pdo), $this->encryption)
            ),
            $this->assets,
            $this->managers
        );

        $this->assetId = $this->assets->create('Local', 'Local Saint-Georges', 'local-saint-georges', 60, 1, null, null, null, true);
        $this->otherAssetId = $this->assets->create('Local', 'Local des autres', 'local-des-autres', 60, 1, null, null, null, true);

        $this->twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views']
        );
        $this->twig->addGlobal('site_name', 'Unité Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_role', 'identified');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('current_path', '/mes-locations');
        $this->twig->addGlobal('csp_nonce', 'test-nonce');

        $this->signInAsManager();
    }

    protected function tearDown(): void
    {
        $_FILES = [];
        if ($this->tempFile !== '' && is_file($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    private function signInAsManager(): void
    {
        $email = 'manager@test.be';
        $memberId = RentalTestHelper::insertMember($this->pdo, 'D-MANAGER1');
        RentalTestHelper::insertMemberYear($this->pdo, $this->encryption, $memberId, $this->scoutYearId, $email);
        $this->managers->grant($this->assetId, $memberId, false);
        AuthSession::login(1, $email, 'identified');
    }

    private function connector(string $answer, bool $available = true): LlmConnectorInterface
    {
        return new class ($answer, $available, $this->requests) implements LlmConnectorInterface {
            /** @param list<LlmRequest> $requests */
            public function __construct(private string $answer, private bool $available, public array &$requests)
            {
            }

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function isTierAvailable(LlmTier $tier): bool
            {
                return $this->available;
            }

            public function complete(LlmRequest $request): LlmResponse
            {
                $this->requests[] = $request;

                return new LlmResponse($this->answer, null, 10, 5);
            }
        };
    }

    private function controller(
        string $answer,
        bool $available = true,
        ?InMemoryTriageMail $mail = null
    ): RentalAiController {
        $assistant = new RentalAiAssistant($this->connector($answer, $available));

        return new RentalAiController(
            $this->twig,
            $this->authorization,
            $this->years,
            $this->assets,
            $this->bookings,
            $assistant,
            new RentalAiAdvisor(
                $assistant,
                new RentalPricingRepository($this->pdo),
                $mail === null ? null : new RentalCommunicationService(
                    $this->bookings,
                    new \Modules\Rental\Repository\RentalDocumentRepository($this->pdo),
                    $this->authorization,
                    new JournalService(new JournalRepository($this->pdo)),
                    $mail
                ),
                bookings: $this->bookings
            )
        );
    }

    private function booking(
        int $assetId,
        string $reference = 'LOC-A2B3C4',
        ?string $comment = null,
        BookingStatus $status = BookingStatus::RECEIVED
    ): RentalBooking {
        $created = $this->bookings->create(
            $assetId,
            $reference,
            '2027-07-01',
            '2027-07-04',
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => '+32 495 11 22 33',
                'organisation' => 'Les Scouts de Nulle Part',
                'purpose' => 'Week-end de groupe',
                'comment' => $comment,
            ],
            null,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        if ($status !== BookingStatus::RECEIVED) {
            $this->bookings->setStatus($created['id'], $status, new \DateTimeImmutable('2027-01-02 10:00:00'));
        }
        $booking = $this->bookings->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }

    /** @param array<string, string> $params */
    private function post(RentalAiController $controller, string $path, string $action, array $params, bool $csrf = true): Response
    {
        $body = $csrf ? ['_csrf_token' => CsrfGuard::generateToken()] : [];
        $_POST = $body;
        $router = new Router();
        $router->addRoute('POST', $path, RentalAiController::class, $action, 'identified');
        $requestPath = $path;
        foreach ($params as $name => $value) {
            $requestPath = str_replace('{' . $name . '}', $value, $requestPath);
        }

        $configFile = sys_get_temp_dir() . '/test_rental_ai_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, $this->twig, new AppConfig($configFile));
        $front->registerController(RentalAiController::class, $controller);
        $response = $front->handle(new Request('POST', $requestPath, [], $body, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));
        @unlink($configFile);

        return $response;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function photo(?string $bytes = null): void
    {
        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'ai');
        file_put_contents($this->tempFile, $bytes ?? base64_decode(self::PNG));
        $_FILES = ['photo' => [
            'name' => 'cadran.png',
            'type' => 'image/png',
            'tmp_name' => $this->tempFile,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($this->tempFile),
        ]];
    }

    private const METER = '/mes-locations/{slug}/ia/compteur';
    private const MISSING = '/mes-locations/{slug}/reservations/{id}/ia/manquant';
    private const SUMMARY = '/mes-locations/{slug}/reservations/{id}/ia/resume';

    // ── Meter ───────────────────────────────────────────────────────────

    public function testTheThreeRoutesAreDeclaredForAnIdentifiedAccountAndPostOnly(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'), true);
        $found = [];
        foreach ($manifest['routes'] as $route) {
            if (in_array($route['path'], [self::METER, self::MISSING, self::SUMMARY], true)) {
                $found[$route['path']] = $route;
            }
        }

        $this->assertCount(3, $found);
        foreach ($found as $path => $route) {
            // The asset's managers are checked inside the controller; the
            // route only asks for a signed-in account, and never answers a GET.
            $this->assertSame('POST', $route['method'], $path);
            $this->assertSame('identified', $route['role_min'], $path);
        }
    }

    public function testAnAnonymousVisitorIsRefusedOnEveryRouteAndNothingIsAsked(): void
    {
        $booking = $this->booking($this->assetId);
        $this->photo();
        \Core\Security\AuthSession::logout();

        $routes = [
            ['meter', self::METER],
            ['missing', self::MISSING],
            ['summary', self::SUMMARY],
        ];
        foreach ($routes as [$action, $path]) {
            $response = $this->post(
                $this->controller('813,070'),
                $path,
                $action,
                ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
            );
            $this->assertContains($response->getStatusCode(), [302, 401, 403], $action);
        }
        $this->assertSame([], $this->requests);
    }

    public function testADialPhotoComesBackAsTheValueAFieldHolds(): void
    {
        $this->photo();

        $answer = $this->json($this->post(
            $this->controller('813,070'),
            self::METER,
            'meter',
            ['slug' => 'local-saint-georges']
        ));

        $this->assertSame(['success' => true, 'value' => '813,07'], $answer);
        $this->assertCount(1, $this->requests);
        $this->assertSame(LlmTier::OCR, $this->requests[0]->tier);
    }

    public function testTheIndexIsFormattedWithoutGroupingOrTrailingZeros(): void
    {
        $this->assertSame('813,07', RentalAiController::formatIndex(813070));
        $this->assertSame('1234', RentalAiController::formatIndex(1234000));
        $this->assertSame('1234,567', RentalAiController::formatIndex(1234567));
        $this->assertSame('0', RentalAiController::formatIndex(0));
        $this->assertSame('1000', RentalAiController::formatIndex(1000000));
    }

    public function testAnUnreadableDialIsNothing(): void
    {
        $this->photo();

        $answer = $this->json($this->post(
            $this->controller('ILLISIBLE'),
            self::METER,
            'meter',
            ['slug' => 'local-saint-georges']
        ));

        $this->assertSame(['success' => false], $answer);
    }

    public function testAFileThatIsNotAnImageIsNeverSentToTheModel(): void
    {
        $this->photo('%PDF-1.4 pas une image');

        $answer = $this->json($this->post(
            $this->controller('813'),
            self::METER,
            'meter',
            ['slug' => 'local-saint-georges']
        ));

        $this->assertSame(['success' => false], $answer);
        $this->assertSame([], $this->requests);
    }

    public function testNoPhotoIsNothing(): void
    {
        $_FILES = [];

        $answer = $this->json($this->post(
            $this->controller('813'),
            self::METER,
            'meter',
            ['slug' => 'local-saint-georges']
        ));

        $this->assertSame(['success' => false], $answer);
    }

    public function testWithoutTheConnectorNothingIsAskedAndNothingIsProposed(): void
    {
        $this->photo();

        $answer = $this->json($this->post(
            $this->controller('813', available: false),
            self::METER,
            'meter',
            ['slug' => 'local-saint-georges']
        ));

        $this->assertSame(['success' => false], $answer);
        $this->assertSame([], $this->requests);
    }

    public function testWithoutTheCsrfTokenNothingHappens(): void
    {
        $this->photo();

        $response = $this->post(
            $this->controller('813'),
            self::METER,
            'meter',
            ['slug' => 'local-saint-georges'],
            csrf: false
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->requests);
    }

    public function testAnAssetTheyDoNotManageIsNotFound(): void
    {
        $this->photo();

        $response = $this->post(
            $this->controller('813'),
            self::METER,
            'meter',
            ['slug' => 'local-des-autres']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->requests);
    }

    // ── What the request leaves out ─────────────────────────────────────

    public function testWhatIsLeftToAskComesBackAsPointsAndADraft(): void
    {
        $booking = $this->booking($this->assetId);

        $answer = $this->json($this->post(
            $this->controller(self::points(['other' => 'Un contact sur place ?', 'billing' => 'Votre adresse ?'])),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertTrue($answer['success']);
        // A booking without billing details may be asked for them.
        $this->assertSame(['Un contact sur place ?', 'Votre adresse ?'], $answer['items']);
        $this->assertFalse($answer['none']);
        $this->assertStringStartsWith('Bonjour,', (string) $answer['draft']);
        $this->assertStringContainsString('- Un contact sur place ?', (string) $answer['draft']);
    }

    /**
     * #2002: a point on what the booking has is never shown, whatever the
     * model said — and when none is left, the page says so, with no draft.
     */
    public function testWhatTheBookingAlreadyHasIsNeverProposedAndNothingLeftIsSaid(): void
    {
        $booking = $this->booking($this->assetId);
        $this->bookings->saveBillingIdentity(
            $booking->id,
            ['address' => 'Rue Haute 1, 1000 Bruxelles', 'country' => 'BE']
        );

        $answer = $this->json($this->post(
            $this->controller(self::points([
                'name' => 'Votre nom ?',
                'phone' => 'Votre téléphone ?',
                'billing' => 'Votre adresse de facturation ?',
                'conditions' => 'Avez-vous accepté le règlement ?',
                'payment' => "Avez-vous payé l'acompte ?",
            ])),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertSame([
            'success' => true,
            'items' => [],
            'draft' => '',
            'none' => true,
            'message' => 'Aucune précision supplémentaire identifiée.',
            'next_step' => null,
        ], $answer);
        $prompt = $this->requests[0]->prompt;
        $this->assertStringContainsString('Coordonnées de facturation : renseigné', $prompt);
        $this->assertStringNotContainsString('Rue Haute', $prompt);
    }

    /** A model answering in prose has not answered: nothing was checked, and the page says so. */
    public function testAnAnswerNotInTheShapeAskedForIsNotANothingMissing(): void
    {
        $booking = $this->booking($this->assetId);

        $answer = $this->json($this->post(
            $this->controller("- Le nombre de nuits\n- Un contact sur place"),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertSame(['success' => false], $answer);
    }

    public function testTheRenterIsNeverNamedToTheProviderAndTheirMessageIsMasked(): void
    {
        $booking = $this->booking(
            $this->assetId,
            comment: 'Je suis Jeanne Martin. Appelez-moi au 0495 11 22 33 ou écrivez à jeanne.martin@example.be'
        );

        $this->post(
            $this->controller(self::points(['other' => 'Un point ?'])),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        );

        $this->assertCount(1, $this->requests);
        $prompt = $this->requests[0]->prompt;
        foreach (['Jeanne Martin', 'jeanne@example.be', 'jeanne.martin@example.be', '495', 'Nulle Part',
            $booking->reference] as $leak) {
            $this->assertStringNotContainsString($leak, $prompt);
        }
        $this->assertStringContainsString('Week-end de groupe', $prompt);
        $this->assertStringContainsString('[adresse e-mail]', $prompt);
        $this->assertStringContainsString('[téléphone]', $prompt);
    }

    /**
     * The wand is on « Écrire au locataire » now (#1966, lot E), at every
     * step: a question is a message like any other, not a status.
     */
    public function testAConfirmedBookingCanStillBeAskedWhatItsRequestLeavesOut(): void
    {
        $booking = $this->booking($this->assetId, status: BookingStatus::CONFIRMED);

        $answer = $this->json($this->post(
            $this->controller(self::points(['other' => 'Un point ?'])),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertTrue($answer['success']);
        $this->assertSame(['Un point ?'], $answer['items']);
        $this->assertCount(1, $this->requests);
    }

    public function testABookingOfAnotherAssetIsNotFound(): void
    {
        $booking = $this->booking($this->otherAssetId);

        $response = $this->post(
            $this->controller('- Un point'),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->requests);
    }

    public function testAnswerWithNoPointIsNothing(): void
    {
        $booking = $this->booking($this->assetId);

        $answer = $this->json($this->post(
            $this->controller('INCERTAIN'),
            self::MISSING,
            'missing',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertSame(['success' => false], $answer);
    }

    /** @param array<string, string> $points the model's answer, by topic */
    private static function points(array $points): string
    {
        $list = [];
        foreach ($points as $topic => $text) {
            $list[] = ['topic' => $topic, 'text' => $text];
        }

        return (string) json_encode(['points' => $list], JSON_UNESCAPED_UNICODE);
    }

    // ── The exchange ────────────────────────────────────────────────────

    /** @return array{InMemoryTriageMail, RentalBooking} */
    private function threadOf(int $messages): array
    {
        $booking = $this->booking($this->assetId);
        $all = [];
        for ($id = 1; $id <= $messages; $id++) {
            $all[] = InMemoryTriageMail::aMessage($id, 'Sujet ' . $id);
        }
        $mail = new InMemoryTriageMail(...$all);
        foreach ($all as $message) {
            $mail->link($message->id, 'rental', $booking->reference);
        }

        return [$mail, $booking];
    }

    public function testAThreadOfFourMessagesIsSummarised(): void
    {
        [$mail, $booking] = $this->threadOf(4);

        $answer = $this->json($this->post(
            $this->controller('Le locataire demande des draps.', mail: $mail),
            self::SUMMARY,
            'summary',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertSame(['success' => true, 'summary' => 'Le locataire demande des draps.'], $answer);
        $this->assertCount(1, $this->requests);
        $this->assertStringNotContainsString('j.leroy@example.be', $this->requests[0]->prompt);
        $this->assertSame([], $this->requests[0]->attachments);
    }

    public function testAThreadOfThreeMessagesIsNotWorthASummary(): void
    {
        [$mail, $booking] = $this->threadOf(3);

        $answer = $this->json($this->post(
            $this->controller('résumé', mail: $mail),
            self::SUMMARY,
            'summary',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        ));

        $this->assertSame(['success' => false], $answer);
        $this->assertSame([], $this->requests);
    }

    public function testTheSummaryStoresNothing(): void
    {
        [$mail, $booking] = $this->threadOf(4);
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM entity_changes')->fetchColumn();

        $this->post(
            $this->controller('résumé', mail: $mail),
            self::SUMMARY,
            'summary',
            ['slug' => 'local-saint-georges', 'id' => (string) $booking->id]
        );

        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM entity_changes')->fetchColumn());
    }
}
