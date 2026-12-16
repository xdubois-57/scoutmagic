<?php

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Service;

use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmTier;
use Modules\LlmConnector\Provider\AnthropicProvider;
use Modules\LlmConnector\Provider\HttpTransport;
use Modules\LlmConnector\Provider\MistralProvider;
use Modules\LlmConnector\Provider\ProviderModelCatalog;
use Modules\LlmConnector\Provider\ScalewayProvider;
use Modules\LlmConnector\Provider\VisionProbeChallenge;
use Modules\LlmConnector\Repository\CallBudgetRepository;
use Modules\LlmConnector\Repository\ProviderModelRepository;
use Modules\LlmConnector\Repository\ProviderRepository;
use Modules\LlmConnector\Service\DailyCallBudget;
use Modules\LlmConnector\Service\LastFailureStore;
use Modules\LlmConnector\Service\LlmAttentionProvider;
use Modules\LlmConnector\Service\LlmConnectorService;
use Modules\LlmConnector\Service\OcrModelSelector;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Maintenance\Remote\InMemorySettingService;
use Tests\DatabaseTestHelper;
use Tests\Modules\LlmConnector\StubHttpServer;

/**
 * The daily call budget (#1835) against the real drivers and a real HTTP
 * server: what is counted, what is refused, and — the point of the whole
 * exercise — that a refusal leaves no traffic and no false diagnostic.
 */
