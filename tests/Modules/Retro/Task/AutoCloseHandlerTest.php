<?php

declare(strict_types=1);

namespace Tests\Modules\Retro\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Retro\Repository\BoardRepository;
use Modules\Retro\Repository\CommentRepository;
use Modules\Retro\Task\AutoCloseHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Retro\RetroTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class AutoCloseHandlerTest extends TestCase
{
    private \PDO $pdo;
    private BoardRepository $boardRepository;
    private TaskContext $context;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RetroTestHelper::createTables($this->pdo);

        $this->boardRepository = new BoardRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createMock(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        );
    }

    private function createOpenBoard(bool $closeNotifyEnabled = true, ?string $closeNotifyEmail = null): int
    {
        return $this->boardRepository->create(
            'Board', '2026-07-01', null, bin2hex(random_bytes(8)), null, 'public', 'unlimited', 5,
            true, 140, '24h', (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'), null,
            $closeNotifyEnabled, $closeNotifyEmail
        );
    }

    public function testClosesAnOpenBoard(): void
    {
        $boardId = $this->createOpenBoard();

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $this->assertSame('closed', $this->boardRepository->findById($boardId)->status);
    }

    public function testIsIdempotentWhenTheBoardWasAlreadyClosedManually(): void
    {
        $boardId = $this->createOpenBoard();
        $this->boardRepository->close($boardId);

        // Must not throw or double-log — the chief may have closed it
        // manually before this scheduled task ran.
        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_auto_closed'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testLogsTheAutoCloseToJournal(): void
    {
        $boardId = $this->createOpenBoard();

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_auto_closed'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testIgnoresAnUnknownBoardId(): void
    {
        // A board deleted between the scheduling and the run: no other
        // board is closed in its place, and nothing is logged.
        $other = $this->createOpenBoard();

        (new AutoCloseHandler())->handle(['board_id' => 999999], $this->context);

        $this->assertSame('open', $this->boardRepository->findById($other)->status);
        $this->assertSame(0, $this->autoCloseLogCount());
    }

    public function testIgnoresAMissingBoardIdInThePayload(): void
    {
        $other = $this->createOpenBoard();

        (new AutoCloseHandler())->handle([], $this->context);

        $this->assertSame('open', $this->boardRepository->findById($other)->status);
        $this->assertSame(0, $this->autoCloseLogCount());
    }

    private function autoCloseLogCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'board_auto_closed'"
        )->fetchColumn();
    }

    public function testClosesAndNotifiesWithoutASummaryWhenNoLlmProviderIsConfigured(): void
    {
        // The provider-absent case, stated explicitly. Since IT-04 the
        // connector is a capability, and this context carries none — the
        // handler sees null, exactly what a disabled or unconfigured
        // llm_connector resolves to. Everything the board owner was
        // promised still happens: the board closes, the notification
        // email leaves; only the AI summary is skipped, silently.
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->context->mailService->expects($this->once())->method('send')->with('chief@example.com');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $board = $this->boardRepository->findById($boardId);
        $this->assertSame('closed', $board->status);
        $this->assertNull($board->aiSummary);
    }

    public function testSendsTheNotificationEmailWhenEnabledAndAddressPresent(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->context->mailService->expects($this->once())->method('send')->with('chief@example.com');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
    }

    public function testDoesNotSendWhenNotifyIsDisabled(): void
    {
        $boardId = $this->createOpenBoard(false, 'chief@example.com');
        $this->context->mailService->expects($this->never())->method('send');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
    }

    public function testDoesNotSendWhenNoAddressIsConfigured(): void
    {
        $boardId = $this->createOpenBoard(true, null);
        $this->context->mailService->expects($this->never())->method('send');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
    }

    public function testJournalLogsWhenTheMailServiceThrows(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->context->mailService->method('send')->willThrowException(new \RuntimeException('SMTP down'));

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $entries = (new JournalRepository($this->pdo))->search('retro');
        $failure = null;
        foreach ($entries as $entry) {
            if ($entry['event_type'] === 'board_close_notification_failed') {
                $failure = $entry;
                break;
            }
        }
        $this->assertNotNull($failure, 'a failed close notification must leave a journal trace');
        $this->assertStringContainsString('SMTP down', (string) $failure['context']);
        // Nothing resends the digest: `error`, never `info` (issue #1450).
        $this->assertSame('error', $failure['level']);
    }

    /**
     * The provider refuses the summary: the board is closed all the same,
     * without a summary, and the journal says the synthesis failed — in the
     * module's own sentence, never the provider's body.
     */
    public function testAProviderThatRefusesTheSummaryStillClosesTheBoard(): void
    {
        $boardId = $this->createOpenBoard(false);
        (new CommentRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create($boardId, 'good', 'Super ambiance !');
        $modules = $this->createStub(\Core\Module\ModuleManager::class);
        $modules->method('getEnabledModuleIds')->willReturn(['llm_connector']);
        $capabilities = new \Core\Scheduler\TaskCapabilities($modules);
        $capabilities->register(
            \Modules\LlmConnector\Api\LlmConnectorInterface::class,
            'llm_connector',
            static fn() => new class implements \Modules\LlmConnector\Api\LlmConnectorInterface {
                public function isAvailable(): bool
                {
                    return true;
                }

                public function isTierAvailable(\Modules\LlmConnector\Api\LlmTier $tier): bool
                {
                    return true;
                }

                public function complete(
                    \Modules\LlmConnector\Api\LlmRequest $request
                ): \Modules\LlmConnector\Api\LlmResponse {
                    throw \Modules\LlmConnector\Api\LlmException::apiError('{"error":"overloaded"}', 529);
                }
            }
        );
        $context = new TaskContext(
            $this->context->connection,
            $this->context->encryption,
            $this->context->mailService,
            $this->context->journal,
            $this->context->settings,
            $this->context->userAccounts,
            sys_get_temp_dir(),
            null,
            $capabilities
        );

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $context);

        $board = $this->boardRepository->findById($boardId);
        $this->assertSame('closed', $board->status);
        $this->assertNull($board->aiSummary);
        $failure = $this->pdo->query(
            "SELECT description, context, level FROM event_log WHERE event_type = 'board_summary_failed'"
        )->fetch();
        $this->assertIsArray($failure);
        // The board closes all the same, without its AI summary: `warning`.
        $this->assertSame('warning', $failure['level']);
        $this->assertSame('Échec de la synthèse IA', $failure['description']);
        $this->assertSame(
            [
                'board_id' => $boardId,
                'error' => 'La synthèse n\'a pas pu être générée par l\'IA — réessayez dans quelques instants.',
            ],
            json_decode((string) $failure['context'], true)
        );
    }

    /** A context whose summary provider refuses every request. */
    private function contextWithARefusingProvider(): TaskContext
    {
        $modules = $this->createStub(\Core\Module\ModuleManager::class);
        $modules->method('getEnabledModuleIds')->willReturn(['llm_connector']);
        $capabilities = new \Core\Scheduler\TaskCapabilities($modules);
        $capabilities->register(
            \Modules\LlmConnector\Api\LlmConnectorInterface::class,
            'llm_connector',
            static fn() => new class implements \Modules\LlmConnector\Api\LlmConnectorInterface {
                public function isAvailable(): bool
                {
                    return true;
                }

                public function isTierAvailable(\Modules\LlmConnector\Api\LlmTier $tier): bool
                {
                    return true;
                }

                public function complete(
                    \Modules\LlmConnector\Api\LlmRequest $request
                ): \Modules\LlmConnector\Api\LlmResponse {
                    throw \Modules\LlmConnector\Api\LlmException::apiError('{"error":"overloaded"}', 529);
                }
            }
        );

        return new TaskContext(
            $this->context->connection,
            $this->context->encryption,
            $this->context->mailService,
            $this->context->journal,
            $this->context->settings,
            $this->context->userAccounts,
            sys_get_temp_dir(),
            null,
            $capabilities
        );
    }

    /** « The notification leaves even when the synthesis fails. » */
    public function testTheCloseNotificationLeavesEvenWhenTheSummaryFails(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $encryption = new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        (new CommentRepository($this->pdo, $encryption))->create($boardId, 'good', 'Super ambiance !');
        $this->context->mailService->expects($this->once())->method('send')->with('chief@example.com');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->contextWithARefusingProvider());

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'board_summary_failed'"
            )->fetchColumn()
        );
    }

    /**
     * The process died between the close and the e-mail: the replay finds the
     * board closed, and still sends the notification — once.
     */
    public function testAReplayOnABoardThatIsAlreadyClosedStillSendsTheNotification(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->boardRepository->close($boardId); // what the first, interrupted run did
        $this->context->mailService->expects($this->once())->method('send')->with('chief@example.com');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $this->assertSame(0, $this->autoCloseLogCount(), 'the closing was logged by the first run, not repeated');
    }

    /** A completed run that is taken up again does not send a second copy. */
    public function testAReplayAfterACompleteRunSendsNothingMore(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->context->mailService->expects($this->once())->method('send')->with('chief@example.com');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $this->assertSame(1, $this->autoCloseLogCount());
    }

    /** An archived board is nobody's to notify about. */
    public function testAnArchivedBoardIsLeftAlone(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->boardRepository->close($boardId);
        $this->boardRepository->archive($boardId);
        $this->context->mailService->expects($this->never())->method('send');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);

        $this->assertSame('archived', $this->boardRepository->findById($boardId)->status);
    }

    /**
     * The chief closed the board by hand (their e-mail went) while this task's
     * row, already running, was not cancelled: the replay must not send a
     * second one.
     */
    public function testAReplayAfterAManualCloseDoesNotNotifyASecondTime(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->boardRepository->close($boardId);
        $closed = $this->boardRepository->findById($boardId);
        // What BoardService::close() does before it sends the chief's e-mail.
        $this->assertTrue($this->boardRepository->claimCloseNotification($closed));
        $this->context->mailService->expects($this->never())->method('send');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
    }

    /** A reopened board closed again another day notifies again; the same day it does not (#1934). */
    public function testAReopenedBoardClosedAgainNotifiesAgain(): void
    {
        $boardId = $this->createOpenBoard(true, 'chief@example.com');
        $this->context->mailService->expects($this->exactly(2))->method('send')->with('chief@example.com');

        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
        $this->boardRepository->reopen($boardId, (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'));
        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
        // The closures above happened long ago.
        $this->pdo->prepare('UPDATE sent_email_claims SET recipient_key = ? WHERE scope = ?')
            ->execute([$boardId . '@2020-01-01', 'retro.board_close_notification']);
        $this->boardRepository->reopen($boardId, (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'));
        (new AutoCloseHandler())->handle(['board_id' => $boardId], $this->context);
    }
}
