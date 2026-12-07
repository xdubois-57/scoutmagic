<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Debug\MeasurementWindow;
use Core\Http\Controller\SupportController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\SecretManager;
use Core\Statistics\InstallationDateService;
use Core\Statistics\InstallationIdentityService;
use Core\Statistics\StatisticsPayloadBuilder;
use Core\Statistics\StatisticsSender;
use Core\Support\Ticket\ArchiveTransportInterface;
use Core\Support\Ticket\SupportArchiveSender;
use Core\Support\Ticket\MailProbeResult;
use Core\Support\Ticket\MailProbeSender;
use Core\Support\Ticket\SupportTicketSender;
use Core\Support\Ticket\TicketIdentityService;
use Core\Statistics\StatisticsTransportInterface;
use Core\Statistics\StatisticsTransportResponse;
use Core\Support\SupportPackageState;
use Core\Support\Task\GenerateSupportPackageHandler;
use Core\Support\Task\SendTicketArchiveHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Core\View\TwigFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * A transport that records the call instead of making it. The page's test
 * send is the one action on this controller that would otherwise reach the
 * network, and what has to be asserted about it — that it went out at all,
 * and to where — is exactly what a fake can answer.
 *
 * Declared here rather than shared with Tests\Core\Statistics: the PSR-4
 * autoloader maps Tests\ to a file per class, so a helper living inside
 * another test file only resolves when that file happens to have been
 * loaded first.
 */
final class SupportRecordingTransport implements StatisticsTransportInterface
{
    /** @var array<int, array{url: string, body: string, token: string}> */
    public array $calls = [];

    public function __construct(private ?StatisticsTransportResponse $response = null)
    {
    }

    public function post(string $url, string $jsonBody, string $bearerToken, string $userAgent): StatisticsTransportResponse
    {
        $this->calls[] = ['url' => $url, 'body' => $jsonBody, 'token' => $bearerToken];

        return $this->response ?? StatisticsTransportResponse::response(200, '');
    }
}

/**
 * A probe sender that records instead of posting and mailing.
 *
 * `Core\Support\Ticket\MailProbeSender` is a class, not an interface, so
 * the seam is a subclass: what these tests assert is that a ticket ALWAYS
 * asks for a probe, never how one travels — `Tests\Core\Support\Ticket\
 * MailProbeSenderTest` owns that half, with a real MailService and a
 * capturing transport.
 *
 * The parent constructor is deliberately not called: nothing here reads a
 * parent property, and building an identity service and a mailer to
 * count calls would be building the very thing this double exists to
 * avoid. Declared here for the same PSR-4 reason as the transports above.
 */
final class RecordingProbeSender extends MailProbeSender
{
    public int $calls = 0;

    public function __construct()
    {
    }

    public function send(\DateTimeImmutable $now): MailProbeResult
    {
        $this->calls++;

        return MailProbeResult::sent('SMP-TESTKEY01', 1, 1);
    }

    /**
     * Overridden for the same reason the constructor is skipped: the real
     * one reads a setting service this double never built, and the page
     * asks for it on every render.
     */
    public function lastRun(): ?array
    {
        return null;
    }
}

/**
 * The archive half of the same seam. Separate class because the interface
 * is separate (`Core\Support\Ticket\ArchiveTransportInterface`), and
 * declared here for the same PSR-4 reason as the one above.
 */
final class SupportRecordingArchiveTransport implements ArchiveTransportInterface
{
    /** @var array<int, array{url: string, bytes: int}> */
    public array $calls = [];

    public function __construct(private ?StatisticsTransportResponse $response = null)
    {
    }

