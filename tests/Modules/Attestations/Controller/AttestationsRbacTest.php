<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Modules\Attestations\Controller\AttestationsController;
use Modules\Attestations\Controller\BatchController;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Repository\MemberNameRepository;
use Modules\Attestations\Service\AttestationPdfReader;
use Modules\Attestations\Service\AttestationPdfSplitter;
use Modules\Attestations\Service\BatchDepositService;
use Core\Scheduler\SchedulerService;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Service\BatchVerificationService;
use Modules\Attestations\Service\DuplicateDetector;
use Modules\Attestations\Value\AttestationCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;
use Tests\TestTwig;
use Twig\Environment;

/**
 * The RBAC boundary of every attestations route, exercised through the real
 * Router/RbacGuard/FrontController stack and the real templates — so a
 * template that fails to compile fails here rather than in production.
 *
 * Every route is `role_min: admin`, the floor of the Espace chefs d'U menu.
 * A `chief`, one level below, is refused on every one of them: an animateur
 * de section has no business opening a file holding the whole unit's
 * nominative paperwork.
 */
#[Group('database')]
class AttestationsRbacTest extends TestCase
{
    private \PDO $pdo;
    private Environment $twig;
    private string $storageRoot;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        AttestationsTestHelper::createTables($this->pdo);
        $this->storageRoot = AttestationsTestHelper::createStorageRoot();
        $this->scoutYearId = AttestationsTestHelper::createScoutYear($this->pdo);
        $this->twig = $this->buildTwig();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
        $_FILES = [];
        AttestationsTestHelper::removeDirectory($this->storageRoot);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function routeProvider(): array
    {
        return [
            'deposit page' => ['GET', '/admin/attestations'],
            'deposit' => ['POST', '/admin/attestations'],
            'batch' => ['GET', '/admin/attestations/1'],
            'assign' => ['POST', '/admin/attestations/1/rattacher'],
            'publish' => ['POST', '/admin/attestations/1/publier'],
            'notify' => ['POST', '/admin/attestations/1/prevenir'],
            'resume' => ['POST', '/admin/attestations/1/relancer-envoi'],
            'reset' => ['POST', '/admin/attestations/1/reprendre'],
            'coverage' => ['GET', '/admin/attestations/couverture'],
        ];
    }

    #[DataProvider('routeProvider')]
    public function testASectionChiefIsRefusedOnEveryRoute(string $method, string $path): void
    {
        AuthSession::login(2, 'animateur@test.be', 'chief');

        $response = $this->frontController()->handle(new Request($method, $path, [], [], [], []));

        $this->assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
    }

    #[DataProvider('routeProvider')]
    public function testAnAnonymousVisitorIsSentToTheLoginPage(string $method, string $path): void
    {
        $response = $this->frontController()->handle(new Request($method, $path, [], [], [], []));

        $this->assertSame(302, $response->getStatusCode(), $method . ' ' . $path);
        $this->assertStringStartsWith('/login', (string) $response->getHeaders()['Location']);
    }

