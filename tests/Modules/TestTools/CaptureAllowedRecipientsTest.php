<?php

declare(strict_types=1);

namespace Tests\Modules\TestTools;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailPurpose;
use Core\Mail\MailService;
use Core\Mail\MailTransportInterface;
use Modules\TestTools\Mail\CaptureTransport;
use Modules\TestTools\Repository\AllowedRecipientRepository;
use Modules\TestTools\Repository\CapturedEmailRepository;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The allowed recipients (issue #1702): a captured site still delivers a
 * message whose EVERY recipient is on the list, files it anyway, and lets
 * nothing else out — whatever the message's category, whoever sits in its
 * Cc or Bcc.
 *
 * The transport under the capture is always a recording fake: no message
 * in this file goes anywhere near a network.
 */
#[Group('database')]
final class CaptureAllowedRecipientsTest extends TestCase
{
    private const ALLOWED = 'testeur@example.net';
    private const OTHER_ALLOWED = 'qa@example.net';
    private const PARENT = 'parent@example.org';

    private \PDO $pdo;
    private CapturedEmailRepository $repository;
    private AllowedRecipientRepository $allowed;
    private EncryptedFileStorageService $fileStorage;
    private string $tempDir;

    protected function setUp(): void
    {
        TestToolsTestHelper::ensureAutoloadable();

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        TestToolsTestHelper::createTables($this->pdo);

        $encryption = TestToolsTestHelper::encryption();
        $this->repository = new CapturedEmailRepository($this->pdo, $encryption);
        $this->allowed = new AllowedRecipientRepository($this->pdo, $encryption);

        $this->tempDir = sys_get_temp_dir() . '/test_tools_allowed_' . uniqid();
        mkdir($this->tempDir . '/storage', 0700, true);
        $this->fileStorage = new EncryptedFileStorageService(
            new FileRepository($this->pdo),
            $encryption,
            $this->tempDir . '/storage'
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tempDir));
    }

    public function testAnEmptyListLetsNothingOutAndChangesNothing(): void
    {
        foreach ([MailPurpose::Ordinary, MailPurpose::Bulk, MailPurpose::MagicLink] as $purpose) {
            $passThrough = $this->recorder();
            $this->deliver($this->transport($passThrough), $this->message(to: [self::ALLOWED]), $purpose);

            $this->assertSame(0, $passThrough->calls, $purpose->name . ' must be captured with an empty list');
        }

        $this->assertSame(3, $this->repository->countAll());
        foreach ($this->repository->findPage(10, 0) as $email) {
            $this->assertFalse($email->delivered);
        }
    }

    /**
     * @return array<string, array{0: MailPurpose}>
     */
    public static function everyPurpose(): array
    {
        return [
            'an ordinary e-mail' => [MailPurpose::Ordinary],
            'a mailing' => [MailPurpose::Bulk],
            'a sign-in link, its own exemption off' => [MailPurpose::MagicLink],
        ];
    }

    #[DataProvider('everyPurpose')]
    public function testAMessageToAnAllowedAddressLeavesOnceAndIsFiledAsDelivered(MailPurpose $purpose): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();

        $this->deliver($this->transport($passThrough), $this->message(to: [self::ALLOWED]), $purpose);

        $this->assertSame(1, $passThrough->calls, 'one real delivery, never two');
        $this->assertSame($purpose, $passThrough->purpose, 'under its own purpose');
        $this->assertSame([self::ALLOWED], $passThrough->to);
        $this->assertSame(1, $this->repository->countAll(), 'one copy in the sandbox');
        $this->assertTrue($this->repository->findPage(10, 0)[0]->delivered);
    }

    #[DataProvider('everyPurpose')]
    public function testAMessageToAnAddressOffTheListIsOnlyCaptured(MailPurpose $purpose): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();

        $this->deliver($this->transport($passThrough), $this->message(to: [self::PARENT]), $purpose);

        $this->assertSame(0, $passThrough->calls);
        $this->assertFalse($this->repository->findPage(10, 0)[0]->delivered);
    }

    public function testTheSignInExemptionStillLetsALinkOutToAnyoneWhateverTheList(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();

        $this->deliver(
            $this->transport($passThrough, deliversMagicLinks: true),
            $this->message(to: [self::PARENT]),
            MailPurpose::MagicLink
        );
        $this->deliver(
            $this->transport($passThrough, deliversMagicLinks: true),
            $this->message(to: [self::PARENT]),
            MailPurpose::Ordinary
        );

        $this->assertSame(1, $passThrough->calls, 'the link leaves, the ordinary e-mail does not');
        $this->assertSame(MailPurpose::MagicLink, $passThrough->purpose);
    }

    /**
     * @return array<string, array{0: list<string>, 1: list<string>, 2: list<string>, 3: bool}>
     */
    public static function recipientSets(): array
    {
        $a = self::ALLOWED;
        $b = self::OTHER_ALLOWED;
        $p = self::PARENT;

        return [
            'two allowed To' => [[$a, $b], [], [], true],
            'one allowed To, one To off the list' => [[$a, $p], [], [], false],
            'allowed To and Cc' => [[$a], [$b], [], true],
            'allowed To, Cc off the list' => [[$a], [$p], [], false],
            'allowed To and Bcc' => [[$a], [], [$b], true],
            'allowed To, Bcc off the list' => [[$a], [], [$p], false],
            'To off the list, allowed Cc' => [[$p], [$a], [], false],
            'every kind allowed, in another case' => [[strtoupper($a)], [' ' . $b], [ucfirst($a)], true],
        ];
    }

    /**
     * @param list<string> $to
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    #[DataProvider('recipientSets')]
    public function testAMessageLeavesOnlyWhenEveryRecipientIsAllowed(
        array $to,
        array $cc,
        array $bcc,
        bool $leaves
    ): void {
        $this->allowed->replaceAll([self::ALLOWED, self::OTHER_ALLOWED]);
        $passThrough = $this->recorder();
        $mail = $this->message($to, $cc, $bcc);
        $before = $this->recipientsOf($mail);

        $this->deliver($this->transport($passThrough), $mail, MailPurpose::Bulk);

        $this->assertSame($leaves ? 1 : 0, $passThrough->calls);
        $this->assertSame($before, $this->recipientsOf($mail), 'no recipient added, removed or rewritten');
        $this->assertSame(1, $this->repository->countAll(), 'filed once either way');
        $this->assertSame($leaves, $this->repository->findPage(10, 0)[0]->delivered);
    }

    /**
     * An internationalised domain waits in PHPMailer's queue, outside the
     * To, Cc and Bcc lists, until send() decides how to encode it — the
     * check reads the queue too, so such a copy keeps the message captured.
     */
    public function testAnAddressStillQueuedByTheLibraryIsCheckedToo(): void
    {
        if (!PHPMailer::idnSupported()) {
            $this->markTestSkipped('PHPMailer queues internationalised domains only with intl and mbstring.');
        }
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();
        $mail = $this->message(to: [self::ALLOWED]);
        $mail->addBCC('jean@exémple.be');
        $this->assertSame([], $mail->getBccAddresses(), 'precondition: the copy is only queued');

        $this->deliver($this->transport($passThrough), $mail, MailPurpose::Ordinary);

        $this->assertSame(0, $passThrough->calls);
    }

    public function testAMessageWithoutRecipientIsCapturedAndStillFails(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();

        try {
            $this->deliver($this->transport($passThrough), $this->message(to: []), MailPurpose::Ordinary);
            $this->fail('a message with no recipient must still fail');
        } catch (\PHPMailer\PHPMailer\Exception) {
        }

        $this->assertSame(0, $passThrough->calls);
        $this->assertNotNull($this->repository->findPage(10, 0)[0]->errorMessage);
    }

    public function testAListThatCannotBeReadAllowsNobodyAndSaysSo(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $this->pdo->exec('DROP TABLE mail_capture_allowed_recipients');
        $passThrough = $this->recorder();

        $this->deliver($this->transport($passThrough), $this->message(to: [self::ALLOWED]), MailPurpose::Ordinary);

        $this->assertSame(0, $passThrough->calls);
        $this->assertFalse($this->repository->findPage(10, 0)[0]->delivered);
        $entry = $this->pdo->query(
            "SELECT level, description, context FROM event_log
             WHERE event_type = 'mail_capture_allowed_recipients_unreadable'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $this->assertSame('error', $entry['level']);
        $this->assertStringNotContainsString('@', $entry['description'] . $entry['context']);
    }

    /**
     * A mass mailing sends one message per recipient through one transport:
     * the cause is written down once for the run, not once per message,
     * and every one of those messages is still captured.
     */
    public function testAnUnreadableListIsJournaledOncePerTransport(): void
    {
        $this->pdo->exec('DROP TABLE mail_capture_allowed_recipients');
        $passThrough = $this->recorder();
        $transport = $this->transport($passThrough);

        foreach ([self::ALLOWED, self::PARENT, self::ALLOWED] as $recipient) {
            $this->deliver($transport, $this->message(to: [$recipient]), MailPurpose::Ordinary);
        }

        $this->assertSame(0, $passThrough->calls);
        $this->assertCount(3, $this->repository->findPage(10, 0));
        $this->assertSame(1, $this->unreadableEntries());

        $this->deliver($this->transport($passThrough), $this->message(to: [self::ALLOWED]), MailPurpose::Ordinary);

        $this->assertSame(2, $this->unreadableEntries(), 'the next run says it again');
    }

    private function unreadableEntries(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'mail_capture_allowed_recipients_unreadable'"
        )->fetchColumn();
    }

    /**
     * The decision is taken on the blind index alone, never on the
     * ciphertext: an address whose stored copy no longer decrypts is still
     * on the list, and nothing on the send path decrypts it. Pinned so the
     * page's « elle reste appliquée telle quelle » stays true.
     */
    public function testADamagedAddressCopyDoesNotChangeTheDecision(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $this->pdo->exec("UPDATE mail_capture_allowed_recipients SET address = 'abîmé'");
        $passThrough = $this->recorder();

        $this->deliver($this->transport($passThrough), $this->message(to: [self::ALLOWED]), MailPurpose::Ordinary);

        $this->assertSame(1, $passThrough->calls);
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'mail_capture_allowed_recipients_unreadable'"
            )->fetchColumn()
        );
    }

    public function testATransportWithoutAListCapturesEverything(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();

        $this->deliver(
            new CaptureTransport($this->repository, $this->fileStorage, $passThrough),
            $this->message(to: [self::ALLOWED]),
            MailPurpose::Ordinary
        );

        $this->assertSame(0, $passThrough->calls);
    }

    public function testTheListIsReadForEachMessageNotWhenTheTransportIsBuilt(): void
    {
        $passThrough = $this->recorder();
        $transport = $this->transport($passThrough);

        $this->allowed->replaceAll([self::ALLOWED]);
        $this->deliver($transport, $this->message(to: [self::ALLOWED]), MailPurpose::Bulk);
        $this->allowed->replaceAll([]);
        $this->deliver($transport, $this->message(to: [self::ALLOWED]), MailPurpose::Bulk);

        $this->assertSame(1, $passThrough->calls, 'an address taken off the list stops receiving at once');
    }

    public function testARefusedDeliveryToAnAllowedAddressIsFiledAsFailedAndRethrown(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $refusing = new class implements MailTransportInterface {
            public int $calls = 0;

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $this->calls++;
                throw new \PHPMailer\PHPMailer\Exception('SMTP Error: 550 <testeur@example.net> refused');
            }
        };

        try {
            $this->deliver($this->transport($refusing), $this->message(to: [self::ALLOWED]), MailPurpose::Bulk);
            $this->fail('the refusal must reach the caller');
        } catch (\PHPMailer\PHPMailer\Exception) {
        }

        $this->assertSame(1, $refusing->calls, 'tried once, not retried by the sandbox');
        $email = $this->repository->findPage(10, 0)[0];
        $this->assertFalse($email->delivered, 'no « Remis » badge for a message that did not go');
        $this->assertStringNotContainsString(self::ALLOWED, (string) $email->errorMessage);
    }

    public function testAFilingFailureAfterAnAllowedDeliveryDoesNotFailTheSend(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();
        $brokenRepository = new class ($this->pdo, TestToolsTestHelper::encryption()) extends CapturedEmailRepository {
            public function create(
                \DateTimeImmutable $capturedAt,
                string $subject,
                string $recipient,
                string $fromAddress,
                ?string $replyTo,
                int $sizeBytes,
                bool $hasDkim,
                ?int $mimeFileId,
                ?int $bodyHtmlFileId,
                ?int $bodyTextFileId,
                ?string $errorMessage,
                array $attachments,
                bool $delivered = false,
                array $cc = []
            ): int {
                throw new \RuntimeException('database went away for ' . $recipient);
            }
        };
        $transport = new CaptureTransport(
            $brokenRepository,
            $this->fileStorage,
            $passThrough,
            false,
            new JournalService(new JournalRepository($this->pdo)),
            $this->allowed
        );

        $this->deliver($transport, $this->message(to: [self::ALLOWED]), MailPurpose::Bulk);

        $this->assertSame(1, $passThrough->calls);
        $entry = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'mail_capture_delivery_unfiled'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $this->assertSame('error', $entry['level']);
        $this->assertStringNotContainsString(self::ALLOWED, (string) $entry['context']);
    }

    /**
     * Through the real MailService, the way every feature sends: an
     * ordinary e-mail and a mailing to an allowed address leave, the same
     * mailing to a parent does not.
     */
    public function testThroughMailServiceAMailingReachesOnlyTheAllowedAddress(): void
    {
        $this->allowed->replaceAll([self::ALLOWED]);
        $passThrough = $this->recorder();
        $service = new MailService(
            mode: 'local',
            fromAddress: 'noreply@example.be',
            fromName: 'Unité Exemple',
            shortName: '25SV',
            dkimManager: new DkimManager($this->tempDir . '/dkim-empty'),
            dkimSelector: 'mail',
            transport: $this->transport($passThrough)
        );

        foreach ([self::ALLOWED, self::PARENT] as $recipient) {
            $service->send(
                to: $recipient,
                subject: 'Infos camp',
                bodyHtml: '<p>Bonjour</p>',
                bodyText: 'Bonjour',
                purpose: MailPurpose::Bulk
            );
        }

        $this->assertSame(1, $passThrough->calls);
        $this->assertSame([self::ALLOWED], $passThrough->to);
        $this->assertSame(2, $this->repository->countAll());
    }

    private function transport(MailTransportInterface $passThrough, bool $deliversMagicLinks = false): CaptureTransport
    {
        return new CaptureTransport(
            $this->repository,
            $this->fileStorage,
            $passThrough,
            $deliversMagicLinks,
            new JournalService(new JournalRepository($this->pdo)),
            $this->allowed
        );
    }

    /**
     * A pass-through that records what it was handed and assembles the
     * message the way PhpMailerTransport's send() would, minus the network.
     */
    private function recorder(): MailTransportInterface
    {
        return new class implements MailTransportInterface {
            public int $calls = 0;
            public ?MailPurpose $purpose = null;
            /** @var list<string> */
            public array $to = [];

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $this->calls++;
                $this->purpose = $purpose;
                $this->to = array_map(static fn(array $a): string => (string) $a[0], $mail->getToAddresses());
                $mail->preSend();
            }
        };
    }

    private function deliver(CaptureTransport $transport, PHPMailer $mail, MailPurpose $purpose): void
    {
        $transport->deliver($mail, $purpose);
    }

    /**
     * @param list<string> $to
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    private function message(array $to, array $cc = [], array $bcc = []): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom('noreply@example.be', 'Unité Exemple');
        foreach ($to as $address) {
            $mail->addAddress($address);
        }
        foreach ($cc as $address) {
            $mail->addCC($address);
        }
        foreach ($bcc as $address) {
            $mail->addBCC($address);
        }
        $mail->Subject = 'Test';
        $mail->Body = '<p>Test</p>';
        $mail->AltBody = 'Test';
        $mail->isHTML(true);

        return $mail;
    }

    /**
     * @return array{to: list<string>, cc: list<string>, bcc: list<string>}
     */
    private function recipientsOf(PHPMailer $mail): array
    {
        $only = static fn(array $list): array => array_map(static fn(array $a): string => (string) $a[0], $list);

        return [
            'to' => $only($mail->getToAddresses()),
            'cc' => $only($mail->getCcAddresses()),
            'bcc' => $only($mail->getBccAddresses()),
        ];
    }
}
