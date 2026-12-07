<?php

declare(strict_types=1);

namespace Tests\Core\Support\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Security\SecretManager;
use Core\Statistics\InstallationIdentityService;
use Core\Statistics\StatisticsTransportResponse;
use Core\Support\LogTokenRedaction;
use Core\Support\SupportPackageState;
use Core\Support\Task\SendTicketArchiveHandler;
use Core\Support\Ticket\ArchiveTransportInterface;
use Core\Support\Ticket\SupportArchiveSender;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Records the archive upload instead of making it. Declared here rather
 * than shared: the PSR-4 autoloader maps Tests\ to one file per class.
 */
final class HandlerRecordingArchiveTransport implements ArchiveTransportInterface
{
    /** @var list<array{url: string, bytes: string}> */
    public array $calls = [];

    public function __construct(private ?StatisticsTransportResponse $response = null)
    {
    }

    public function postArchive(string $url, string $bytes, string $bearerToken, string $userAgent): StatisticsTransportResponse
    {
        $this->calls[] = ['url' => $url, 'bytes' => $bytes];

        return $this->response ?? StatisticsTransportResponse::response(200, '{"status":"accepted"}');
    }
}

/**
 * The task that waits for a ticket's diagnostic archive.
 *
 * Opening a support ticket transmits the archive without asking a second
 * time, so « on est sûr de tout recevoir ». Generating one takes seconds
 * to minutes and belongs nowhere near a form submission: the controller
 * queues the generation, and this handler waits for its result.
 *
 * **Waiting is the whole behaviour, and waiting is what goes wrong.** A
 * task that re-queues itself while a condition is unmet has exactly two
 * failure modes, and both are silent:
 *
 * - it gives up too early, and the ticket arrives with nothing attached;
 * - it never gives up, and becomes a task nobody notices has been failing
 *   since March.
 *
 * Measured at 0 %: nothing in the repository ran a line of it. The bound
 * below — ten attempts a minute apart, then one journal line saying the
 * archive is still to send by hand — is pinned here so that neither end
 * of it can be tuned away by accident.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SendTicketArchiveHandlerTest extends TestCase
{
    private const REFERENCE = 'SUP-2026-0042';

    private \PDO $pdo;
    private SettingService $settingService;
    private ?string $storagePath = null;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settingService = new SettingService(new SettingRepository($this->pdo));
    }

    protected function tearDown(): void
    {
        if ($this->storagePath !== null) {
            self::removeTree(dirname($this->storagePath));
        }
    }

    // ── nothing to wait for ───────────────────────────────────────────

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function payloadsWithoutAReference(): array
    {
        return [
            'no reference at all' => [[]],
            'an empty one' => [['reference' => '']],
            'not a string' => [['reference' => 42]],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('payloadsWithoutAReference')]
    public function testWithoutATicketToAttachToTheTaskEndsQuietly(array $payload): void
    {
        (new SendTicketArchiveHandler())->handle($payload, $this->context());

        $this->assertSame([], $this->retries(), 'There is nothing to come back for.');
        $this->assertSame([], $this->journal());
    }

    // ── still being waited for (issue #1613) ──────────────────────────

    private function scheduler(): \Core\Scheduler\SchedulerService
    {
        return new \Core\Scheduler\SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo));
    }

    private function waiting(string $reference = self::REFERENCE): bool
    {
        return SendTicketArchiveHandler::isWaitingFor($this->scheduler(), $this->settingService, $reference);
    }

    /** Queues a look the way the support page does, under the ticket's reference. */
    private function queueLook(string $reference, int $delaySeconds = 60, ?int $generatedAfter = null): int
    {
        return $this->scheduler()->scheduleAfter(
            'core',
            SendTicketArchiveHandler::TASK_KEY,
            $delaySeconds,
            array_filter(
                ['reference' => $reference, 'attempt' => 1, 'generated_after' => $generatedAfter],
                static fn (mixed $value): bool => $value !== null
            ),
            $reference
        );
    }

    public function testAQueuedLookForThisTicketMeansItsArchiveIsStillWaitedFor(): void
    {
        $this->queueLook(self::REFERENCE);

        $this->assertTrue($this->waiting());
    }

    /** The archive in place is the old one: the new one is still being built. */
    public function testAnOldPackageStillInPlaceMeansTheNewOneIsWaitedFor(): void
    {
        $this->receiverThatAcceptsArchives();
        $ticketOpenedAt = time() - 30;
        $this->storeArchive('PK-old-archive', new \DateTimeImmutable('-5 days'));
        $this->queueLook(self::REFERENCE, 60, $ticketOpenedAt);

        $this->assertTrue($this->waiting());
    }

    /**
     * The new package exists and the SEND is what keeps failing (a network
     * hiccup, a 5xx): the task re-queues itself, yet the archive is fresh,
     * a hand resend sends the right one, and « en cours de génération »
     * would be false.
     */
    public function testOnceTheNewPackageExistsALookRetryingTheSendIsNotAGeneration(): void
    {
        $this->receiverThatAcceptsArchives();
        $ticketOpenedAt = time() - 120;
        $this->storeArchive('PK-new-archive', new \DateTimeImmutable('@' . ($ticketOpenedAt + 60)));
        $this->queueLook(self::REFERENCE, 60, $ticketOpenedAt);

        $this->assertFalse($this->waiting());
    }

    /** A ticket opened with no archive at all: the first one is awaited until it exists. */
    public function testWithNoPackageAtAllTheFirstOneIsWaitedFor(): void
    {
        $this->queueLook(self::REFERENCE);

        $this->assertTrue($this->waiting());
    }

    /** A hand resend got there first: the task does not send the same archive a second time. */
    public function testAnArchiveAlreadyTransmittedForTheTicketIsNotSentAgain(): void
    {
        $transport = $this->receiverThatAcceptsArchives();
        $this->storeArchive('PK-archive', new \DateTimeImmutable('-1 minute'));
        $this->settingService->setInternal(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING, self::REFERENCE);

        (new SendTicketArchiveHandler($transport))->handle(
            ['reference' => self::REFERENCE, 'attempt' => 4],
            $this->context()
        );

        $this->assertSame([], $transport->calls, 'the archive is on its way already');
        $this->assertSame([], $this->retries(), 'and the chain ends there');
    }

    public function testALookThatIsRunningIsWaitedForToo(): void
    {
        $id = $this->queueLook(self::REFERENCE);
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'processing' WHERE id = {$id}");

        $this->assertTrue($this->waiting());
    }

    /** Sent, given up on, failed: nothing waits any more, and the hand retry is back. */
    public function testALookThatIsOverIsNotWaitedFor(): void
    {
        foreach (['done', 'failed', 'canceled'] as $status) {
            $this->pdo->exec('DELETE FROM scheduled_actions');
            $id = $this->queueLook(self::REFERENCE);
            $this->pdo->exec("UPDATE scheduled_actions SET status = '{$status}' WHERE id = {$id}");

            $this->assertFalse(
                $this->waiting(),
                "a look that is {$status}"
            );
        }
    }

    public function testAnotherTicketsLookIsNotThisOnes(): void
    {
        $this->queueLook('SUP-2026-0099');

        $this->assertFalse($this->waiting());
        $this->assertFalse($this->waiting(''));
    }

    /** Nothing runs the tasks: the button must not stay hidden for good. */
    public function testALookLeftOverdueForHalfAnHourIsNoLongerWaitedFor(): void
    {
        $id = $this->queueLook(self::REFERENCE);
        $grace = SendTicketArchiveHandler::OVERDUE_GRACE_SECONDS;

        $this->pdo->prepare('UPDATE scheduled_actions SET run_at = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable('-' . ($grace - 120) . ' seconds'))->format('Y-m-d H:i:s'), $id]);
        $this->assertTrue(
            $this->waiting(),
            'a look a little overdue is a busy queue'
        );

        $this->pdo->prepare('UPDATE scheduled_actions SET run_at = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable('-' . ($grace + 120) . ' seconds'))->format('Y-m-d H:i:s'), $id]);
        $this->assertFalse(
            $this->waiting(),
            'a look overdue past the grace is a queue nobody runs'
        );
    }

    /** The chain keeps the ticket's reference from look to look, or the page loses it after the first retry. */
    public function testTheRequeuedLookKeepsTheTicketsReference(): void
    {
        (new SendTicketArchiveHandler())->handle(['reference' => self::REFERENCE], $this->context());

        $references = $this->pdo->query(
            "SELECT reference FROM scheduled_actions WHERE task_key = '" . SendTicketArchiveHandler::TASK_KEY . "'"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame([self::REFERENCE], $references);
        $this->assertTrue($this->waiting());
    }

    // ── waiting ───────────────────────────────────────────────────────

    public function testWhileNoPackageExistsTheTaskComesBackForIt(): void
    {
        (new SendTicketArchiveHandler())->handle(['reference' => self::REFERENCE], $this->context());

        $retries = $this->retries();
        $this->assertCount(1, $retries);
        $this->assertSame(self::REFERENCE, $retries[0]['reference']);
        $this->assertSame(2, $retries[0]['attempt'], 'Each look forward is one attempt further.');
    }

    public function testItComesBackAMinuteLaterRatherThanImmediately(): void
    {
        // Derived from the constant, not from the number in it: a delay
        // raised to an hour is as much a regression as one lowered to
        // zero, and only an upper bound catches the first.
        $notAfter = (new \DateTimeImmutable(
            '+' . (SendTicketArchiveHandler::RETRY_SECONDS + 30) . ' seconds'
        ))->format('Y-m-d H:i:s');

        (new SendTicketArchiveHandler())->handle(['reference' => self::REFERENCE], $this->context());

        $runAt = (string) $this->pdo
            ->query("SELECT run_at FROM scheduled_actions WHERE task_key = 'send_ticket_archive'")
            ->fetchColumn();

        $this->assertGreaterThan(
            (new \DateTimeImmutable('+30 seconds'))->format('Y-m-d H:i:s'),
            $runAt,
            'A generation takes minutes; looking again at once only spends the queue.'
        );
        $this->assertLessThanOrEqual($notAfter, $runAt);
    }

    public function testAnAttemptItCannotReadCountsAsTheFirst(): void
    {
        (new SendTicketArchiveHandler())->handle(
            ['reference' => self::REFERENCE, 'attempt' => 'beaucoup'],
            $this->context()
        );

        $this->assertSame(2, $this->retries()[0]['attempt'], 'An unreadable count must not become an endless one.');
    }

    public function testTheAttemptCountCarriesForward(): void
    {
        (new SendTicketArchiveHandler())->handle(
            ['reference' => self::REFERENCE, 'attempt' => 7],
            $this->context()
        );

        $this->assertSame(8, $this->retries()[0]['attempt']);
    }

    // ── giving up, out loud ───────────────────────────────────────────

    public function testAfterTheLastAttemptItStopsComingBack(): void
    {
        (new SendTicketArchiveHandler())->handle(
            ['reference' => self::REFERENCE, 'attempt' => SendTicketArchiveHandler::MAX_ATTEMPTS],
            $this->context()
        );

        $this->assertSame([], $this->retries(), 'A task that retries for ever is one nobody notices has failed.');
    }

    public function testGivingUpSaysSoLoudlyEnoughToBeActedOn(): void
    {
        (new SendTicketArchiveHandler())->handle(
            ['reference' => self::REFERENCE, 'attempt' => SendTicketArchiveHandler::MAX_ATTEMPTS],
            $this->context()
        );

        $entries = $this->journal();
        $this->assertCount(1, $entries);
        $this->assertSame('support_ticket_archive_not_sent', $entries[0]['event_type']);
        $this->assertSame('warning', $entries[0]['level'], 'An archive nobody sent is not routine information.');
        $this->assertStringContainsString(
            self::REFERENCE,
            (string) $entries[0]['context'],
            'The reference is what lets somebody finish the job by hand.'
        );
    }

    /**
     * Ten attempts a minute apart is roughly ten minutes of waiting — long
     * enough for a slow generation, short enough that the ticket is still
     * being read when the answer comes.
     */
    public function testTheWaitIsBoundedToAboutTenMinutes(): void
    {
        $total = SendTicketArchiveHandler::MAX_ATTEMPTS * SendTicketArchiveHandler::RETRY_SECONDS;

        $this->assertGreaterThanOrEqual(5 * 60, $total);
        $this->assertLessThanOrEqual(20 * 60, $total);
    }

    public function testEveryAttemptBeforeTheLastStaysSilent(): void
    {
        for ($attempt = 1; $attempt < SendTicketArchiveHandler::MAX_ATTEMPTS; $attempt++) {
            $this->pdo->exec('DELETE FROM scheduled_actions');
            (new SendTicketArchiveHandler())->handle(
                ['reference' => self::REFERENCE, 'attempt' => $attempt],
                $this->context()
            );
        }

        $this->assertSame([], $this->journal(), 'Still waiting is not yet news.');
    }

    // ── a refusal is not retried (issue #1493) ────────────────────────

    /**
     * A refusal the receiver made on purpose answers the same way ten
     * times, and each try spends the hourly allowance of the address on
     * the receiver's side. The task stops at once and says why.
     */
    public function testAnExplicitRefusalIsNotRetriedAndTheJournalSaysWhy(): void
    {
        $transport = $this->receiverThatAcceptsArchives(
            StatisticsTransportResponse::response(200, '{"status":"refused","reason":"archive_too_large"}')
        );
        $this->storeArchive('PK-archive', new \DateTimeImmutable());

        (new SendTicketArchiveHandler($transport))->handle(
            ['reference' => self::REFERENCE, 'attempt' => 2],
            $this->context()
        );

        $this->assertCount(1, $transport->calls, 'one attempt, not ten');
        $this->assertSame([], $this->retries());
        $byType = [];
        foreach ($this->journal() as $entry) {
            $byType[$entry['event_type']] = json_decode((string) $entry['context'], true);
        }
        $this->assertSame('refused', $byType['support_ticket_archive_not_sent']['last_reason']);
        $this->assertSame('archive_too_large', $byType['support_ticket_archive_not_sent']['receiver_reason']);
        $this->assertSame(2, $byType['support_ticket_archive_failed']['attempt']);
    }

    public function testAWrongSecretIsNotRetriedEither(): void
    {
        $transport = $this->receiverThatAcceptsArchives(StatisticsTransportResponse::response(403, '{"status":"rejected"}'));
        $this->storeArchive('PK-archive', new \DateTimeImmutable());

        (new SendTicketArchiveHandler($transport))->handle(['reference' => self::REFERENCE, 'attempt' => 1], $this->context());

        $this->assertSame([], $this->retries());
        $byType = [];
        foreach ($this->journal() as $entry) {
            $byType[$entry['event_type']] = json_decode((string) $entry['context'], true);
        }
        $this->assertSame('access_denied', $byType['support_ticket_archive_not_sent']['last_reason']);
        $this->assertSame(403, $byType['support_ticket_archive_not_sent']['http_status']);
    }

    /**
     * A server that did not answer, or answered with an error of its own,
     * may answer differently a minute later: that is what the retries are
     * for, and the journal line of the attempt is the only noise.
     */
    public function testAServerErrorIsStillRetried(): void
    {
        $transport = $this->receiverThatAcceptsArchives(StatisticsTransportResponse::response(503, 'maintenance'));
        $this->storeArchive('PK-archive', new \DateTimeImmutable());

        (new SendTicketArchiveHandler($transport))->handle(['reference' => self::REFERENCE, 'attempt' => 2], $this->context());

        $this->assertSame([['reference' => self::REFERENCE, 'attempt' => 3]], $this->retries());
        $events = array_column($this->journal(), 'event_type');
        $this->assertContains('support_ticket_archive_failed', $events);
        $this->assertNotContains('support_ticket_archive_not_sent', $events);
    }

    public function testAnUnreadableAnswerIsStillRetried(): void
    {
        $transport = $this->receiverThatAcceptsArchives(StatisticsTransportResponse::response(200, 'pas du json'));
        $this->storeArchive('PK-archive', new \DateTimeImmutable());

        (new SendTicketArchiveHandler($transport))->handle(['reference' => self::REFERENCE, 'attempt' => 2], $this->context());

        $this->assertSame([['reference' => self::REFERENCE, 'attempt' => 3]], $this->retries());
    }

    public function testTheGiveUpLineCarriesTheLastReason(): void
    {
        $transport = $this->receiverThatAcceptsArchives(StatisticsTransportResponse::response(503, 'maintenance'));
        $this->storeArchive('PK-archive', new \DateTimeImmutable());

        (new SendTicketArchiveHandler($transport))->handle(
            ['reference' => self::REFERENCE, 'attempt' => SendTicketArchiveHandler::MAX_ATTEMPTS],
            $this->context()
        );

        $this->assertSame([], $this->retries());
        foreach ($this->journal() as $entry) {
            if ($entry['event_type'] === 'support_ticket_archive_not_sent') {
                $context = json_decode((string) $entry['context'], true);
                $this->assertSame('server_error', $context['last_reason']);
                $this->assertSame(503, $context['http_status']);

                return;
            }
        }
        $this->fail('the give-up line is missing');
    }

    // ── joining the archive (issue #1481) ─────────────────────────────

    /**
     * The end of the regeneration road: the ticket found an archive too
     * old for it, a new one was generated, and this task joins THAT one.
     */
    public function testTheNewArchiveIsJoinedToTheTicketOnceItExists(): void
    {
        $transport = $this->receiverThatAcceptsArchives();
        $ticketOpenedAt = time() - 120;
        $this->storeArchive('PK-new-archive', new \DateTimeImmutable('@' . ($ticketOpenedAt + 60)));

        (new SendTicketArchiveHandler($transport))->handle(
            ['reference' => self::REFERENCE, 'attempt' => 3, 'generated_after' => $ticketOpenedAt],
            $this->context()
        );

        $this->assertCount(1, $transport->calls);
        $this->assertStringEndsWith('/' . self::REFERENCE . '/archive', $transport->calls[0]['url']);
        $this->assertSame('PK-new-archive', $transport->calls[0]['bytes']);
        $this->assertSame(
            self::REFERENCE,
            (string) $this->settingService->get(SupportArchiveSender::ARCHIVE_REFERENCE_SETTING),
            'the page then reads « Archive transmise » for this ticket'
        );
        $this->assertSame([], $this->retries());
    }

    /**
     * Until the generation has replaced it, the old archive is still the
     * current one — and « a package exists » used to be enough to send it
     * at the first look.
     */
    public function testTheArchiveTheTicketFoundTooOldIsNotTheOneJoined(): void
    {
        $transport = $this->receiverThatAcceptsArchives();
        $ticketOpenedAt = time();
        $this->storeArchive('PK-monday', new \DateTimeImmutable('-5 days'));

        (new SendTicketArchiveHandler($transport))->handle(
            ['reference' => self::REFERENCE, 'attempt' => 1, 'generated_after' => $ticketOpenedAt],
            $this->context()
        );

        $this->assertSame([], $transport->calls, "Monday's archive must not go with Saturday's ticket");
        $payloads = $this->rawRetryPayloads();
        $this->assertCount(1, $payloads);
        $this->assertSame($ticketOpenedAt, $payloads[0]['generated_after'] ?? null, 'the bound travels with every retry');
        $this->assertSame(2, $payloads[0]['attempt'] ?? null);
    }

    /** Without the bound — no archive existed at all — any package will do, as before. */
    public function testWithoutABoundTheArchiveThatExistsIsJoined(): void
    {
        $transport = $this->receiverThatAcceptsArchives();
        $this->storeArchive('PK-first', new \DateTimeImmutable('-2 minutes'));

        (new SendTicketArchiveHandler($transport))->handle(['reference' => self::REFERENCE], $this->context());

        $this->assertCount(1, $transport->calls);
        $this->assertSame('PK-first', $transport->calls[0]['bytes']);
    }

    /**
     * A look queued before the upgrade carries no `generated_after`, and the
     * package in place was built before its logs' tokens were masked: it is
     * waited past like a missing one, never sent, and the give-up line
     * names why.
     */
    public function testAQueuedLookNeverSendsAnArchiveBuiltBeforeTheLogMasking(): void
    {
        $transport = $this->receiverThatAcceptsArchives();
        $this->storeArchive('PK-unmasked', new \DateTimeImmutable('-2 minutes'), '');

        (new SendTicketArchiveHandler($transport))->handle(['reference' => self::REFERENCE, 'attempt' => 1], $this->context());

        $this->assertSame([], $transport->calls);
        $this->assertSame([['reference' => self::REFERENCE, 'attempt' => 2]], $this->retries());

        $this->pdo->exec("DELETE FROM scheduled_actions WHERE task_key = 'send_ticket_archive'");
        (new SendTicketArchiveHandler($transport))->handle(
            ['reference' => self::REFERENCE, 'attempt' => SendTicketArchiveHandler::MAX_ATTEMPTS],
            $this->context()
        );

        $this->assertSame([], $transport->calls);
        $gaveUp = array_values(array_filter(
            $this->journal(),
            static fn (array $row): bool => $row['event_type'] === 'support_ticket_archive_not_sent'
        ));
        $this->assertCount(1, $gaveUp);
        $this->assertStringContainsString(SupportArchiveSender::FAILURE_UNMASKED_ARCHIVE, (string) $gaveUp[0]['context']);
    }

    /** Once the regenerated, masked package replaces it, the same look sends that one. */
    public function testOnceAMaskedPackageReplacesItTheLookSendsIt(): void
    {
        $transport = $this->receiverThatAcceptsArchives();
        $this->storeArchive('PK-masked', new \DateTimeImmutable('-1 minute'));

        (new SendTicketArchiveHandler($transport))->handle(['reference' => self::REFERENCE, 'attempt' => 4], $this->context());

        $this->assertCount(1, $transport->calls);
        $this->assertSame('PK-masked', $transport->calls[0]['bytes']);
    }

    // ── harness ───────────────────────────────────────────────────────

    /**
     * A storage tree with a master key and a secrets file, and the
     * settings a ticket's identity needs — what the real task finds on an
     * installation — plus a receiver that accepts any archive.
     */
    private function receiverThatAcceptsArchives(?StatisticsTransportResponse $answer = null): HandlerRecordingArchiveTransport
    {
        $root = sys_get_temp_dir() . '/scoutmagic-ticket-archive-' . bin2hex(random_bytes(6));
        $this->storagePath = $root . '/storage';
        mkdir($this->storagePath . '/keys', 0700, true);
        mkdir($this->storagePath . '/config', 0700, true);
        $secrets = new SecretManager($this->storagePath . '/keys/master.key', $this->storagePath . '/config/secrets.enc');
        $secrets->generateMasterKey();
        $secrets->writeSecrets([]);

        $this->settingService->register('statistics_destination', 'https://www.scoutmagic.be', 'url', 'L', 'D');
        $this->settingService->register('base_url', 'https://unite-exemple.be', 'url', 'L', 'D');
        InstallationIdentityService::register($this->settingService);
        foreach ([
            SupportPackageState::FILE_ID,
            SupportPackageState::GENERATED_AT,
            SupportPackageState::LOG_REDACTION_VERSION,
            SupportArchiveSender::ARCHIVE_SENT_AT_SETTING,
            SupportArchiveSender::ARCHIVE_REFERENCE_SETTING,
        ] as $key) {
            $this->settingService->register($key, '', 'text', 'L', 'D', null, null, null, false);
        }
        $this->settingService->clearCache();

        return new HandlerRecordingArchiveTransport($answer);
    }

    /**
     * An archive stored and stamped the way SupportPackageService does it —
     * with the log masking version it records, unless $maskedVersion says
     * otherwise ('' for a package built before the masking existed).
     */
    private function storeArchive(
        string $bytes,
        \DateTimeImmutable $generatedAt,
        ?string $maskedVersion = null
    ): void {
        $fileId = (new EncryptedFileStorageService(
            new FileRepository($this->pdo),
            $this->encryption(),
            (string) $this->storagePath
        ))->store($bytes, 'application/zip', 'support.zip', 'core/support', 'superadmin');

        $this->settingService->setInternal(SupportPackageState::FILE_ID, (string) $fileId);
        $this->settingService->setInternal(
            SupportPackageState::GENERATED_AT,
            $generatedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)
        );
        $this->settingService->setInternal(
            SupportPackageState::LOG_REDACTION_VERSION,
            $maskedVersion ?? (string) LogTokenRedaction::VERSION
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rawRetryPayloads(): array
    {
        $rows = $this->pdo
            ->query("SELECT payload FROM scheduled_actions WHERE task_key = 'send_ticket_archive'")
            ->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_map(
            static fn (string $payload): array => (array) json_decode($payload, true),
            $rows
        ));
    }

    private function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            if (is_file($path)) {
                unlink($path);
            }

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }


    /**
     * @return array<int, array{reference: string, attempt: int}>
     */
    private function retries(): array
    {
        $rows = $this->pdo
            ->query("SELECT payload FROM scheduled_actions WHERE task_key = 'send_ticket_archive'")
            ->fetchAll(\PDO::FETCH_COLUMN);

        return array_map(
            static function (string $payload): array {
                $decoded = json_decode($payload, true);

                return [
                    'reference' => (string) ($decoded['reference'] ?? ''),
                    'attempt' => (int) ($decoded['attempt'] ?? 0),
                ];
            },
            $rows
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function journal(): array
    {
        return (new JournalRepository($this->pdo))->search();
    }

    private function context(): TaskContext
    {
        $encryption = $this->encryption();

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settingService,
            new UserAccountRepository($this->pdo, $encryption),
            $this->storagePath ?? sys_get_temp_dir()
        );
    }
}