    public function testTheUnitStaffReachesTheDepositPage(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $response = $this->frontController()->handle(new Request('GET', '/admin/attestations', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testAUnitWithNoBatchSeesAnEmptyStateAndTheDepositForm(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $body = (string) $this->frontController()
            ->handle(new Request('GET', '/admin/attestations', [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('Aucun lot n&#039;a encore été déposé.', $body);
        $this->assertStringContainsString('name="pdf_file"', $body);
        $this->assertStringContainsString('name="scout_year_id"', $body);
        $this->assertStringContainsString('name="category"', $body);
        $this->assertStringContainsString('name="label"', $body);
        $this->assertStringContainsString('_csrf_token', $body);
    }

    /**
     * The year before the one in progress (issue #2156), found by its label:
     * it is created last here, so no order of ids can stand in for it.
     */
    public function testTheDepositFormPreselectsTheYearBeforeTheOneInProgress(): void
    {
        $current = (new ScoutYearService($this->pdo))->getCurrentYear();
        $this->pdo->exec('DELETE FROM scout_years WHERE id <> ' . (int) $current['id']);
        AttestationsTestHelper::createScoutYear($this->pdo, '2019-2020');
        $previousId = AttestationsTestHelper::createScoutYear(
            $this->pdo,
            ScoutYearService::previousLabel($current['label'])
        );

        $this->assertSame($previousId, $this->selectedYear($this->depositPage()));
    }

    /** No year just before: the one in progress, never an older one, and none is created. */
    public function testWithoutAPreviousYearTheOneInProgressIsPreselected(): void
    {
        $current = (new ScoutYearService($this->pdo))->getCurrentYear();
        $this->pdo->exec('DELETE FROM scout_years WHERE id <> ' . (int) $current['id']);
        AttestationsTestHelper::createScoutYear($this->pdo, '2019-2020');

        $this->assertSame((int) $current['id'], $this->selectedYear($this->depositPage()));
        $this->assertNull(
            (new ScoutYearService($this->pdo))->findByLabel(ScoutYearService::previousLabel($current['label']))
        );
    }

    /** The year chosen comes back with the refusal, not the form's own default. */
    public function testAChosenYearSurvivesARefusedDeposit(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');
        $chosenId = AttestationsTestHelper::createScoutYear($this->pdo, '2019-2020');
        $typed = [
            'scout_year_id' => (string) $chosenId,
            'category' => AttestationCategory::Attendance->value,
            'label' => 'Camp 2020',
        ];
        $notAPdf = sys_get_temp_dir() . '/attestations_not_pdf_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($notAPdf, 'Ceci n\'est pas un PDF.');

        try {
            $refusals = [
                $this->post($notAPdf, $typed),
                $this->post(AttestationsTestHelper::goldenFixturePath(), ['label' => ' '] + $typed),
            ];
        } finally {
            @unlink($notAPdf);
        }

        foreach ($refusals as $response) {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($chosenId, $this->selectedYear((string) $response->getBody()));
        }
        $this->assertStringContainsString('value="Camp 2020"', (string) $refusals[0]->getBody());
    }

    private function depositPage(): string
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        return (string) $this->frontController()
            ->handle(new Request('GET', '/admin/attestations', [], [], [], []))
            ->getBody();
    }

    /** The one year the deposit form has selected. */
    private function selectedYear(string $body): int
    {
        $this->assertSame(1, preg_match('#<select[^>]*name="scout_year_id".*?</select>#s', $body, $select));
        $this->assertSame(1, preg_match_all('#<option value="(\d+)"[^>]*selected#', $select[0], $chosen));

        return (int) $chosen[1][0];
    }

    public function testADepositedBatchIsListedAndLinksToItsVerificationScreen(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $batchId = (new BatchRepository(Connection::withPdo($this->pdo)))->create(
            $this->scoutYearId,
            AttestationCategory::Tax,
            'Attestation fiscale 2025',
            10,
            2,
            5,
            1
        );

        $body = (string) preg_replace('/\s+/', ' ', (string) $this->frontController()
            ->handle(new Request('GET', '/admin/attestations', [], [], [], []))
            ->getBody());

        $this->assertStringContainsString('Attestation fiscale 2025', $body);
        $this->assertStringContainsString('href="/admin/attestations/' . $batchId . '"', $body);
        $this->assertStringContainsString('À vérifier', $body);
    }

    // --- depositing -----------------------------------------------------

    public function testDepositingTheGoldenFixtureRedirectsToItsVerificationScreen(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');
        AttestationsTestHelper::createMember($this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande');

        $response = $this->post(AttestationsTestHelper::goldenFixturePath(), [
            'scout_year_id' => (string) $this->scoutYearId,
            'category' => AttestationCategory::Tax->value,
            'label' => 'Attestation fiscale 2025',
        ]);

        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
        $this->assertMatchesRegularExpression(
            '#^/admin/attestations/\d+$#',
            (string) $response->getHeaders()['Location']
        );
    }

    /**
     * The deposited file holds every family's certificate in one document
     * and has no use once the pieces are out of it. It goes in a `finally`,
     * so neither a success nor a crash can leave it on disk.
     */
    public function testTheDepositedFileIsNotKept(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $this->post(AttestationsTestHelper::goldenFixturePath(), [
            'scout_year_id' => (string) $this->scoutYearId,
            'category' => AttestationCategory::Tax->value,
            'label' => 'Attestation fiscale 2025',
        ]);

        $this->assertSame([], glob($this->storageRoot . '/temp/*') ?: []);
    }

    /**
     * Issues #1931 and #2036: certificates of unequal length are deposited,
     * cut where each one begins, and the verification screen names the ones
     * that differ from the usual length — and the one whose pages name two
     * members.
     */
    public function testACertificateOfUnusualLengthIsFlaggedOnTheVerificationScreen(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');
        AttestationsTestHelper::createMember($this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande');
        AttestationsTestHelper::createMember($this->pdo, $this->scoutYearId, 'Sacha', 'Meunier');
        AttestationsTestHelper::createMember($this->pdo, $this->scoutYearId, 'Timéo', 'Roskam');

        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'Sacha MEUNIER'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'Sacha MEUNIER'],
        ]);

        try {
            $response = $this->post($path, [
                'scout_year_id' => (string) $this->scoutYearId,
                'category' => AttestationCategory::Tax->value,
                'label' => 'Attestation fiscale 2025',
            ]);

            $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());

            $screen = $this->frontController()->handle(
                new Request('GET', (string) $response->getHeaders()['Location'], [], [], [], [])
            );
            $body = (string) preg_replace('/\s+/', ' ', (string) $screen->getBody());

            $this->assertStringContainsString('id="attestations-size-deviations"', $body);
            $this->assertStringContainsString('1 attestation a une longueur différente des autres', $body);
            $this->assertStringContainsString(
                '<li> p. 3–4 — VANDENBRANDE Margaux / Sacha MEUNIER (2 pages) </li>',
                $body
            );
            $this->assertStringContainsString('Cette attestation compte 2 pages, les autres en général 1.', $body);
            $this->assertStringContainsString('Plusieurs noms', $body);
            $this->assertSame(1, substr_count($body, 'data-size-deviation'));
        } finally {
            @unlink($path);
        }
    }

    /** Issue #2036: a line that swallowed a page says so and is not ticked. */
    public function testAHeldBackLineIsFlaggedAndNotTickedOnTheVerificationScreen(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');
        AttestationsTestHelper::createMember($this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande');
        AttestationsTestHelper::createMemberWithFunction(
            $this->pdo,
            $this->scoutYearId,
            'Timéo',
            'Roskam',
            AttestationsTestHelper::createFunction($this->pdo, 'SCOUT', 'Scout')
        );

        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['Attestation', 'MARTIN Alice'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
        ]);

        try {
            $response = $this->post($path, [
                'scout_year_id' => (string) $this->scoutYearId,
                'category' => AttestationCategory::Tax->value,
                'label' => 'Attestation fiscale 2025',
            ]);
            $screen = $this->frontController()->handle(
                new Request('GET', (string) $response->getHeaders()['Location'], [], [], [], [])
            );
        } finally {
            @unlink($path);
        }

        $body = (string) preg_replace('/\s+/', ' ', (string) $screen->getBody());

        $this->assertStringContainsString(
            'À vérifier — La page 2 du PDF découpé ne nomme aucun membre : elle appartient peut-être à quelqu&#039;un d&#039;autre.',
            $body
        );
        $this->assertSame(1, substr_count($body, 'data-line-check'));
        preg_match_all('/<input type="checkbox" class="form-check-input attestations-line-check"[^>]*>/', $body, $boxes);
        $this->assertCount(2, $boxes[0]);
        $this->assertStringNotContainsString('checked', $boxes[0][0]);
        $this->assertStringNotContainsString('disabled', $boxes[0][0]);
        $this->assertStringContainsString('checked', $boxes[0][1]);
    }

    public function testAFileThatIsNotAPdfIsRefused(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $path = sys_get_temp_dir() . '/attestations_not_pdf_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($path, 'Ceci n\'est pas un PDF.');

        try {
            $response = $this->post($path, [
                'scout_year_id' => (string) $this->scoutYearId,
                'category' => AttestationCategory::Tax->value,
                'label' => 'Attestation fiscale 2025',
            ]);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM attestation_batches')->fetchColumn());
        } finally {
            @unlink($path);
        }
    }

    /**
     * Bytes that start like a PDF pass the type check, then the reader
     * refuses them: its own French sentence is what the page says, and the
     * form keeps what was typed.
     */
    public function testAPdfTheReaderCannotOpenIsRefusedWithTheReadersOwnSentence(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $path = sys_get_temp_dir() . '/attestations_broken_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($path, "%PDF-1.4\n" . str_repeat('pas un objet PDF ', 40));

        try {
            $response = $this->post($path, [
                'scout_year_id' => (string) $this->scoutYearId,
                'category' => AttestationCategory::Tax->value,
                'label' => 'Attestation fiscale 2025',
            ]);
        } finally {
            @unlink($path);
        }

        $body = html_entity_decode((string) $response->getBody(), ENT_QUOTES);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            "Ce fichier n'a pas pu être ouvert comme un PDF. S'il est protégé par un mot de passe, "
                . "demandez à la fédération une version qui ne l'est pas.",
            $body
        );
        $this->assertStringContainsString('value="Attestation fiscale 2025"', $body);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM attestation_batches')->fetchColumn());
        $this->assertSame([], glob($this->storageRoot . '/temp/*') ?: []);
    }

