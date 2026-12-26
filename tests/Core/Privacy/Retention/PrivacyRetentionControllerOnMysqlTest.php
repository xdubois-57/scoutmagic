<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Retention;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\PrivacyRetentionController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Retention\FormerMemberRetention;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\UserAccountRepository;
use Core\Scheduler\TaskContext;
use PHPUnit\Framework\Attributes\Group;
use Tests\Core\Http\Controller\PrivacyRetentionControllerRbacTest;
use Tests\Support\Privacy\ModulePrivacyTestCase;
use Tests\TestTwig;

/**
 * The preview page of the retention purge (RGPD IT-04): it shows numbers,
 * never a name, journals that it was shown, and the confirmation stores
 * exactly the duration that was on the screen.
 */
#[Group('database')]
final class PrivacyRetentionControllerOnMysqlTest extends ModulePrivacyTestCase
{
    private SettingService $settings;

    private PrivacyRetentionController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register(FormerMemberRetention::SETTING_KEY, '5', 'number', 'Conservation', 'Années.', null, '^[1-9][0-9]*$');
        $this->settings->register(FormerMemberRetention::CONFIRMED_SETTING_KEY, '', 'text', 'Confirmé', 'Années.', null, '^([1-9][0-9]*)?$', null, false);
        // The page as a superadmin reaches it, under Configuration > RGPD.
        $twig = TestTwig::create();
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('route_breadcrumb', ['label' => 'Effacement des anciens membres', 'parents' => ['Configuration']]);
        $twig->addGlobal('route_breadcrumb_ancestors', [['label' => 'RGPD', 'url' => '/config/rgpd']]);
        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings,
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
        $this->controller = new PrivacyRetentionController($twig, $context, $this->settings);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
    }

    public function testThePreviewShowsNumbersNeverANameAndIsJournaled(): void
    {
        // A member of 2026-2027: past the duration only years from now —
        // the page still renders, with nobody concerned.
        $this->member('DESK-1', 'Dupont', 'Léa');

        $response = $this->controller->index(new Request('GET', PrivacyRetentionController::PATH, [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Confirmer l\'effacement après 5 ans', $response->getBody());
        $this->assertStringNotContainsString('Dupont', $response->getBody());
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_erasure_previewed' AND level = 'info'"));
    }

    /**
     * Issue #2103: the people a module keeps by their activity (a
     * registration request in progress) are said, as a number.
     */
    public function testThePreviewSaysHowManyPeopleAnActivityKeeps(): void
    {
        $preview = [
            'years' => 5, 'cutoff' => '2021-08-31', 'members' => 3, 'accounts' => 1, 'sampled' => 0,
            'rows_to_delete' => 0, 'rows_to_anonymise' => 0, 'rows_kept' => 0, 'to_check_by_hand' => 0,
            'incomplete' => false,
        ];
        $render = fn (int $kept): string => TestTwig::create()->render('config/rgpd_purge.html.twig', [
            'preview' => [...$preview, 'kept_by_activity' => $kept],
            'confirmed_years' => null,
            'is_confirmed' => false,
            'batch' => 50,
        ]);

        $this->assertStringContainsString('<strong>2</strong> ne seront pas effacées pour l\'instant', $render(2));
        $this->assertStringContainsString('demande d\'inscription en cours', $render(2));
        $this->assertStringNotContainsString('ne seront pas effacées', $render(0));
    }

    public function testTheConfirmationStoresTheDurationShownAndRefusesAnother(): void
    {
        $this->controller->confirm($this->form(['years' => '7']), []);
        $this->assertNull((new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());

        $response = $this->controller->confirm($this->form(['years' => '5']), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(5, (new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_retention_confirmed' AND level = 'security'"));
    }

    public function testAConfirmationWithoutAValidTokenStoresNothing(): void
    {
        $this->controller->confirm(new Request('POST', '/config/rgpd/purge/confirm', [], ['years' => '5'], [], []), []);

        $this->assertNull((new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());
    }

    /**
     * PR #1694 review: the confirmation through the real Router, RbacGuard
     * and FrontController, at the role public/index.php registers it at,
     * with a valid token — a superadmin's confirmation is stored; the same
     * form from a « chef d'unité » is refused and stores nothing.
     */
    public function testARoutedConfirmationFromASuperadminIsStored(): void
    {
        $response = $this->routed()->handle($this->form(['years' => '5']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(5, (new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());
    }

    public function testARoutedConfirmationFromAnAdminIsRefusedAndStoresNothing(): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');

        $response = $this->routed()->handle($this->form(['years' => '5']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull((new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());
    }

    private function routed(): FrontController
    {
        $path = '/config/rgpd/purge/confirm';
        $route = PrivacyRetentionControllerRbacTest::registeredRoute('POST', $path);
        $router = new Router();
        $router->addRoute('POST', $path, PrivacyRetentionController::class, $route['action'], $route['role']);
        $configFile = sys_get_temp_dir() . '/test_privacy_retention_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, TestTwig::create(), new AppConfig($configFile));
        $front->registerController(PrivacyRetentionController::class, $this->controller);
        @unlink($configFile);

        return $front;
    }

    /** @param array<string, string> $fields */
    private function form(array $fields): Request
    {
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', '/config/rgpd/purge/confirm', [], $fields + ['_csrf_token' => $token], [], []);
    }
}
