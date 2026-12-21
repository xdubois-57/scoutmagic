<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Mail\MessageSource;
use Modules\Rental\Mail\NewMessageNotifier;
use Modules\Rental\Mail\ReplyCall;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\WrittenBy;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalRenterMessageRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Repository\RentalUnreadMessageRepository;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalThreadService;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The booking's message thread (#1966, lot C): what the renter writes on
 * their page, « Écrire au locataire », and the unit-wide « lu » state.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RentalThreadServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $bookings;
    private RentalSentEmailRepository $sentEmails;
    private RentalUnreadMessageRepository $unread;
    private RentalAsset $asset;
    /** @var list<array{to: string, subject: string, html: string, text: string, reply_to: ?string}> */
    private array $mails = [];
    private bool $transportFails = false;
    private int $announced = 0;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->sentEmails = new RentalSentEmailRepository($this->pdo, $this->encryption);
        $this->unread = new RentalUnreadMessageRepository($this->pdo);
        $assets = new RentalAssetRepository($this->pdo, $this->encryption);
        $assetId = $assets->create('Local Saint-Georges', 'Local', 'local-saint-georges', 60, 1, '18:00', '11:00', null, true);
        $asset = $assets->findById($assetId);
        $this->assertNotNull($asset);
        $this->asset = $asset;
    }

    // ── The renter's page messages ──────────────────────────────────────

    public function testAPageMessageIsKeptEncryptedUnreadAndAnnouncedOnce(): void
    {
        $booking = $this->booking();

        $this->service()->postRenterMessage($booking, "  Bonjour,\r\nles clés ?  ", $this->now());

        $messages = (new RentalRenterMessageRepository($this->pdo, $this->encryption))->findForBooking($booking->id);
        $this->assertCount(1, $messages);
        $this->assertSame("Bonjour,\nles clés ?", $messages[0]->body);
        $stored = (string) $this->pdo->query('SELECT body_encrypted FROM rental_booking_renter_messages')->fetchColumn();
        $this->assertStringNotContainsString('clés', $stored);
        $this->assertSame(1, $this->service()->unreadCount($booking));
        $this->assertSame(1, $this->announced);
    }

    public function testAMessageIsPlainTextKeptAsTypedAndNeverMarkup(): void
    {
        $booking = $this->booking();

        $this->service()->postRenterMessage($booking, '<script>alert(1)</script> <b>ok</b>', $this->now());

        // Stored as typed; every view escapes it where it is printed.
        $thread = $this->service()->renterThread($booking);
        $this->assertSame('<script>alert(1)</script> <b>ok</b>', $thread[0]['text']);
    }

    public function testAnEmptyMessageIsRefused(): void
    {
        $this->expectException(RentalException::class);
        $this->service()->postRenterMessage($this->booking(), " \n\t ", $this->now());
    }

    public function testTwoThousandCharactersPassAndOneMoreIsRefused(): void
    {
        $booking = $this->booking();
        $this->service()->postRenterMessage($booking, str_repeat('é', 2000), $this->now());

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('2000 caractères');
        $this->service()->postRenterMessage($booking, str_repeat('é', 2001), $this->now());
    }

    public function testTheRenterIsBoundedPerHour(): void
    {
        $booking = $this->booking();
        for ($i = 0; $i < RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR; $i++) {
            $this->service()->postRenterMessage($booking, 'Message ' . $i, $this->now());
        }

        try {
            $this->service()->postRenterMessage($booking, 'Un de trop', $this->now());
            $this->fail('the eleventh message of the hour must be refused');
        } catch (RentalException $e) {
            $this->assertStringContainsString('réessayez dans une heure', $e->getMessage());
        }
        // An hour later, the renter writes again.
        $this->service()->postRenterMessage($booking, 'Plus tard', $this->now()->modify('+61 minutes'));
        $this->assertSame(RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR + 1, $this->announced);
    }

    // ── « Lu » for the whole unit (D7) ──────────────────────────────────

    public function testReadAndUnreadAreTheUnitsAndCheckedAgainstTheBooking(): void
    {
        $booking = $this->booking();
        $other = $this->booking('LOC-W9Y8X7');
        $this->service()->postRenterMessage($booking, 'Bonjour', $this->now());
        $id = (int) $this->pdo->query('SELECT id FROM rental_booking_renter_messages')->fetchColumn();

        $this->service()->markAllRead($booking);
        $this->assertSame([], $this->service()->unreadCounts([$booking, $other]));

        $this->service()->markUnread($booking, MessageSource::PAGE, $id, $this->now());
        $this->assertSame([$booking->id => 1], $this->service()->unreadCounts([$booking, $other]));

        $this->service()->markRead($booking, MessageSource::PAGE, $id);
        $this->assertSame(0, $this->service()->unreadCount($booking));

        // Another booking's message is not this one's to mark.
        $this->expectException(RentalException::class);
        $this->service()->markUnread($other, MessageSource::PAGE, $id, $this->now());
    }

    public function testAnInboundIdIsRefusedWithoutTheMessageFiledUnderTheBooking(): void
    {
        $this->expectException(RentalException::class);
        $this->service()->markUnread($this->booking(), MessageSource::INBOUND, 77, $this->now());
    }

    // ── « Écrire au locataire » ─────────────────────────────────────────

    public function testWritingSendsAModuleEmailKeptWithItsAuthor(): void
    {
        $booking = $this->booking();

        $this->service()->writeToRenter(
            $booking,
            $this->asset,
            new WrittenBy("Bonjour,\nles clés sont chez le voisin.", 42, null),
            'Marie Dupont',
            $this->now()
        );

        $this->assertCount(1, $this->mails);
        $this->assertSame('jeanne@example.be', $this->mails[0]['to']);
        $this->assertStringContainsString('les clés sont chez le voisin.', $this->mails[0]['text']);
        $this->assertStringContainsString('Marie Dupont', $this->mails[0]['text']);
        // D5, without inbound mail: the page is the one way back.
        $this->assertStringContainsString(ReplyCall::PAGE_ONLY, $this->mails[0]['text']);
        $this->assertStringContainsString(ReplyCall::PAGE_ONLY, $this->mails[0]['html']);

        $logged = $this->sentEmails->findForBooking($booking->id);
        $this->assertCount(1, $logged);
        $this->assertTrue($logged[0]->isWritten());
        $this->assertSame(42, $logged[0]->authorMemberId);
        $this->assertSame("Bonjour,\nles clés sont chez le voisin.", $logged[0]->writtenText);
        $this->assertSame(SentEmail::STATUS_SENT, $logged[0]->status);
    }

    public function testTheWrittenHtmlIsEscaped(): void
    {
        $this->service()->writeToRenter(
            $this->booking(),
            $this->asset,
            new WrittenBy('<a href="https://ailleurs.example">clic</a>', 42, null),
            'Marie Dupont',
            $this->now()
        );

        $this->assertStringNotContainsString('<a href="https://ailleurs.example">', $this->mails[0]['html']);
        $this->assertStringContainsString('&lt;a href=', $this->mails[0]['html']);
    }

    public function testARenterWithoutAnAddressIsNotWrittenTo(): void
    {
        $booking = $this->booking('LOC-A2B3C4', '');

        try {
            $this->service()->writeToRenter($booking, $this->asset, new WrittenBy('Bonjour', 42, null), 'Marie', $this->now());
            $this->fail('no address, no e-mail');
        } catch (RentalException $e) {
            $this->assertStringContainsString('pas d\'adresse e-mail', $e->getMessage());
        }
        $this->assertSame([], $this->mails);
        $this->assertSame([], $this->sentEmails->findForBooking($booking->id));
    }

    public function testAFailedSendIsRecordedThenRethrownAndStaysOnTheRentersPage(): void
    {
        $booking = $this->booking();
        $this->transportFails = true;

        try {
            $this->service()->writeToRenter($booking, $this->asset, new WrittenBy('Bonjour', 42, null), 'Marie', $this->now());
            $this->fail('the failure must reach the manager');
        } catch (MailException) {
            // expected
        }

        $logged = $this->sentEmails->findForBooking($booking->id);
        $this->assertSame(SentEmail::STATUS_FAILED, $logged[0]->status);
        $this->assertSame('Bonjour', $this->service()->renterThread($booking)[0]['text']);
    }

    public function testTheManagersAreBoundedPerBookingAndHour(): void
    {
        $booking = $this->booking();
        for ($i = 0; $i < RentalThreadService::MAX_WRITTEN_PER_HOUR; $i++) {
            $this->service()->writeToRenter($booking, $this->asset, new WrittenBy('M' . $i, 42, null), 'Marie', $this->now());
        }

        $this->expectException(RentalException::class);
        $this->service()->writeToRenter($booking, $this->asset, new WrittenBy('Un de trop', 42, null), 'Marie', $this->now());
    }

    public function testTheManagersThreadNamesTheAuthorAndCarriesThePageMessages(): void
    {
        $booking = $this->booking();
        $this->service()->postRenterMessage($booking, 'Question', $this->now());
        $this->service()->writeToRenter($booking, $this->asset, new WrittenBy('Réponse', 42, null), 'Marie', $this->now());

        $thread = $this->service()->managerThread(
            $booking,
            [],
            static fn(array $written): array => [$written[0]->id => 'Marie Dupont']
        );

        $this->assertCount(2, $thread);
        $authors = array_filter(array_column($thread, 'author_name'));
        $this->assertSame(['Marie Dupont'], array_values($authors));
        $this->assertContains('page:' . (int) $this->pdo->query('SELECT id FROM rental_booking_renter_messages')->fetchColumn(), array_column($thread, 'key'));
    }

    /** Oldest first (#1966, D9): the Messages page reads like a conversation. */
    public function testTheManagersThreadReadsOldestFirst(): void
    {
        $booking = $this->booking();
        $this->service()->postRenterMessage($booking, 'Plus tard', new \DateTimeImmutable('2026-12-19 10:00:00'));
        $this->service()->postRenterMessage($booking, 'Avant', new \DateTimeImmutable('2026-12-11 10:00:00'));

        $this->assertSame(['Avant', 'Plus tard'], array_column($this->service()->managerThread($booking), 'text'));
    }

    public function testTheSummaryCountsWhatWaitsForTheUnit(): void
    {
        $booking = $this->booking();
        $this->service()->postRenterMessage($booking, 'Bonjour', new \DateTimeImmutable('2026-12-19 10:00:00'));

        $summary = $this->service()->unreadSummary($booking);
        $this->assertSame(1, $summary['count']);
        $this->assertSame('19/12/2026', $summary['latest']?->format('d/m/Y'));

        $this->service()->markAllRead($booking);
        $this->assertSame(['count' => 0, 'latest' => null], $this->service()->unreadSummary($booking));
    }

    private function service(): RentalThreadService
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $notifier = $this->createStub(NewMessageNotifier::class);
        $notifier->method('messageWritten')->willReturnCallback(function (): void {
            $this->announced++;
        });

        return new RentalThreadService(
            new RentalRenterMessageRepository($this->pdo, $this->encryption),
            $this->unread,
            $this->sentEmails,
            $this->bookings,
            $this->mailService($journal),
            $journal,
            null,
            $notifier
        );
    }

    private function mailService(JournalService $journal): RentalBookingMailService
    {
        $transport = $this->createStub(MailService::class);
        $transport->method('send')->willReturnCallback(
            function (string $to, string $subject, string $html, string $text, ?string $replyTo = null): void {
                if ($this->transportFails) {
                    throw new MailException('SMTP 421');
                }
                $this->mails[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text, 'reply_to' => $replyTo];
            }
        );
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn(string $key): ?string => match ($key) {
                'site_name' => 'Unité Test',
                'base_url' => 'https://unite.test',
                default => null,
            }
        );
        $twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views']
        );

        return new RentalBookingMailService(
            $transport,
            EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'rental'),
            $settings,
            $journal,
            sentEmails: $this->sentEmails
        );
    }

    private function booking(string $reference = 'LOC-K7Q2MX', string $email = 'jeanne@example.be'): RentalBooking
    {
        $created = $this->bookings->create(
            $this->asset->id, $reference, '2027-07-01', '2027-07-04', 1, 20, null,
            ['name' => 'Jeanne Martin', 'email' => $email, 'phone' => null, 'organisation' => null,
                'purpose' => null, 'comment' => null],
            null, null, null, 'v1', str_repeat('0', 64), 'v1', str_repeat('0', 64),
            new \DateTimeImmutable('2027-01-01 10:00:00')
        );
        $booking = $this->bookings->findById($created['id']);
        $this->assertNotNull($booking);

        return $booking;
    }

    /** The clock the sent-mail log itself writes with. */
    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
