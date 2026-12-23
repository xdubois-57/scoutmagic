<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Http\Controller\ConfigModeController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\TemporaryMemberExitJournal;
use Core\Member\TemporaryMemberSession;
use Core\Security\CsrfGuard;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Issue #1932: the temporary member mode (ARCHITECTURE.md §8.42) ends four
 * ways, and each leaves a `temporary_member_removed` line with its cause.
 * The banner's button and the sign-out are covered by their controllers'
 * tests, the revoked session by SessionRevalidatorTest; this one covers the
 * journal itself and the way out through configuration mode.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class TemporaryMemberExitJournalTest extends TestCase
{
    private \PDO $pdo;
    private TemporaryMemberExitJournal $exitJournal;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->exitJournal = new TemporaryMemberExitJournal(new JournalService(new JournalRepository($this->pdo)));
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        $rows = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'temporary_member_removed'")
            ->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn(array $r): array => [
            'context' => json_decode((string) $r['context'], true),
        ], $rows);
    }

    public function testALineNamesTheMemberYearAndTheCauseAndNothingElse(): void
    {
        TemporaryMemberSession::set(42);

        $this->exitJournal->record(TemporaryMemberExitJournal::CAUSE_LOGOUT, null);

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame(['member_year_id' => 42, 'cause' => 'logout'], $lines[0]['context']);
    }

    public function testNothingIsWrittenWhenNoTemporaryMemberIsActive(): void
    {
        $this->exitJournal->record(TemporaryMemberExitJournal::CAUSE_LOGOUT, null);

        $this->assertSame([], $this->lines());
    }

    /**
     * A journal that cannot be written must not keep an admin signed in as
     * the member: the exit goes on and only the line is lost.
     */
    public function testAFailingJournalNeverStopsTheExit(): void
    {
        $failing = new class (new JournalRepository($this->pdo)) extends JournalService {
            public function log(
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ): void {
                throw new \RuntimeException('event_log unavailable');
            }
        };
        $controller = new ConfigModeController(new Environment(new ArrayLoader([]), ['cache' => false]));
        $controller->setTemporaryMemberExitJournal(new TemporaryMemberExitJournal($failing));
        TemporaryMemberSession::set(42);
        $token = CsrfGuard::generateToken();

        $response = $controller->deactivate(
            new Request('POST', '/config-mode/deactivate', [], ['_csrf_token' => $token], [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull(TemporaryMemberSession::get(), 'the mode ends although its line could not be written');
    }

    public function testLeavingConfigurationModeJournalsTheExit(): void
    {
        $controller = new ConfigModeController(new Environment(new ArrayLoader([]), ['cache' => false]));
        $controller->setTemporaryMemberExitJournal($this->exitJournal);
        TemporaryMemberSession::set(42);
        $token = CsrfGuard::generateToken();

        $controller->deactivate(new Request('POST', '/config-mode/deactivate', [], ['_csrf_token' => $token], [], []), []);

        $this->assertNull(TemporaryMemberSession::get());
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame('config_mode_left', $lines[0]['context']['cause']);
    }

    public function testLeavingConfigurationModeWithoutATemporaryMemberJournalsNothing(): void
    {
        $controller = new ConfigModeController(new Environment(new ArrayLoader([]), ['cache' => false]));
        $controller->setTemporaryMemberExitJournal($this->exitJournal);
        $token = CsrfGuard::generateToken();

        $controller->deactivate(new Request('POST', '/config-mode/deactivate', [], ['_csrf_token' => $token], [], []), []);

        $this->assertSame([], $this->lines());
    }

    /** Issue #2021: an hour, then the mode is over, journaled and dropped. */
    public function testAnOverridePastItsHourIsEndedAndSaidSo(): void
    {
        TemporaryMemberSession::set(42, time() - TemporaryMemberSession::MAX_DURATION_SECONDS);

        $this->assertNull(TemporaryMemberSession::get());
        $this->assertTrue($this->exitJournal->endIfExpired(null));
        $this->assertNull(TemporaryMemberSession::stored());
        $this->assertSame([['context' => ['member_year_id' => 42, 'cause' => 'expired']]], $this->lines());
        $this->assertFalse($this->exitJournal->endIfExpired(null));
    }

    public function testAnOverrideWithinItsHourStays(): void
    {
        TemporaryMemberSession::set(42, time() - TemporaryMemberSession::MAX_DURATION_SECONDS + 60);

        $this->assertFalse($this->exitJournal->endIfExpired(null));
        $this->assertSame(42, TemporaryMemberSession::get());
        $this->assertSame([], $this->lines());
    }

    /** A session opened before the hour existed holds a bare id: it is over. */
    public function testAnOverrideWithoutAStartTimeIsOver(): void
    {
        $_SESSION['_temporary_member'] = 42;

        $this->assertNull(TemporaryMemberSession::get());
        $this->assertTrue($this->exitJournal->endIfExpired(null));
    }

    public function testAnotherExitAfterTheHourIsStillAnExpiry(): void
    {
        TemporaryMemberSession::set(42, time() - TemporaryMemberSession::MAX_DURATION_SECONDS);

        $this->exitJournal->record(TemporaryMemberExitJournal::CAUSE_LOGOUT, null);

        $this->assertSame('expired', $this->lines()[0]['context']['cause']);
    }

    /** A renewal made since this request read its session keeps its hour. */
    public function testAStaleSnapshotDoesNotEndARenewedOverride(): void
    {
        // Under the application's own session settings, so that what is written is what is reloaded.
        session_write_close();
        \Core\Security\SessionManager::start();
        TemporaryMemberSession::set(42);
        session_write_close();
        $_SESSION['_temporary_member'] = ['id' => 42, 'since' => time() - TemporaryMemberSession::MAX_DURATION_SECONDS];

        $this->assertFalse($this->exitJournal->endIfExpired(null));
        $this->assertSame(42, TemporaryMemberSession::get());
        $this->assertSame([], $this->lines());
    }
}
