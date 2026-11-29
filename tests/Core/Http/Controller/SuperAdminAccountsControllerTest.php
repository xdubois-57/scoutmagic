<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\SuperAdminAccountsController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RbacGuard;
use Core\Security\Role;
use Core\Security\SuperAdminService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;

/**
 * Configuration > Comptes superadmin.
 *
 * The three refusals are the point of this file, and they are asserted
 * against the controller — not against the JavaScript, which only greys
 * a button out and is not where a refusal can live.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SuperAdminAccountsControllerTest extends TestCase
{
    private \PDO $pdo;
    private UserAccountRepository $userRepo;
    private SuperAdminAccountsController $controller;
    private string $csrfToken;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->userRepo = new UserAccountRepository($this->pdo, $encryption);

        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');

        $this->controller = new SuperAdminAccountsController(
            $twig,
            $this->userRepo,
            new SuperAdminService(
                $this->userRepo,
                $journal = new JournalService(new JournalRepository($this->pdo)),
                new \Core\Signature\PersonalSignatureService(new \Core\Signature\PersonalSignatureRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))), $journal)
            )
        );

        $this->csrfToken = CsrfGuard::generateToken();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    // ---------------------------------------------------------------
    // RBAC boundary
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function superAdminRoutes(): array
    {
        return [
            'the page itself' => ['GET', '/config/superadmins', 'index'],
            'granting the right' => ['POST', '/config/superadmins/add', 'add'],
            'withdrawing the right' => ['POST', '/config/superadmins/revoke', 'revoke'],
        ];
    }

    /**
     * Read out of public/index.php rather than copied here: the route
     * table lives in a procedural bootstrap no unit test loads, so a
     * source-level read is the only way to assert the value the
     * application actually registers (same technique as
     * Tests\Core\Http\Controller\EditableContentRbacTest).
     */
    private static function registeredRoleMin(string $method, string $path, string $action): string
    {
        $contents = file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        self::assertNotFalse($contents);

        $matched = preg_match(
            '/addRoute\s*\(\s*[\'"]' . $method . '[\'"]\s*,\s*[\'"]' . preg_quote($path, '/') . '[\'"]\s*,'
                . '\s*SuperAdminAccountsController::class\s*,\s*[\'"]' . preg_quote($action, '/') . '[\'"]\s*,'
                . '\s*[\'"]([a-z_]+)[\'"]/',
            $contents,
            $m
        );
        self::assertSame(1, $matched, "No addRoute registration found for {$method} {$path}");

        return $m[1];
    }

    #[DataProvider('superAdminRoutes')]
    public function testEveryRouteIsRegisteredAtSuperadmin(string $method, string $path, string $action): void
    {
        $this->assertSame('superadmin', self::registeredRoleMin($method, $path, $action));
    }

    #[DataProvider('superAdminRoutes')]
    public function testASuperAdminReachesIt(string $method, string $path, string $action): void
    {
        AuthSession::login(1, 'admin@test.be', 'superadmin');

        $this->assertNull(
            (new RbacGuard())->enforce(Role::fromString(self::registeredRoleMin($method, $path, $action)))
        );
    }

    /**
     * One level below the floor: a chef d'unité (admin) manages the unit,
     * not the accounts that administer the site.
     */
    #[DataProvider('superAdminRoutes')]
    public function testAnAdminIsRefused(string $method, string $path, string $action): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');

        $response = (new RbacGuard())->enforce(Role::fromString(self::registeredRoleMin($method, $path, $action)));

        $this->assertNotNull($response, "A « chef d'unité » must not reach {$method} {$path}.");
        $this->assertSame(403, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // Adding
    // ---------------------------------------------------------------

    public function testAddingAnUnknownAddressCreatesTheAccount(): void
    {
        $this->loginAsExistingSuperAdmin();

        $this->controller->add($this->postRequest(['email' => 'nouveau@example.com']), []);

        $created = $this->userRepo->findByEmail('nouveau@example.com');
        $this->assertNotNull($created);
        $this->assertTrue($created->isSuperAdmin);
        $this->assertTrue($created->isActive);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
    }

    public function testAddingAnExistingAccountSetsTheFlagWithoutDuplicating(): void
    {
        $this->loginAsExistingSuperAdmin();
        $chief = $this->userRepo->create('chef-unite@example.com', false);

        $this->controller->add($this->postRequest(['email' => 'chef-unite@example.com']), []);

        $this->assertCount(2, $this->userRepo->findAllIds(), 'no second row for the same address');
        $this->assertTrue($this->userRepo->findById($chief->id)?->isSuperAdmin);
    }

    public function testAddingAnAddressThatIsAlreadySuperAdminChangesNothing(): void
    {
        $this->loginAsExistingSuperAdmin();
        $other = $this->userRepo->create('deja@example.com', true);

        $this->controller->add($this->postRequest(['email' => 'DEJA@example.com']), []);

        $this->assertCount(2, $this->userRepo->findAllIds());
        $this->assertTrue($this->userRepo->findById($other->id)?->isSuperAdmin);
        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
    }

    public function testAnInvalidAddressIsRefused(): void
    {
        $this->loginAsExistingSuperAdmin();

        $this->controller->add($this->postRequest(['email' => 'pas-une-adresse']), []);

        $this->assertCount(1, $this->userRepo->findAllIds());
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    // ---------------------------------------------------------------
    // The three refusals — server-side
    // ---------------------------------------------------------------

    public function testTheLastSuperAdminCannotBeRevoked(): void
    {
        // The only super admin, and someone else is doing the revoking,
        // so it is the "last one" rule that has to catch this and not the
        // "not yourself" one.
        $alone = $this->userRepo->create('seul@example.com', true);
        AuthSession::login(999, 'quelquun@example.com', 'superadmin');

        $this->controller->revoke($this->postRequest(['user_account_id' => (string) $alone->id]), []);

        $this->assertTrue($this->userRepo->findById($alone->id)?->isSuperAdmin, 'still a super admin');
        $flash = FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('dernier', (string) ($flash['message'] ?? ''));
        $this->assertRefusalJournaled('last_super_admin');
    }

    /**
     * Counted on the accounts that can actually log in: a deactivated
     * super admin is refused by every login path, so leaving only one
     * behind would lock the unit out of its own configuration.
     */
    public function testADeactivatedSuperAdminDoesNotCountAsTheOneThatRemains(): void
    {
        $active = $this->userRepo->create('actif@example.com', true);
        $dormant = $this->userRepo->create('dormant@example.com', true);
        $this->userRepo->deactivate($dormant->id);
        AuthSession::login(999, 'quelquun@example.com', 'superadmin');

        $this->controller->revoke($this->postRequest(['user_account_id' => (string) $active->id]), []);

        $this->assertTrue($this->userRepo->findById($active->id)?->isSuperAdmin);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    /**
     * Compared on the session's account id, never on the address: an
     * address can be re-typed or re-cased, and the identity of the person
     * clicking is the session's.
     */
    public function testYouCannotRevokeYourself(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        $this->userRepo->create('autre@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');

        $this->controller->revoke($this->postRequest(['user_account_id' => (string) $me->id]), []);

        $this->assertTrue($this->userRepo->findById($me->id)?->isSuperAdmin, 'still a super admin');
        $flash = FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('propre', (string) ($flash['message'] ?? ''));
        $this->assertRefusalJournaled('self');
    }

    public function testRevokingSomebodyElseWorksAndKeepsTheRow(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        $other = $this->userRepo->create('autre@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');

        $this->controller->revoke($this->postRequest(['user_account_id' => (string) $other->id]), []);

        $reloaded = $this->userRepo->findById($other->id);
        $this->assertNotNull($reloaded, 'the row is never deleted');
        $this->assertFalse($reloaded->isSuperAdmin);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
    }

    // ---------------------------------------------------------------
    // CSRF
    // ---------------------------------------------------------------

    public function testAToggleWithoutACsrfTokenChangesNothing(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        $other = $this->userRepo->create('autre@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');

        $response = $this->controller->toggleActive(
            $this->jsonRequest(['user_account_id' => $other->id, 'is_active' => false]),
            []
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertTrue($this->userRepo->findById($other->id)?->isActive);
    }

    // ---------------------------------------------------------------
    // The actif/inactif switch — same two refusals, same server
    // ---------------------------------------------------------------

    public function testTheSwitchDeactivatesAndReactivates(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        $other = $this->userRepo->create('autre@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');

        $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $other->id, 'is_active' => false, '_csrf_token' => $this->csrfToken,
        ]), []);
        $this->assertFalse($this->userRepo->findById($other->id)?->isActive);

        $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $other->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
        ]), []);
        $this->assertTrue($this->userRepo->findById($other->id)?->isActive);
    }

    public function testYouCannotDeactivateYourself(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        $this->userRepo->create('autre@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');

        $response = $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $me->id, 'is_active' => false, '_csrf_token' => $this->csrfToken,
        ]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertTrue($this->userRepo->findById($me->id)?->isActive, 'still active');
        $this->assertRefusalJournaled('self', 'super_admin_deactivate_refused');
    }

    public function testTheLastUsableSuperAdminCannotBeDeactivated(): void
    {
        $alone = $this->userRepo->create('seul@example.com', true);
        AuthSession::login(999, 'quelquun@example.com', 'superadmin');

        $response = $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $alone->id, 'is_active' => false, '_csrf_token' => $this->csrfToken,
        ]), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertTrue($this->userRepo->findById($alone->id)?->isActive);
        $this->assertRefusalJournaled('last_super_admin', 'super_admin_deactivate_refused');
    }

    /**
     * Reactivation can lock nobody out, so it is allowed even when the
     * account is the only super admin there is — otherwise a site whose
     * single administrator got deactivated could never be recovered from
     * this page.
     */
    public function testTheOnlySuperAdminCanStillBeReactivated(): void
    {
        $alone = $this->userRepo->create('seul@example.com', true);
        $this->userRepo->deactivate($alone->id);
        AuthSession::login(999, 'quelquun@example.com', 'superadmin');

        $response = $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $alone->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
        ]), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->userRepo->findById($alone->id)?->isActive);
    }

    public function testARevokeWithoutACsrfTokenChangesNothing(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        $other = $this->userRepo->create('autre@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');

        $this->controller->revoke(
            new Request('POST', '/config/superadmins/revoke', [], ['user_account_id' => (string) $other->id], [], []),
            []
        );

        $this->assertTrue($this->userRepo->findById($other->id)?->isSuperAdmin);
    }

    // ---------------------------------------------------------------
    // Issue #1531: a recent login, and every other super admin told
    // ---------------------------------------------------------------

    /** @var list<array{to: string, html: string}> */
    private array $alertsSent = [];

    private function controllerWithAlerts(?\Core\Security\SuperAdminMailer $mailer = null): SuperAdminAccountsController
    {
        $this->alertsSent = [];
        $mailService = $this->createStub(\Core\Mail\MailService::class);
        $mailService->method('send')->willReturnCallback(
            function (string $to, string $subject, string $bodyHtml): void {
                $this->alertsSent[] = ['to' => $to, 'html' => $bodyHtml];
            }
        );
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $service = new SuperAdminService(
            $this->userRepo,
            $journal,
            new \Core\Signature\PersonalSignatureService(
                new \Core\Signature\PersonalSignatureRepository($this->pdo, $encryption),
                $journal
            ),
            $mailer
        );
        $service->setSecurityAlerts(new \Core\Security\AccountSecurityAlertService(
            $this->userRepo,
            $mailService,
            \Tests\Core\Mail\Template\EmailTemplateRendererFactory::overTestDatabase(
                $this->pdo,
                \Tests\TestTwig::create()
            ),
            'Unité Test',
            'https://unite.example',
            $journal
        ), new \Core\Security\SecurityAlertSlotRepository($this->pdo));
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');

        return new SuperAdminAccountsController($twig, $this->userRepo, $service);
    }

    private function makeLastLoginStale(): void
    {
        $_SESSION['_auth']['authenticated_at'] = time() - \Core\Security\RecentAuthentication::WINDOW_SECONDS - 1;
    }

    public function testGrantingFromAnOldLoginAsksToConfirmFirstAndChangesNothing(): void
    {
        $this->loginAsExistingSuperAdmin();
        $this->makeLastLoginStale();

        $response = $this->controller->add($this->postRequest(['email' => 'nouveau@example.com']), []);

        $location = $response->getHeaders()['Location'] ?? '';
        $this->assertStringStartsWith('/login?', $location);
        $this->assertStringContainsString('reauth=1', $location);
        $this->assertStringContainsString(rawurlencode('/config/superadmins'), $location);
        $this->assertNull($this->userRepo->findByEmail('nouveau@example.com'));
    }

    public function testWithdrawingFromAnOldLoginAsksToConfirmFirstAndChangesNothing(): void
    {
        $this->loginAsExistingSuperAdmin();
        $other = $this->userRepo->create('autre@example.com', true);
        $this->makeLastLoginStale();

        $response = $this->controller->revoke($this->postRequest(['user_account_id' => (string) $other->id]), []);

        $this->assertStringContainsString('reauth=1', $response->getHeaders()['Location'] ?? '');
        $this->assertTrue($this->userRepo->findById($other->id)?->isSuperAdmin);
    }

    public function testReactivatingFromAnOldLoginIsRefusedButDeactivatingIsNot(): void
    {
        $this->loginAsExistingSuperAdmin();
        $other = $this->userRepo->create('autre@example.com', true);
        $this->makeLastLoginStale();

        $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $other->id, 'is_active' => false, '_csrf_token' => $this->csrfToken,
        ]), []);
        $this->assertFalse($this->userRepo->findById($other->id)?->isActive, 'taking access away is not gated');

        $response = $this->controller->toggleActive($this->jsonRequest([
            'user_account_id' => $other->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
        ]), []);
        $this->assertSame(403, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertStringContainsString('reauth=1', (string) ($body['reauth_url'] ?? ''));
        $this->assertFalse($this->userRepo->findById($other->id)?->isActive);
    }

    /**
     * Every active super admin hears of a new one — the one who granted
     * it included — and the journal line stays at `security`.
     */
    public function testGrantingAlertsEveryExistingSuperAdmin(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $this->userRepo->create('collegue@example.com', true);
        $asleep = $this->userRepo->create('endormi@example.com', true);
        $this->userRepo->deactivate($asleep->id);

        $controller->add($this->postRequest(['email' => 'nouveau@example.com']), []);

        $recipients = array_column($this->alertsSent, 'to');
        sort($recipients);
        $this->assertSame(['collegue@example.com', 'moi@example.com'], $recipients);
        $body = html_entity_decode($this->alertsSent[0]['html'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('Le droit superadmin a été accordé à un compte', $body);
        $this->assertStringContainsString('nouveau@example.com', $body);
        $level = $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'super_admin_granted'")
            ->fetchColumn();
        $this->assertSame('security', $level);
    }

    public function testWithdrawingAlertsTheOtherSuperAdmins(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $other = $this->userRepo->create('autre@example.com', true);
        $this->userRepo->create('collegue@example.com', true);

        $controller->revoke($this->postRequest(['user_account_id' => (string) $other->id]), []);

        $recipients = array_column($this->alertsSent, 'to');
        sort($recipients);
        $this->assertSame(['collegue@example.com', 'moi@example.com'], $recipients);
        $this->assertFalse($this->userRepo->findById($other->id)?->isSuperAdmin);
    }

    /**
     * The e-mail to the account concerned failing — a template that does
     * not render, an address the transport refuses — must not keep the
     * others uninformed: the change is made, and a retry would only meet
     * « déjà superadmin ».
     */
    public function testAFailingMailToTheAccountConcernedStillAlertsTheOthers(): void
    {
        $mailer = $this->createStub(\Core\Security\SuperAdminMailer::class);
        $mailer->method('sendGranted')->willThrowException(new \RuntimeException('template broken'));
        $mailer->method('sendRevoked')->willThrowException(new \RuntimeException('template broken'));
        $controller = $this->controllerWithAlerts($mailer);
        $this->loginAsExistingSuperAdmin();
        $this->userRepo->create('collegue@example.com', true);

        $controller->add($this->postRequest(['email' => 'nouveau@example.com']), []);
        $added = $this->userRepo->findByEmail('nouveau@example.com');
        $this->assertTrue($added?->isSuperAdmin);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
        $recipients = array_column($this->alertsSent, 'to');
        sort($recipients);
        $this->assertSame(['collegue@example.com', 'moi@example.com'], $recipients);

        $this->alertsSent = [];
        $controller->revoke($this->postRequest(['user_account_id' => (string) $added->id]), []);
        $this->assertCount(2, $this->alertsSent);

        $rows = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'super_admin_mail_failed' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        $this->assertSame('warning', $rows[0]['level']);
        $context = json_decode((string) $rows[0]['context'], true);
        $this->assertSame('super_admin_granted', $context['change']);
        $this->assertStringNotContainsString('@', (string) $rows[0]['context']);
    }

    /**
     * Reactivating a dormant super admin restores the access a grant
     * gives: every other active super admin is told, the one who acted
     * included, and the journal line stays at `security`.
     */
    public function testReactivatingAlertsTheOtherSuperAdmins(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $this->userRepo->create('collegue@example.com', true);
        $dormant = $this->userRepo->create('endormi@example.com', true);
        $this->userRepo->deactivate($dormant->id);

        $controller->toggleActive($this->jsonRequest([
            'user_account_id' => $dormant->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
        ]), []);

        $this->assertTrue($this->userRepo->findById($dormant->id)?->isActive);
        $recipients = array_column($this->alertsSent, 'to');
        sort($recipients);
        $this->assertSame(['collegue@example.com', 'moi@example.com'], $recipients);
        $body = html_entity_decode($this->alertsSent[0]['html'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('Un compte superadmin désactivé a été réactivé', $body);
        $this->assertStringContainsString('endormi@example.com', $body);
        $level = $this->pdo->query("SELECT level FROM event_log WHERE event_type = 'super_admin_reactivated'")
            ->fetchColumn();
        $this->assertSame('security', $level);
    }

    /**
     * Deactivating is ungated and tells nobody else: a deactivate,
     * reactivate loop is announced REACTIVATION_ALERTS_PER_WINDOW times a
     * day at most; every reactivation still happens and is journaled.
     */
    public function testADeactivateReactivateLoopIsAnnouncedAtMostTheBudget(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $dormant = $this->userRepo->create('endormi@example.com', true);
        $limit = SuperAdminService::REACTIVATION_ALERTS_PER_WINDOW;

        for ($i = 0; $i <= $limit; $i++) {
            $this->userRepo->deactivate($dormant->id);
            $controller->toggleActive($this->jsonRequest([
                'user_account_id' => $dormant->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
            ]), []);
            $this->assertTrue($this->userRepo->findById($dormant->id)?->isActive);
        }

        $this->assertCount($limit, $this->alertsSent, 'one super admin to tell, told at most the budget');
        $reactivated = $this->pdo
            ->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'super_admin_reactivated'")
            ->fetchColumn();
        $this->assertSame($limit + 1, (int) $reactivated);
        $suppressed = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'super_admin_alert_suppressed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $suppressed);
        $this->assertSame('warning', $suppressed[0]['level']);
        $this->assertSame(
            ['user_account_id' => $dormant->id, 'limit' => $limit, 'window_hours' => 24],
            json_decode((string) $suppressed[0]['context'], true)
        );
    }

    /**
     * The slot store failing fails OPEN: the others are still told, and the
     * missing cap is journaled.
     */
    public function testABrokenSlotStoreStillAlertsTheOthersAndSaysSo(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $dormant = $this->userRepo->create('endormi@example.com', true);
        $this->userRepo->deactivate($dormant->id);
        $this->pdo->exec('DROP TABLE security_alert_slots');

        $controller->toggleActive($this->jsonRequest([
            'user_account_id' => $dormant->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
        ]), []);

        $this->assertSame(['moi@example.com'], array_column($this->alertsSent, 'to'));
        $row = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'security_alert_slot_failed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame('super_admin_reactivated', $context['kind']);
        $this->assertSame($dormant->id, $context['user_account_id']);
    }

    /**
     * A reactivation whose alerts reached nobody — no other active super
     * admin — gives its slot back: it never spends the budget.
     */
    public function testAReactivationThatReachedNobodyDoesNotSpendTheBudget(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $me = $this->userRepo->findByEmail('moi@example.com');
        $this->assertNotNull($me);
        $dormant = $this->userRepo->create('endormi@example.com', true);
        $this->userRepo->deactivate($dormant->id);
        $this->userRepo->deactivate($me->id);

        $controller->toggleActive($this->jsonRequest([
            'user_account_id' => $dormant->id, 'is_active' => true, '_csrf_token' => $this->csrfToken,
        ]), []);

        $this->assertSame([], $this->alertsSent);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM security_alert_slots')->fetchColumn());
    }

    public function testAnAddressAlreadySuperAdminAlertsNobody(): void
    {
        $controller = $this->controllerWithAlerts();
        $this->loginAsExistingSuperAdmin();
        $this->userRepo->create('deja@example.com', true);

        $controller->add($this->postRequest(['email' => 'deja@example.com']), []);

        $this->assertSame([], $this->alertsSent);
    }

    // ---------------------------------------------------------------

    private function loginAsExistingSuperAdmin(): void
    {
        $me = $this->userRepo->create('moi@example.com', true);
        AuthSession::login($me->id, $me->email, 'superadmin');
    }

    /**
     * @param array<string, string> $body
     */
    private function postRequest(array $body): Request
    {
        return new Request(
            'POST',
            '/config/superadmins',
            [],
            $body + ['_csrf_token' => $this->csrfToken],
            [],
            []
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonRequest(array $body): Request
    {
        $request = new RequestWithInput('POST', '/config/superadmins/toggle-active', [], [], [], [], json_encode($body));

        return $request;
    }

    private function assertRefusalJournaled(string $reason, string $type = 'super_admin_revoke_refused'): void
    {
        $stmt = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = '{$type}' ORDER BY id DESC LIMIT 1"
        );
        $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;

        $this->assertIsArray($row, 'a refused attempt is journaled');
        $this->assertSame('security', $row['level']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame($reason, $context['reason'] ?? null);
        $this->assertStringNotContainsString('@', (string) $row['context'], 'never the address');
    }
}
