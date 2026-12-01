<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Controller;

use Core\Config\AppConfig;
use Core\File\FileRepository;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\InboundMail\Controller\InboundMailboxController;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\GeneralMailboxService;
use Modules\InboundMail\Service\StoredMessageRemover;
use Modules\InboundMail\Service\InboundMailService;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;
use Tests\TestTwig;

/**
 * Every `/courrier` route — the unit's whole mail, « Supprimer ce message »
 * included (issue #1534) — through the REAL Router/RbacGuard pipeline, at
 * the role_min module.json declares for it: allowed at that floor (the
 * Chef d'Unité's admin), refused one level below (chief) and to a parent.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class InboundMailboxRbacTest extends TestCase
{
    private \PDO $pdo;
    private InboundMessageRepository $messages;
    private InboundMailboxController $controller;
    private int $messageId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->messages = new InboundMessageRepository($this->pdo, $encryption);
        $mailboxes = new InboundMailboxRepository($this->pdo, $encryption);
        $registry = new MessageConsumerRegistry();
        $registry->register(new FakeMessageConsumer('rental'));

        $twig = TestTwig::create(['inbound_mail']);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $this->controller = new InboundMailboxController(
            $twig,
            new GeneralMailboxService(
                $this->messages,
                $mailboxes,
                $registry,
                new StoredMessageRemover($this->messages)
            ),
            new InboundMailService($this->messages, $mailboxes, new FileRepository($this->pdo), $registry),
            $registry,
            new JournalService(new JournalRepository($this->pdo))
        );

        $mailboxId = $mailboxes->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'contact@unite.be',
            'secret',
            [],
            true
        );
        $this->messageId = $this->messages->create(
            mailboxId: $mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 1,
            messageId: 'rbac@example.be',
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'jeanne@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00')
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
     * Every `/courrier` route module.json declares.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function routes(): array
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/inbound_mail/module.json'),
            true
        );

        $cases = [];
        foreach ($manifest['routes'] as $route) {
            if (!str_starts_with($route['path'], '/courrier')) {
                continue;
            }
            $cases[$route['method'] . ' ' . $route['path']] = [
                $route['method'],
                $route['path'],
                $route['action'],
                $route['role_min'],
            ];
        }

        return $cases;
    }

    public function testTheDeletionRouteIsAmongThoseChecked(): void
    {
        $this->assertArrayHasKey('POST /courrier/{id}/suppression', self::routes());
    }

    #[DataProvider('routes')]
    public function testTheDeclaredFloorGetsThrough(string $method, string $path, string $action, string $floor): void
    {
        AuthSession::login(1, 'chef@test.be', $floor);

        $response = $this->frontController($method, $path, $action, $floor)
            ->handle(new Request($method, $this->resolve($path), [], [], [], []));

        $this->assertNotSame(403, $response->getStatusCode(), "{$floor} refused on {$method} {$path}");
    }

    #[DataProvider('routes')]
    public function testOneLevelBelowIsRefused(string $method, string $path, string $action, string $floor): void
    {
        $this->assertSame('admin', $floor, 'every /courrier route is the Chef d\'Unité\'s');

        foreach (['chief', 'identified'] as $role) {
            AuthSession::login(1, $role . '@test.be', $role);

            $response = $this->frontController($method, $path, $action, $floor)
                ->handle(new Request($method, $this->resolve($path), [], [], [], []));

            $this->assertSame(403, $response->getStatusCode(), "{$role} reached {$method} {$path}");
        }

        $this->assertNotNull(
            $this->messages->findAnyForAnalysis($this->messageId),
            'nothing refused deleted the message'
        );
    }

    private function resolve(string $path): string
    {
        return str_replace('{id}', (string) $this->messageId, $path);
    }

    private function frontController(string $method, string $path, string $action, string $floor): FrontController
    {
        $router = new Router();
        $router->addRoute($method, $path, InboundMailboxController::class, $action, $floor);

        $configFile = sys_get_temp_dir() . '/test_inbound_mailbox_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $front = new FrontController($router, TestTwig::create(['inbound_mail']), new AppConfig($configFile));
        $front->registerController(InboundMailboxController::class, $this->controller);

        return $front;
    }
}
