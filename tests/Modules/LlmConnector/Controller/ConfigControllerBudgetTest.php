<?php

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Controller;

use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\LlmConnector\Controller\ConfigController;
use Modules\LlmConnector\Repository\CallBudgetRepository;
use Modules\LlmConnector\Repository\ProviderModelRepository;
use Modules\LlmConnector\Repository\ProviderRepository;
use Modules\LlmConnector\Service\DailyCallBudget;
use Modules\LlmConnector\Service\OcrModelSelector;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Maintenance\Remote\InMemorySettingService;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * The « Budget IA » card and its two routes (#1835): the card is drawn on
 * the configuration page, the cap is saved on change by a JSON route that
 * answers with the refreshed figures, and a bad value is refused by the
 * server whatever the browser let through.
 */
#[Group('database')]
final class ConfigControllerBudgetTest extends TestCase
{
    private \PDO $pdo;
    private InMemorySettingService $settings;
    private DailyCallBudget $budget;
    private ConfigController $controller;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->pdo->exec('CREATE TABLE llm_providers (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, driver TEXT NOT NULL,
            api_endpoint TEXT NOT NULL, api_key BLOB NOT NULL, model_probe_cache TEXT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->pdo->exec('CREATE TABLE llm_provider_models (
            id INTEGER PRIMARY KEY AUTOINCREMENT, provider_id INTEGER NOT NULL, model_id TEXT NOT NULL,
            display_name TEXT NOT NULL, is_tier_cheap INTEGER NOT NULL DEFAULT 0,
            is_tier_capable INTEGER NOT NULL DEFAULT 0, is_tier_ocr INTEGER NOT NULL DEFAULT 0,
            last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->pdo->exec('CREATE TABLE llm_call_days (
            usage_day TEXT NOT NULL PRIMARY KEY, calls_used INTEGER NOT NULL DEFAULT 0, cap_notified_at TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE llm_call_categories (
            usage_day TEXT NOT NULL, category TEXT NOT NULL, calls INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (usage_day, category)
        )');

        $twig = TestTwig::create(['llm_connector']);
        foreach ([
            'site_name' => 'Test', 'is_authenticated' => true, 'current_user_role' => 'superadmin',
            'config_mode' => true, 'cookie_consent_given' => true, 'menus' => null, 'csp_nonce' => 'test-nonce',
        ] as $key => $value) {
            $twig->addGlobal($key, $value);
        }

        $this->settings = new InMemorySettingService([DailyCallBudget::SETTING_CAP => '3']);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->budget = new DailyCallBudget(new CallBudgetRepository($this->pdo), $this->settings, $journal);
        $this->controller = new ConfigController(
            $twig,
            new ProviderRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            new ProviderModelRepository($this->pdo),
            new OcrModelSelector(),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $journal,
            null,
            $this->budget
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    /** @param array<string, mixed> $data */
    private function post(array $data): array
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $request = $this->createConfiguredStub(Request::class, [
            'getRawBody' => (string) json_encode($data + ['_csrf_token' => $token]),
        ]);

        return json_decode($this->controller->saveBudget($request, [])->getBody(), true);
    }

    public function testThePageDrawsTheCardWithTodaysFiguresAndTheAutosaveSentence(): void
    {
        $this->budget->reserve('cheap');
        $this->budget->reserve('cheap');

        $html = $this->controller->index(new Request('GET', '/config/llm', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Budget IA', $html);
        $this->assertStringContainsString('<strong data-budget-used>2</strong> / <span data-budget-cap>3</span> appels aujourd', $html);
        $this->assertStringContainsString('id="llm-budget-cap"', $html);
        $this->assertStringContainsString('il n\'y a pas de bouton « Enregistrer »', $html);
        $this->assertStringNotContainsString('<button type="submit" class="btn btn-primary text-nowrap">Enregistrer</button>', $html);
        $this->assertStringContainsString('assets/js/llm-budget.js', $html);
    }

    public function testTheCapReachedStateIsExplicitAndHiddenOtherwise(): void
    {
        $page = fn (): string => $this->controller->index(new Request('GET', '/config/llm', [], [], [], []), [])->getBody();

        $this->assertMatchesRegularExpression('/alert alert-warning d-none"[^>]*data-budget-exhausted/', $page());

        foreach (range(1, 3) as $call) {
            $this->budget->reserve();
        }
        $html = (string) preg_replace('/\s+/', ' ', $page());
        $this->assertDoesNotMatchRegularExpression('/alert alert-warning d-none"[^>]*data-budget-exhausted/', $html);
        $this->assertMatchesRegularExpression('/<output class="alert alert-warning d-block"[^>]*data-budget-exhausted/', $html);
        $this->assertStringContainsString('Plafond journalier atteint. Les fonctions IA sont temporairement indisponibles.', $html);
        $this->assertStringContainsString('Les autres fonctions du site restent utilisables. Réactivation automatique demain.', $html);
    }

    public function testSavingTheCapAnswersWithTheRefreshedFiguresAndKeepsTheConsumption(): void
    {
        foreach (range(1, 3) as $call) {
            $this->budget->reserve();
        }

        $answer = $this->post(['cap' => '50']);

        $this->assertTrue($answer['success']);
        $this->assertSame(
            ['used' => 3, 'cap' => 50, 'remaining' => 47, 'exhausted' => false, 'percent' => 6],
            array_intersect_key($answer['budget'], array_flip(['used', 'cap', 'remaining', 'exhausted', 'percent']))
        );
    }

    public function testLoweringTheCapBelowTheCounterShowsTheExhaustedState(): void
    {
        foreach (range(1, 3) as $call) {
            $this->budget->reserve();
        }

        $answer = $this->post(['cap' => '2']);

        $this->assertTrue($answer['success']);
        $this->assertTrue($answer['budget']['exhausted']);
        $this->assertSame(3, $answer['budget']['used']);
        $this->assertSame(100, $answer['budget']['percent']);
    }

    /** @return array<string, array{mixed}> */
    public static function badValues(): array
    {
        return [
            'zero' => ['0'], 'negative' => ['-1'], 'decimal' => ['2.5'], 'empty' => [''],
            'word' => ['illimité'], 'array' => [['1']], 'null' => [null], 'bool' => [true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badValues')]
    public function testTheServerRefusesAnInvalidCapWhateverTheBrowserSent(mixed $value): void
    {
        $answer = $this->post(['cap' => $value]);

        $this->assertFalse($answer['success']);
        $this->assertNotSame('', $answer['error']);
        $this->assertSame('3', $this->settings->values[DailyCallBudget::SETTING_CAP], 'nothing was stored');
    }

    public function testASavedCapIsJournaledWithTheTwoFiguresOnly(): void
    {
        $this->post(['cap' => '7']);

        $row = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'llm_daily_cap_changed'");
        $this->assertNotFalse($row);
        $context = json_decode((string) $row->fetchColumn(), true);
        $this->assertSame(['old_cap' => 3, 'new_cap' => 7], $context);
    }

    /**
     * The cap is stored first: a journal that cannot be written must not make
     * the page say it was refused — the card would then show a value the
     * database no longer holds.
     */
    public function testAJournalThatCannotBeWrittenDoesNotUndoOrDisownTheSavedCap(): void
    {
        $this->pdo->exec('DROP TABLE event_log');

        $answer = $this->post(['cap' => '7']);

        $this->assertTrue($answer['success']);
        $this->assertSame(7, $answer['budget']['cap']);
        $this->assertSame('7', $this->settings->values[DailyCallBudget::SETTING_CAP]);
    }

    /** The audited route is the only writer: the generic settings page must not list the cap. */
    public function testTheCapIsNotEditableThroughTheGenericSettingsRoute(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/llm_connector/module.json'), true);
        $settings = array_column($manifest['settings'], null, 'key');

        $this->assertFalse($settings[DailyCallBudget::SETTING_CAP]['editable']);
    }

    public function testAMissingCsrfTokenIsRefused(): void
    {
        $_SESSION['_csrf_token'] = 'x';
        $request = $this->createConfiguredStub(Request::class, ['getRawBody' => '{"cap":"9"}']);

        $response = $this->controller->saveBudget($request, []);

        $this->assertNotTrue(json_decode($response->getBody(), true)['success'] ?? false);
        $this->assertSame('3', $this->settings->values[DailyCallBudget::SETTING_CAP]);
    }

    public function testTheFiguresRouteIsReadOnly(): void
    {
        $this->budget->reserve('cheap');

        $answer = json_decode($this->controller->budget(new Request('GET', '/config/llm/budget', [], [], [], []), [])->getBody(), true);

        $this->assertTrue($answer['success']);
        $this->assertSame(1, $answer['budget']['used']);
        $this->assertSame(['cheap' => 1], $answer['budget']['categories']);
        $this->assertSame(1, $this->budget->snapshot()['used']);
    }
}
