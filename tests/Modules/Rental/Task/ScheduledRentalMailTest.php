<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Cookie\CookieConsentService;
use Core\Database\Connection;
use Core\Database\MigrationRunner;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Module\ModuleRegistryRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerRunner;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\EncryptionService;
use Core\Security\HtmlSanitizer;
use Core\Security\Role;
use Core\Security\UserAccountRepository;
use Core\View\MenuBuilder;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\InboundMailInterface;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Client\FakeMailboxClient;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\AnalysisResultApplier;
use Modules\InboundMail\Service\AttachmentPolicy;
use Modules\InboundMail\Service\MailboxClientFactory;
use Modules\InboundMail\Service\MailboxErrorFormatter;
use Modules\InboundMail\Service\MailboxSyncService;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Service\MessageContentSanitizer;
use Modules\InboundMail\Service\ReplyAddressService;
use Modules\InboundMail\Task\AnalyzeStoredMessagesHandler;
use Modules\InboundMail\Task\SyncMailboxesHandler;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\RentalMessageConsumer;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Task\SendRentalRemindersHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The rental mail on the SCHEDULED path, through the graph
 * `public/scheduler-bootstrap.php` really builds (issue #1475).
 *
 * Both halves of the bug were invisible from every test that wires its
 * services by hand: the reminders went out without the signed reply address
 * and without their Message-ID remembered, because the handler built its
 * mail service without the inbound-mail capability; and the re-run that
 * follows a decision found no consumer, because the scheduler's capability
 * was built without its registry. Nothing failed and nothing was journalled
 * — the renter's answer simply landed nowhere, and the older mail of a
 * sender stayed unattributed. So these tests call the real bootstrap, run
 * the real handlers it registers or auto-resolves, and only stand in for
 * the mailbox and the outgoing transport.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class ScheduledRentalMailTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private SchedulerRunner $runner;
    private TaskContext $context;
    private RentalBookingRepository $bookingRepository;
    private InboundMailboxRepository $mailboxRepository;
    private InboundMessageRepository $messageRepository;
    private FakeMailboxClient $client;
    private int $mailboxId;
    private int $assetId;
    private string $storagePath;

    /** @var list<array{to: string, replyTo: ?string, headers: array<string, string>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        if (!defined('SCOUTMAGIC_ENTRYPOINT')) {
            define('SCOUTMAGIC_ENTRYPOINT', true);
        }
        require_once dirname(__DIR__, 4) . '/public/scheduler-bootstrap.php';

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        InboundMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $this->storagePath = sys_get_temp_dir() . '/scheduled-rental-mail-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath, 0777, true);

        // The bootstrap's own reading of which modules run, as in
        // Tests\Core\Scheduler\SchedulerBootstrapTest.
        $migrationRunner = $this->createStub(MigrationRunner::class);
        $migrationRunner->method('migrate')->willReturn(new \Core\Database\MigrationResult([], []));
        $moduleManager = new ModuleManager(
            dirname(__DIR__, 4) . '/modules',
            $settingService,
            new CookieConsentService(),
            new MenuBuilder(Role::SUPERADMIN),
            new ModuleRegistryRepository($this->pdo),
            $journalService,
            new Router()
        );
        foreach (['rental', 'inbound_mail'] as $moduleId) {
            $this->pdo->exec(
                "INSERT INTO module_registry (module_id, enabled, installed_version) VALUES ('{$moduleId}', 1, '999.0.0')"
            );
        }
        $moduleManager->loadEnabledModules();

        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(
            function (
                string $to,
                string $subject,
                string $html,
                string $text,
                ?string $replyTo = null,
                array $attachments = [],
                ?string $fromAddress = null,
                ?string $fromName = null,
                array $headers = []
            ): void {
                $this->sent[] = ['to' => $to, 'replyTo' => $replyTo, 'headers' => $headers];
            }
        );

        $schedulerRepository = new SchedulerRepository($this->pdo);
        $this->runner = new SchedulerRunner($schedulerRepository, $journalService);
        $this->context = scoutmagicBootstrapScheduler(
            $this->runner,
            new SchedulerService($schedulerRepository),
            $moduleManager,
            Connection::withPdo($this->pdo),
            $this->encryption,
            $mail,
            $journalService,
            $settingService,
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storagePath,
            null
        );

        $this->bookingRepository = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->mailboxRepository = new InboundMailboxRepository($this->pdo, $this->encryption);
        $this->messageRepository = new InboundMessageRepository($this->pdo, $this->encryption);
        $this->client = new FakeMailboxClient();

        // The unit's general box: the one a signed address is minted on,
        // and the one every consumer reads.
        $this->mailboxId = $this->mailboxRepository->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'locations@unite.be',
            'mdp',
            ['INBOX'],
            true,
            // The box the unit reserved to rentals: only there does the
            // address alone file a message (issue #1523).
            \Modules\InboundMail\Api\MailboxPurpose::DEDICATED,
            'rental'
        );
        $this->assetId = (new RentalAssetRepository($this->pdo, $this->encryption))
            ->create('Local', 'Local Saint-Georges', 'local-saint-georges', 60, 1, '18:00', '11:00', null, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->storagePath . '/*') ?: [] as $directory) {
            @rmdir($directory);
        }
        @rmdir($this->storagePath);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /**
     * A confirmed stay four days away: the renter's practical-info e-mail
     * is due today (`ReminderKind::PRACTICAL_INFO`, a week before).
     */
    private function bookingArrivingSoon(): RentalBooking
    {
        $today = new \DateTimeImmutable('today');
        $received = $today->modify('-30 days');
        $created = $this->bookingRepository->create(
            $this->assetId,
            'LOC-K7Q2M4',
            $today->modify('+4 days')->format('Y-m-d'),
            $today->modify('+7 days')->format('Y-m-d'),
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => null,
                'organisation' => 'Les Scouts de Nulle Part',
                'purpose' => null,
                'comment' => null,
            ],
            null,
            null,
            null,
            'v1',
            str_repeat('0', 64),
            'v1',
            str_repeat('0', 64),
            $received
        );
        $this->bookingRepository->setStatus($created['id'], BookingStatus::CONFIRMED, $received);
        $booking = $this->bookingRepository->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    private function deliver(int $uid, string $subject, string $from, string $to, array $extraHeaders = []): void
    {
        $this->client->addRawMessage('INBOX', $uid, InboundMailTestHelper::rawMessage(array_merge([
            // Vouched for by the receiving server (issue #1121): a decision
            // about a message nobody vouched for teaches nothing.
            'Authentication-Results' => 'mx.unite.be; dmarc=pass header.from=' . substr($from, strrpos($from, '@') + 1),
            'From' => '<' . $from . '>',
            'To' => $to,
            'Subject' => $subject,
            'Message-ID' => '<' . $uid . '-' . bin2hex(random_bytes(4)) . '@groupe.example>',
            'Date' => (new \DateTimeImmutable('-2 days'))->modify('+' . $uid . ' minutes')->format(\DATE_RFC2822),
            'Content-Type' => 'text/plain; charset=UTF-8',
        ], $extraHeaders), 'Bonjour,'));
    }

    /**
     * The consumer registry a handler the bootstrap registered was given.
     */
    private function registryOf(string $taskKey, string $handlerClass): MessageConsumerRegistry
    {
        /** @var array<string, \Closure(TaskContext): TaskHandlerInterface> $factories */
        $factories = (new \ReflectionProperty(SchedulerRunner::class, 'handlerFactories'))->getValue($this->runner);
        $handler = ($factories['inbound_mail::' . $taskKey])($this->context);
        $this->assertInstanceOf($handlerClass, $handler);
        $registry = (new \ReflectionProperty($handlerClass, 'consumerRegistry'))->getValue($handler);
        $this->assertInstanceOf(MessageConsumerRegistry::class, $registry);

        return $registry;
    }

    /**
     * The box read through the SCHEDULED registry — the consumers the
     * synchronisation task is built with. Only the IMAP client is a
     * stand-in.
     */
    private function sync(): void
    {
        $factory = new MailboxClientFactory();
        $factory->register(ProviderType::FAKE, $this->client);
        $mailbox = $this->mailboxRepository->findById($this->mailboxId);
        $this->assertNotNull($mailbox);

        (new MailboxSyncService(
            $this->mailboxRepository,
            $this->messageRepository,
            $this->registryOf(SyncMailboxesHandler::TASK_KEY, SyncMailboxesHandler::class),
            new MessageContentSanitizer(new HtmlSanitizer()),
            new AttachmentPolicy(),
            new MailboxErrorFormatter(),
            $factory,
            new AnalysisResultApplier($this->messageRepository),
            \Tests\Support\EncryptingUploads::handler(new FileRepository($this->pdo), $this->storagePath),
            null,
            null,
            null,
            new ReplyAddressService($this->mailboxRepository, $this->encryption)
        ))->syncMailbox($mailbox, new \DateTimeImmutable());
    }

    private function inboundMail(): InboundMailInterface
    {
        $inboundMail = $this->context->getOptional(InboundMailInterface::class);
        $this->assertNotNull($inboundMail);

        return $inboundMail;
    }

    /**
     * @return array<string, LinkOrigin> subject => how it was filed
     */
    private function filedOn(RentalBooking $booking): array
    {
        $filed = [];
        foreach ($this->inboundMail()->findForReference(RentalMessageConsumer::CONSUMER_ID, $booking->reference) as $message) {
            $filed[$message->subject] = $message->linkOrigin;
        }
        ksort($filed);

        return $filed;
    }

    // ── The reminders (first half of #1475) ─────────────────────────────

    public function testAReminderTheTaskSendsCarriesTheSignedReplyAddressOfItsBooking(): void
    {
        $booking = $this->bookingArrivingSoon();

        // Exactly as the scheduler runs it: auto-resolved from the
        // manifest with no argument, handed the bootstrap's context.
        (new SendRentalRemindersHandler())->handle([], $this->context);

        $this->assertCount(1, $this->sent, 'the practical-info e-mail goes out');
        $this->assertSame('jeanne@example.be', $this->sent[0]['to']);
        $replyTo = $this->sent[0]['replyTo'];
        $this->assertNotNull($replyTo, 'a reminder sent by the task carries the signed reply address');
        $addressed = (new ReplyAddressService($this->mailboxRepository, $this->encryption))->resolve([$replyTo]);
        $this->assertNotNull($addressed, 'the address is one this site signed');
        $this->assertSame(RentalMessageConsumer::CONSUMER_ID, $addressed->consumerId);
        $this->assertSame($booking->reference, $addressed->businessReference);
    }

    public function testTheRentersAnswersToATaskReminderFileThemselvesOnTheBooking(): void
    {
        $booking = $this->bookingArrivingSoon();
        (new SendRentalRemindersHandler())->handle([], $this->context);
        $this->assertCount(1, $this->sent);
        $replyTo = $this->sent[0]['replyTo'];
        $messageId = $this->sent[0]['headers']['Message-ID'] ?? '';
        $this->assertNotSame('', $messageId);

        // Two answers nothing else would file: a stranger to the booking,
        // no reference in the subject. One was sent to the signed address;
        // the other only answers the reminder's Message-ID.
        $this->deliver(10, 'Les clés', 'tresorier@groupe.example', (string) $replyTo);
        $this->deliver(11, 'Le contrat signé', 'secretaire@groupe.example', 'locations@unite.be', [
            'In-Reply-To' => $messageId,
        ]);
        $this->sync();

        $this->assertSame(
            ['Le contrat signé' => LinkOrigin::THREAD, 'Les clés' => LinkOrigin::REPLY_ADDRESS],
            $this->filedOn($booking),
            'the reply address resolves, and the Message-ID was remembered'
        );
    }

    // ── The re-run after a decision (second half of #1475) ──────────────

    public function testAfterTheDeferredPassFilesAMessageTheSendersEarlierMailFollows(): void
    {
        // Three messages from the group's treasurer, an address the
        // booking does not know: none is filed on arrival.
        $booking = $this->bookingArrivingSoon();
        $this->deliver(10, 'Question 1', 'tresorier@groupe.example', 'locations@unite.be');
        $this->deliver(11, 'Question 2', 'tresorier@groupe.example', 'locations@unite.be');
        $this->deliver(12, 'Question 3', 'tresorier@groupe.example', 'locations@unite.be');
        $this->sync();
        $this->assertSame([], $this->filedOn($booking));

        // The two older ones were read by an earlier hourly pass; the
        // newest is what this one reads.
        $ids = $this->pdo->query('SELECT id FROM inbound_messages ORDER BY imap_uid')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(3, $ids);
        $now = new \DateTimeImmutable();
        $this->messageRepository->markStoredAnalysisDone((int) $ids[0], $now);
        $this->messageRepository->markStoredAnalysisDone((int) $ids[1], $now);

        // The deferred pass the bootstrap registers, run for real. The one
        // stand-in is the model's answer: a consumer under the rental id
        // that files the newest message as « ai », the decision
        // `BookingChoiceByModel` makes when the connector is configured.
        // Everything after it — the association written, the real rental
        // consumer told, the address learned, the re-run through the
        // capability — is the scheduled graph's own.
        $registry = $this->registryOf(AnalyzeStoredMessagesHandler::TASK_KEY, AnalyzeStoredMessagesHandler::class);
        $registry->register(new FakeMessageConsumer(
            RentalMessageConsumer::CONSUMER_ID,
            onAnalyzeStored: static fn(InboundMessage $message): AnalysisResult => $message->subject === 'Question 3'
                ? AnalysisResult::linkedTo(RentalMessageConsumer::CONSUMER_ID, $booking->reference, LinkOrigin::AI)
                : AnalysisResult::nothing()
        ));
        $handler = new AnalyzeStoredMessagesHandler(
            $registry,
            new \Modules\InboundMail\Service\AnalysisJournal(new JournalService(new JournalRepository($this->pdo)))
        );
        $handler->handle([], $this->context);

        $this->assertSame(
            ['Question 1' => LinkOrigin::SENDER, 'Question 2' => LinkOrigin::SENDER, 'Question 3' => LinkOrigin::AI],
            $this->filedOn($booking),
            'the earlier messages of the sender are attached on the scheduled path'
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'rental_mail_reanalysis_skipped'"
            )->fetchColumn()
        );
    }
}
