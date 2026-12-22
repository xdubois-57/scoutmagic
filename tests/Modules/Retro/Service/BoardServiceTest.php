<?php

declare(strict_types=1);

namespace Tests\Modules\Retro\Service;

use Tests\Core\Mail\Template\EmailTemplateRendererFactory;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\Role;
use Core\Url\ShortUrlService;
use Modules\Calendar\Api\CalendarEventLookupInterface;
use Modules\Calendar\Api\EventSummary;
use Modules\Retro\Repository\BoardRepository;
use Modules\Retro\Repository\CommentRepository;
use Modules\Retro\Service\BoardService;
use Modules\Retro\Service\RetroException;
use Modules\Retro\Service\SummaryService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Retro\RetroTestHelper;
use Tests\TestTwig;
use Twig\Environment;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class BoardServiceTest extends TestCase
{
    private \PDO $pdo;
    private BoardRepository $boardRepository;
    private JournalService $journalService;
    private SchedulerService $schedulerService;
    private MemberService $memberService;
    private SectionService $sectionService;
    private Environment $twig;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RetroTestHelper::createTables($this->pdo);

        $this->boardRepository = new BoardRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->journalService = new JournalService(new JournalRepository($this->pdo));
        $this->schedulerService = new SchedulerService(new SchedulerRepository($this->pdo));
        $this->memberService = $this->createMock(MemberService::class);
        $this->sectionService = $this->createStub(SectionService::class);

        $this->twig = TestTwig::create(['retro']);
    }

    private function service(
        ?ShortUrlService $shortUrlService = null,
        ?CalendarEventLookupInterface $calendarEventLookup = null,
        ?SummaryService $summaryService = null,
        ?MailService $mailService = null
    ): BoardService {
        return new BoardService(
            $this->boardRepository, new CommentRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))), $this->memberService, $this->sectionService,
            $this->schedulerService, $this->journalService, $mailService ?? $this->createStub(MailService::class),
            EmailTemplateRendererFactory::shippedOnlyForModule($this->twig, 'retro'), 'Test Unit', 'https://example.test',
            $shortUrlService, $calendarEventLookup, $summaryService
        );
    }

    public function testCreateWithoutAnEventUsesTheManualDate(): void
    {
        $board = $this->service()->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3
        );

        $this->assertSame('2026-07-15', $board->boardDate);
        $this->assertSame('Camp', $board->title);
        $this->assertNotSame('', $board->token);
    }

    public function testCreateLogsToJournal(): void
    {
        $this->service()->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE category = 'retro' AND event_type = 'board_created'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testCreateRejectsBlankTitle(): void
    {
        $this->expectException(RetroException::class);
        $this->service()->create('   ', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
    }

    public function testCreateRejectsMaxCommentLengthOutOfRange(): void
    {
        $this->expectException(RetroException::class);
        $this->service()->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 500, 'none', Role::CHIEF, 3);
    }

    public function testCreateSchedulesAutoCloseWhenDelayIsSet(): void
    {
        $board = $this->service()->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, '24h', Role::CHIEF, 3);

        $scheduled = $this->schedulerService->find('retro', 'auto_close_board', 'board_' . $board->id);
        $this->assertNotNull($scheduled);
    }

    public function testCreateSkipsSchedulingWhenAutoCloseDelayIsNone(): void
    {
        $board = $this->service()->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $scheduled = $this->schedulerService->find('retro', 'auto_close_board', 'board_' . $board->id);
        $this->assertNull($scheduled);
    }

    public function testCreateWithAnEventRequiresTheCalendarModule(): void
    {
        $this->expectException(RetroException::class);
        $this->service()->create('Camp', 42, null, 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
    }

    public function testCreateWithAnEventResolvesTheDateServerSideIgnoringTheClient(): void
    {
        $calendarLookup = $this->createStub(CalendarEventLookupInterface::class);
        $calendarLookup->method('findEventById')->willReturn(new EventSummary(42, 'Camp d\'été', 'Animateurs', '2026-08-05', '2026-08-10'));

        $board = $this->service(null, $calendarLookup)->create(
            'Camp', 42, '2099-01-01', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3
        );

        // Server-resolved end date wins over the client-submitted manual date.
        $this->assertSame('2026-08-10', $board->boardDate);
    }

    /**
     * Regression test: the create/edit form disables the title input the
     * moment an event is picked (retro-config.js), and a disabled input is
     * never included in the browser's form submission — so a real client
     * request for an event-linked board arrives with an empty/missing
     * title. This must not throw "Le titre est obligatoire.".
     */
    public function testCreateWithAnEventResolvesTheTitleServerSideEvenWhenTheClientSendsNone(): void
    {
        $calendarLookup = $this->createStub(CalendarEventLookupInterface::class);
        $calendarLookup->method('findEventById')->willReturn(new EventSummary(42, 'Camp d\'été', 'Animateurs', '2026-08-05', '2026-08-10'));

        $board = $this->service(null, $calendarLookup)->create(
            '', 42, null, 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3
        );

        $this->assertSame("Rétrospective Camp d'été - Animateurs - 2026-08-05", $board->title);
    }

    public function testUpdateWithAnEventResolvesTheTitleServerSideEvenWhenTheClientSendsNone(): void
    {
        $calendarLookup = $this->createStub(CalendarEventLookupInterface::class);
        $calendarLookup->method('findEventById')->willReturn(new EventSummary(42, 'Camp d\'été', 'Animateurs', '2026-08-05', '2026-08-10'));
        $service = $this->service(null, $calendarLookup);

        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $updated = $service->update(
            $board->id, '', 42, null, 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3
        );

        $this->assertSame("Rétrospective Camp d'été - Animateurs - 2026-08-05", $updated->title);
    }

    public function testCreateThrowsWhenLinkedEventDoesNotExist(): void
    {
        $calendarLookup = $this->createStub(CalendarEventLookupInterface::class);
        $calendarLookup->method('findEventById')->willReturn(null);

        $this->expectException(RetroException::class);
        $this->service(null, $calendarLookup)->create('Camp', 999, null, 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
    }

    public function testCreateDegradesGracefullyWithoutShortUrlService(): void
    {
        $board = $this->service(null)->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->assertNull($board->shortCode);
        $this->assertSame('/r/' . $board->token, $this->service()->publicUrl($board));
    }

    public function testCreateUsesTheShortUrlWhenAvailable(): void
    {
        $shortUrlService = $this->createStub(ShortUrlService::class);
        $shortUrlService->method('createShortUrl')->willReturn('abc123');

        $board = $this->service($shortUrlService)->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->assertSame('abc123', $board->shortCode);
        $this->assertSame('/s/abc123', $this->service($shortUrlService)->publicUrl($board));
    }

    public function testCreateSurvivesAShortUrlServiceFailure(): void
    {
        $shortUrlService = $this->createStub(ShortUrlService::class);
        $shortUrlService->method('createShortUrl')->willThrowException(new \RuntimeException('boom'));

        $board = $this->service($shortUrlService)->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->assertNull($board->shortCode);
    }

    public function testListEventsForPickerReturnsEmptyWithoutCalendarModule(): void
    {
        $events = $this->service()->listEventsForPicker(1, false, Role::CHIEF);

        $this->assertSame([], $events);
    }

    public function testListEventsForPickerDelegatesToCalendarLookup(): void
    {
        $calendarLookup = $this->createMock(CalendarEventLookupInterface::class);
        $calendarLookup->expects($this->once())->method('findEventsInWindow')->willReturn([
            new EventSummary(1, 'Event', 'Cal', '2026-07-01', '2026-07-01'),
        ]);

        $events = $this->service(null, $calendarLookup)->listEventsForPicker(1, false, Role::CHIEF);

        $this->assertCount(1, $events);
    }

    public function testUpdateChangesFieldsAndReturnsUpdatedBoard(): void
    {
        $board = $this->service()->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $updated = $this->service()->update(
            $board->id, 'New title', null, '2026-07-20', 'identified', 'budget', 3, false, 160, 'none', Role::CHIEF, 3
        );

        $this->assertSame('New title', $updated->title);
        $this->assertSame('budget', $updated->voteMode);
    }

    public function testUpdateThrowsForUnknownBoard(): void
    {
        $this->expectException(RetroException::class);
        $this->service()->update(999999, 'Title', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
    }

    public function testUpdateReschedulesAutoCloseWhenStillOpen(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, '24h', Role::CHIEF, 3);
        $originalSchedule = $this->schedulerService->find('retro', 'auto_close_board', 'board_' . $board->id);

        $service->update($board->id, 'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, '7d', Role::CHIEF, 3);

        $newSchedule = $this->schedulerService->find('retro', 'auto_close_board', 'board_' . $board->id);
        $this->assertNotSame($originalSchedule['run_at'], $newSchedule['run_at']);
    }

    public function testCloseIsIdempotent(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $service->close($board->id, 3);
        $secondClose = $service->close($board->id, 3);

        $this->assertSame('closed', $secondClose->status);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_closed'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testCloseCancelsThePendingAutoClose(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, '24h', Role::CHIEF, 3);

        $service->close($board->id, 3);

        $this->assertNull($this->schedulerService->find('retro', 'auto_close_board', 'board_' . $board->id));
    }

    public function testCloseGeneratesAiSummaryWhenAvailable(): void
    {
        $summaryService = $this->createStub(SummaryService::class);
        $summaryService->method('isAvailable')->willReturn(true);
        $summaryService->method('generate')->willReturn('- Thème principal');
        $service = $this->service(null, null, $summaryService);
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $closed = $service->close($board->id, 3);

        $this->assertSame('- Thème principal', $closed->aiSummary);
    }

    public function testCloseSurvivesAiSummaryFailure(): void
    {
        $summaryService = $this->createStub(SummaryService::class);
        $summaryService->method('isAvailable')->willReturn(true);
        $summaryService->method('generate')->willThrowException(new RetroException('AI down'));
        $service = $this->service(null, null, $summaryService);
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $closed = $service->close($board->id, 3);

        $this->assertSame('closed', $closed->status);
        $this->assertNull($closed->aiSummary);
    }

    /** The manual close writes the line the automatic one does, with the account that pressed the button. */
    public function testAFailedSummaryOfAManualCloseIsJournaledWithTheActingAccount(): void
    {
        $summaryService = $this->createStub(SummaryService::class);
        $summaryService->method('isAvailable')->willReturn(true);
        $summaryService->method('generate')->willThrowException(new RetroException('AI down'));
        $service = $this->service(null, null, $summaryService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3
        );

        $service->close($board->id, 3);

        $row = $this->pdo->query(
            'SELECT level, description, context, user_account_id FROM event_log'
            . " WHERE event_type = 'board_summary_failed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $this->assertSame('Échec de la synthèse IA', $row['description']);
        $this->assertSame(
            ['board_id' => $board->id, 'error' => 'AI down'],
            json_decode((string) $row['context'], true)
        );
        $this->assertSame(3, (int) $row['user_account_id']);
    }

    /** A journal that cannot write the summary line neither fails the closure nor costs the notification. */
    public function testAJournalThatCannotWriteTheSummaryLineDoesNotStopTheClosure(): void
    {
        $this->journalService = new JournalService(new class ($this->pdo) extends JournalRepository {
            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $contextJson,
                ?int $userId,
                ?string $ipAddress = null
            ): void {
                if ($type === 'board_summary_failed') {
                    throw new \PDOException('event_log is unwritable');
                }
                parent::insert($category, $type, $level, $description, $contextJson, $userId, $ipAddress);
            }
        });
        $summaryService = $this->createStub(SummaryService::class);
        $summaryService->method('isAvailable')->willReturn(true);
        $summaryService->method('generate')->willThrowException(new RetroException('AI down'));
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->once())->method('send')->with('chief@example.com');
        $service = $this->service(null, null, $summaryService, $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $closed = $service->close($board->id, 3);

        $this->assertSame('closed', $closed->status);
    }

    /** The chief's e-mail takes the claim of the closure: a replayed auto-close finds it held. */
    public function testAManualCloseTakesTheNotificationClaimOfItsClosure(): void
    {
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->once())->method('send')->with('chief@example.com');
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $closed = $service->close($board->id, 3);

        $this->assertFalse($this->boardRepository->claimCloseNotification($closed), 'already held');
    }

    public function testCloseSendsTheNotificationEmailWhenEnabledAndAddressPresent(): void
    {
        $commentRepository = new CommentRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->once())->method('send')->with(
            'chief@example.com',
            $this->stringContains('Camp'),
            $this->callback(fn(string $html) => str_contains($html, 'Super ambiance') && !str_contains($html, 'Propos injurieux')),
            $this->callback(fn(string $text) => str_contains($text, 'Super ambiance') && !str_contains($text, 'Propos injurieux'))
        );
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );
        $commentRepository->create($board->id, 'good', 'Super ambiance');
        $hiddenId = $commentRepository->create($board->id, 'good', 'Propos injurieux');
        $commentRepository->setHidden($hiddenId, true);

        $service->close($board->id, 3);
    }

    public function testCloseIncludesTheAiSummaryInTheEmailWhenGenerated(): void
    {
        $summaryService = $this->createStub(SummaryService::class);
        $summaryService->method('isAvailable')->willReturn(true);
        $summaryService->method('generate')->willReturn('- Résumé IA');
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->once())->method('send')->with(
            // The recipient, named rather than waved through: this used to
            // be `anything()`, which let a regression routing the closing
            // mail to the wrong address pass both this test and the guard
            // that exists to catch exactly that (#439).
            $this->identicalTo('chief@example.com'),
            $this->anything(),
            $this->stringContains('Résumé IA'),
            $this->stringContains('Résumé IA')
        );
        $service = $this->service(null, null, $summaryService, $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $service->close($board->id, 3);
    }

    public function testCloseOmitsTheAiSummarySectionWhenNoneWasGenerated(): void
    {
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->once())->method('send')->with(
            $this->identicalTo('chief@example.com'),
            $this->anything(),
            $this->logicalNot($this->stringContains('Synthèse')),
            $this->anything()
        );
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $service->close($board->id, 3);
    }

    public function testCloseDoesNotSendWhenNotifyIsDisabled(): void
    {
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->never())->method('send');
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            false, 'chief@example.com'
        );

        $service->close($board->id, 3);
    }

    public function testCloseDoesNotSendWhenNoAddressIsConfigured(): void
    {
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->never())->method('send');
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, null
        );

        $service->close($board->id, 3);
    }

    public function testCloseSucceedsEvenWhenTheMailServiceThrows(): void
    {
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willThrowException(new \RuntimeException('SMTP down'));
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $closed = $service->close($board->id, 3);

        $this->assertSame('closed', $closed->status);
    }

    public function testCloseJournalLogsWhenTheMailServiceThrows(): void
    {
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willThrowException(new \RuntimeException('SMTP down'));
        $service = $this->service(mailService: $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $service->close($board->id, 3);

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

    public function testCreateRejectsAnInvalidNotificationEmail(): void
    {
        $service = $this->service();

        $this->expectException(RetroException::class);
        $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'not-an-email'
        );
    }

    public function testUpdateRejectsAnInvalidNotificationEmail(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->expectException(RetroException::class);
        $service->update(
            $board->id, 'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'not-an-email'
        );
    }

    public function testCloseDegradesGracefullyWithoutSummaryService(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $closed = $service->close($board->id, 3);

        $this->assertSame('closed', $closed->status);
        $this->assertNull($closed->aiSummary);
    }

    public function testReopenRestoresOpenStatusAndClearsClosedAt(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $service->close($board->id, 3);

        $reopened = $service->reopen($board->id, 3);

        $this->assertSame('open', $reopened->status);
        $this->assertNull($reopened->closedAt);
    }

    public function testReopenReschedulesAutoCloseWhenDelayIsSet(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, '24h', Role::CHIEF, 3);
        $service->close($board->id, 3);

        $service->reopen($board->id, 3);

        $this->assertNotNull($this->schedulerService->find('retro', 'auto_close_board', 'board_' . $board->id));
    }

    public function testReopenLogsToJournal(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $service->close($board->id, 3);

        $service->reopen($board->id, 3);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_reopened'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testReopenRejectsAnAlreadyOpenBoard(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->expectException(RetroException::class);
        $service->reopen($board->id, 3);
    }

    public function testReopenRejectsAnArchivedBoard(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $service->close($board->id, 3);
        $service->archive($board->id, 3);

        $this->expectException(RetroException::class);
        $service->reopen($board->id, 3);
    }

    public function testArchiveRequiresAClosedBoard(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->expectException(RetroException::class);
        $service->archive($board->id, 3);
    }

    public function testArchiveSetsStatusAndLogsToJournal(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $service->close($board->id, 3);

        $archived = $service->archive($board->id, 3);

        $this->assertSame('archived', $archived->status);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_archived'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testUnarchiveRequiresAnArchivedBoard(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $service->close($board->id, 3);

        $this->expectException(RetroException::class);
        $service->unarchive($board->id, 3);
    }

    public function testUnarchiveRestoresClosedStatusAndLogsToJournal(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $service->close($board->id, 3);
        $service->archive($board->id, 3);

        $unarchived = $service->unarchive($board->id, 3);

        $this->assertSame('closed', $unarchived->status);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_unarchived'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testRegenerateLinkChangesTokenAndLogsToJournal(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $regenerated = $service->regenerateLink($board->id, 3);

        $this->assertNotSame($board->token, $regenerated->token);
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'board_link_regenerated'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testResolvePrincipalSectionIdReturnsNullWithoutLinkedMembers(): void
    {
        $this->memberService->method('getLinkedMembers')->willReturn([]);

        $this->assertNull($this->service()->resolvePrincipalSectionId('nobody@example.com', 1));
    }

    /**
     * The actual STAFFDU-membership logic now lives in, and is fully
     * tested against real fixtures by, Core\Member\MemberServiceTest —
     * isUnitChief() here is a one-line delegate, so this only needs to
     * confirm the delegation itself.
     */
    public function testIsUnitChiefDelegatesToMemberService(): void
    {
        $this->memberService->expects($this->once())->method('isUnitChief')->with('unit-chief@example.com', 1)->willReturn(true);

        $this->assertTrue($this->service()->isUnitChief('unit-chief@example.com', 1));
    }

    public function testHasLinkedBoardIsFalseWithoutAnyBoard(): void
    {
        $this->assertFalse($this->service()->hasLinkedBoard(999));
    }

    public function testHasLinkedBoardIsTrueOnceABoardIsLinked(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $this->linkBoardToEvent($board->id, 42);

        $this->assertTrue($service->hasLinkedBoard(42));
    }

    public function testFindLinkedBoardLinkIsNullWithoutAnyLinkedBoard(): void
    {
        $link = $this->service()->findLinkedBoardLink(999, Role::SUPERADMIN, 'admin@example.com', 1);

        $this->assertNull($link);
    }

    public function testFindLinkedBoardLinkIsAbsoluteAndCarriesTheTitle(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'identified', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $this->linkBoardToEvent($board->id, 42);

        $link = $service->findLinkedBoardLink(42, Role::IDENTIFIED, 'someone@example.com', 1);

        $this->assertNotNull($link);
        $this->assertSame('https://example.test/r/' . $board->token, $link->url);
        $this->assertSame('Camp', $link->title);
    }

    /**
     * Issue #833: the link follows the board's access mode — the readers
     * who could open the board, and nobody for a public one.
     *
     * @return array<string, array{0: string, 1: Role, 2: bool}>
     */
    public static function linkAudienceCases(): array
    {
        return [
            'animators: an anonymous reader does not see it' => ['animators', Role::PUBLIC, false],
            'animators: a parent does not see it' => ['animators', Role::IDENTIFIED, false],
            'animators: an intendant sees it' => ['animators', Role::INTENDANT, true],
            'animators: a chief sees it' => ['animators', Role::CHIEF, true],
            'identified: an anonymous reader does not see it' => ['identified', Role::PUBLIC, false],
            'identified: a parent sees it' => ['identified', Role::IDENTIFIED, true],
            'identified: a superadmin sees it' => ['identified', Role::SUPERADMIN, true],
            'public: nobody sees it, not even a superadmin' => ['public', Role::SUPERADMIN, false],
            'public: nor an anonymous reader' => ['public', Role::PUBLIC, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkAudienceCases')]
    public function testFindLinkedBoardLinkFollowsTheAccessMode(string $accessMode, Role $viewerRole, bool $shown): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', $accessMode, 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $this->linkBoardToEvent($board->id, 42);

        $link = $service->findLinkedBoardLink(42, $viewerRole, 'viewer@example.com', 1);

        $this->assertSame($shown, $link !== null);
    }

    /** Issue #833: a closed or archived retrospective is exposed nowhere. */
    public function testFindLinkedBoardLinkIsNullOnceTheBoardIsClosedOrArchived(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'animators', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $this->linkBoardToEvent($board->id, 42);
        $this->assertNotNull($service->findLinkedBoardLink(42, Role::CHIEF, 'chief@example.com', 1));

        $service->close($board->id, 3);
        $this->assertNull($service->findLinkedBoardLink(42, Role::CHIEF, 'chief@example.com', 1));

        $service->archive($board->id, 3);
        $this->assertNull($service->findLinkedBoardLink(42, Role::CHIEF, 'chief@example.com', 1));
        // Still linked, though: the calendar's « create one » offer stays off.
        $this->assertTrue($service->hasLinkedBoard(42));
    }

    /** A board created by hand defaults to the animators (issue #833). */
    public function testTheDefaultAccessModeIsAnimators(): void
    {
        $this->assertSame('animators', \Modules\Retro\Repository\Board::DEFAULT_ACCESS_MODE);
    }

    public function testAnUnknownAccessModeIsRefused(): void
    {
        $this->expectException(RetroException::class);
        $this->expectExceptionMessage("Mode d'accès invalide.");

        $this->service()->create('Camp', null, '2026-07-15', 'everyone', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
    }

    /**
     * Issue #833: frozen from the first vote — server-side, whatever the
     * form sends, since votes keyed by account and by cookie can never be
     * matched to each other.
     */
    public function testTheAccessModeCannotChangeOnceAVoteExists(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $this->assertFalse($service->isAccessModeLocked($board));

        $commentId = (new \Modules\Retro\Repository\CommentRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create($board->id, 'good', 'Top');
        (new \Modules\Retro\Repository\VoteRepository($this->pdo))->create($commentId, $board->id, 'h1', 'b1', 1);
        $this->assertTrue($service->isAccessModeLocked($board));

        try {
            $service->update($board->id, 'Camp', null, '2026-07-15', 'animators', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
            $this->fail('The access mode changed after a vote.');
        } catch (RetroException $e) {
            $this->assertSame(BoardService::ACCESS_MODE_LOCKED_MESSAGE, $e->getMessage());
        }
        $this->assertSame('public', $this->boardRepository->findById($board->id)->accessMode);

        // Everything else still saves, the mode kept as it is.
        $updated = $service->update($board->id, 'Camp revu', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);
        $this->assertSame('Camp revu', $updated->title);
    }

    public function testTheAccessModeChangesFreelyBeforeTheFirstVote(): void
    {
        $service = $this->service();
        $board = $service->create('Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $updated = $service->update($board->id, 'Camp', null, '2026-07-15', 'identified', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3);

        $this->assertSame('identified', $updated->accessMode);
    }

    private function linkBoardToEvent(int $boardId, int $eventId): void
    {
        $stmt = $this->pdo->prepare('UPDATE retro_boards SET calendar_event_id = ? WHERE id = ?');
        $stmt->execute([$eventId, $boardId]);
    }

    /** The results go to the account itself or to the staff, not to a free address (#1934). */
    public function testTheNotificationAddressMustBeOnesOwnOrTheStaffs(): void
    {
        $create = fn(bool $enabled, string $address): \Modules\Retro\Repository\Board => $this->service()->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            $enabled, $address, 'chief@example.com'
        );

        $this->assertSame('Chief@example.com', $create(true, 'Chief@example.com')->closeNotifyEmail);
        $board = $create(false, 'dehors@exemple.org');
        $this->assertFalse($board->closeNotifyEnabled, 'an address nobody writes to is not checked');

        try {
            $create(true, 'dehors@exemple.org');
            $this->fail('a stranger\'s address is refused at creation');
        } catch (RetroException $e) {
            $this->assertSame(\Modules\Retro\Service\NotifyAddressPolicy::REFUSED, $e->getMessage());
        }
        $this->expectException(RetroException::class);
        $this->service()->update(
            $board->id, 'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'dehors@exemple.org', 'chief@example.com'
        );
    }

    public function testAnEditIsJournaledWithoutTheAddress(): void
    {
        $service = $this->service();
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3
        );

        $service->update(
            $board->id, 'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );

        $context = (string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'board_updated' AND user_account_id = 3"
        )->fetchColumn();
        $this->assertSame(
            ['board_id' => $board->id, 'notify_address_changed' => true],
            json_decode($context, true)
        );
    }

    /** Reopening and closing in a loop writes once a day and asks the AI once per content (#1934). */
    public function testClosingInALoopSendsOneMessageAndOneQuestionToTheAi(): void
    {
        $asked = 0;
        $summaryService = $this->createStub(SummaryService::class);
        $summaryService->method('isAvailable')->willReturn(true);
        $summaryService->method('generate')->willReturnCallback(static function () use (&$asked): string {
            return '- Résumé ' . ++$asked;
        });
        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->once())->method('send')->with($this->identicalTo('chief@example.com'));
        $service = $this->service(null, null, $summaryService, $mailService);
        $board = $service->create(
            'Camp', null, '2026-07-15', 'public', 'unlimited', 5, true, 140, 'none', Role::CHIEF, 3,
            true, 'chief@example.com', 'chief@example.com'
        );
        $comments = new CommentRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $comments->create($board->id, 'good', 'Super ambiance');

        for ($i = 0; $i < 3; $i++) {
            $closed = $service->close($board->id, 3);
            $this->assertSame('- Résumé 1', $closed->aiSummary);
            $service->reopen($board->id, 3);
        }
        $this->assertSame(1, $asked);

        $comments->create($board->id, 'good', 'Et la météo');
        $this->assertSame('- Résumé 2', $service->close($board->id, 3)->aiSummary, 'new comments, new summary');
    }
}
