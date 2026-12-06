<?php

declare(strict_types=1);

namespace Tests\Core\Journal;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[\PHPUnit\Framework\Attributes\Group('database')]
class JournalServiceTest extends TestCase
{
    private JournalService $service;
    private JournalRepository $repo;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repo = new JournalRepository($this->pdo);
        $this->service = new JournalService($this->repo);
    }

    public function testLogInsertsEntry(): void
    {
        $this->service->log('core', 'login_success', 'security', 'User logged in', ['ip' => '127.0.0.1'], 1);

        $entries = $this->repo->search();
        $this->assertCount(1, $entries);
        $this->assertSame('core', $entries[0]['category']);
        $this->assertSame('login_success', $entries[0]['event_type']);
        $this->assertSame('security', $entries[0]['level']);
        $this->assertSame('User logged in', $entries[0]['description']);
        $this->assertSame(1, (int) $entries[0]['user_account_id']);
        $this->assertNotNull($entries[0]['context']);
        $decoded = json_decode($entries[0]['context'], true);
        $this->assertSame('127.0.0.1', $decoded['ip']);
    }

    public function testHasEventWithDescriptionFindsOnlyThatEventTypeAndThatText(): void
    {
        $this->service->log('core', 'rule_pending', 'warning', 'Réglage « core::retention_years »');

        $this->assertTrue($this->service->hasEventWithDescription('core', 'rule_pending', 'Réglage « core::retention_years »'));
        $this->assertFalse($this->service->hasEventWithDescription('core', 'rule_pending', 'Réglage « core::other »'));
        $this->assertFalse($this->service->hasEventWithDescription('core', 'another_type', 'Réglage « core::retention_years »'));
        $this->assertFalse($this->service->hasEventWithDescription('mod', 'rule_pending', 'Réglage « core::retention_years »'));
    }

    public function testHasEventWithDescriptionComparesTheTextAsStoredWhenItWasCut(): void
    {
        $long = str_repeat('é', 600);
        $this->service->log('core', 'rule_pending', 'warning', $long);

        $this->assertTrue($this->service->hasEventWithDescription('core', 'rule_pending', $long));
    }

    public function testLogWithNullUserAndEmptyContext(): void
    {
        $this->service->log('core', 'system_event', 'info', 'Something happened');

        $entries = $this->repo->search();
        $this->assertCount(1, $entries);
        $this->assertNull($entries[0]['user_account_id']);
        $this->assertNull($entries[0]['context']);
    }

    public function testSearchFiltersByCategory(): void
    {
        $this->service->log('core', 'a', 'info', 'Event A');
        $this->service->log('import', 'b', 'info', 'Event B');
        $this->service->log('core', 'c', 'info', 'Event C');

        $results = $this->repo->search('core');
        $this->assertCount(2, $results);
    }

    public function testSearchFiltersByLevel(): void
    {
        $this->service->log('core', 'a', 'info', 'Info event');
        $this->service->log('core', 'b', 'security', 'Security event');

        $results = $this->repo->search(null, 'security');
        $this->assertCount(1, $results);
        $this->assertSame('security', $results[0]['level']);
    }

    public function testSearchFiltersByDescription(): void
    {
        $this->service->log('core', 'a', 'info', 'Login succeeded');
        $this->service->log('core', 'b', 'info', 'Import completed');

        $results = $this->repo->search(null, null, 'Login');
        $this->assertCount(1, $results);
    }

    public function testCountReturnsTotal(): void
    {
        $this->service->log('core', 'a', 'info', 'E1');
        $this->service->log('core', 'b', 'info', 'E2');
        $this->service->log('core', 'c', 'info', 'E3');

        $count = $this->repo->count();
        $this->assertSame(3, $count);
    }

    public function testDeleteOlderThan(): void
    {
        // Insert an entry with an old date
        $oldDate = (new \DateTimeImmutable('-100 days'))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO event_log (logged_at, category, event_type, level, description) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$oldDate, 'core', 'old', 'info', 'Old entry']);

        // Insert recent entry
        $this->service->log('core', 'recent', 'info', 'Recent entry');

        $deleted = $this->service->cleanup(30);
        $this->assertSame(1, $deleted);

        $remaining = $this->repo->search();
        $this->assertCount(1, $remaining);
        $this->assertSame('recent', $remaining[0]['event_type']);
    }

    public function testGetDistinctCategories(): void
    {
        $this->service->log('core', 'a', 'info', 'E1');
        $this->service->log('import', 'b', 'info', 'E2');
        $this->service->log('core', 'c', 'info', 'E3');
        $this->service->log('scheduler', 'd', 'info', 'E4');

        $categories = $this->repo->getDistinctCategories();
        $this->assertCount(3, $categories);
        $this->assertContains('core', $categories);
        $this->assertContains('import', $categories);
        $this->assertContains('scheduler', $categories);
    }

    public function testPagination(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->service->log('core', "event_{$i}", 'info', "Event {$i}");
        }

        $page1 = $this->repo->search(null, null, null, null, null, null, null, 2, 0);
        $this->assertCount(2, $page1);

        $page2 = $this->repo->search(null, null, null, null, null, null, null, 2, 2);
        $this->assertCount(2, $page2);

        $page3 = $this->repo->search(null, null, null, null, null, null, null, 2, 4);
        $this->assertCount(1, $page3);
    }

    public function testLogCapturesIpAddress(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->service->log('core', 'login_success', 'security', 'Connexion');
        unset($_SERVER['REMOTE_ADDR']);

        $entries = $this->repo->search();
        $this->assertSame('203.0.113.7', $entries[0]['ip_address']);
    }

    public function testSearchFiltersByIp(): void
    {
        $this->repo->insert('core', 'a', 'info', 'A', null, null, '10.0.0.1');
        $this->repo->insert('core', 'b', 'info', 'B', null, null, '10.0.0.2');

        $results = $this->repo->search(null, null, null, null, null, '10.0.0.2');
        $this->assertCount(1, $results);
        $this->assertSame('10.0.0.2', $results[0]['ip_address']);
    }

    public function testSearchFiltersByUserAccountId(): void
    {
        $this->repo->insert('core', 'a', 'info', 'A', null, 5, '10.0.0.1');
        $this->repo->insert('core', 'b', 'info', 'B', null, 9, '10.0.0.2');

        $results = $this->repo->search(null, null, null, null, null, null, 9);
        $this->assertCount(1, $results);
        $this->assertSame(9, (int) $results[0]['user_account_id']);
    }

    /**
     * A database that refuses the line still reaches the caller (issue
     * #1438): whether an action may stand without its journal line is the
     * caller's decision — a reactivated address rolls back when its audit
     * cannot be written — so log() makes every line fit and stops there.
     */
    public function testADatabaseThatRefusesTheLineStillReachesTheCaller(): void
    {
        $broken = new class ($this->pdo) extends JournalRepository {
            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $contextJson,
                ?int $userId,
                ?string $ipAddress = null
            ): void {
                throw new \PDOException('SQLSTATE[HY000]: no such table: event_log');
            }
        };

        $this->expectException(\PDOException::class);
        (new JournalService($broken))->log('core', 'anything', 'info', 'Ligne');
    }

    public function testFitCutsByCharactersAndMarksTheCut(): void
    {
        $this->assertSame('éé', JournalService::fit('éé', 2));
        $this->assertSame('é…', JournalService::fit('ééé', 2));
        $this->assertTrue(mb_check_encoding(JournalService::fit("Bo\xEEte", 10), 'UTF-8'));
    }

    public function testAContextThatThrowsWhileEncodingStillWritesTheLine(): void
    {
        $throwing = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('cannot serialise');
            }
        };

        $this->service->log('core', 'throwing_context', 'info', 'Ligne', ['value' => $throwing]);

        $context = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'throwing_context'")->fetchColumn();
        $this->assertSame(['context_unencodable' => true], json_decode((string) $context, true));
    }

    public function testTheSinkRedactsTheDescriptionAndTheFreeTextFieldsOnly(): void
    {
        $failure = new \PDOException(
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jean@example.be' for key 'uniq'"
        );

        $this->service->log(
            'core',
            'redacted_line',
            'error',
            'Échec : ' . $failure->getMessage(),
            [
                'error' => $failure->getMessage(),
                'error_detail' => '{"error":{"code":"invalid_api_key","key":"sk-proj-abcdefghij1234"}}',
                'error_code' => 401,
                'mailbox_address' => 'boite@unite.be',
                'sha256' => str_repeat('0f', 32),
                'url' => 'https://example.be/?token=keep',
            ]
        );

        $row = $this->pdo->query("SELECT description, context FROM event_log WHERE event_type = 'redacted_line'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(
            "Échec : SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[valeur]' for key 'uniq'",
            $row['description']
        );
        $this->assertEquals(
            [
                'error' => "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[valeur]' "
                    . "for key 'uniq'",
                'error_detail' => '{"error":{"code":"invalid_api_key","key":"[secret]"}}',
                'error_code' => 401,
                // Not free text: what these keys hold is decided by the call
                // site, and a hash or the mailbox's address (SECURITY.md §11)
                // stays readable.
                'mailbox_address' => 'boite@unite.be',
                'sha256' => str_repeat('0f', 32),
                'url' => 'https://example.be/?token=keep',
            ],
            json_decode((string) $row['context'], true)
        );
    }

    public function testDeduplicationComparesTheRedactedDescription(): void
    {
        $description = 'Clé refusée : sk-proj-abcdefghij1234';
        $this->service->log('core', 'dedup_redacted', 'warning', $description);

        $this->assertTrue($this->service->hasEventWithDescription('core', 'dedup_redacted', $description));
        $stored = $this->pdo->query("SELECT description FROM event_log WHERE event_type = 'dedup_redacted'")
            ->fetchColumn();
        $this->assertSame('Clé refusée : [secret]', $stored);
    }

    public function testANonUtf8ExceptionMessageIsStillWritten(): void
    {
        $this->service->log('core', 'latin1_error', 'error', "Relais : r\xE9ponse", ['error' => "Bo\xEEte pleine"]);

        $row = $this->pdo->query("SELECT description, context FROM event_log WHERE event_type = 'latin1_error'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertTrue(mb_check_encoding((string) $row['description'], 'UTF-8'));
        $this->assertStringStartsWith('Bo', (string) json_decode((string) $row['context'], true)['error']);
    }
}