    public function postArchive(string $url, string $bytes, string $bearerToken, string $userAgent): StatisticsTransportResponse
    {
        $this->calls[] = ['url' => $url, 'bytes' => strlen($bytes)];

        return $this->response ?? StatisticsTransportResponse::response(200, '{"status":"accepted"}');
    }
}

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SupportControllerTest extends TestCase
{
    private \PDO $pdo;
    private SupportController $controller;
    private MeasurementWindow $measurementWindow;
    private SettingService $settings;
    private SettingRepository $settingRepository;
    private Environment $twig;
    private string $projectRoot;
    private SecretManager $secretManager;
    private InstallationIdentityService $identityService;
    private SupportRecordingTransport $ticketTransport;
    private SupportRecordingTransport $transport;
    private SupportRecordingArchiveTransport $archiveTransport;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settingRepository = new SettingRepository($this->pdo);
        $this->settings = new SettingService($this->settingRepository);

        $this->projectRoot = sys_get_temp_dir() . '/scoutmagic-support-' . bin2hex(random_bytes(6));
        mkdir($this->projectRoot . '/storage/keys', 0700, true);
        mkdir($this->projectRoot . '/storage/config', 0700, true);
        file_put_contents($this->projectRoot . '/VERSION', "1.0.33\n");

        $this->secretManager = new SecretManager(
            $this->projectRoot . '/storage/keys/master.key',
            $this->projectRoot . '/storage/config/secrets.enc'
        );
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([]);

        $this->registerSettings();

        $this->identityService = new InstallationIdentityService($this->settings, $this->secretManager);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        // The REAL environment, not a hand-rolled one with the four
        // helpers this page happened to need. A stub list drifts: the
        // support page grew a `|datetime_fr` and every test in this class
        // errored on an unknown filter, which says nothing about the page
        // and everything about the harness. TwigFactory takes only a
        // template directory, so there is no reason to reproduce it.
        $this->twig = TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates', true);
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'n');

        $payloadBuilder = new StatisticsPayloadBuilder(
            $this->settings,
            $this->pdo,
            $this->identityService,
            $this->projectRoot
        );
        $this->transport = new SupportRecordingTransport();
        $this->ticketTransport = new SupportRecordingTransport();
        $this->archiveTransport = new SupportRecordingArchiveTransport();
        $ticketIdentity = new TicketIdentityService($this->settings, $this->identityService, $journalService);
        // The archive sender is wired here rather than left null: the
        // « Archive transmise » / « non transmise » line only renders when
        // one is present, and it was precisely that line that lied in
        // production while every test rendered a page without it.
        $archiveSender = new SupportArchiveSender(
            $this->settings,
            $ticketIdentity,
            new EncryptedFileStorageService(
                new FileRepository($this->pdo),
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
                $this->projectRoot . '/storage'
            ),
            $this->archiveTransport,
            $journalService,
            '1.0.33'
        );
        $this->controller = new SupportController(
            $this->twig,
            $this->settings,
            $journalService,
            $payloadBuilder,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new StatisticsSender(
                $this->settings,
                $payloadBuilder,
                $this->identityService,
                $this->transport,
                $journalService,
                $this->pdo,
                '1.0.33'
            ),
            new SupportTicketSender(
                $this->settings,
                $ticketIdentity,
                $this->ticketTransport,
                $journalService,
                '1.0.33'
            ),
            $ticketIdentity,
            $archiveSender,
            measurementWindow: $this->measurementWindow = new MeasurementWindow($this->projectRoot . '/storage/temp/measure_until')
        );

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index, is_super_admin) VALUES (?, ?, 1)');
        $stmt->execute(['enc', 'idx']);
        $this->userId = (int) $this->pdo->lastInsertId();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login($this->userId, 'admin@test.example', 'superadmin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_POST = [];
        self::removeTree($this->projectRoot);
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            if (is_file($path)) {
                unlink($path);
            }
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }

    private function registerSettings(): void
    {
        $this->settings->register('base_url', 'https://unite-exemple.be', 'url', 'L', 'D');
        $this->settings->register('statistics_enabled', '1', 'boolean', 'L', 'D');
        $this->settings->register('statistics_destination', 'https://www.scoutmagic.be', 'url', 'L', 'D');
        $this->settings->register('support_email', 'support@scoutmagic.be', 'email', 'L', 'D', null, null, null, false);
        $this->settings->register(InstallationIdentityService::INSTALLATION_ID_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportController::LAST_SUCCESS_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportController::LAST_FAILURE_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportController::LAST_FAILURE_REASON_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportPackageState::FILE_ID, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportPackageState::GENERATED_AT, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportPackageState::LOG_REDACTION_VERSION, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportTicketSender::LAST_REFERENCE_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportTicketSender::LAST_SENT_AT_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportTicketSender::CATEGORIES_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportTicketSender::RECENT_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportArchiveSender::ARCHIVE_SENT_AT_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        $this->settings->register(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING, '', 'text', 'L', 'D', null, null, null, false);
        InstallationDateService::register($this->settings);
        $this->settings->clearCache();
    }

    private function issueCsrfToken(): string
    {
        $token = CsrfGuard::generateToken();
        $_SESSION['_csrf_token'] = $token;
        $_POST['_csrf_token'] = $token;

        return $token;
    }

    /**
     * #751: the « connexion non sécurisée » state goes into the diagnostic
     * package (SecureConnectionCollector), never onto this page — even
     * while it is active.
     */
    public function testTheDiagnosticPageDoesNotShowTheInsecureAccessState(): void
    {
        $observedAt = time() - 2 * 3600;
        (new \Core\Http\InsecureBrowserAccess($this->settings))->record($observedAt);

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('accès non sécurisé', $body);
        $this->assertStringNotContainsString('Accès non sécurisé', $body);
        $this->assertStringNotContainsString(\Core\Alert\Check\HttpsCheck::TITLE, $body);
        $this->assertStringNotContainsString(date('Y-m-d H:i', $observedAt), $body);
        $this->assertStringNotContainsString(date('d/m/Y à H:i', $observedAt), $body);
    }

    /**
     * Issue #744, on the real rendered page: the spinner and « Génération
     * en cours… » live inside the one container support-package.js shows
     * and hides, hidden on arrival, and nothing of it sits outside —
     * which a synthetic DOM in a JavaScript test could never notice.
     */
    public function testTheGenerationIndicatorIsOneHiddenContainerWithItsSentenceInside(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $body);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $progress = $document->getElementById('support-package-progress');
        $this->assertNotNull($progress);
        $this->assertContains('d-none', explode(' ', (string) $progress->getAttribute('class')));
        $this->assertStringContainsString('Génération en cours…', (string) $progress->textContent);
        $this->assertSame(
            1,
            (new \DOMXPath($document))->query('.//*[contains(@class, "spinner-border")]', $progress)?->length
        );
        $this->assertSame(1, substr_count($body, 'Génération en cours…'), 'the sentence exists only inside it');

        // And the card's markup is balanced: the stray closing tag that
        // left the sentence outside is gone.
        $start = strpos($body, 'id="support-package-generate"');
        $end = strpos($body, 'id="support-package-download"');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $between = substr($body, $start, $end - $start);
        $this->assertSame(substr_count($between, '<span'), substr_count($between, '</span>'));
        $this->assertSame(substr_count($between, '<output'), substr_count($between, '</output>'));
    }

    /**
     * Issue #1109: the setting can outlive the package file it names. With
     * no address to give, the button stays hidden rather than pointing at
     * this very page.
     */
    public function testAPackageWhoseFileIsGoneOffersNoDownload(): void
    {
        $this->settings->setInternal(\Core\Support\SupportPackageState::FILE_ID, '987654');
        \Core\File\FilePublicIds::useRepository(new \Core\File\FileRepository($this->pdo));
        try {
            $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        } finally {
            \Core\File\FilePublicIds::useRepository(null);
        }

        $this->assertMatchesRegularExpression(
            '~<a class="btn btn-primary d-none" id="support-package-download"\s+href="#">~',
            $body
        );
    }

    // ── The measurement window (CHANTIER-performance §6) ────────────────

    public function testThePageOffersToMeasureAndSaysWhatItRecordsAndWhatItCannot(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Mesurer une lenteur', $body);
        $this->assertStringContainsString('Mesurer pendant 5 minutes', $body);
        $this->assertStringContainsString('pour tous les comptes', $body);
        $this->assertStringContainsString('le réseau et l\'appareil du visiteur ne sont pas mesurés', $body);
        $this->assertStringContainsString('data-confirm=', $body);
        $this->assertStringNotContainsString('Mesure en cours', $body);
    }

    public function testStartingOpensTheWindowJournalsItAndComesBackToThePage(): void
    {
        $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/measure', [], ['_csrf_token' => $_POST['_csrf_token']], [], []);

        $response = $this->controller->startMeasurement($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/config/support', $response->getHeaders()['Location'] ?? null);
        $this->assertTrue($this->measurementWindow->isOpen());
        $this->assertLessThanOrEqual(5 * 60, $this->measurementWindow->expiresAt()->getTimestamp() - time());
        $this->assertSame(['measurement_window_opened'], $this->journalEventTypes());

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('Mesure en cours jusqu', $body);
        $this->assertStringContainsString('Arrêter la mesure', $body);
    }

    public function testStartingWithoutTheTokenChangesNothing(): void
    {
        $request = new Request('POST', '/config/support/measure', [], [], [], []);

        $this->controller->startMeasurement($request, []);

        $this->assertFalse($this->measurementWindow->isOpen());
        $this->assertSame([], $this->journalEventTypes());
    }

    public function testStoppingClosesTheWindowAndTheNextArchiveIsStillAnnounced(): void
    {
        $this->measurementWindow->open(5);
        $this->measurementWindow->recordRequest();
        $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/measure/stop', [], ['_csrf_token' => $_POST['_csrf_token']], [], []);

        $this->controller->stopMeasurement($request, []);

        $this->assertFalse($this->measurementWindow->isOpen());
        $this->assertSame(['measurement_window_closed'], $this->journalEventTypes());
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('La dernière mesure a enregistré 1 requête(s)', $body);
        $this->assertStringContainsString('Mesurer pendant 5 minutes', $body);
    }

    // ── The support ticket (roadmap IT-25) ─────────────────────────────

    public function testTheFormOffersTheShippedCategoriesAndSaysWhatTravels(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Envoyer des informations techniques', $body);
        $this->assertStringContainsString('Import Desk', $body);
        $this->assertStringContainsString("l'identifiant de cette installation", $body);
        $this->assertStringContainsString('la version du site', $body);
        $this->assertStringContainsString('la version de PHP', $body);
        // Pre-filled with the signed-in superadmin's own address.
        $this->assertStringContainsString('admin@test.example', $body);
    }

    public function testASentTicketShowsItsReferenceAndTheLocalStatus(): void
    {
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode([
            'status' => 'accepted',
            'ticket_reference' => 'SUP-7KQ4F2',
            'categories' => [['value' => 'other', 'label' => 'Autre']],
        ]));

        $response = $this->sendTicket();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            'SUP-7KQ4F2',
            (string) $this->settings->get(SupportTicketSender::LAST_REFERENCE_SETTING)
        );

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('SUP-7KQ4F2', $body);
        $this->assertStringContainsString('Envoyé', $body);
    }

    /**
     * The one thing this page must never lose. A redirect carries a flash
     * message and not a form, so a failed send re-renders.
     */
    public function testAnUnreachableServerKeepsTheAdministratorsInputAndMarksNothingSent(): void
    {
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(503, 'nope');

        $response = $this->sendTicket();

        $this->assertSame(200, $response->getStatusCode(), 're-rendered, not redirected');
        $this->assertStringContainsString('Mon import Desk ne passe plus', $response->getBody());
        $this->assertSame('', (string) $this->settings->get(SupportTicketSender::LAST_REFERENCE_SETTING));
        $this->assertStringNotContainsString('SUP-', $response->getBody());
    }

    /**
     * A refusal is still an answer, and the list it carries is exactly
     * what the instance needs to correct itself.
     */
    public function testARefusalRemembersTheCategoriesTheReceiverPublished(): void
    {
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode([
            'status' => 'refused',
            'reason' => 'unknown_category',
            'categories' => [['value' => 'nouvelle', 'label' => 'Nouvelle catégorie']],
        ]));

        $this->sendTicket();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('Nouvelle catégorie', $body);
    }

    /**
     * The description is the one field a person wrote. It is on its way to
     * somebody else's installation; it has no business in this one's
     * journal, on success or on failure.
     */
    public function testTheJournalNeverCarriesTheDescription(): void
    {
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode([
            'status' => 'accepted',
            'ticket_reference' => 'SUP-7KQ4F2',
        ]));

        $this->sendTicket();

        $rows = $this->pdo->query(
            "SELECT event_type, level, description, context FROM event_log WHERE event_type = 'support_ticket_sent'"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $rows);
        $this->assertSame('info', $rows[0]['level']);
        $this->assertStringContainsString('SUP-7KQ4F2', (string) $rows[0]['context']);
        $this->assertStringNotContainsString('Mon import Desk', (string) $rows[0]['context']);
        $this->assertStringNotContainsString('Mon import Desk', (string) $rows[0]['description']);
    }

    public function testAnEmptyDescriptionIsRefusedBeforeAnythingLeaves(): void
    {
        $this->issueCsrfToken();

        $response = $this->controller->sendTicket(new Request('POST', '/config/support/ticket', [], [
            '_csrf_token' => (string) $_POST['_csrf_token'],
            'ticket_category' => 'desk_import',
            'ticket_description' => '   ',
            'ticket_contact_email' => 'chef@unite.be',
        ], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->ticketTransport->calls, 'nothing left the site');
    }

    /**
     * The guards are the report's own: a destination that is not HTTPS or
     * not a public name means the form is not offered at all, rather than
     * offered and then failing.
     */
    public function testACleartextDestinationHidesTheFormRatherThanFailingLater(): void
    {
        $this->settings->setInternal('statistics_destination', 'http://scoutmagic.be');

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Envoyer des informations techniques', $body);
        $this->assertStringContainsString("n'est pas en HTTPS", $body);
        $this->assertStringNotContainsString('name="ticket_description"', $body);
        // The form can be unavailable; reporting never is. Somebody must
        // not leave this page believing support itself is closed.
        $this->assertStringContainsString(SupportController::GITHUB_ISSUES_URL, $body);
    }

    // ── Reporting goes to GitHub, and says so first ─────────────────────

    /**
     * A support address is a private queue beside a public one: the unit
     * next door with the same fault learns nothing, and the person who
     * already reported it is asked again. The page now names one route.
     */
    public function testThePageSendsPeopleToGithubAndNamesNoSupportAddress(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString(SupportController::GITHUB_ISSUES_URL, $body);
        $this->assertStringContainsString('Signaler un problème sur GitHub', $body);
        $this->assertStringContainsString('gratuit', $body);
        // The line that used to print `support_email` next to the support
        // package. Naming an address beside a public tracker reopens the
        // private queue this change closed, and catches precisely the
        // people least at ease with the public one.
        $this->assertStringNotContainsString('Adresse du support ScoutMagic', $body);
    }

    /**
     * The two boxes somebody scrolls past on the way to reporting are
     * folded, so the report button is what the page opens on.
     */
    public function testTheStatisticsAndMeasurementBoxesOpenFolded(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        foreach (['#support-statistics', '#support-measurement'] as $target) {
            $this->assertStringContainsString('data-bs-target="' . $target . '"', $body);
        }
        // « État des envois » was a card of its own directly underneath —
        // one setting the sending, the other saying whether it worked.
        $this->assertStringContainsString('État des envois', $body);
        $this->assertSame(1, substr_count($body, 'État des envois'));
    }

    private RecordingProbeSender $probeSender;

    private function respondWith(int $status, string $body): SupportRecordingTransport
    {
        $transport = new SupportRecordingTransport(StatisticsTransportResponse::response($status, $body));

        $journalService = new JournalService(new JournalRepository($this->pdo));
        $ticketIdentity = new TicketIdentityService($this->settings, $this->identityService, $journalService);
        $payloadBuilder = new StatisticsPayloadBuilder(
            $this->settings,
            $this->pdo,
            $this->identityService,
            $this->projectRoot
        );

        $this->controller = new SupportController(
            $this->twig,
            $this->settings,
            $journalService,
            $payloadBuilder,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new StatisticsSender(
                $this->settings,
                $payloadBuilder,
                $this->identityService,
                $this->transport,
                $journalService,
                $this->pdo,
                '1.0.33'
            ),
            new SupportTicketSender($this->settings, $ticketIdentity, $transport, $journalService, '1.0.33'),
            $ticketIdentity,
            null,
            [],
            null,
            // A probe sender that records rather than posting and mailing:
            // what these tests are about is that a ticket ALWAYS asks for
            // one, never how a probe travels (Core\Support\Ticket\
            // MailProbeSenderTest covers that).
            $this->probeSender = new RecordingProbeSender()
        );

        return $transport;
    }

    /**
     * @param array<string, string> $overrides
     */
    private function sendTicket(array $overrides = []): \Core\Http\Response
    {
        return $this->controller->sendTicket(new Request('POST', '/config/support/ticket', [], array_replace([
            '_csrf_token' => (string) $_POST['_csrf_token'],
            'ticket_category' => 'desk_import',
            'ticket_description' => 'Mon import Desk ne passe plus depuis hier.',
            'ticket_contact_email' => 'chef@unite.be',
            // Both boxes: the form cannot be submitted without them, and
            // the server refuses a POST that omits either.
            'archive_acknowledged' => '1',
            'probe_acknowledged' => '1',
        ], $overrides), [], []), []);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function missingAcknowledgementProvider(): array
    {
        return [
            'no archive box' => [['archive_acknowledged' => '']],
            'no probe box' => [['probe_acknowledged' => '']],
            'neither box' => [['archive_acknowledged' => '', 'probe_acknowledged' => '']],
        ];
    }

    /**
     * Every accepted ticket carries a probe. Every one, every time.
     *
     * There used to be an hourly limit on both sides of the wire, and its
     * cost fell exactly where the probe is most needed: somebody writes
     * « mes e-mails ne partent pas » BECAUSE they have been pressing
     * send, and the probe that would answer them was refused for being
     * the second one that afternoon. A report whose evidence was dropped
     * to save one message is a report the maintainer cannot answer.
     */
    public function testEveryTicketSendsAProbeIncludingTwoInARow(): void
    {
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode([
            'status' => 'accepted',
            'ticket_reference' => 'SUP-7KQ4F2',
        ]));

        $this->sendTicket();
        $this->sendTicket();

        $this->assertSame(2, $this->probeSender->calls, 'a ticket must always carry a probe');
    }

    public function testTheTicketConfirmationNamesTheProbeThatWentWithIt(): void
    {
        // The key is what a maintainer looks for in the mailboxes, and
        // what the person who reported the bug can quote back.
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode([
            'status' => 'accepted',
            'ticket_reference' => 'SUP-7KQ4F2',
        ]));

        $this->sendTicket();

        $flash = \Core\Http\FlashMessage::get();
        $this->assertIsArray($flash);
        $this->assertStringContainsString('SMP-TESTKEY01', (string) $flash['message']);
    }

    public function testARefusedTicketSendsNoProbe(): void
    {
        // The probe goes WITH a report. No report, nothing to attach it
        // to — and nothing to send.
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode(['status' => 'refused']));

        $this->sendTicket();

        $this->assertSame(0, $this->probeSender->calls);
    }

    /**
     * The two boxes are the whole consent for what leaves beside the
     * message, and `required` in the browser is a decoration a hand-made
     * POST walks past. Verified on the server, which is what posting
     * without them proves.
     *
     * @param array<string, string> $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingAcknowledgementProvider')]
    public function testNoTicketLeavesWithoutBothAcknowledgements(array $overrides): void
    {
        $this->issueCsrfToken();
        $this->ticketTransport = $this->respondWith(200, (string) json_encode([
            'status' => 'accepted',
            'ticket_reference' => 'SUP-7KQ4F2',
        ]));

        $this->sendTicket($overrides);

        $this->assertSame([], $this->ticketTransport->calls, 'nothing may leave without both boxes');
        $this->assertSame(
            '',
            (string) $this->settings->get(SupportTicketSender::LAST_REFERENCE_SETTING)
        );
    }

    /**
     * Roadmap IT-26: the consent screen names what is in the archive and
     * how big it is, BEFORE the box that agrees to transmit it — and the
     * box is verified on the server, which is what this test proves by
     * posting without it.
     */
    public function testTheArchiveIsNotTransmittedWithoutTheAcknowledgement(): void
    {
        $this->issueCsrfToken();
        $this->settings->setInternal(SupportTicketSender::LAST_REFERENCE_SETTING, 'SUP-7KQ4F2');

        $response = $this->controller->sendArchive(new Request('POST', '/config/support/ticket/archive', [], [
            '_csrf_token' => (string) $_POST['_csrf_token'],
            // No archive_acknowledged at all — exactly what a hand-made
            // POST looks like.
        ], [], []), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('', (string) $this->settings->get(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING));
    }

    /**
     * The symptom a superadmin actually reported: the archive left, the
     * confirmation said so, and the page went on saying « Archive non
     * transmise » — for ever, because the reference it compares against
     * was never written.
     *
     * The root cause was a setting nobody registered, which
     * `Tests\Architecture\SupportSettingsAreRegisteredTest` now guards.
     * This test pins the other half: given the bookkeeping IS written,
     * the badge has to flip.
     */
    public function testATransmittedArchiveStopsSayingItIsNotTransmitted(): void
    {
        $this->settings->setInternal(SupportTicketSender::LAST_REFERENCE_SETTING, 'SUP-7KQ4F2');
        $this->settings->setInternal(SupportTicketSender::LAST_SENT_AT_SETTING, '2026-09-01 08:14:02');

        $before = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('Archive non transmise', $before);

        // What SupportArchiveSender records on a successful send.
        $this->settings->setInternal(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING, 'SUP-7KQ4F2');
        $this->settings->setInternal(SupportArchiveSender::ARCHIVE_SENT_AT_SETTING, '2026-09-01 08:14:05');

        $after = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Archive transmise', $after);
        $this->assertStringNotContainsString('Archive non transmise', $after);
    }

    /**
     * The bookkeeping is per ticket, not a global flag: an archive sent
     * for the PREVIOUS ticket must not make the new one look complete.
     */
    public function testAnArchiveFromAnEarlierTicketDoesNotCountForThisOne(): void
    {
        $this->settings->setInternal(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING, 'SUP-OLDONE');
        $this->settings->setInternal(SupportArchiveSender::ARCHIVE_SENT_AT_SETTING, '2026-08-30 10:00:00');
        $this->settings->setInternal(SupportTicketSender::LAST_REFERENCE_SETTING, 'SUP-7KQ4F2');
        $this->settings->setInternal(SupportTicketSender::LAST_SENT_AT_SETTING, '2026-09-01 08:14:02');

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Archive non transmise', $body);
    }

    public function testWithoutATicketThereIsNothingToAttachAnArchiveTo(): void
    {
        $this->issueCsrfToken();

        $response = $this->controller->sendArchive(new Request('POST', '/config/support/ticket/archive', [], [
            '_csrf_token' => (string) $_POST['_csrf_token'],
            'archive_acknowledged' => '1',
        ], [], []), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('', (string) $this->settings->get(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING));
    }

    // ── The archive's age when a ticket leaves (issue #1481) ───────────

    /**
     * The controller of these tests, with a receiver that accepts the
     * ticket and the archive alike, the archive sender wired and no probe
     * sender — what is under test is which archive goes, and when.
     */
    private function controllerThatAcceptsTickets(): void
    {
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $ticketIdentity = new TicketIdentityService($this->settings, $this->identityService, $journalService);
        $payloadBuilder = new StatisticsPayloadBuilder($this->settings, $this->pdo, $this->identityService, $this->projectRoot);
        $this->ticketTransport = new SupportRecordingTransport(StatisticsTransportResponse::response(200, (string) json_encode([
            'status' => 'accepted',
            'ticket_reference' => 'SUP-7KQ4F2',
        ])));

        $this->controller = new SupportController(
            $this->twig,
            $this->settings,
            $journalService,
            $payloadBuilder,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new StatisticsSender($this->settings, $payloadBuilder, $this->identityService, $this->transport, $journalService, $this->pdo, '1.0.33'),
            new SupportTicketSender($this->settings, $ticketIdentity, $this->ticketTransport, $journalService, '1.0.33'),
            $ticketIdentity,
            new SupportArchiveSender(
                $this->settings,
                $ticketIdentity,
                $this->archiveStorage(),
                $this->archiveTransport,
                $journalService,
                '1.0.33'
            ),
            // The archive's size is what makes the page offer a hand resend
            // (issue #1613): without a repository to ask, none is offered.
            fileRepository: new FileRepository($this->pdo),
            measurementWindow: $this->measurementWindow
        );
    }

    private function archiveStorage(): EncryptedFileStorageService
    {
        return new EncryptedFileStorageService(
            new FileRepository($this->pdo),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            $this->projectRoot . '/storage'
        );
    }

    /**
     * A stored, readable archive, stamped as SupportPackageService stamps
     * one — with the current log masking version, unless $maskedVersion is
     * '' (a package built before the masking existed).
     */
    private function archiveGeneratedAt(\DateTimeImmutable $generatedAt, ?string $maskedVersion = null): void
    {
        $fileId = $this->archiveStorage()->store('PK-archive', 'application/zip', 'support.zip', 'core/support', 'superadmin');
        $this->settings->setInternal(SupportPackageState::FILE_ID, (string) $fileId);
        $this->settings->setInternal(
            SupportPackageState::GENERATED_AT,
            $generatedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)
        );
        $this->settings->setInternal(
            SupportPackageState::LOG_REDACTION_VERSION,
            $maskedVersion ?? (string) \Core\Support\LogTokenRedaction::VERSION
        );
    }

    private function flashMessage(): string
    {
        return (string) ((\Core\Http\FlashMessage::get() ?? [])['message'] ?? '');
    }

    /**
     * @return array<string, array<string, mixed>> task key => payload
     */
    private function scheduledTasks(): array
    {
        $stmt = $this->pdo->query('SELECT task_key, payload FROM scheduled_actions ORDER BY id');
        $tasks = [];
        foreach ($stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $decoded = json_decode((string) ($row['payload'] ?? ''), true);
            $tasks[(string) $row['task_key']] = is_array($decoded) ? $decoded : [];
        }

        return $tasks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function regenerationLines(): array
    {
        $stmt = $this->pdo->query(
            "SELECT category, level, description, context, user_account_id FROM event_log"
            . " WHERE event_type = 'support_package_regenerated_for_ticket'"
        );

        return $stmt !== false ? array_values($stmt->fetchAll(\PDO::FETCH_ASSOC)) : [];
    }

    /**
     * The scenario of the issue: an archive generated on Monday, a ticket
     * on Saturday. Monday's archive must not go — its journal stops
     * before the incident — and the confirmation must not say it went.
     */
    public function testAFiveDayOldArchiveIsRegeneratedRatherThanSentAndTheScreenSaysSo(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-5 days'));
        $this->issueCsrfToken();
        $before = time();

        $this->sendTicket();

        $this->assertSame([], $this->archiveTransport->calls, 'the five-day-old archive must not be the one that goes');

        $tasks = $this->scheduledTasks();
        $this->assertArrayHasKey(GenerateSupportPackageHandler::TASK_KEY, $tasks, 'a fresh archive is generated');
        $this->assertArrayHasKey(SendTicketArchiveHandler::TASK_KEY, $tasks, 'and joined by the deferred task');
        $this->assertSame('SUP-7KQ4F2', $tasks[SendTicketArchiveHandler::TASK_KEY]['reference'] ?? null);
        $this->assertGreaterThanOrEqual(
            $before,
            $tasks[SendTicketArchiveHandler::TASK_KEY]['generated_after'] ?? 0,
            'the deferred task must wait for an archive built after the ticket, not take the old one'
        );

        $flash = $this->flashMessage();
        $this->assertStringContainsString('Référence : SUP-7KQ4F2', $flash);
        $this->assertStringContainsString('en cours de génération et partira ensuite', $flash);
        $this->assertStringNotContainsString('est partie avec lui', $flash);

        $lines = $this->regenerationLines();
        $this->assertCount(1, $lines);
        $this->assertSame('core', $lines[0]['category']);
        $this->assertSame('info', $lines[0]['level']);
        $this->assertSame($this->userId, (int) $lines[0]['user_account_id']);
        $context = json_decode((string) $lines[0]['context'], true);
        $this->assertIsArray($context);
        $this->assertSame(['ticket_reference', 'previous_age_hours'], array_keys($context), 'nothing else, and no personal data');
        $this->assertSame('SUP-7KQ4F2', $context['ticket_reference']);
        $this->assertEqualsWithDelta(120.0, $context['previous_age_hours'], 0.2);
        $this->assertStringNotContainsString('chef@unite.be', (string) $lines[0]['description'] . $lines[0]['context']);
        $this->assertStringNotContainsString('Desk', (string) $lines[0]['description'] . $lines[0]['context']);
    }

    /**
     * Twenty minutes old is recent — but a measurement window recorded
     * after it, and the measurements are what the window was opened for.
     */
    public function testAnArchiveOlderThanTheLastMeasurementWindowIsRegenerated(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-20 minutes'));
        $this->measurementWindow->open(5, new \DateTimeImmutable('-15 minutes'));
        $this->issueCsrfToken();

        $this->sendTicket();

        $this->assertSame([], $this->archiveTransport->calls);
        $this->assertArrayHasKey(SendTicketArchiveHandler::TASK_KEY, $this->scheduledTasks());
        $flash = $this->flashMessage();
        $this->assertStringContainsString('précédait votre dernière mesure', $flash);
        $this->assertStringNotContainsString('est partie avec lui', $flash);
        $this->assertCount(1, $this->regenerationLines());
    }

    /** Stopping the window early still records where it ended. */
    public function testAWindowStoppedEarlyStillCountsAsTheLastMeasurement(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-20 minutes'));
        $this->measurementWindow->open(5);
        $this->measurementWindow->close();
        $this->issueCsrfToken();

        $this->sendTicket();

        $this->assertSame([], $this->archiveTransport->calls, 'the archive predates the measurements just taken');
        $this->assertCount(1, $this->regenerationLines());
    }

    /**
     * What the page itself asks for — measure, then generate, then send —
     * must not be second-guessed: that archive carries the measurements.
     */
    public function testAnArchiveGeneratedAfterTheLastMeasurementWindowGoesAtOnce(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->measurementWindow->open(5, new \DateTimeImmutable('-30 minutes'));
        $this->archiveGeneratedAt(new \DateTimeImmutable('-10 minutes'));
        $this->issueCsrfToken();

        $this->sendTicket();

        $this->assertCount(1, $this->archiveTransport->calls);
        $this->assertStringContainsString("L'archive de diagnostic est partie avec lui.", $this->flashMessage());
    }

    public function testATenMinuteOldArchiveIsSentAtOnceWithTheUsualMessage(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-10 minutes'));
        $this->issueCsrfToken();

        $this->sendTicket();

        $this->assertCount(1, $this->archiveTransport->calls, 'a recent archive goes with the ticket, as it always did');
        $this->assertStringContainsString('/SUP-7KQ4F2/archive', $this->archiveTransport->calls[0]['url']);
        $this->assertStringContainsString("L'archive de diagnostic est partie avec lui.", $this->flashMessage());
        $this->assertSame([], $this->scheduledTasks(), 'nothing to generate, nothing to wait for');
        $this->assertSame([], $this->regenerationLines());
    }

    /**
     * An archive generated minutes before the upgrade is recent, but its
     * logs were copied with their tokens in clear: the ticket must not send
     * it under the box that says they are masked. It is regenerated, and
     * the confirmation says why.
     */
    public function testARecentArchiveBuiltBeforeTheLogMaskingIsRegeneratedNotSent(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-5 minutes'), '');

        $form = $this->supportPage();
        $this->assertStringContainsString('précède le masquage des jetons dans les journaux', $form);

        $this->issueCsrfToken();
        $this->sendTicket();

        $this->assertSame([], $this->archiveTransport->calls);
        $this->assertArrayHasKey(SendTicketArchiveHandler::TASK_KEY, $this->scheduledTasks());
        $flash = $this->flashMessage();
        $this->assertStringContainsString('avant le masquage des jetons', $flash);
        $this->assertStringNotContainsString('est partie avec lui', $flash);
        $this->assertCount(1, $this->regenerationLines());
    }

    /** The hand resend passes the same gate: nothing travels, and the page says what to do. */
    public function testTheHandResendRefusesAnArchiveBuiltBeforeTheLogMasking(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-5 minutes'));
        $this->issueCsrfToken();
        $this->sendTicket();
        $this->assertCount(1, $this->archiveTransport->calls, 'a masked archive goes at once');
        $this->settings->setInternal(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING, '');
        $this->settings->setInternal(SupportPackageState::LOG_REDACTION_VERSION, '');

        $this->resendArchiveByHand();

        $this->assertCount(1, $this->archiveTransport->calls, 'the unmasked archive did not travel');
        $flash = $this->flashMessage();
        $this->assertStringContainsString('avant le masquage des jetons', $flash);
        $this->assertStringContainsString('Générez-en une nouvelle', $flash);
    }

    /**
     * The consent screen announces the size of the archive that will
     * travel; an archive about to be replaced is not that archive.
     */
    public function testTheFormSaysAnArchiveTooOldWillBeRegeneratedAtSending(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-5 days'));

        $stale = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('trop ancienne pour cet envoi', $stale);

        $this->archiveGeneratedAt(new \DateTimeImmutable('-10 minutes'));
        $recent = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
        $this->assertStringNotContainsString('trop ancienne pour cet envoi', $recent);
    }

    // ── The hand resend while the archive is being generated (issue #1613) ──

    /** A five-day-old archive, a ticket sent on top of it: the regeneration is queued, the old archive is in place. */
    private function ticketWhoseArchiveIsBeingRegenerated(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-5 days'));
        $this->issueCsrfToken();
        $this->sendTicket();
    }

    private function supportPage(): string
    {
        return $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();
    }

    private function resendArchiveByHand(): \Core\Http\Response
    {
        $this->issueCsrfToken();

        return $this->controller->sendArchive(new Request('POST', '/config/support/ticket/archive', [], [
            '_csrf_token' => (string) $_POST['_csrf_token'],
            'archive_acknowledged' => '1',
        ], [], []), []);
    }

    /** The old archive is still the one in place: the page must not offer to send it. */
    public function testWhileTheArchiveIsBeingGeneratedThePageOffersNoResend(): void
    {
        $this->ticketWhoseArchiveIsBeingRegenerated();

        $page = $this->supportPage();

        $this->assertStringContainsString('Archive en cours de génération', $page);
        $this->assertStringContainsString('jointe au ticket automatiquement', $page);
        $this->assertStringNotContainsString("Réessayer la transmission de l'archive", $page);
        $this->assertStringNotContainsString('Archive non transmise', $page);
    }

    /** A form left open, a hand-made POST: the server refuses what the page no longer offers. */
    public function testWhileTheArchiveIsBeingGeneratedAHandResendSendsNothing(): void
    {
        $this->ticketWhoseArchiveIsBeingRegenerated();
        $callsBefore = count($this->archiveTransport->calls);

        $response = $this->resendArchiveByHand();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($callsBefore, count($this->archiveTransport->calls), 'the old archive did not leave');
        $this->assertSame('', (string) $this->settings->get(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING));
        $flash = $this->flashMessage();
        $this->assertStringContainsString('en cours de génération', $flash);
        $this->assertStringContainsString('Le ticket est intact', $flash);
    }

    /**
     * The new archive was built and the SEND is what keeps failing: the task
     * re-queues itself, but the archive in place is the right one. The page
     * says nothing about a generation, and a hand resend goes (review of
     * #1653).
     */
    public function testOnceTheNewArchiveExistsTheResendIsOfferedWhileTheTaskRetriesItsSend(): void
    {
        $this->ticketWhoseArchiveIsBeingRegenerated();
        $this->archiveGeneratedAt(new \DateTimeImmutable('+30 seconds'));

        $page = $this->supportPage();
        $this->assertStringNotContainsString('Archive en cours de génération', $page);
        $this->assertStringContainsString("Réessayer la transmission de l'archive", $page);

        $this->resendArchiveByHand();

        $this->assertCount(1, $this->archiveTransport->calls, 'the fresh archive goes by hand');
        $this->assertSame('SUP-7KQ4F2', (string) $this->settings->get(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING));
    }

    /** The generation failed and the task gave up: the way out the page promised is back. */
    public function testOnceTheTaskHasGivenUpTheResendIsOfferedAgainAndWorks(): void
    {
        $this->ticketWhoseArchiveIsBeingRegenerated();
        $this->pdo->exec(
            "UPDATE scheduled_actions SET status = 'done' WHERE task_key = '" . SendTicketArchiveHandler::TASK_KEY . "'"
        );

        $page = $this->supportPage();
        $this->assertStringContainsString("Réessayer la transmission de l'archive", $page);
        $this->assertStringNotContainsString('Archive en cours de génération', $page);

        $this->resendArchiveByHand();

        $this->assertCount(1, $this->archiveTransport->calls, 'the hand resend goes');
        $this->assertSame('SUP-7KQ4F2', (string) $this->settings->get(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING));
    }

    /** Nothing runs the tasks any more: the page does not hide the retry for ever. */
    public function testALookNobodyRunsDoesNotHideTheResendForEver(): void
    {
        $this->ticketWhoseArchiveIsBeingRegenerated();
        $this->pdo->prepare('UPDATE scheduled_actions SET run_at = ? WHERE task_key = ?')->execute([
            (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'),
            SendTicketArchiveHandler::TASK_KEY,
        ]);

        $this->assertStringContainsString("Réessayer la transmission de l'archive", $this->supportPage());
    }

    /** An archive recent enough goes at once and queues nothing: a failed send keeps the ordinary retry. */
    public function testATicketWithARecentArchiveKeepsTheOrdinaryResend(): void
    {
        $this->controllerThatAcceptsTickets();
        $this->archiveGeneratedAt(new \DateTimeImmutable('-10 minutes'));
        $this->issueCsrfToken();
        $this->sendTicket();
        $this->settings->setInternal(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING, '');

        $page = $this->supportPage();

        $this->assertArrayNotHasKey(SendTicketArchiveHandler::TASK_KEY, $this->scheduledTasks());
        $this->assertStringNotContainsString('Archive en cours de génération', $page);
        $this->assertStringContainsString("Réessayer la transmission de l'archive", $page);
    }

    public function testIndexRendersTheThreeBlocksAndTheWarning(): void
    {
        $response = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Statistiques d\'utilisation', $body);
        // Now a heading inside the statistics box rather than a card of
        // its own: one subject, one place.
        $this->assertStringContainsString('État des envois', $body);
        $this->assertStringContainsString('Aperçu de ce qui est envoyé', $body);
        $this->assertStringContainsString('Paquet de support', $body);
        $this->assertStringContainsString('alert-warning', $body);
        $this->assertStringContainsString('mais cela ne peut pas être garanti', $body);
        // The support address used to be printed here. It is not printed
        // anywhere any more — see
        // testThePageSendsPeopleToGithubAndNamesNoSupportAddress().
        $this->assertStringContainsString('Signaler un problème', $body);
    }

    public function testTheExplanationDoesNotClaimTheReportIsAnonymous(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('n\'est pas anonyme', $body);
    }

    /**
     * The payload is a couple of dozen lines of JSON answering a question
     * most people on this page are not asking. Unfolded, it pushed the
     * support-package block — what most of them came for — below the fold.
     */
    public function testThePayloadPreviewIsCollapsedByDefault(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('data-bs-target="#support-payload"', $body);
        $this->assertStringContainsString('aria-expanded="false"', $body);
        $this->assertStringContainsString('<div class="collapse mt-3" id="support-payload">', $body);
        $this->assertStringNotContainsString('collapse show" id="support-payload"', $body);
    }

    public function testThePreviewIsProducedEvenWhenReportingIsDisabled(): void
    {
        $this->settingRepository->updateValue(null, 'statistics_enabled', '0');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('statistics_schema_version', $body);
        $this->assertStringContainsString('installation_id', $body);
        $this->assertStringContainsString('unite-exemple.be', $body);
    }

    public function testNoSendStateIsShownAsSuchRatherThanAsZero(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Aucun envoi n\'a encore abouti', $body);
    }

    public function testSendStateIsShownWhenPresent(): void
    {
        $this->settingRepository->updateValue(null, SupportController::LAST_SUCCESS_SETTING, '2026-08-19T03:00:00+00:00');
        $this->settingRepository->updateValue(null, SupportController::LAST_FAILURE_SETTING, '2026-08-18T03:00:00+00:00');
        $this->settingRepository->updateValue(null, SupportController::LAST_FAILURE_REASON_SETTING, 'http_500');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('2026-08-19T03:00:00+00:00', $body);
        $this->assertStringContainsString('http_500', $body);
    }

    /**
     * On the receiver, "no report is ever sent" is the correct, permanent
     * answer — so the panel says it, rather than leaving a first-day
     * failure sitting there dated and unexplained.
     */
    public function testTheReceiverIsToldWhyItNeverSendsAnything(): void
    {
        $this->settingRepository->updateValue(null, 'base_url', 'https://www.scoutmagic.be');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('il ne s\'envoie pas de rapport à lui-même', $body);
        $this->assertStringNotContainsString('Aucun envoi n\'a encore abouti', $body);
    }

    public function testAnOrdinaryInstallationIsNotToldItIsTheReceiver(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('il ne s\'envoie pas de rapport à lui-même', $body);
    }

    public function testNoNextScheduledSendIsAdvertised(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('Prochain envoi', $body);
    }

    public function testNoBugReportFormIsOffered(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('name="contact_email"', $body);
        $this->assertStringNotContainsString('name="description"', $body);
        $this->assertStringNotContainsString('name="contact_name"', $body);
    }

    public function testTheSecretNeverAppearsInTheResponse(): void
    {
        $secret = $this->identityService->getSecret();
        $this->assertNotNull($secret);

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString($secret, $body);
        $this->assertStringNotContainsString('statistics_secret', $body);
    }

    public function testSavingRequiresAValidCsrfToken(): void
    {
        $request = new Request('POST', '/config/support/statistics', [], ['_csrf_token' => 'wrong', 'statistics_enabled' => ''], [], []);
        $response = $this->controller->saveStatistics($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->settings->clearCache();
        $this->assertSame('1', $this->settings->get('statistics_enabled'));
    }

    public function testDisablingReportingPersistsAndIsJournaled(): void
    {
        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/statistics', [], ['_csrf_token' => $token], [], []);

        $this->controller->saveStatistics($request, []);

        $this->settings->clearCache();
        $this->assertSame('0', $this->settings->get('statistics_enabled'));
        $this->assertSame(['statistics_reporting_disabled'], $this->journalEventTypes());
    }

    public function testEnablingReportingIsJournaled(): void
    {
        $this->settingRepository->updateValue(null, 'statistics_enabled', '0');
        $this->settings->clearCache();

        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/statistics', [], ['_csrf_token' => $token, 'statistics_enabled' => '1'], [], []);

        $this->controller->saveStatistics($request, []);

        $this->settings->clearCache();
        $this->assertSame('1', $this->settings->get('statistics_enabled'));
        $this->assertSame(['statistics_reporting_enabled'], $this->journalEventTypes());
    }

    public function testSavingWithoutAChangeIsNotJournaled(): void
    {
        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/statistics', [], ['_csrf_token' => $token, 'statistics_enabled' => '1'], [], []);

        $this->controller->saveStatistics($request, []);

        $this->assertSame([], $this->journalEventTypes());
    }

    // --- the destination is not this page's business any more ---

    /**
     * Where the report goes is a project-level fact. The field is gone from
     * the form, and the URL itself is not in the page either — a unit
     * reading it would only wonder whether they were supposed to change it.
     */
    public function testTheDestinationIsNeitherShownNorOffered(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('name="statistics_destination"', $body);
        $this->assertStringNotContainsString('www.scoutmagic.be', $body);
    }

    /**
     * A field no page renders must not stay writable through a hand-made
     * POST: this is the setting that decides where this installation's
     * bearer secret is sent.
     */
    public function testAPostedDestinationIsIgnored(): void
    {
        $token = $this->issueCsrfToken();

        $this->controller->saveStatistics(new Request('POST', '/config/support/statistics', [], [
            '_csrf_token' => $token,
            'statistics_enabled' => '1',
            'statistics_destination' => 'https://ailleurs.exemple.be',
        ], [], []), []);

        $this->settings->clearCache();
        $this->assertSame('https://www.scoutmagic.be', $this->settings->get('statistics_destination'));
    }

    // --- the test send ---

    public function testTheTestSendIsOffered(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('/config/support/statistics/test', $body);
        $this->assertStringContainsString('Envoyer un rapport de test maintenant', $body);
    }

    public function testTheTestSendTransmitsTheReportAndSaysSo(): void
    {
        $token = $this->issueCsrfToken();

        $response = $this->controller->sendTestStatistics(
            new Request('POST', '/config/support/statistics/test', [], ['_csrf_token' => $token], [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $this->transport->calls);
        $this->assertSame('https://www.scoutmagic.be/api/statistics', $this->transport->calls[0]['url']);
        $this->assertSame(['statistics_test_sent'], $this->journalEventTypes());
        $this->assertSame('success', (\Core\Http\FlashMessage::get() ?? [])['type'] ?? null);
    }

    /**
     * The whole point of the button on the installation that IS the
     * receiver: the daily task skips itself (`self_destination`), so this is
     * the only way its own report — and the intake endpoint it is sent to —
     * is ever exercised.
     */
    public function testTheTestSendIsAllowedToReachThisInstallationItself(): void
    {
        $this->settingRepository->updateValue(null, 'statistics_destination', 'https://unite-exemple.be');
        $this->settings->clearCache();

        $this->controller->sendTestStatistics(
            new Request('POST', '/config/support/statistics/test', [], ['_csrf_token' => $this->issueCsrfToken()], [], []),
            []
        );

        $this->assertCount(1, $this->transport->calls);
        $this->assertSame('https://unite-exemple.be/api/statistics', $this->transport->calls[0]['url']);
    }

    /**
     * A test send never writes the daily bookkeeping: "État des envois"
     * answers "is automatic reporting healthy?", and a click must not be
     * able to answer it.
     */
    public function testTheTestSendLeavesTheDailySendStateUntouched(): void
    {
        $this->controller->sendTestStatistics(
            new Request('POST', '/config/support/statistics/test', [], ['_csrf_token' => $this->issueCsrfToken()], [], []),
            []
        );

        $this->settings->clearCache();
        $this->assertSame('', (string) $this->settings->get(SupportController::LAST_SUCCESS_SETTING));
        $this->assertSame('', (string) $this->settings->get(SupportController::LAST_FAILURE_SETTING));
    }

    /**
     * One button must not overrule a unit's opt-out — the switch is the
     * decision, and the test send only checks that the decision works.
     */
    public function testTheTestSendRespectsTheOptOut(): void
    {
        $this->settingRepository->updateValue(null, 'statistics_enabled', '0');
        $this->settings->clearCache();

        $this->controller->sendTestStatistics(
            new Request('POST', '/config/support/statistics/test', [], ['_csrf_token' => $this->issueCsrfToken()], [], []),
            []
        );

        $this->assertSame([], $this->transport->calls);
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString('doit être activé', $flash['message'] ?? '');
    }

    public function testTheTestSendRequiresAValidCsrfToken(): void
    {
        $response = $this->controller->sendTestStatistics(
            new Request('POST', '/config/support/statistics/test', [], ['_csrf_token' => 'wrong'], [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->transport->calls);
    }

    // --- "État des envois" ---

    /**
     * StatisticsSender deliberately never clears the failure settings on a
     * later success, so a motif from weeks ago sits under "État des envois"
     * looking like the site's current state. The page now says which of the
     * two came last.
     */
    public function testAFailureOlderThanTheLastSuccessIsShownAsResolved(): void
    {
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_FAILURE_AT, '2026-08-01T03:00:00+00:00');
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_FAILURE_REASON, 'non_public_host');
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_SUCCESS_AT, '2026-08-20T03:00:00+00:00');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('non_public_host', $body);
        $this->assertStringContainsString('cet échec est résolu', $body);
    }

    public function testAFailureNewerThanTheLastSuccessIsNotShownAsResolved(): void
    {
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_SUCCESS_AT, '2026-08-01T03:00:00+00:00');
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_FAILURE_AT, '2026-08-20T03:00:00+00:00');
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_FAILURE_REASON, 'http_502');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('http_502', $body);
        $this->assertStringNotContainsString('cet échec est résolu', $body);
    }

    public function testAFailureWithNoSuccessAtAllIsNeverShownAsResolved(): void
    {
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_FAILURE_AT, '2026-08-20T03:00:00+00:00');
        $this->settingRepository->updateValue(null, \Core\Statistics\StatisticsStateSettings::LAST_FAILURE_REASON, 'http_502');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('cet échec est résolu', $body);
    }

    /**
     * @return array<int, string>
     */
    private function journalEventTypes(): array
    {
        $stmt = $this->pdo->query('SELECT event_type FROM event_log ORDER BY id');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_COLUMN) : [];

        return array_map('strval', $rows);
    }

    // --- support package ---

    public function testTheGenerateButtonIsOfferedEvenWhenReportingIsDisabled(): void
    {
        $this->settingRepository->updateValue(null, 'statistics_enabled', '0');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('support-package-generate', $body);
        $this->assertStringContainsString('Générer un paquet de support', $body);
    }

    public function testGeneratingSchedulesTheBackgroundTaskForTheRequestingSuperadmin(): void
    {
        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/package', [], ['_csrf_token' => $token], [], []);

        $data = json_decode($this->controller->generatePackage($request, [])->getBody(), true);

        $this->assertTrue($data['success']);
        $this->assertIsInt($data['action_id']);

        $stmt = $this->pdo->query('SELECT * FROM scheduled_actions');
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        $this->assertCount(1, $rows);
        $this->assertSame('core', $rows[0]['module_id']);
        $this->assertSame(GenerateSupportPackageHandler::TASK_KEY, $rows[0]['task_key']);
        $this->assertSame($this->userId, (int) $rows[0]['requested_by_user_account_id']);
    }

    public function testGeneratingRequiresAValidCsrfToken(): void
    {
        $request = new Request('POST', '/config/support/package', [], ['_csrf_token' => 'wrong'], [], []);

        $response = $this->controller->generatePackage($request, []);

        $this->assertSame(403, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertSame(\Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE, $decoded['error'] ?? null);
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions');
        $this->assertSame(0, (int) ($stmt !== false ? $stmt->fetchColumn() : 1));
    }

    public function testPackageStatusReportsProgressThenTheDownloadUrl(): void
    {
        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/config/support/package', [], ['_csrf_token' => $token], [], []);
        $actionId = (int) json_decode($this->controller->generatePackage($request, [])->getBody(), true)['action_id'];

        $pending = json_decode(
            $this->controller->packageStatus(new Request('GET', '/api/support/package-status/' . $actionId, [], [], [], []), ['id' => (string) $actionId])->getBody(),
            true
        );
        $this->assertSame('pending', $pending['status']);
        $this->assertNull($pending['download_url']);

        $this->pdo->prepare('UPDATE scheduled_actions SET status = ? WHERE id = ?')->execute(['done', $actionId]);
        $this->settingRepository->updateValue(null, SupportPackageState::FILE_ID, '42');
        $this->settings->clearCache();

        $done = json_decode(
            $this->controller->packageStatus(new Request('GET', '/api/support/package-status/' . $actionId, [], [], [], []), ['id' => (string) $actionId])->getBody(),
            true
        );
        $this->assertSame('done', $done['status']);
        $this->assertSame('/files/42', $done['download_url']);
    }

    public function testPackageStatusRefusesAnUnrelatedScheduledAction(): void
    {
        $this->pdo->prepare('INSERT INTO scheduled_actions (module_id, task_key, run_at, status) VALUES (?, ?, ?, ?)')
            ->execute(['core', 'auto_backup', '2026-08-20 03:00:00', 'pending']);
        $id = (int) $this->pdo->lastInsertId();

        $response = $this->controller->packageStatus(new Request('GET', '/api/support/package-status/' . $id, [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * The stamp is the one timestamp of this page stored as ISO 8601
     * **UTC**, and it is shown with its hour, on the clock the rest of
     * the site runs on: 10:00 UTC in August is 12:00 in Brussels, and
     * « générée le 19 août 2026 » with no hour never said whether the
     * archive was built this morning or the evening before.
     */
    public function testAnExistingPackageIsOfferedForDownloadWithItsLocalGenerationTime(): void
    {
        $this->settingRepository->updateValue(null, SupportPackageState::FILE_ID, '7');
        $this->settingRepository->updateValue(null, SupportPackageState::GENERATED_AT, '2026-08-19T10:00:00+00:00');
        $this->settings->clearCache();

        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('/files/7', $body);
        $this->assertStringContainsString('19/08/2026 à 12:00', $body);
        $this->assertStringNotContainsString('2026-08-19T10:00:00+00:00', $body);
    }

    public function testThePageNeverOffersAnAutomaticTransmission(): void
    {
        $body = $this->controller->index(new Request('GET', '/config/support', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('mailto:?', $body);
        $this->assertStringNotContainsString('attachment', $body);
        $this->assertStringContainsString('Rien n\'est jamais transmis', $body);
    }

    // --- RBAC ---

    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/config/support', SupportController::class, 'index', 'superadmin');
        $router->addRoute('POST', '/config/support/package', SupportController::class, 'generatePackage', 'superadmin');
        $router->addRoute('POST', '/config/support/statistics/test', SupportController::class, 'sendTestStatistics', 'superadmin');
        $router->addRoute('GET', '/api/support/package-status/{id}', SupportController::class, 'packageStatus', 'superadmin');
        $router->addRoute('POST', '/config/support/ticket', SupportController::class, 'sendTicket', 'superadmin');

        $configFile = sys_get_temp_dir() . '/test_support_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, $this->twig, $config);
        $fc->registerController(SupportController::class, $this->controller);

        return $fc;
    }

    public function testSuperadminIsAllowedThrough(): void
    {
        $response = $this->buildFrontController()->handle(new Request('GET', '/config/support', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAdminIsDenied(): void
    {
        AuthSession::logout();
        AuthSession::login($this->userId, 'admin@test.example', 'admin');

        $response = $this->buildFrontController()->handle(new Request('GET', '/config/support', [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * A ticket carries this installation's identity, so who may speak for
     * the installation is a superadmin question — the same floor as the
     * rest of the page.
     */
    public function testAdminCannotOpenATicket(): void
    {
        AuthSession::logout();
        AuthSession::login($this->userId, 'admin@test.example', 'admin');
        $this->issueCsrfToken();

        $response = $this->buildFrontController()->handle(new Request('POST', '/config/support/ticket', [], [
            '_csrf_token' => (string) $_POST['_csrf_token'],
            'ticket_category' => 'other',
            'ticket_description' => 'Bonjour',
            'ticket_contact_email' => 'chef@unite.be',
        ], [], []));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->ticketTransport->calls);
    }

    public function testAdminCanNeitherTriggerAGenerationNorPollItsStatusNorSendATestReport(): void
    {
        AuthSession::logout();
        AuthSession::login($this->userId, 'admin@test.example', 'admin');

        $frontController = $this->buildFrontController();

        $this->assertSame(
            403,
            $frontController->handle(new Request('POST', '/config/support/statistics/test', [], [], [], []))->getStatusCode()
        );
        $this->assertSame([], $this->transport->calls);

        $this->assertSame(
            403,
            $frontController->handle(new Request('POST', '/config/support/package', [], [], [], []))->getStatusCode()
        );
        $this->assertSame(
            403,
            $frontController->handle(new Request('GET', '/api/support/package-status/1', [], [], [], []))->getStatusCode()
        );
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions');
        $this->assertSame(0, (int) ($stmt !== false ? $stmt->fetchColumn() : 1));
    }
}
