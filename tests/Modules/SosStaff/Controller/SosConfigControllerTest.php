<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Controller;

use Core\Config\AppConfig;
use Core\Database\Connection;
use Core\Http\FrontController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\SosStaff\Controller\SosConfigController;
use Modules\SosStaff\Repository\ProviderCredentialRepository;
use Modules\SosStaff\Repository\SosSettingsRepository;
use Modules\SosStaff\Repository\ExcludedSectionRepository;
use Modules\SosStaff\Service\ProviderConfigService;
use Modules\SosStaff\Service\SosSettingsService;
use Core\Import\MemberYearRepository;
use Core\Member\UnitStaffSectionService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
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
class SosConfigControllerTest extends TestCase
{
    private \PDO $pdo;
    private SosConfigController $controller;
    private ProviderCredentialRepository $credentialRepository;
    private Environment $twig;
    private SectionService $sectionService;
    private SosSettingsService $settingsService;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SosStaffTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->credentialRepository = new ProviderCredentialRepository($this->pdo, $encryption);
        $providerConfigService = new ProviderConfigService($this->credentialRepository, $this->fakeTransport());

        $memberBadgeRepository = new \Core\Badge\MemberBadgeRepository($this->pdo);
        $this->sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register('transition_hour', '10:00', 'text', 'Heure', 'desc', 'sos_staff');
        $settingService->register('email_notifications_enabled', '1', 'boolean', 'Emails', 'desc', 'sos_staff');
        $this->settingsService = new SosSettingsService(
            new ExcludedSectionRepository($this->pdo),
            new SosSettingsRepository($this->pdo),
            $this->sectionService,
            new MemberYearRepository($this->pdo),
            new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo)),
            $settingService
        );

        $journalService = new JournalService(new JournalRepository($this->pdo));

        $moduleViews = dirname(__DIR__, 4) . '/modules/sos_staff/views';
        $this->twig = TestTwig::create(['sos_staff' => $moduleViews]);
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_role', 'superadmin');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new SosConfigController(
            $this->twig,
            $providerConfigService,
            $this->settingsService,
            $this->sectionService,
            $journalService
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

    private function fakeTransport(): \Closure
    {
        return function (string $method, string $url, array $headers, ?string $body): array {
            if (str_ends_with($url, '/auth/time')) {
                return ['status' => 200, 'body' => (string) time()];
            }
            if (str_ends_with($url, '/auth/credential')) {
                return ['status' => 200, 'body' => '{"consumerKey":"CK123","validationUrl":"https://ovh.example/auth/CK123"}'];
            }
            if (str_ends_with($url, '/telephony')) {
                return ['status' => 200, 'body' => '["ba-1"]'];
            }
            if (str_ends_with($url, '/telephony/ba-1/line')) {
                return ['status' => 200, 'body' => '["0033100000001"]'];
            }
            return ['status' => 404, 'body' => '{}'];
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonRequest(array $data, string $path = '/config/sos/x'): Request
    {
        $request = new RequestWithInput('POST', $path, [], [], [], [], json_encode($data));
        return $request;
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    public function testIndexRendersPage(): void
    {
        $response = $this->controller->index(new Request('GET', '/config/sos', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString("Téléphone d&#039;urgence", $response->getBody());
        $this->assertStringContainsString('OVH Télécom', $response->getBody());
    }

    public function testIndexListsStaffduAsAlwaysExcluded(): void
    {
        $response = $this->controller->index(new Request('GET', '/config/sos', [], [], [], []), []);

        // STAFFDU is rendered unchecked ("not included") and disabled, so
        // it can never be toggled back into the picker.
        $this->assertMatchesRegularExpression('/id="excluded-section-\d+" value="\d+"\s+disabled/', $response->getBody());
    }

    public function testSaveOvhCredentialsValidatesCsrf(): void
    {
        $response = $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak', 'application_secret' => 'as', '_csrf_token' => 'bad']),
            []
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testSaveOvhCredentialsPersists(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak123', 'application_secret' => 'as456', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
    }

    public function testSaveOvhCredentialsRejectsEmptyValues(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => '', 'application_secret' => '', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testFullOvhGuidedFlowEndToEnd(): void
    {
        $token = $this->csrfToken();

        $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak', 'application_secret' => 'as', '_csrf_token' => $token]),
            []
        );

        $genResponse = $this->controller->generateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);
        $genDecoded = json_decode($genResponse->getBody(), true);
        $this->assertTrue($genDecoded['success']);
        $this->assertSame('https://ovh.example/auth/CK123', $genDecoded['validation_url']);

        $validateResponse = $this->controller->validateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);
        $this->assertTrue(json_decode($validateResponse->getBody(), true)['success']);

        $listResponse = $this->controller->listLines($this->jsonRequest(['_csrf_token' => $token]), []);
        $listDecoded = json_decode($listResponse->getBody(), true);
        $this->assertTrue($listDecoded['success']);
        $this->assertSame('ba-1', $listDecoded['lines'][0]['billing_account']);

        $selectResponse = $this->controller->selectLine(
            $this->jsonRequest(['billing_account' => 'ba-1', 'service_name' => '0033100000001', '_csrf_token' => $token]),
            []
        );
        $selectDecoded = json_decode($selectResponse->getBody(), true);
        $this->assertTrue($selectDecoded['success']);
        $this->assertSame('0033100000001', $selectDecoded['sos_number']);
        // Issue #2039: which line, before and after, by its last digits only.
        $this->assertSame(
            ['previous_line' => null, 'new_line' => '•••••••••0001', 'billing_account_changed' => false],
            $this->lastJournalContext('ovh_line_selected')
        );

        $this->controller->selectLine(
            $this->jsonRequest(['billing_account' => 'ba-2', 'service_name' => '0033100000002', '_csrf_token' => $token]),
            []
        );
        $this->assertSame(
            ['previous_line' => '•••••••••0001', 'new_line' => '•••••••••0002', 'billing_account_changed' => true],
            $this->lastJournalContext('ovh_line_selected')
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

    /**
     * Step 2a before step 1: there is no Application Key to ask OVH with,
     * so the admin is sent back a step, nothing is stored and no Consumer
     * Key is journaled as generated.
     */
    public function testGeneratingAConsumerKeyBeforeTheApplicationKeyIsRefused(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->generateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Configuration OVH incomplète (étape précédente manquante).'],
            json_decode($response->getBody(), true)
        );
        $this->assertNull($this->credentialRepository->findByProvider('ovh'));
        $this->assertSame(0, $this->journalCount('ovh_consumer_key_generated'));
    }

    /**
     * Issue #2120: a refused generation is explained to the admin and leaves
     * a journal line with the status and OVH's code — never the body OVH
     * answered with.
     */
    public function testARefusedConsumerKeyIsExplainedAndJournaledWithoutOvhsAnswer(): void
    {
        $token = $this->csrfToken();
        $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak', 'application_secret' => 'as', '_csrf_token' => $token]),
            []
        );
        $controller = $this->controllerWithTransport(static fn (): array => [
            'status' => 400,
            'body' => '{"class":"Client::BadRequest","message":"see https://ovh.example.test/auth/secret-link"}',
        ]);

        $response = $controller->generateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);

        $this->assertSame(400, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        $this->assertStringContainsString('erreur HTTP 400', $decoded['error']);
        $this->assertStringNotContainsString('secret-link', $response->getBody());
        $this->assertSame(
            ['http_status' => 400, 'ovh_error_code' => 'Client::BadRequest'],
            $this->lastJournalContext('ovh_consumer_key_failed')
        );
        $line = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'ovh_consumer_key_failed'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('warning', $line['level']);
        $this->assertStringNotContainsString('secret-link', json_encode($line, JSON_THROW_ON_ERROR));
        $this->assertSame(0, $this->journalCount('ovh_consumer_key_generated'));
        $this->assertArrayNotHasKey('consumer_key', $this->credentialRepository->findByProvider('ovh')?->config);
    }

    /**
     * A key waiting for approval is found on a later visit: OVH's link is
     * not stored, so the page offers none rather than a link to nowhere,
     * and keeps « J'ai validé, vérifier » in reach.
     */
    public function testAPendingConsumerKeyIsShownWithoutADeadLink(): void
    {
        $token = $this->csrfToken();
        $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak', 'application_secret' => 'as', '_csrf_token' => $token]),
            []
        );
        $this->controller->generateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);

        $body = $this->buildFrontController()->handle(new Request('GET', '/config/sos', [], [], [], []))->getBody();

        $this->assertStringContainsString('<div id="consumer-key-validation" class="mt-2 ">', $body);
        $this->assertStringContainsString('<div id="consumer-key-validation-steps" class="d-none">', $body);
        $this->assertStringContainsString('Une autorisation est en attente', $body);
        $this->assertStringContainsString('id="validate-consumer-key-btn"', $body);
    }

    /** « Régénérer » needs somewhere to show its link without a reload. */
    public function testAValidatedConsumerKeyPageCarriesTheHiddenValidationBlock(): void
    {
        $this->credentialRepository->save('ovh', [
            'application_key' => 'ak',
            'application_secret' => 'as',
            'consumer_key' => 'ck',
            'consumer_key_validated' => true,
        ]);

        $body = $this->buildFrontController()->handle(new Request('GET', '/config/sos', [], [], [], []))->getBody();

        $this->assertStringContainsString('id="regenerate-consumer-key-btn"', $body);
        $this->assertStringContainsString('<div id="consumer-key-validation" class="mt-2 d-none">', $body);
    }

    /**
     * Step 2b while the key is still waiting for its approval on OVH's
     * site: OVH refuses the authenticated call, and the admin is told to
     * approve it first. The key stays unvalidated.
     */
    public function testValidatingAConsumerKeyOvhHasNotApprovedYetSaysSo(): void
    {
        $token = $this->csrfToken();
        $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak', 'application_secret' => 'as', '_csrf_token' => $token]),
            []
        );
        $this->controller->generateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);
        $unapproved = $this->fakeTransport();
        $controller = $this->controllerWithTransport(
            static function (string $method, string $url, array $headers, ?string $body) use ($unapproved): array {
                if (str_ends_with($url, '/telephony')) {
                    return ['status' => 403, 'body' => '{"message":"This credential is not valid"}'];
                }

                return $unapproved($method, $url, $headers, $body);
            }
        );

        $response = $controller->validateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            [
                'success' => false,
                'error' => 'La Consumer Key n\'est pas (encore) validée — approuvez-la sur le site d\'OVH, puis '
                    . 'relancez la vérification.',
            ],
            json_decode($response->getBody(), true)
        );
        $this->assertFalse($this->credentialRepository->findByProvider('ovh')?->config['consumer_key_validated']);
        $this->assertSame(0, $this->journalCount('ovh_consumer_key_validated'));
    }

    /**
     * Step 3a with a key generated but never validated: the lines are not
     * fetched at all, and the admin is told which step is missing.
     */
    public function testListingLinesBeforeTheConsumerKeyIsValidatedIsRefused(): void
    {
        $token = $this->csrfToken();
        $this->controller->saveOvhCredentials(
            $this->jsonRequest(['application_key' => 'ak', 'application_secret' => 'as', '_csrf_token' => $token]),
            []
        );
        $this->controller->generateConsumerKey($this->jsonRequest(['_csrf_token' => $token]), []);

        $response = $this->controller->listLines($this->jsonRequest(['_csrf_token' => $token]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'La Consumer Key doit être validée avant de récupérer les lignes.'],
            json_decode($response->getBody(), true)
        );
    }

    private function controllerWithTransport(\Closure $transport): SosConfigController
    {
        return new SosConfigController(
            $this->twig,
            new ProviderConfigService($this->credentialRepository, $transport),
            $this->settingsService,
            $this->sectionService,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function journalCount(string $eventType): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute([$eventType]);

        return (int) $stmt->fetchColumn();
    }

    public function testUpdateExcludedSectionsPersists(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute(['ROU01', 'ROU01', 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute(['ROU01', $branchId, 'Routiers']);
        $sectionId = (int) $this->pdo->lastInsertId();

        $token = $this->csrfToken();
        $before = $this->settingsService->getExcludedSectionIds();
        $this->assertNotContains($sectionId, $before);
        $response = $this->controller->updateExcludedSections(
            $this->jsonRequest(['section_ids' => [$sectionId], '_csrf_token' => $token]),
            []
        );

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $after = $this->settingsService->getExcludedSectionIds();
        $this->assertContains($sectionId, $after);
        sort($before);
        sort($after);
        $this->assertSame(
            ['before' => $before, 'after' => $after],
            $this->lastJournalContext('excluded_sections_updated')
        );
    }

    public function testTestConnectionFailsWhenNoProviderConfigured(): void
    {
        $token = $this->csrfToken();
        $response = $this->controller->testConnection($this->jsonRequest(['_csrf_token' => $token]), []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    /**
     * RBAC boundary for /config/sos (Configuration menu, role_min
     * superadmin): superadmin -> 200, admin ("Chef d'Unité", the
     * espace_admin ceiling) -> 403.
     */
    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/config/sos', SosConfigController::class, 'index', 'superadmin');

        $configFile = sys_get_temp_dir() . '/test_sos_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, $this->twig, $config);
        $fc->registerController(SosConfigController::class, $this->controller);

        return $fc;
    }

    public function testSuperadminGetsPage(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $response = $this->buildFrontController()->handle(new Request('GET', '/config/sos', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAdminIsDenied(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');

        $response = $this->buildFrontController()->handle(new Request('GET', '/config/sos', [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }
}
