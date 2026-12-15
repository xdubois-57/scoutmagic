<?php

declare(strict_types=1);

namespace Tests\Core\Debug;

use Core\Debug\RequestTimelineJournal;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * #1580 (A.3): a line written during a measurement window is written for
 * every visitor; it must not become a trace of who looked at which page.
 * Every address and route below is made up.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RequestTimelineJournalTest extends TestCase
{
    private JournalRepository $repository;
    private JournalService $journal;

    protected function setUp(): void
    {
        $this->repository = new JournalRepository(DatabaseTestHelper::createTestDatabase());
        $this->journal = new JournalService($this->repository);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
    }

    private function line(): array
    {
        $rows = $this->repository->search();
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    public function testAMeasurementWindowLineCarriesNeitherTheAccountNorTheAddress(): void
    {
        RequestTimelineJournal::write(
            $this->journal,
            false,
            'GET',
            '/calendar/feed/personal/{token}.ics',
            'member',
            [['step' => 'routing', 'ms' => 1.5]],
            42
        );

        $row = $this->line();
        $this->assertNull($row['user_account_id']);
        $this->assertNull($row['ip_address']);
        $this->assertSame(
            'Chronologie détaillée de requête (fenêtre de mesure) : GET /calendar/feed/personal/{token}.ics',
            $row['description']
        );
        $context = json_decode((string) $row['context'], true);
        $this->assertSame('/calendar/feed/personal/{token}.ics', $context['route']);
        $this->assertSame('member', $context['role']);
        $this->assertNotNull($context['timeline']);
    }

    public function testAnAdministratorsOwnDebugRequestKeepsTheirAccountAndAddress(): void
    {
        RequestTimelineJournal::write($this->journal, true, 'GET', '/admin/journal', 'admin', [], 7);

        $row = $this->line();
        $this->assertSame(7, (int) $row['user_account_id']);
        $this->assertSame('203.0.113.7', $row['ip_address']);
        $this->assertStringStartsWith('Chronologie détaillée de requête (', $row['description']);
        $this->assertStringContainsString('GET /admin/journal', $row['description']);
    }

    public function testOrdinaryJournalLinesStillCarryTheAddress(): void
    {
        $this->journal->log('core', 'login_success', 'security', 'Connexion', [], 1);

        $this->assertSame('203.0.113.7', $this->line()['ip_address']);
    }
}
