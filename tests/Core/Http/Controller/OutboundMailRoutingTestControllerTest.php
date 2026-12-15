<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\OutboundMailRoutingTestController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailPurpose;
use Core\Mail\MailTransportInterface;
use Core\Mail\Transport\DomainPreferences;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailboxProviderRepository;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Mail\Transport\MailTransportChain;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\RoutingDiagnostic;
use Core\Mail\Transport\SendCounterRepository;
use Core\Mail\Transport\TransportConfigurator;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RbacGuard;
use Core\Security\Role;
use Core\View\TwigFactory;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * POST /config/courrier-sortant/acheminement/tester — « Tester une
 * adresse » (issue #1831).
 *
 * The floor first, read out of `public/index.php` and fed to the real
 * `RbacGuard`, as for every other route of the section: superadmin only.
 * Then the CSRF wall, the refusals of what cannot be a recipient, and the
 * promise the screen makes in so many words — « Rien n'est envoyé ni
 * enregistré »: no journal line, no session entry, no MX-cache row.
 */
#[Group('database')]
class OutboundMailRoutingTestControllerTest extends TestCase
{
    private const ROUTE = '/config/courrier-sortant/acheminement/tester';

    private \PDO $pdo;
    private OutboundMailRoutingTestController $controller;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settings = new SettingService(new SettingRepository($this->pdo));
        $providers = new MailProviderRepository($this->pdo);
        $chains = new LaneChainRepository($this->pdo);
        $counters = new SendCounterRepository($this->pdo);

        $secrets = [];
        $relays = [];
        foreach (['Brevo', 'Mailjet'] as $name) {
            $id = $providers->create($name, null, 50, 10);
            $prefix = ProviderConnections::prefixFor($id);
            $secrets[$prefix . '_host'] = 'smtp.' . strtolower($name) . '.test';
            $secrets[$prefix . '_port'] = '587';
            $secrets[$prefix . '_user'] = 'unite@exemple.test';
            $secrets[$prefix . '_password'] = 'secret';
            $relays[$name] = $id;
        }
        foreach (MailLane::ordered() as $lane) {
            $chains->append($lane, $relays['Brevo'], true);
            $chains->append($lane, $relays['Mailjet'], true);
        }

        $rules = new MailRoutingRuleRepository($this->pdo, $encryption);
        $rules->createManual(
            MailRoutingTarget::family(MailFamily::Microsoft),
            ['transactional' => $relays['Mailjet']],
            1,
            new \DateTimeImmutable()
        );

        $connections = new ProviderConnections($secrets);
        $directory = new MailProviderDirectory($providers, $connections, $settings);
        $preferences = new DomainPreferences($rules, new MailboxProviderRepository($this->pdo, $encryption));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $delivery = new class implements MailTransportInterface {
            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                throw new \LogicException('A diagnosis never sends anything.');
            }
        };

        $twig = TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates');
        $this->controller = new OutboundMailRoutingTestController(
            $twig,
            new RoutingDiagnostic(
                $preferences,
                new MailTransportChain(
                    $directory,
                    $chains,
                    $counters,
                    new TransportConfigurator($connections),
                    $delivery,
                    $journal,
                    null,
                    null,
                    $preferences
                ),
                $directory,
                $journal
            )
        );

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    // ── the RBAC floor ────────────────────────────────────────────────

    public function testTheRouteIsRegisteredWithRoleMinSuperadmin(): void
    {
        $this->assertSame('superadmin', self::registeredRoleMin());
    }

    public function testSuperadminIsAllowedThrough(): void
    {
        $this->assertNull((new RbacGuard())->enforce(Role::fromString(self::registeredRoleMin())));
    }

    public function testAdminIsRefused(): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');

        $response = (new RbacGuard())->enforce(Role::fromString(self::registeredRoleMin()));

        $this->assertNotNull($response, 'A « chef d\'unité » must not reach the routing diagnosis.');
        $this->assertSame(403, $response->getStatusCode());
    }

    // ── the CSRF wall ─────────────────────────────────────────────────

    public function testAStaleTokenIsRefused(): void
    {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'périmé';

        $response = $this->controller->diagnose(
            $this->request('{"address":"prenom@hotmail.be","_csrf_token":"périmé"}'),
            []
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('hotmail', (string) $response->getBody());
    }

    public function testNoTokenAtAllIsRefusedBeforeTheBodyIsJudged(): void
    {
        $response = $this->controller->diagnose($this->request('pas du JSON'), []);

        $this->assertSame(403, $response->getStatusCode());
    }

    // ── what is refused ───────────────────────────────────────────────

    public function testABodyThatIsNotJsonIsABadRequest(): void
    {
        $this->assertSame(400, $this->controller->diagnose($this->request('pas du JSON', withToken: true), [])
            ->getStatusCode());
    }

    public function testSomethingThatIsNotARecipientIsRefusedInWords(): void
    {
        foreach (['', 'localhost', 'prenom@', ['liste'], 42] as $address) {
            $response = $this->controller->diagnose($this->jsonRequest(['address' => $address]), []);
            $data = json_decode((string) $response->getBody(), true);

            $this->assertSame(422, $response->getStatusCode(), (string) json_encode($address));
            $this->assertSame('Saisissez une adresse e-mail ou un domaine.', $data['error']);
        }
    }

    // ── the diagnosis ─────────────────────────────────────────────────

    public function testTheDiagnosisComesBackLaneByLaneAndIsNotCached(): void
    {
        $response = $this->controller->diagnose($this->jsonRequest(['address' => 'Prenom@Hotmail.be']), []);
        $data = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertTrue($data['success']);
        $this->assertSame('hotmail.be', $data['domain']);
        $this->assertSame('Microsoft', $data['family']);
        $this->assertSame('domaine public connu', $data['origin']);

        $lanes = array_column($data['lanes'], null, 'key');
        $this->assertSame('Exception manuelle : famille Microsoft — ordre habituel', $lanes['authentication']['rule']);
        $this->assertSame(['Brevo', 'Mailjet'], $lanes['authentication']['order']);
        $this->assertSame('Exception manuelle : famille Microsoft', $lanes['transactional']['rule']);
        $this->assertSame(['Mailjet', 'Brevo'], $lanes['transactional']['order']);
        $this->assertSame('Transactionnel', $lanes['transactional']['label']);
    }

    /**
     * « Rien n'est envoyé ni enregistré », checked where it would show: the
     * journal, the session, and the MX cache a real send would have noted
     * the domain in. The local part never even leaves the request.
     */
    public function testNothingAboutTheAddressIsKeptAnywhere(): void
    {
        $response = $this->controller->diagnose(
            $this->jsonRequest(['address' => 'jean.dupont@dupont-famille-exemple.be']),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('jean.dupont', (string) $response->getBody());
        $journal = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString('dupont', (string) json_encode($journal));
        $this->assertStringNotContainsString('dupont', (string) json_encode($_SESSION));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_domain_providers')->fetchColumn());
    }

    // ── the card ──────────────────────────────────────────────────────

    public function testTheCardIsOnTheRoutingPageAndCannotLeakTheAddressIntoAUrl(): void
    {
        $templates = dirname(__DIR__, 4) . '/core/View/templates/config/outbound_mail';
        $page = (string) file_get_contents($templates . '/routing.html.twig');
        $this->assertStringContainsString("{% include 'config/outbound_mail/_routing_test.html.twig' %}", $page);
        $this->assertStringContainsString('/assets/js/outbound-mail-routing-test.js', $page);

        $card = TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates')
            ->render('config/outbound_mail/_routing_test.html.twig');

        $this->assertStringContainsString('Tester une adresse', $card);
        $this->assertStringContainsString('Rien n’est envoyé ni enregistré.', $card);
        $this->assertStringContainsString('placeholder="prenom@hotmail.be ou domaine-exemple.be"', $card);
        $this->assertStringContainsString('method="post"', $card, 'A GET would put the address in the URL.');
        $this->assertStringContainsString('action="' . self::ROUTE . '"', $card);
        $this->assertMatchesRegularExpression('/<button[^>]*id="routing-test-submit"[^>]*disabled/', $card);
    }

    // ── helpers ───────────────────────────────────────────────────────

    /**
     * The route table lives in a procedural bootstrap no unit test loads,
     * so it is read at source — as `OutboundMailControllerTest` does.
     */
    private static function registeredRoleMin(): string
    {
        $contents = file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        self::assertNotFalse($contents);

        $matched = preg_match(
            '/addRoute\s*\(\s*[\'"]POST[\'"]\s*,\s*[\'"]' . preg_quote(self::ROUTE, '/') . '[\'"]\s*,'
                . '[^;]*?OutboundMailRoutingTestController::class\s*,\s*[\'"]diagnose[\'"]\s*,\s*[\'"]([a-z_]+)[\'"]/',
            $contents,
            $m
        );

        self::assertSame(1, $matched, 'No addRoute registration found for POST ' . self::ROUTE);

        return $m[1];
    }

    /** @param array<string, mixed> $body */
    private function jsonRequest(array $body): Request
    {
        return $this->request((string) json_encode($body), withToken: true);
    }

    /**
     * `getRawBody()` reads `php://input`, which no unit test can write, so
     * it is overridden — the one thing this double does.
     */
    private function request(string $raw, bool $withToken = false): Request
    {
        if ($withToken) {
            $token = CsrfGuard::generateToken();
            $_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = (string) json_encode($decoded + ['_csrf_token' => $token]);
            }
        }

        return new class ('POST', self::ROUTE, [], [], [], [], $raw) extends Request {
            /**
             * @param array<string, mixed> $query
             * @param array<string, mixed> $body
             * @param array<string, mixed> $cookies
             * @param array<string, mixed> $server
             */
            public function __construct(
                string $method,
                string $path,
                array $query,
                array $body,
                array $cookies,
                array $server,
                private string $raw
            ) {
                parent::__construct($method, $path, $query, $body, $cookies, $server);
            }

            public function getRawBody(): string
            {
                return $this->raw;
            }
        };
    }
}
