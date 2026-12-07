<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Review;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\PrivacyReviewController;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Privacy\Register\PrivacyRegisterService;
use Core\Privacy\Register\RegisterComplementRepository;
use Core\Privacy\Register\UnitProcessingRepository;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Scheduler\TaskContext;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Http\Controller\PrivacyReviewControllerRbacTest;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * Configuration › RGPD › Revue (chantier RGPD, IT-09) through its
 * controller, on the engine production runs: the page says when the last
 * review was confirmed and by whom, lists the register's changes since
 * (escaped), and the explicit confirmation is kept with its date and its
 * author and journaled with its year only.
 */
#[Group('database')]
final class PrivacyReviewControllerOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    /** A text that names somebody: it must never reach the journal. */
    private const NAMING_TEXT = 'Classeur <b>tenu</b> par Jeanne Dupont';

    private \PDO $pdo;

    private SettingService $settings;

    private PrivacyRegisterService $register;

    private PrivacyReviewController $controller;

    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        PrivacyReviewService::registerSettings($this->settings);
        $this->settings->register(PrivacyPolicyService::IN_FORCE_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $this->settings->register(PrivacyPolicyService::REVIEWED_FACTS_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $accounts = new UserAccountRepository($this->pdo, $encryption);
        $this->accountId = $accounts->create('revue@test.be', true)->id;
        $accounts->updateProfile($this->accountId, 'Akela', 'Loup');
        AuthSession::login($this->accountId, 'revue@test.be', 'superadmin');

        $journal = new JournalService(new JournalRepository($this->pdo));
        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            $journal,
            $this->settings,
            $accounts,
            sys_get_temp_dir(),
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
        $notice = new RgpdContentService($this->createStub(ModuleManager::class), $this->settings, $context->privacy());
        $review = new PrivacyReviewService($this->settings, $accounts);
        $this->register = new PrivacyRegisterService(
            $context->privacy(),
            $notice,
            new RegisterComplementRepository($this->pdo, $encryption),
            new UnitProcessingRepository($this->pdo, $encryption),
            $review
        );
        $policy = new PrivacyPolicyService(
            $this->settings,
            new EditableContentService(new EditableContentRepository($this->pdo)),
            $notice,
            new PrivacyPolicyVersionRepository($this->pdo),
            new PolicyAcknowledgementRepository($this->pdo, $encryption),
            $journal
        );

        $twig = TestTwig::create();
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('current_path', PrivacyReviewController::PATH);
        $twig->addGlobal('route_breadcrumb', ['label' => 'Revue du registre et de la politique RGPD', 'parents' => ['Configuration']]);
        $twig->addGlobal('route_breadcrumb_ancestors', [['label' => 'RGPD', 'url' => '/config/rgpd']]);

        $this->controller = new PrivacyReviewController($twig, $review, $this->register, $policy, $journal);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
    }

    public function testThePageSaysNoReviewYetAndListsTheRegistersChangesEscaped(): void
    {
        $this->register->saveUnitProcessing(
            null,
            ['name' => self::NAMING_TEXT, 'purpose' => 'Camp', 'legal_basis' => 'consent'],
            new \DateTimeImmutable()
        );

        $body = $this->page();

        $this->assertMatchesRegularExpression('#href="/config/rgpd/revue"[^>]*aria-current="page"|aria-current="page"[^>]*href="/config/rgpd/revue"#', $body);
        $this->assertStringContainsString('Aucune revue n\'a encore été confirmée', $body);
        $this->assertStringContainsString('à faire', $body);
        $this->assertStringContainsString('Classeur &lt;b&gt;tenu&lt;/b&gt; par Jeanne Dupont', $body, 'The unit\'s text is escaped.');
        $this->assertStringNotContainsString('<b>tenu</b>', $body);
        $this->assertStringContainsString('la finalité et la base légale', $body);
        $this->assertStringContainsString(
            'Le registre des activités de traitement et la politique RGPD ont été revus et, si nécessaire, mis à jour.',
            $body,
            'The confirmation in the roadmap\'s own words.'
        );
        $this->assertStringContainsString('janvier', $body, 'The month the review is due from.');
    }

    public function testTheConfirmationIsKeptWithItsDateAndAuthorAndJournaledWithItsYearOnly(): void
    {
        $this->register->saveComplement('core/member_records', ['recipients' => self::NAMING_TEXT], new \DateTimeImmutable());

        $response = $this->controller->confirm($this->form(['reviewed' => '1', 'changes_token' => $this->token()]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
        $year = (int) \Core\Config\AppClock::now()->format('Y');
        $lines = $this->pdo->query(
            "SELECT event_type, level, description, context, user_account_id FROM event_log WHERE event_type = 'privacy_review_confirmed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $lines);
        $this->assertSame('info', $lines[0]['level']);
        $this->assertSame($this->accountId, (int) $lines[0]['user_account_id']);
        $this->assertEquals(['year' => $year], json_decode((string) $lines[0]['context'], true));
        $this->assertStringNotContainsString('Jeanne', $lines[0]['description'] . $lines[0]['context']);

        $body = $this->page();
        $this->assertStringContainsString('Revue ' . $year . ' confirmée', $body);
        $this->assertStringContainsString('par Akela Loup', $body);
        $this->assertStringContainsString('À jour', $body);
        $this->assertStringContainsString('Aucun changement de finalité', $body);
    }

    public function testWithoutTheBoxTickedNothingIsRecorded(): void
    {
        $this->controller->confirm($this->form(['changes_token' => $this->token()]), []);

        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        $this->assertNull((new PrivacyReviewService($this->settings))->lastReview());
        $this->assertSame(0, $this->journalLines());
    }

    public function testAConfirmationOfAPageTheRegisterChangedUnderIsRefused(): void
    {
        $shown = $this->token();
        $this->register->saveComplement('core/member_records', ['retention' => 'Dix ans'], new \DateTimeImmutable());

        $this->controller->confirm($this->form(['reviewed' => '1', 'changes_token' => $shown]), []);

        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        $this->assertNull((new PrivacyReviewService($this->settings))->lastReview());
        $this->assertSame(0, $this->journalLines());
    }

    public function testAPageShownBeforeTheSameFieldChangedAgainIsRefused(): void
    {
        $this->register->saveComplement('core/member_records', ['retention' => 'Dix ans'], new \DateTimeImmutable());
        $this->assertSame(1, preg_match('/name="changes_token" value="([0-9a-f]{64})"/', $this->page(), $match));

        $this->register->saveComplement('core/member_records', ['retention' => 'Douze ans'], new \DateTimeImmutable());
        $this->controller->confirm($this->form(['reviewed' => '1', 'changes_token' => $match[1]]), []);

        $this->assertSame('warning', FlashMessage::get()['type'] ?? null, 'Same field, same list — a change all the same.');
        $this->assertNull((new PrivacyReviewService($this->settings))->lastReview());
        $this->assertSame(0, $this->journalLines());
    }

    public function testAFormWithoutAValidTokenRecordsNothing(): void
    {
        $this->controller->confirm(
            new Request('POST', '/config/rgpd/revue/confirmer', [], ['reviewed' => '1', 'changes_token' => $this->token()], [], []),
            []
        );

        $this->assertNull((new PrivacyReviewService($this->settings))->lastReview());
    }

    public function testARoutedConfirmationFromAnAdminIsRefusedAndRecordsNothing(): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');
        $path = '/config/rgpd/revue/confirmer';
        $route = PrivacyReviewControllerRbacTest::registeredRoute('POST', $path);
        $router = new Router();
        $router->addRoute('POST', $path, PrivacyReviewController::class, $route['action'], $route['role']);
        $configFile = sys_get_temp_dir() . '/test_privacy_review_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, TestTwig::create(), new AppConfig($configFile));
        $front->registerController(PrivacyReviewController::class, $this->controller);
        @unlink($configFile);

        $response = $front->handle($this->form(['reviewed' => '1', 'changes_token' => $this->token()]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull((new PrivacyReviewService($this->settings))->lastReview());
    }

    private function page(): string
    {
        $response = $this->controller->index(new Request('GET', PrivacyReviewController::PATH, [], [], [], []), []);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    private function token(): string
    {
        return (new PrivacyReviewService($this->settings))->changesToken();
    }

    private function journalLines(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'privacy_review_confirmed'")->fetchColumn();
    }

    /** @param array<string, string> $fields */
    private function form(array $fields): Request
    {
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', '/config/rgpd/revue/confirmer', [], $fields + ['_csrf_token' => $token], [], []);
    }
}
