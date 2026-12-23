<?php

declare(strict_types=1);

namespace Tests\Core\Journal;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Journal\RgpdFailureTraceScrub;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\UsesProductionEngine;

/**
 * The one-time removal of the call arguments a failed RGPD generation wrote
 * into the journal (issue #2020): the AI provider's key and the prompt. No
 * such line may keep an argument, each keeps what a diagnosis needs, and no
 * other line is touched.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RgpdFailureTraceScrubTest extends TestCase
{
    use UsesProductionEngine;

    private const KEY = 'clef-factice-0123456789';

    private \PDO $pdo;
    private SettingService $settings;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
    }

    public function testAnOldLineLosesItsArgumentsAndKeepsTheDiagnosis(): void
    {
        $id = $this->insertOldFailure($this->pdo);

        $this->assertSame(1, $this->scrub($this->pdo)->ensure());

        $row = $this->row($this->pdo, $id);
        $this->assertStringNotContainsString(self::KEY, $row['context']);
        $this->assertStringNotContainsString('"args"', $row['context']);
        $this->assertSame('Échec de génération du contenu RGPD via IA', $row['description']);
        $this->assertSame('2026-11-30 10:00:00', $row['logged_at']);
        // assertEquals: MySQL 8 reorders the keys of a JSON object.
        $this->assertEquals([
            'error' => 'Fournisseur injoignable',
            'error_class' => 'RuntimeException',
            'file' => '/srv/site/core/Ai/Transport.php',
            'line' => 42,
            'trace_preview' => [
                'Core\\Ai\\Transport->post() /srv/site/core/Ai/Driver.php:17',
                '{closure}() [internal]',
            ],
        ], json_decode($row['context'], true));
    }

    public function testOtherEventsAndLinesAlreadyCleanAreLeftAlone(): void
    {
        $clean = $this->insert($this->pdo, 'rgpd_generation_failed', [
            'trace_preview' => ['Core\\Ai\\Transport->post() /srv/site/core/Ai/Driver.php:17'],
        ]);
        $other = $this->insert($this->pdo, 'login_success', ['trace_preview' => [['args' => [self::KEY]]]]);
        $before = [$this->row($this->pdo, $clean), $this->row($this->pdo, $other)];

        $this->assertSame(0, $this->scrub($this->pdo)->ensure());

        $this->assertSame($before, [$this->row($this->pdo, $clean), $this->row($this->pdo, $other)]);
    }

    public function testItRunsOnceAndJournalsACount(): void
    {
        $this->insertOldFailure($this->pdo);

        $this->assertSame(1, $this->scrub($this->pdo)->ensure());
        $this->assertSame('1', (string) $this->settings->get(RgpdFailureTraceScrub::DONE_FLAG));
        $this->assertSame(['{"count":1}'], $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'rgpd_failure_traces_scrubbed'"
        )->fetchAll(\PDO::FETCH_COLUMN));

        $this->insertOldFailure($this->pdo);
        $this->assertSame(0, $this->scrub($this->pdo)->ensure());
    }

    /** A context that cannot be read back could hold anything: it goes whole. */
    public function testAnUnreadableContextIsReplacedWhole(): void
    {
        $this->assertSame(
            '{"trace_removed":true}',
            RgpdFailureTraceScrub::scrub('{"trace_preview":[{"args":["' . self::KEY)
        );
    }

    /**
     * `event_log.context` is a JSON column on the engines production runs,
     * which re-serialise what they store.
     */
    public function testOnTheProductionEngine(): void
    {
        $pdo = $this->productionEngine();
        $settings = new SettingService(new SettingRepository($pdo));
        $id = $this->insertOldFailure($pdo);

        $this->assertSame(1, (new RgpdFailureTraceScrub(new JournalRepository($pdo), $settings))->ensure());

        $context = $this->row($pdo, $id)['context'];
        $this->assertStringNotContainsString(self::KEY, $context);
        $this->assertStringNotContainsString('"args"', $context);
        $this->assertCount(2, json_decode($context, true)['trace_preview']);
    }

    public function testTheSiteRunsIt(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');

        $this->assertSame(1, substr_count($index, 'new \\Core\\Journal\\RgpdFailureTraceScrub('));
    }

    private function scrub(\PDO $pdo): RgpdFailureTraceScrub
    {
        $repository = new JournalRepository($pdo);

        return new RgpdFailureTraceScrub($repository, $this->settings, new JournalService($repository));
    }

    /** A line as Core\View\RgpdGenerationRunner wrote it before the fix. */
    private function insertOldFailure(\PDO $pdo): int
    {
        return $this->insert($pdo, 'rgpd_generation_failed', [
            'error' => 'Fournisseur injoignable',
            'error_class' => 'RuntimeException',
            'file' => '/srv/site/core/Ai/Transport.php',
            'line' => 42,
            'trace_preview' => [
                [
                    'file' => '/srv/site/core/Ai/Driver.php',
                    'line' => 17,
                    'function' => 'post',
                    'class' => 'Core\\Ai\\Transport',
                    'type' => '->',
                    'args' => [['Authorization: Bearer ' . self::KEY], 'Prompt entier'],
                ],
                ['function' => '{closure}', 'args' => [self::KEY]],
            ],
        ]);
    }

    /** @param array<string, mixed> $context */
    private function insert(\PDO $pdo, string $type, array $context): int
    {
        $pdo->prepare(
            'INSERT INTO event_log (logged_at, category, event_type, level, description, context) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            '2026-11-30 10:00:00',
            'core',
            $type,
            'error',
            'Échec de génération du contenu RGPD via IA',
            json_encode($context),
        ]);

        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, string> */
    private function row(\PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare('SELECT logged_at, event_type, description, context FROM event_log WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return array_map('strval', $row);
    }
}
