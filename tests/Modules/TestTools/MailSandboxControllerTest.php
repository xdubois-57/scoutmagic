<?php

declare(strict_types=1);

namespace Tests\Modules\TestTools;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\View\TwigFactory;
use Modules\TestTools\Controller\MailSandboxController;
use Modules\TestTools\Controller\TestToolsController;
use Modules\TestTools\Telephony\SimulatedTelephony;
use Modules\TestTools\Repository\CapturedEmailRepository;
use Modules\TestTools\Repository\AllowedRecipientRepository;
use Modules\TestTools\Service\MailSandboxService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;

/**
 * Every route of the toolbox through the REAL Router/RbacGuard pipeline:
 * allowed at `superadmin`, denied one level below.
 */
#[Group('database')]
class MailSandboxControllerTest extends TestCase
{
    private \PDO $pdo;
    private Environment $twig;
    private MailSandboxService $sandboxService;
    private CapturedEmailRepository $repository;
    private string $tempDir;
    private SimulatedTelephony $simulatedTelephony;

    protected function setUp(): void
    {
        TestToolsTestHelper::ensureAutoloadable();

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        TestToolsTestHelper::createTables($this->pdo);

        $encryption = TestToolsTestHelper::encryption();
        $this->repository = new CapturedEmailRepository($this->pdo, $encryption);

        $this->tempDir = sys_get_temp_dir() . '/test_tools_ctrl_' . uniqid();
        mkdir($this->tempDir, 0700, true);

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register(
            MailSandboxService::SETTING_ARMED,
            '0',
            'boolean',
            'Capture des e-mails sortants',
            'Réglage de test.',
            MailSandboxService::MODULE_ID,
            null,
            null,
            false
        );

        foreach ([SimulatedTelephony::SETTING_ARMED => 'boolean', SimulatedTelephony::SETTING_FORWARDING => 'text'] as $key => $type) {
            $settingService->register(
                $key,
                $type === 'boolean' ? '0' : '',
                $type,
                'Téléphonie simulée',
                'Réglage de test.',
                MailSandboxService::MODULE_ID,
                null,
                null,
                false
            );
        }
        $this->simulatedTelephony = new SimulatedTelephony(
            $settingService,
            new JournalService(new JournalRepository($this->pdo))
        );

        $settingService->register(
            MailSandboxService::SETTING_DELIVER_MAGIC_LINKS,
            '0',
            'boolean',
            'Laisser partir les liens de connexion',
            'Réglage de test.',
            MailSandboxService::MODULE_ID,
            null,
            null,
            false
        );

        $this->sandboxService = new MailSandboxService(
            $this->repository,
            $settingService,
            new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, $this->tempDir),
            new JournalService(new JournalRepository($this->pdo)),
            new AllowedRecipientRepository($this->pdo, $encryption)
        );

