<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Scheduler\TaskCapabilities;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\InboundMail\Api\InboundMailInterface;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\InboundMailService;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Mail\RentalMessageConsumer;
use Modules\Rental\Service\RentalRetentionService;
use Modules\Rental\Task\PurgeRentalBookingsHandler;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\InboundMailTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * #1682: the retention purge takes a booking's mail with it, whether or not
 * `inbound_mail` is enabled when it runs.
 *
 * A disabled module keeps its data and its schema, so the messages that
 * were attached to a booking while the module was on are still there when
 * the booking's retention expires. The purge used to resolve the module
 * through `TaskContext::getOptional()`, which answers null for a disabled
 * module, and so skipped the call: the message and its attachment outlived
 * the booking, with no deadline left to erase them.
 *
 * Real services all the way down, not a stub of `purgeReference()`: what
 * matters is that the rows and the file really disappear.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PurgeRentalBookingsDisabledInboundMailTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        InboundMailTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->storagePath = sys_get_temp_dir() . '/purge-disabled-mail-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath . '/inbound_mail', 0777, true);

        $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            'rental',
            RentalRetentionService::SETTING_RETENTION_YEARS,
            '7',
            'number',
            'Rétention',
            'Années.',
        ]);

        foreach ([['2017-2018', '2017-09-01', '2018-08-31'], ['2018-2019', '2018-09-01', '2019-08-31']] as $year) {
            $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
                ->execute($year);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/inbound_mail/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/inbound_mail');
        @rmdir($this->storagePath);
    }

    /**
     * @param string[] $enabledModuleIds
     */
    private function contextWith(array $enabledModuleIds): TaskContext
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn($enabledModuleIds);
        $moduleManager->method('isInstalled')->willReturn(true);
        $capabilities = new TaskCapabilities($moduleManager);
        $capabilities->register(
            InboundMailInterface::class,
            'inbound_mail',
            fn (): object => new InboundMailService(
                new InboundMessageRepository($this->pdo, $this->encryption),
                new InboundMailboxRepository($this->pdo, $this->encryption),
                new FileRepository($this->pdo),
                null,
                null,
                null,
                new \Core\File\EncryptedFileStorageService(
                    new FileRepository($this->pdo),
                    $this->encryption,
                    $this->storagePath
                )
            )
        );

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storagePath,
            null,
            $capabilities
        );
    }

    /**
     * A booking whose retention has long run out, with one message and one
     * attachment file attached to it. Fictitious data throughout.
     *
     * @return array{messageId: int, fileId: int}
     */
    private function expiredBookingWithMail(): array
    {
        $assetId = (new RentalAssetRepository($this->pdo, $this->encryption))
            ->create('Local', 'Local Saint-Georges', 'local-saint-georges', 60, 1, '18:00', '11:00', null, true);
        $bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $created = $bookings->create(
            $assetId,
            'LOC-K7Q2M4',
            '2018-10-05',
            '2018-10-07',
            1,
            20,
            null,
            [
                'name' => 'Jeanne Martin',
                'email' => 'jeanne@example.be',
                'phone' => '+32 495 11 22 33',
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
            new \DateTimeImmutable('2018-10-05 10:00:00')
        );
        $bookings->setStatus($created['id'], BookingStatus::CLOSED, new \DateTimeImmutable('2018-10-05 10:00:00'));

        $messages = new InboundMessageRepository($this->pdo, $this->encryption);
        $mailboxId = (new InboundMailboxRepository($this->pdo, $this->encryption))
            ->create(ProviderType::IMAP, 'imap.test', 993, 'ssl', 'locations@unite.be', 'secret', ['INBOX'], true);
        $messageId = $messages->create(
            mailboxId: $mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: 10,
            messageId: 'msg-1@example.be',
            inReplyTo: null,
            subject: 'Demande',
            fromEmail: 'jeanne@example.be',
            fromName: 'Jeanne Martin',
            bodyText: 'Bonjour',
            bodyHtml: '<p>Bonjour</p>',
            sentAt: new \DateTimeImmutable('2018-10-01 09:30:00')
        );
        $messages->addLink($messageId, RentalMessageConsumer::CONSUMER_ID, 'LOC-K7Q2M4', LinkOrigin::REFERENCE);

        $relative = 'inbound_mail/' . bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($this->storagePath . '/' . $relative, '%PDF-1.4');
        $fileId = (new FileRepository($this->pdo))
            ->create($relative, 'contrat.pdf', 'application/pdf', 8, 'identified', 'inbound_mail', null);
        $messages->addAttachment($messageId, $fileId, 'contrat.pdf', 'application/pdf', 8, str_repeat('a', 64));

        return ['messageId' => $messageId, 'fileId' => $fileId];
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    public function testThePurgeTakesTheMailWithItWhileInboundMailIsDisabled(): void
    {
        $mail = $this->expiredBookingWithMail();
        $this->assertSame(1, $this->rows('inbound_messages'));

        (new PurgeRentalBookingsHandler())->handle([], $this->contextWith(['rental']));

        $this->assertSame(0, $this->rows('rental_bookings'), 'the booking is purged');
        $this->assertSame(0, $this->rows('inbound_messages'), 'its message does not outlive it');
        $this->assertSame(0, $this->rows('inbound_message_links'));
        $this->assertSame(0, $this->rows('inbound_message_attachments'));
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM files WHERE id = ' . $mail['fileId'])->fetchColumn()
        );
    }

    public function testThePurgeTakesTheMailWithItWhileInboundMailIsEnabled(): void
    {
        $this->expiredBookingWithMail();

        (new PurgeRentalBookingsHandler())->handle([], $this->contextWith(['rental', 'inbound_mail']));

        $this->assertSame(0, $this->rows('rental_bookings'));
        $this->assertSame(0, $this->rows('inbound_messages'));
    }
}