#[Group('database')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class CallBudgetEnforcementTest extends TestCase
{
    private \PDO $pdo;
    private InMemorySettingService $settings;
    private CallBudgetRepository $counter;
    private DailyCallBudget $budget;
    private ProviderRepository $providers;
    private ProviderModelRepository $models;
    private LastFailureStore $lastFailure;
    /** @var list<array{string, string, string}> */
    private array $journaled = [];
    private ?StubHttpServer $server = null;

    private const OK = '{"choices":[{"message":{"content":"Lu"},"finish_reason":"stop"}],"usage":{"prompt_tokens":1,"completion_tokens":1}}';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->createTables();
        $this->settings = new InMemorySettingService([
            LastFailureStore::SETTING_AT => '',
            LastFailureStore::SETTING_CODE => '',
            DailyCallBudget::SETTING_CAP => '2',
        ]);
        $this->counter = new CallBudgetRepository($this->pdo);
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(function (string $c, string $type, string $level): void {
            $this->journaled[] = [$c, $type, $level];
        });
        $this->budget = new DailyCallBudget($this->counter, $this->settings, $journal);
        $this->providers = new ProviderRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->models = new ProviderModelRepository($this->pdo);
        $this->lastFailure = new LastFailureStore($this->settings);
        $this->journaled = [];
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    private function connector(): LlmConnectorService
    {
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(function (string $c, string $type, string $level): void {
            $this->journaled[] = [$c, $type, $level];
        });

        return new LlmConnectorService(
            $this->providers,
            $this->models,
            $journal,
            $this->lastFailure,
            static fn (string $url): bool => true,
            $this->budget
        );
    }

    private function configureProvider(string $driver = 'mistral'): void
    {
        $id = $this->providers->create('Fournisseur', $driver, $this->server?->baseUrl() ?? 'https://x.example', 'key', true);
        $this->models->upsert($id, 'modele', 'Modèle');
        foreach ($this->models->findByProvider($id) as $model) {
            $this->models->assignTier($model['id'], LlmTier::CHEAP);
            $this->models->assignTier($model['id'], LlmTier::CAPABLE);
        }
    }

    public function testTheNthCallReachesTheProviderAndTheNextOneNeverLeavesTheServer(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->configureProvider();
        $connector = $this->connector();

        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'un'));
        $connector->complete(new LlmRequest(LlmTier::CAPABLE, 'deux'));
        $this->assertCount(2, $this->server->requests());

        try {
            $connector->complete(new LlmRequest(LlmTier::CHEAP, 'trois'));
            $this->fail('The third call must be refused.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $e->getCode());
        }

        $this->assertCount(2, $this->server->requests(), 'the refused call sent nothing');
    }

    public function testTheTotalIsSharedByEveryTierAndTheCategoriesAreRecorded(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->configureProvider();
        $connector = $this->connector();

        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'un'));
        $connector->complete(new LlmRequest(LlmTier::CAPABLE, 'deux'));

        $snapshot = $this->budget->snapshot();
        $this->assertSame(2, $snapshot['used']);
        $this->assertEqualsCanonicalizing(['cheap' => 1, 'capable' => 1], $snapshot['categories']);
    }

    public function testEveryDriverSpendsTheSameBudget(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK], ['body' => '{"content":[{"type":"text","text":"Lu"}],"stop_reason":"end_turn","usage":{"input_tokens":1,"output_tokens":1}}']]);
        $this->settings->values[DailyCallBudget::SETTING_CAP] = '3';

        (new ScalewayProvider($this->server->baseUrl(), 'k', [], $this->budget))->complete('glm-5.2', 'p');
        (new MistralProvider($this->server->baseUrl(), 'k', $this->budget))->complete('glm-5.2', 'p');
        (new AnthropicProvider($this->server->baseUrl(), 'k', $this->budget))->complete('glm-5.2', 'p');
        $this->assertSame(3, $this->budget->snapshot()['used']);

        foreach ([
            new ScalewayProvider($this->server->baseUrl(), 'k', [], $this->budget),
            new MistralProvider($this->server->baseUrl(), 'k', $this->budget),
            new AnthropicProvider($this->server->baseUrl(), 'k', $this->budget),
        ] as $driver) {
            try {
                $driver->complete('glm-5.2', 'p');
                $this->fail('Refused expected.');
            } catch (LlmException $e) {
                $this->assertSame(LlmException::DAILY_BUDGET_REACHED, $e->getCode());
            }
        }
        $this->assertCount(3, $this->server->requests());
    }

    public function testAFailedCallStillCountsAndIsNotRefunded(): void
    {
        $this->server = StubHttpServer::start([['status' => 500, 'body' => '{"error":{"message":"x"}}']]);
        $this->configureProvider();
        $connector = $this->connector();

        foreach ([1, 2] as $attempt) {
            try {
                $connector->complete(new LlmRequest(LlmTier::CHEAP, 'x'));
            } catch (LlmException $e) {
                $this->assertSame(LlmException::API_ERROR, $e->getCode(), "attempt $attempt");
            }
        }

        $this->assertSame(2, $this->budget->snapshot()['used']);
        $this->expectExceptionCode(LlmException::DAILY_BUDGET_REACHED);
        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'x'));
    }

    public function testAnUnencodableRequestIsNotCounted(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $transport = new HttpTransport(budget: $this->budget);

        try {
            $transport->postJson($this->server->baseUrl() . '/x', [], ['text' => "\xB1\xB2"], 5);
            $this->fail('invalid UTF-8 must be refused');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::INVALID_REQUEST, $e->getCode());
        }

        $this->assertSame(0, $this->budget->snapshot()['used']);
    }

    public function testReadingTheModelCatalogueIsNeverCounted(): void
    {
        $this->server = StubHttpServer::start([['body' => '{"data":[{"id":"modele"}]}']]);
        $this->settings->values[DailyCallBudget::SETTING_CAP] = '1';
        $this->budget->reserve();

        $catalog = (new ScalewayProvider($this->server->baseUrl(), 'k', [], $this->budget))->listModels();

        $this->assertInstanceOf(ProviderModelCatalog::class, $catalog);
        $this->assertSame(1, $this->budget->snapshot()['used'], 'the GET went out although the budget is spent');
        $this->assertCount(1, $this->server->requests());
    }

    public function testACapabilityProbeIsCountedAsAProbeAndRefusedAtTheCapWithoutALookingLikeAnAnswer(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $driver = new ScalewayProvider($this->server->baseUrl(), 'k', [], $this->budget);

        $driver->probeVision('glm-5.2', VisionProbeChallenge::create());
        $this->assertSame(['probe' => 1], $this->budget->snapshot()['categories']);

        $driver->probeVision('glm-5.2', VisionProbeChallenge::create());
        $this->assertCount(2, $this->server->requests());

        try {
            $driver->probeVision('glm-5.2', VisionProbeChallenge::create());
            $this->fail('A refused probe must not return a verdict about the model.');
        } catch (LlmException $e) {
            $this->assertTrue($e->isLocalBudgetRefusal());
        }
        $this->assertCount(2, $this->server->requests());
    }

    public function testTheModelRankingQueryOfARefreshIsCountedAndFallsBackWhenRefused(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->settings->values[DailyCallBudget::SETTING_CAP] = '1';
        $driver = new ScalewayProvider($this->server->baseUrl(), 'k', [], $this->budget);
        $catalog = new ProviderModelCatalog([
            ['id' => 'glm-5.2', 'display_name' => 'GLM', 'chat' => true, 'vision' => false],
        ]);
        $selector = new OcrModelSelector(null);

        $selector->selectTiers($driver, $catalog);
        $this->assertSame(['selection' => 1], $this->budget->snapshot()['categories']);
        $this->assertCount(1, $this->server->requests());

        // Budget spent: the ranking is not asked, and the refresh still
        // gets the compatible fallback choices instead of an error.
        $tiers = $selector->selectTiers($driver, $catalog);
        $this->assertCount(1, $this->server->requests());
        $this->assertSame('glm-5.2', $tiers['cheap']);
    }

    public function testARefusalIsNotAProviderFailureAndNotJournaledAsOne(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->configureProvider();
        $connector = $this->connector();
        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'un'));
        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'deux'));
        $this->journaled = [];

        for ($call = 0; $call < 4; $call++) {
            try {
                $connector->complete(new LlmRequest(LlmTier::CHEAP, 'x'));
            } catch (LlmException) {
            }
        }

        $this->assertNull($this->lastFailure->lastFailure(), 'no « dernier appel en échec »');
        $this->assertSame(
            [['llm_connector', 'llm_daily_budget_reached', 'warning']],
            $this->journaled,
            'one dedicated entry for the day, and no llm_request_failed per refusal'
        );
    }

    public function testAnExhaustedBudgetIsAnAttentionPointOfItsOwnAndTheProviderStaysConfigured(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->configureProvider();
        $connector = $this->connector();
        $provider = new LlmAttentionProvider($connector, $this->lastFailure, $this->budget);

        $this->assertSame([], $provider->collect(1));

        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'un'));
        $connector->complete(new LlmRequest(LlmTier::CHEAP, 'deux'));

        $this->assertTrue($connector->isAvailable(), 'configured is not the same as budgeted');
        $points = $provider->collect(1);
        $this->assertCount(1, $points);
        $this->assertStringContainsString('plafond journalier', $points[0]->title);

        $this->settings->values[DailyCallBudget::SETTING_CAP] = '50';
        $this->assertSame([], $provider->collect(1), 'raising the cap lifts the point');
    }

    public function testACounterThatCannotBeUsedSendsNothing(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->configureProvider();
        $this->pdo->exec('DROP TABLE llm_call_days');

        try {
            $this->connector()->complete(new LlmRequest(LlmTier::CHEAP, 'x'));
            $this->fail('No call may leave without being counted.');
        } catch (LlmException $e) {
            $this->assertSame(LlmException::BUDGET_UNAVAILABLE, $e->getCode());
        }

        $this->assertCount(0, $this->server->requests());
        $this->assertNull($this->lastFailure->lastFailure());
    }

    public function testTheBudgetIsNotResetByChangingTheProviderOrItsKey(): void
    {
        $this->server = StubHttpServer::start([['body' => self::OK]]);
        $this->configureProvider();
        $this->connector()->complete(new LlmRequest(LlmTier::CHEAP, 'un'));
        $this->connector()->complete(new LlmRequest(LlmTier::CHEAP, 'deux'));

        foreach ($this->providers->findAll() as $row) {
            $this->providers->update($row['id'], 'Autre', 'mistral', $this->server->baseUrl(), 'autre-cle', true);
        }

        $this->expectExceptionCode(LlmException::DAILY_BUDGET_REACHED);
        $this->connector()->complete(new LlmRequest(LlmTier::CHEAP, 'trois'));
    }

    private function createTables(): void
    {
        $this->pdo->exec('CREATE TABLE llm_providers (
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, driver TEXT NOT NULL,
            api_endpoint TEXT NOT NULL, api_key BLOB NOT NULL, is_active INTEGER NOT NULL DEFAULT 1,
            model_probe_cache TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->pdo->exec('CREATE TABLE llm_provider_models (
            id INTEGER PRIMARY KEY AUTOINCREMENT, provider_id INTEGER NOT NULL, model_id TEXT NOT NULL,
            display_name TEXT NOT NULL, is_tier_cheap INTEGER NOT NULL DEFAULT 0,
            is_tier_capable INTEGER NOT NULL DEFAULT 0, is_tier_ocr INTEGER NOT NULL DEFAULT 0,
            last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(provider_id, model_id),
            FOREIGN KEY (provider_id) REFERENCES llm_providers(id) ON DELETE CASCADE
        )');
        $this->pdo->exec('CREATE TABLE llm_call_days (
            usage_day TEXT NOT NULL PRIMARY KEY, calls_used INTEGER NOT NULL DEFAULT 0, cap_notified_at TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE llm_call_categories (
            usage_day TEXT NOT NULL, category TEXT NOT NULL, calls INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (usage_day, category)
        )');
    }
}