        $root = dirname(__DIR__, 3);
        $this->twig = TwigFactory::create(
            $root . '/core/View/templates',
            false,
            ['test_tools' => $root . '/modules/test_tools/views']
        );
        $this->twig->addGlobal('site_name', 'Test Unit');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_role', 'superadmin');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('current_path', '/test-tools');
        $this->twig->addGlobal('csp_nonce', 'test-nonce');

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        self::removeDir($this->tempDir);
    }

    private function frontController(string $path, string $controllerClass, string $action, string $method = 'GET'): FrontController
    {
        $router = new Router();
        $router->addRoute($method, $path, $controllerClass, $action, 'superadmin');

        $configFile = $this->tempDir . '/config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));
        $frontController->registerController(
            TestToolsController::class,
            new TestToolsController($this->twig, $this->simulatedTelephony)
        );
        $frontController->registerController(
            MailSandboxController::class,
            new MailSandboxController($this->twig, $this->sandboxService)
        );

        return $frontController;
    }

    public function testSuperadminReachesTheToolboxIndex(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $response = $this->frontController('/test-tools', TestToolsController::class, 'index')
            ->handle(new Request('GET', '/test-tools', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Outils de test', $response->getBody());
    }

    public function testAdminIsRejectedFromTheToolboxIndex(): void
    {
        AuthSession::login(1, 'admin@test.com', 'admin');

        $response = $this->frontController('/test-tools', TestToolsController::class, 'index')
            ->handle(new Request('GET', '/test-tools', [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testSuperadminReachesTheMailSandbox(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $response = $this->frontController('/test-tools/mail-sandbox', MailSandboxController::class, 'index')
            ->handle(new Request('GET', '/test-tools/mail-sandbox', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Bac à sable e-mail', $response->getBody());
    }

    public function testAdminIsRejectedFromTheMailSandbox(): void
    {
        AuthSession::login(1, 'admin@test.com', 'admin');

        $response = $this->frontController('/test-tools/mail-sandbox', MailSandboxController::class, 'index')
            ->handle(new Request('GET', '/test-tools/mail-sandbox', [], [], [], []));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testAdminIsRejectedFromTheCaptureSwitch(): void
    {
        AuthSession::login(1, 'admin@test.com', 'admin');

        $response = $this->frontController(
            '/test-tools/mail-sandbox/capture',
            MailSandboxController::class,
            'toggleCapture',
            'POST'
        )->handle(new Request('POST', '/test-tools/mail-sandbox/capture', [], ['armed' => '1'], [], []));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->sandboxService->armed());
    }

    public function testTheCaptureSwitchRefusesAMissingCsrfToken(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $response = $this->frontController(
            '/test-tools/mail-sandbox/capture',
            MailSandboxController::class,
            'toggleCapture',
            'POST'
        )->handle(new Request('POST', '/test-tools/mail-sandbox/capture', [], ['armed' => '1'], [], []));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
        $this->assertFalse($this->sandboxService->armed());
    }

    public function testArmingAndDisarmingIsJournaledAtSecurityWithNoAddress(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $this->sandboxService->setArmed(true, 1);
        $this->assertTrue($this->sandboxService->armed());

        $this->sandboxService->setArmed(false, 1);
        $this->assertFalse($this->sandboxService->armed());

        $entries = $this->pdo->query('SELECT * FROM event_log ORDER BY id ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $entries);

        foreach ($entries as $entry) {
            $this->assertSame('security', $entry['level']);
            $this->assertSame('test_tools', $entry['category']);
            $this->assertStringNotContainsString('@', (string) $entry['description']);
            $this->assertStringNotContainsString('@', (string) ($entry['context'] ?? ''));
        }

        $this->assertSame('mail_capture_armed', $entries[0]['event_type']);
        $this->assertSame('mail_capture_disarmed', $entries[1]['event_type']);
    }

    /**
     * The exemption is `superadmin`, like every other route of this module
     * — it decides whether a live sign-in link reaches a real inbox.
     */
    public function testAdminIsRejectedFromTheMagicLinkExemption(): void
    {
        AuthSession::login(1, 'admin@test.com', 'admin');

        $response = $this->frontController(
            '/test-tools/mail-sandbox/magic-links',
            MailSandboxController::class,
            'toggleMagicLinks',
            'POST'
        )->handle(new Request(
            'POST',
            '/test-tools/mail-sandbox/magic-links',
            [],
            ['deliver_magic_links' => '1'],
            [],
            []
        ));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->sandboxService->magicLinksDelivered());
    }

    public function testTheMagicLinkExemptionRefusesAMissingCsrfToken(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $response = $this->frontController(
            '/test-tools/mail-sandbox/magic-links',
            MailSandboxController::class,
            'toggleMagicLinks',
            'POST'
        )->handle(new Request(
            'POST',
            '/test-tools/mail-sandbox/magic-links',
            [],
            ['deliver_magic_links' => '1'],
            [],
            []
        ));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertFalse($this->sandboxService->magicLinksDelivered());
    }

    /**
     * An unticked checkbox submits nothing at all, so the absent field has
     * to read as "off" — otherwise the box could be ticked and never
     * unticked again.
     */
    public function testTheMagicLinkExemptionIsSetAndUnsetThroughTheRoute(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $post = function (array $body): int {
            return $this->frontController(
                '/test-tools/mail-sandbox/magic-links',
                MailSandboxController::class,
                'toggleMagicLinks',
                'POST'
            )->handle(new Request(
                'POST',
                '/test-tools/mail-sandbox/magic-links',
                [],
                $body + ['_csrf_token' => CsrfGuard::generateToken()],
                [],
                []
            ))->getStatusCode();
        };

        $this->assertSame(302, $post(['deliver_magic_links' => '1']));
        $this->assertTrue($this->sandboxService->magicLinksDelivered());

        $this->assertSame(302, $post([]));
        $this->assertFalse($this->sandboxService->magicLinksDelivered());
    }

    // ── Destinataires autorisés (issue #1702) ───────────────────────────

    /**
     * @param array<string, mixed> $body
     */
    private function postRecipients(array $body): Response
    {
        return $this->frontController(
            '/test-tools/mail-sandbox/recipients',
            MailSandboxController::class,
            'saveRecipients',
            'POST'
        )->handle(new Request('POST', '/test-tools/mail-sandbox/recipients', [], $body, [], []));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesBelowSuperadmin(): array
    {
        return ['admin' => ['admin'], 'identified' => ['identified']];
    }

    /**
     * Whoever edits this list decides who receives real mail while the
     * capture is armed: superadmin, like every other route of the module.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rolesBelowSuperadmin')]
    public function testTheRecipientListRefusesEveryRoleBelowSuperadmin(string $role): void
    {
        AuthSession::login(1, $role . '@test.com', $role);

        $response = $this->postRecipients([
            'recipients' => ['chef@exemple.be'],
            '_csrf_token' => CsrfGuard::generateToken(),
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->sandboxService->allowedRecipients());
    }

    public function testTheRecipientListRefusesAMissingCsrfToken(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $response = $this->postRecipients(['recipients' => ['chef@exemple.be']]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->sandboxService->allowedRecipients());
    }

    public function testSuperadminSavesTheWholeListAtOnce(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');
        $this->sandboxService->saveAllowedRecipients(['ancien@exemple.be'], 1);

        $response = $this->postRecipients([
            'recipients' => ['', ' Chef@Exemple.be ', 'animateur@exemple.be'],
            '_csrf_token' => CsrfGuard::generateToken(),
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/test-tools/mail-sandbox', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['animateur@exemple.be', 'chef@exemple.be'],
            $this->sandboxService->allowedRecipients()
        );
    }

    /**
     * The address field of the dialog is itself a `recipients[]` field, and
     * a list with every address removed submits nothing else: absent means
     * empty, so the last address can be removed.
     */
    public function testSubmittingNoAddressEmptiesTheList(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');
        $this->sandboxService->saveAllowedRecipients(['chef@exemple.be'], 1);

        $response = $this->postRecipients(['recipients' => [''], '_csrf_token' => CsrfGuard::generateToken()]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->sandboxService->allowedRecipients());
    }

    /**
     * A refused list saves nothing, and comes back with the dialog open on
     * what was submitted and the reason, so one line is fixed instead of
     * the whole list retyped.
     */
    public function testARefusedListIsNotSavedAndReopensTheDialogOnTheDraft(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');
        $this->sandboxService->saveAllowedRecipients(['ancien@exemple.be'], 1);

        $response = $this->postRecipients([
            'recipients' => ['chef@exemple.be', '*@exemple.be'],
            '_csrf_token' => CsrfGuard::generateToken(),
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['ancien@exemple.be'], $this->sandboxService->allowedRecipients());

        $body = $response->getBody();
        $this->assertStringContainsString('data-open-on-load', $body);
        $this->assertStringContainsString('« *@exemple.be » n&#039;est pas une adresse e-mail valide.', $body);
        $this->assertStringContainsString('name="recipients[]" value="chef@exemple.be"', $body);
        $this->assertStringContainsString('name="recipients[]" value="*@exemple.be"', $body);
        // « Annuler » still restores the list that is actually saved.
        $this->assertStringContainsString('data-saved-recipients="[&quot;ancien@exemple.be&quot;]"', $body);
    }

    public function testTheMagicLinkExemptionIsJournaledAtSecurityWithNoAddress(): void
    {
        $this->sandboxService->setMagicLinksDelivered(true, 1);
        $this->sandboxService->setMagicLinksDelivered(false, 1);

        $entries = $this->pdo->query('SELECT * FROM event_log ORDER BY id ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $entries);

        foreach ($entries as $entry) {
            $this->assertSame('security', $entry['level']);
            $this->assertSame('test_tools', $entry['category']);
            $this->assertStringNotContainsString('@', (string) $entry['description']);
        }

        $this->assertSame('mail_capture_magic_links_delivered', $entries[0]['event_type']);
        $this->assertSame('mail_capture_magic_links_captured', $entries[1]['event_type']);
    }

    public function testTheSwitchIsHonouredThroughTheRoute(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');
        $token = CsrfGuard::generateToken();

        $response = $this->frontController(
            '/test-tools/mail-sandbox/capture',
            MailSandboxController::class,
            'toggleCapture',
            'POST'
        )->handle(new Request(
            'POST',
            '/test-tools/mail-sandbox/capture',
            [],
            ['armed' => '1', '_csrf_token' => $token],
            [],
            []
        ));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertTrue($this->sandboxService->armed());
    }

    public function testTheToolboxPageOffersTheSimulatedTelephonySwitch(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $body = $this->frontController('/test-tools', TestToolsController::class, 'index')
            ->handle(new Request('GET', '/test-tools', [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('Téléphonie simulée', $body);
        $this->assertStringContainsString('action="/test-tools/simulated-telephony"', $body);
        $this->assertStringContainsString('Activer la simulation', $body);
    }

    public function testTheSimulatedTelephonySwitchIsSetThroughTheRouteAndJournaled(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');
        $post = fn (string $armed) => $this->frontController(
            '/test-tools/simulated-telephony',
            TestToolsController::class,
            'toggleSimulatedTelephony',
            'POST'
        )->handle(new Request(
            'POST',
            '/test-tools/simulated-telephony',
            [],
            ['armed' => $armed, '_csrf_token' => CsrfGuard::generateToken()],
            [],
            []
        ));

        $this->assertSame(302, $post('1')->getStatusCode());
        $this->assertTrue($this->simulatedTelephony->armed());
        $post('0');
        $this->assertFalse($this->simulatedTelephony->armed());

        $entries = $this->pdo->query(
            "SELECT event_type, level FROM event_log WHERE event_type LIKE 'simulated_telephony_%' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([
            ['event_type' => 'simulated_telephony_armed', 'level' => 'security'],
            ['event_type' => 'simulated_telephony_disarmed', 'level' => 'security'],
        ], $entries);
    }

    public function testAdminIsRejectedFromTheSimulatedTelephonySwitch(): void
    {
        AuthSession::login(1, 'admin@test.com', 'admin');

        $response = $this->frontController(
            '/test-tools/simulated-telephony',
            TestToolsController::class,
            'toggleSimulatedTelephony',
            'POST'
        )->handle(new Request(
            'POST',
            '/test-tools/simulated-telephony',
            [],
            ['armed' => '1', '_csrf_token' => CsrfGuard::generateToken()],
            [],
            []
        ));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->simulatedTelephony->armed());
    }

    public function testTheSimulatedTelephonySwitchRefusesABadToken(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');
        CsrfGuard::generateToken();

        $response = $this->frontController(
            '/test-tools/simulated-telephony',
            TestToolsController::class,
            'toggleSimulatedTelephony',
            'POST'
        )->handle(new Request('POST', '/test-tools/simulated-telephony', [], ['armed' => '1', '_csrf_token' => 'faux'], [], []));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
        $this->assertFalse($this->simulatedTelephony->armed());
    }

    public function testTheListShowsCapturedMessagesNewestFirst(): void
    {
        AuthSession::login(1, 'superadmin@test.com', 'superadmin');

        $this->repository->create(
            new \DateTimeImmutable('2026-01-01 10:00:00'),
            '[25SV] Ancien message',
            'ancien@example.be',
            'noreply@example.be',
            null,
            100,
            false,
            null,
            null,
            null,
            null,
            []
        );
        $this->repository->create(
            new \DateTimeImmutable('2026-02-01 10:00:00'),
            '[25SV] Message récent',
            'recent@example.be',
            'noreply@example.be',
            null,
            120,
            true,
            null,
            null,
            null,
            null,
            []
        );

        $body = $this->frontController('/test-tools/mail-sandbox', MailSandboxController::class, 'index')
            ->handle(new Request('GET', '/test-tools/mail-sandbox', [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('Message récent', $body);
        $this->assertStringContainsString('Ancien message', $body);
        $this->assertLessThan(
            strpos($body, 'Ancien message'),
            strpos($body, 'Message récent'),
            'The newest capture must come first'
        );
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? self::removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