    /**
     * A failure that is not the module's own — here the line table is
     * gone — shows the generic sentence, never the database's text.
     */
    public function testADepositTheDatabaseRefusesShowsTheGenericSentence(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');
        $this->pdo->exec('DROP TABLE attestation_batch_lines');

        $response = $this->post(AttestationsTestHelper::goldenFixturePath(), [
            'scout_year_id' => (string) $this->scoutYearId,
            'category' => AttestationCategory::Tax->value,
            'label' => 'Attestation fiscale 2025',
        ]);

        $body = html_entity_decode((string) $response->getBody(), ENT_QUOTES);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Le dépôt a échoué. Réessayez dans un instant.', $body);
        $this->assertStringNotContainsString('attestation_batch_lines', $body);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM attestation_batches')->fetchColumn());
        $this->assertSame([], glob($this->storageRoot . '/temp/*') ?: []);
    }

    public function testADepositWithNoLabelIsRefusedBeforeTheFileIsEvenRead(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $response = $this->post(AttestationsTestHelper::goldenFixturePath(), [
            'scout_year_id' => (string) $this->scoutYearId,
            'category' => AttestationCategory::Tax->value,
            'label' => '   ',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM attestation_batches')->fetchColumn());
    }

    public function testADepositWithoutAValidCsrfTokenIsRefused(): void
    {
        AuthSession::login(1, 'chef-unite@test.be', 'admin');

        $response = $this->post(
            AttestationsTestHelper::goldenFixturePath(),
            [
                'scout_year_id' => (string) $this->scoutYearId,
                'category' => AttestationCategory::Tax->value,
                'label' => 'Attestation fiscale 2025',
            ],
            false
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM attestation_batches')->fetchColumn());
    }

    // --- harness --------------------------------------------------------

    /**
     * @param array<string, string> $body
     */
    private function post(string $pdfPath, array $body, bool $validCsrf = true): \Core\Http\Response
    {
        $copy = sys_get_temp_dir() . '/attestations_upload_' . bin2hex(random_bytes(6)) . '.pdf';
        copy($pdfPath, $copy);

        $_FILES['pdf_file'] = [
            'name' => 'attestations.pdf',
            'type' => 'application/pdf',
            'tmp_name' => $copy,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($copy),
        ];

        $body['_csrf_token'] = $validCsrf ? \Core\Security\CsrfGuard::generateToken() : 'invalide';

        try {
            return $this->frontController()->handle(
                new Request('POST', '/admin/attestations', [], $body, [], [])
            );
        } finally {
            @unlink($copy);
        }
    }

    private function frontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/admin/attestations', AttestationsController::class, 'index', 'admin');
        $router->addRoute('POST', '/admin/attestations', AttestationsController::class, 'store', 'admin');
        $router->addRoute('GET', '/admin/attestations/{id}', BatchController::class, 'show', 'admin');
        $router->addRoute('POST', '/admin/attestations/{id}/rattacher', BatchController::class, 'assign', 'admin');
        $router->addRoute('POST', '/admin/attestations/{id}/publier', BatchController::class, 'publish', 'admin');
        $router->addRoute('POST', '/admin/attestations/{id}/prevenir', BatchController::class, 'notify', 'admin');
        $router->addRoute(
            'POST',
            '/admin/attestations/{id}/relancer-envoi',
            BatchController::class,
            'resumeDistribution',
            'admin'
        );
        $router->addRoute('POST', '/admin/attestations/{id}/reprendre', BatchController::class, 'resetBatch', 'admin');
        // Before the {id} route, as the manifest declares it — {id} matches
        // digits only, so the two could not collide, but the reader checks
        // the order first.
        $router->addRoute('GET', '/admin/attestations/couverture', \Modules\Attestations\Controller\CoverageController::class, 'index', 'admin');

        $configFile = sys_get_temp_dir() . '/test_attestations_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));

        $connection = Connection::withPdo($this->pdo);
        $encryption = AttestationsTestHelper::encryption();
        $files = new FileRepository($this->pdo);
        $fileStorage = new EncryptedFileStorageService($files, $encryption, $this->storageRoot);
        $batches = new BatchRepository($connection);
        $lines = new BatchLineRepository($connection, $encryption);
        $members = new MemberNameRepository($connection, $encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $scoutYears = new ScoutYearService($this->pdo);
        $resolver = new ScoutYearResolver(
            $scoutYears,
            new SettingService(new SettingRepository($this->pdo)),
            new MemberYearRepository($this->pdo)
        );

        $frontController->registerController(
            AttestationsController::class,
            new AttestationsController(
                $this->twig,
                $batches,
                $scoutYears,
                $resolver,
                new BatchDepositService(
                    $connection,
                    $batches,
                    $lines,
                    $members,
                    new AttestationPdfReader(),
                    new AttestationPdfSplitter(),
                    $fileStorage,
                    $journal,
                    AttestationsTestHelper::functionResolver($this->pdo)
                ),
                $this->storageRoot
            )
        );

        $frontController->registerController(
            \Modules\Attestations\Controller\CoverageController::class,
            new \Modules\Attestations\Controller\CoverageController(
                $this->twig,
                new \Modules\Attestations\Service\CoverageService($members, $lines),
                $resolver,
                $scoutYears
            )
        );

        $frontController->registerController(
            BatchController::class,
            new BatchController(
                $this->twig,
                $batches,
                $lines,
                $members,
                $attestationVerification = new BatchVerificationService(
                    $connection, $batches, $lines, $files, $fileStorage, $journal,
                    AttestationsTestHelper::functionResolver($this->pdo)
                ),
                new BatchPublicationService(
                    $connection,
                    $batches,
                    $lines,
                    $attestationVerification,
                    new \Core\Member\MemberDocumentRepository($this->pdo),
                    SchedulerService::forPdo($this->pdo),
                    $journal
                ),
                new \Modules\Attestations\Service\BatchResetService(
                    $connection,
                    $batches,
                    $lines,
                    new \Core\Member\MemberDocumentRepository($this->pdo),
                    $fileStorage,
                    $journal
                ),
                new DuplicateDetector($lines),
                $scoutYears,
                AttestationsTestHelper::functionResolver($this->pdo)
            )
        );

        return $frontController;
    }

    private function buildTwig(): Environment
    {
        $twig = TestTwig::create(['attestations']);

        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'test@test.be');
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        return $twig;
    }
}
