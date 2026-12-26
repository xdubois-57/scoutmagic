<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Http\Controller\FirewallController;
use Core\Http\Controller\FirewallSecondOpinionController;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\Firewall\Firewall;
use Core\Security\Firewall\FirewallAllowlist;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallModeSwitch;
use Core\Security\Firewall\FirewallOverview;
use Core\Security\Firewall\SourceLedger;
use PHPUnit\Framework\TestCase;
use Tests\Core\Security\Firewall\FirewallHarness;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;
use Twig\Environment;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * The Pare-feu page and its buttons (#2108) over the real firewall, through
 * the router and at the floor public/index.php declares. No request leaves
 * the machine: FirewallHarness::$http answers.
 */
abstract class FirewallPageTestCase extends TestCase
{
    protected const PAGE = '/config/maintenance/pare-feu';
    protected const OPINION = self::PAGE . '/second-avis';
    protected const TOKEN = 'known-token';

    protected FirewallHarness $harness;
    private mixed $remoteAddress;

    protected function setUp(): void
    {
        $this->remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $this->harness = new FirewallHarness(DatabaseTestHelper::createTestDatabase());
        $this->signIn('superadmin');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if ($this->remoteAddress === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->remoteAddress;
        }
    }

    protected function signIn(string $role): void
    {
        $_SESSION = [];
        AuthSession::login(1, 'quelquun@example.org', $role);
        $_SESSION['_csrf_token'] = self::TOKEN;
    }

    protected function hash(string $address): string
    {
        return Firewall::sourceHash($this->harness->encryption, $address);
    }

    protected function journal(): JournalRepository
    {
        return new JournalRepository($this->harness->pdo);
    }

    protected function overview(): FirewallOverview
    {
        return new FirewallOverview(
            $this->harness->firewallSettings,
            $this->harness->sources,
            new FirewallCounterRepository($this->harness->pdo),
            $this->journal(),
            $this->harness->encryption
        );
    }

    protected function page(): string
    {
        $response = $this->handle('GET', self::PAGE);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    protected function text(string $html): string
    {
        return (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
    }

    /** @param array<string, mixed> $body */
    protected function post(string $path, array $body): Response
    {
        FlashMessage::get();

        return $this->handle('POST', self::PAGE . $path, $body + ['_csrf_token' => self::TOKEN]);
    }

    /** A fresh one per request: Twig freezes its globals at the first render. */
    private static function twig(): Environment
    {
        $twig = TestTwig::create();
        $globals = [
            'site_name' => 'Unité de test',
            'is_authenticated' => true,
            'current_user_email' => null,
            'current_user_role' => 'superadmin',
            'menus' => null,
            'cookie_consent_given' => true,
            'current_path' => self::PAGE,
        ];
        foreach ($globals as $name => $value) {
            $twig->addGlobal($name, $value);
        }

        return $twig;
    }

    /**
     * Through the router, at the action and the floor public/index.php
     * declares.
     *
     * @param array<string, mixed> $body
     */
    protected function handle(string $method, string $path, array $body = []): Response
    {
        $twig = self::twig();
        $sources = $this->harness->sources;
        $settings = $this->harness->firewallSettings;
        $journal = new JournalService($this->journal());
        $secondOpinion = $this->harness->secondOpinion();
        $ledger = new SourceLedger(
            $sources,
            new FirewallCounterRepository($this->harness->pdo),
            $journal,
            $secondOpinion->secondOpinion()
        );
        $actions = [
            self::PAGE => 'index',
            self::PAGE . '/mode' => 'changeMode',
            self::PAGE . '/lever' => 'lift',
            self::PAGE . '/adresses/ajouter' => 'allow',
            self::PAGE . '/adresses/retirer' => 'disallow',
        ];
        $opinionActions = [
            self::OPINION . '/crowdsec' => 'saveCrowdSec',
            self::OPINION . '/crowdsec/tester' => 'testCrowdSec',
            self::OPINION . '/crowdsec/retirer' => 'removeCrowdSec',
            self::OPINION . '/service' => 'chooseService',
            self::OPINION . '/cle' => 'saveKey',
            self::OPINION . '/cle/tester' => 'testKey',
            self::OPINION . '/cle/retirer' => 'removeKey',
            self::OPINION . '/seuil' => 'changeThreshold',
        ];
        $router = new Router();
        $found = 0;
        foreach (\authzCoreRoutes() as $route) {
            $action = $actions[$route['path']] ?? $opinionActions[$route['path']] ?? null;
            if ($action !== null) {
                $found++;
                $router->addRoute(
                    $route['method'],
                    $route['path'],
                    isset($actions[$route['path']])
                        ? FirewallController::class
                        : FirewallSecondOpinionController::class,
                    $action,
                    $route['role_min']
                );
            }
        }
        $this->assertSame(count($actions) + count($opinionActions), $found);

        $configFile = (string) tempnam(sys_get_temp_dir(), 'firewall_config_');
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, $twig, new AppConfig($configFile));
        unlink($configFile);
        $front->registerController(FirewallController::class, new FirewallController(
            $twig,
            $this->harness->settings,
            $settings,
            new FirewallModeSwitch($settings, $sources),
            $this->overview(),
            new FirewallAllowlist($settings, $this->overview(), $ledger),
            $ledger,
            $journal,
            $secondOpinion->panel()
        ));
        $front->registerController(FirewallSecondOpinionController::class, new FirewallSecondOpinionController(
            $twig,
            $secondOpinion->administration()
        ));

        return $front->handle(new Request($method, $path, [], $body, [], ['SERVER_ADDR' => '192.0.2.1']));
    }
}
