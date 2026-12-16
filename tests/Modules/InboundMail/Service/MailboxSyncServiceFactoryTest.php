<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\AttachmentOmission;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Client\FakeMailboxClient;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\MailboxClientFactory;
use Modules\InboundMail\Service\MailboxSyncServiceFactory;
use Modules\InboundMail\Service\MessageConsumerRegistry;
use Modules\InboundMail\Service\StorageQuotaService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\FakeMessageConsumer;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * « Relever le courrier maintenant » honours the storage ceiling like the
 * scheduled relève (issue #1489).
 *
 * Both paths assemble their service with `MailboxSyncServiceFactory`, so a
 * service built the way the manual button builds it, against a ceiling that
 * is reached, must do what the scheduled pass does: refuse the attachment's
 * bytes, say so on the message, write `inbound_quota_exceeded` and tell the
 * superadmin. The wiring itself — that both paths do go through the factory
 * — is pinned by `Tests\Architecture\ManualRefreshJournalsLikeTheScheduledSyncTest`.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MailboxSyncServiceFactoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private SettingService $settings;
    private JournalService $journal;
    private InboundMailboxRepository $mailboxes;
    private InboundMessageRepository $messages;
    private FakeMailboxClient $client;
    private MessageConsumerRegistry $registry;
    private string $storagePath;
    private int $mailboxId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            InboundMailTestHelper::createTables($this->pdo);
        }
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->journal = new JournalService(new JournalRepository($this->pdo));
        $this->mailboxes = new InboundMailboxRepository($this->pdo, $this->encryption);
        $this->messages = new InboundMessageRepository($this->pdo, $this->encryption);
        $this->client = new FakeMailboxClient();
        $this->registry = new MessageConsumerRegistry();
        $this->registry->register(new FakeMessageConsumer(
            'rental',
            static fn(CandidateMessage $m): AnalysisResult => AnalysisResult::linkedTo(
                'rental',
                'LOC-K7Q2M4',
                LinkOrigin::REFERENCE
            )
        ));

        $this->storagePath = sys_get_temp_dir() . '/inbound-factory-test-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath, 0777, true);

        $quotaKey = StorageQuotaService::SETTING_QUOTA_MB;
        $this->settings->register($quotaKey, '500', 'number', 'Quota', 'Quota', 'inbound_mail');
        $this->settings->register(
            StorageQuotaService::SETTING_LAST_ALERT,
            '',
            'text',
            'Alerte',
            'Alerte',
            'inbound_mail'
        );
        $this->settings->set(StorageQuotaService::SETTING_QUOTA_MB, '1', 'inbound_mail');

        $this->mailboxId = $this->mailboxes->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'locations@unite.be',
            'un-mot-de-passe',
            ['INBOX'],
            true
        );
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storagePath)) {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
            @rmdir($this->storagePath);
        }
    }

    private function build(?NotificationService $notifications): \Modules\InboundMail\Service\MailboxSyncService
    {
        $clients = new MailboxClientFactory();
        $clients->register(ProviderType::FAKE, $this->client);

        return MailboxSyncServiceFactory::create(
            $this->pdo,
            $this->encryption,
            $this->storagePath,
            $this->settings,
            $this->journal,
            $this->registry,
            $notifications,
            $clients
        );
    }

    private function sync(?NotificationService $notifications): \Modules\InboundMail\Service\SyncOutcome
    {
        $mailbox = $this->mailboxes->findById($this->mailboxId);
        $this->assertNotNull($mailbox);

        return $this->build($notifications)->syncMailbox($mailbox, new \DateTimeImmutable('2027-07-12 10:00:00'));
    }

    /** An older message nobody claims, holding 2 MiB against the 1 MiB ceiling. */
    private function fillTheDisk(): void
    {
        $old = $this->messages->create(
            mailboxId: $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 1,
            messageId: 'vieux@b',
            inReplyTo: null,
            subject: 'Ancien',
            fromEmail: 'paul@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-01-04 09:00:00')
        );
        $this->messages->addAttachment(
            $old,
            4242,
            'ancien.pdf',
            'application/pdf',
            2 * 1024 * 1024,
            str_repeat('a', 64)
        );
    }

    private function receiveAMessageWithAnAttachment(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
        $this->client->addRawMessage('INBOX', 10, implode("\r\n", [
            'From: Jeanne Martin <jeanne@example.be>',
            'Subject: Document',
            'Message-ID: <nouveau@b>',
            'Date: Mon, 12 Jul 2027 09:30:00 +0200',
            'Content-Type: multipart/mixed; boundary="frontier"',
            '',
            '--frontier',
            'Content-Type: text/plain',
            '',
            'Voici le document.',
            '--frontier',
            'Content-Type: application/octet-stream',
            'Content-Disposition: attachment; filename="contrat.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode($pdf),
            '--frontier--',
        ]));
    }

    public function testAReachedCeilingRefusesTheAttachmentNotesItJournalsItAndTellsTheSuperadmin(): void
    {
        $accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $superadmin = $accounts->create('super@test.com')->id;
        $this->pdo->prepare('UPDATE user_accounts SET is_super_admin = 1 WHERE id = ?')->execute([$superadmin]);
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())
            ->method('notify')
            ->with($superadmin, $this->stringContains('stockage'), $this->stringContains('1 Mo'), '/config/settings');

        $this->fillTheDisk();
        $this->receiveAMessageWithAnAttachment();

        $outcome = $this->sync($notifications);

        $this->assertFalse($outcome->isFailure());
        $this->assertSame(1, $outcome->messagesStored);
        $stored = $this->messages->findForReference('rental', 'LOC-K7Q2M4');
        $this->assertCount(1, $stored, 'the message itself is kept');
        $this->assertFalse($stored[0]->hasAttachments(), 'the bytes are refused');
        $this->assertSame(AttachmentOmission::QUOTA_EXCEEDED, $stored[0]->omittedAttachments[0]->reason);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'inbound_quota_exceeded'")
                ->fetchColumn()
        );
    }

    /** The alert's link is a page that exists (issue #1721): a route the front controller registers. */
    public function testTheAlertLinksToTheRegisteredSettingsRoute(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        $this->assertStringContainsString("'/config/settings',", $index);
        $this->assertStringContainsString(
            "'/config/settings'",
            (string) file_get_contents(
                dirname(__DIR__, 4) . '/modules/inbound_mail/src/Service/MailboxSyncServiceFactory.php'
            )
        );
    }

    public function testUnderTheCeilingTheAttachmentIsKeptAndTheArrivalIsJournalled(): void
    {
        $this->settings->set(StorageQuotaService::SETTING_QUOTA_MB, '500', 'inbound_mail');
        $this->receiveAMessageWithAnAttachment();

        $this->sync(null);

        $this->assertGreaterThan(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE category = 'inbound_mail'")->fetchColumn(),
            'the arrival pass leaves its line, as the scheduled relève does (#1406)'
        );
        $this->assertTrue(
            $this->messages->findForReference('rental', 'LOC-K7Q2M4')[0]->hasAttachments(),
            'under the ceiling the attachment is kept'
        );
    }

    /**
     * #1542: the largest message a pass fetches. A value outside 1–1 000
     * falls back to the default rather than lifting the ceiling: the
     * ceiling is what keeps one message from exhausting the host.
     *
     * @return array<string, array{?string, ?int}>
     */
    public static function maxMessageSettings(): array
    {
        return [
            'not set' => [null, null],
            'a value' => ['40', 40],
            'the smallest' => ['1', 1],
            'the largest' => ['1000', 1000],
            'zero' => ['0', null],
            'too large' => ['5000', null],
            'not a number' => ['beaucoup', null],
            'negative' => ['-3', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('maxMessageSettings')]
    public function testTheMessageCeilingIsReadFromTheSetting(?string $stored, ?int $expected): void
    {
        if ($stored !== null) {
            // Registered without module.json's pattern, so a value the
            // settings page would refuse — one written some other way —
            // still reaches the reader under test.
            $this->settings->register('inbound_mail_max_message_mb', '25', 'text', 'Taille', '', 'inbound_mail');
            $this->settings->set('inbound_mail_max_message_mb', $stored, 'inbound_mail');
        }

        $this->assertSame($expected, MailboxSyncServiceFactory::maxMessageMb($this->settings));
    }
}
