<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Security\EncryptionService;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageLink;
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
use Modules\Rental\Service\RentalCommunicationService;
use Modules\Rental\Service\RentalException;
use Modules\Rental\Service\RentalThreadService;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;
use Tests\TestTwig;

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
    private \Modules\Rental\Repository\RentalMessageVisibilityRepository $visibility;
    private RentalAsset $asset;
    /** @var list<array{to: string, subject: string, html: string, text: string, reply_to: ?string}> */
    private array $mails = [];
    private bool $transportFails = false;
    private int $announced = 0;
    /** @var (\Closure(): void)|null run as each e-mail is handed to the transport */
    private ?\Closure $onSend = null;
    /** @var list<string> */
    private array $statusesAtSend = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->bookings = new RentalBookingRepository($this->pdo, $this->encryption);
        $this->sentEmails = new RentalSentEmailRepository($this->pdo, $this->encryption);
        $this->unread = new RentalUnreadMessageRepository($this->pdo);
        $this->visibility = new \Modules\Rental\Repository\RentalMessageVisibilityRepository($this->pdo);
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
        $stored = (string) $this->scalar(
            'SELECT body_encrypted FROM rental_booking_renter_messages WHERE booking_id = ?',
            [$booking->id]
        );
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

    /**
     * The message and its « non lu » marker are one write: a marker that
     * cannot be written takes the message back, and nobody is told of it.
     */
    public function testAMarkerThatCannotBeWrittenTakesTheMessageBack(): void
    {
        $booking = $this->booking();
        $this->unread = new class ($this->pdo) extends RentalUnreadMessageRepository {
            public function markUnread(
                int $bookingId,
                MessageSource $source,
                int $messageId,
                \DateTimeImmutable $at
            ): void {
                throw new \PDOException('table gone');
            }
        };

        try {
            $this->service()->postRenterMessage($booking, 'Bonjour', $this->now());
            $this->fail('the failure must reach the caller');
        } catch (\PDOException) {
            // expected
        }

        $messages = new RentalRenterMessageRepository($this->pdo, $this->encryption);
        $this->assertSame([], $messages->findForBooking($booking->id));
        $this->assertSame(0, $this->announced);
    }

    /** No address is kept for a page message (#1966, lot C): its journal line has none. */
    public function testThePageMessagesJournalLineKeepsNoAddress(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        try {
            $this->service()->postRenterMessage($this->booking(), 'Bonjour', $this->now());
        } finally {
            unset($_SERVER['REMOTE_ADDR']);
        }

        $stmt = $this->pdo->prepare('SELECT ip_address FROM event_log WHERE event_type = ?');
        $stmt->execute(['rental_renter_message_received']);
        $rows = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]);
    }

    // ── « Lu » for the whole unit (D7) ──────────────────────────────────

    public function testReadAndUnreadAreTheUnitsAndCheckedAgainstTheBooking(): void
    {
        $booking = $this->booking();
        $other = $this->booking('LOC-W9Y8X7');
        $this->service()->postRenterMessage($booking, 'Bonjour', $this->now());
        $id = (int) $this->scalar('SELECT id FROM rental_booking_renter_messages WHERE booking_id = ?', [$booking->id]);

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

    // ── What the renter's page shows, decided by a manager (#1998) ──────

    public function testADecisionIsTheUnitsAndMovesNothingElse(): void
    {
        $booking = $this->booking();
        $this->service()->postRenterMessage($booking, 'Bonjour', $this->now());
        $this->service()->writeToRenter(
            $booking,
            $this->asset,
            new WrittenBy('Réponse', 42, null),
            'Marie',
            $this->now()
        );
        $page = (int) $this->scalar('SELECT id FROM rental_booking_renter_messages WHERE booking_id = ?', [$booking->id]);
        $sent = $this->sentEmails->findForBooking($booking->id)[0]->id;
        $this->announced = 0;
        $this->mails = [];

        $this->service()->decideVisibility($booking, MessageSource::PAGE, $page, false, $this->now(), 42);
        $this->service()->decideVisibility($booking, MessageSource::SENT, $sent, false, $this->now(), 42);

        $this->assertSame([], $this->service()->renterThread($booking));
        $this->assertCount(2, $this->service()->managerThread($booking), 'the managers keep both');
        $this->assertSame(1, $this->service()->unreadCount($booking));
        $this->assertSame(0, $this->announced);
        $this->assertSame([], $this->mails);

        $this->service()->decideVisibility($booking, MessageSource::SENT, $sent, true, $this->now(), 42);
        $this->assertSame(['Réponse'], array_column($this->service()->renterThread($booking), 'text'));

        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ?');
        $stmt->execute(['rental_message_visibility_decided']);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(3, $rows);
        // The account that decided (issue #2037).
        $this->assertSame([42, 42, 42], array_map('intval', array_column($rows, 'user_account_id')));
        $this->assertStringNotContainsString('Réponse', (string) json_encode($rows, JSON_UNESCAPED_UNICODE));
    }

    /** @return iterable<string, array{MessageSource}> */
    public static function everySource(): iterable
    {
        foreach (MessageSource::cases() as $source) {
            yield $source->value => [$source];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('everySource')]
    public function testAMessageOfAnotherBookingIsNotThisOnesToShow(MessageSource $source): void
    {
        $booking = $this->booking();
        $other = $this->booking('LOC-W9Y8X7');
        $this->service()->postRenterMessage($other, 'Bonjour', $this->now());
        $this->service()->writeToRenter(
            $other,
            $this->asset,
            new WrittenBy('Réponse', 42, null),
            'Marie',
            $this->now()
        );
        $id = match ($source) {
            MessageSource::PAGE => (int) $this->scalar('SELECT MAX(id) FROM rental_booking_renter_messages', []),
            MessageSource::SENT => $this->sentEmails->findForBooking($other->id)[0]->id,
            MessageSource::INBOUND => 77,
        };

        try {
            $this->service()->decideVisibility($booking, $source, $id, true, $this->now());
            $this->fail('not a message of this booking');
        } catch (RentalException $e) {
            $this->assertStringContainsString('n\'appartient pas', $e->getMessage());
        }
        $this->assertSame([], $this->visibility->decisionsFor($booking->id));
    }

    /**
     * The decision holds for the filing it was taken on: detached then filed
     * again, the message follows the rule even if the clean-up never ran.
     */
    public function testADecisionDoesNotOutliveTheFilingItWasTakenOn(): void
    {
        $booking = $this->booking();
        $filedAt = new \DateTimeImmutable('2027-01-02 11:00:00');
        $communication = $this->createStub(RentalCommunicationService::class);
        $read = function () use (&$filedAt): InboundMessage {
            return $this->filed(31, 'voisin@ailleurs.be', LinkOrigin::MANUAL, 'Du voisin', $filedAt);
        };
        $communication->method('timeline')->willReturnCallback(static fn(): array => [$read()]);
        $communication->method('filedMessage')->willReturnCallback($read);
        $service = $this->service(communication: $communication);
        $texts = static fn(): array => array_column($service->renterThread($booking), 'text');

        $this->assertSame([], $texts(), 'somebody else\'s e-mail, by rule');
        $service->decideVisibility($booking, MessageSource::INBOUND, 31, true, $this->now());
        $this->assertSame(['Du voisin'], $texts());

        $filedAt = new \DateTimeImmutable('2027-01-03 09:00:00');
        $this->assertSame([], $texts());

        $service->decideVisibility($booking, MessageSource::INBOUND, 31, true, $this->now());
        $this->assertSame(['Du voisin'], $texts());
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

    /**
     * The words are kept before they leave: the log is their only copy, and
     * the row is there — as being sent — when the e-mail goes.
     */
    public function testAWrittenMessageIsKeptBeforeItIsSent(): void
    {
        $booking = $this->booking();
        $this->onSend = function () use ($booking): void {
            $this->statusesAtSend = array_map(
                static fn(SentEmail $e): string => $e->status,
                $this->sentEmails->findForBooking($booking->id)
            );
        };

        $this->service()
            ->writeToRenter($booking, $this->asset, new WrittenBy('Bonjour', 42, null), 'Marie', $this->now());

        $this->assertSame([SentEmail::STATUS_SENDING], $this->statusesAtSend);
        $logged = $this->sentEmails->findForBooking($booking->id);
        $this->assertCount(1, $logged);
        $this->assertSame(SentEmail::STATUS_SENT, $logged[0]->status);
        $this->assertSame('Bonjour', $logged[0]->writtenText);
    }

    /** A message that cannot be kept is refused in French, and nothing is sent. */
    public function testAWrittenMessageThatCannotBeKeptIsNotSent(): void
    {
        $booking = $this->booking();
        $failingLog = new class ($this->pdo, $this->encryption) extends RentalSentEmailRepository {
            public function record(
                int $bookingId,
                string $kind,
                string $recipient,
                string $subject,
                string $bodyText,
                string $bodyHtml,
                array $documentIds,
                string $messageId,
                string $status,
                \DateTimeImmutable $sentAt,
                ?WrittenBy $writtenBy = null
            ): int {
                throw new \PDOException('table gone');
            }
        };

        try {
            $this->service($failingLog)
                ->writeToRenter($booking, $this->asset, new WrittenBy('Bonjour', 42, null), 'Marie', $this->now());
            $this->fail('a message that cannot be kept must not be sent');
        } catch (RentalException $e) {
            $this->assertSame(RentalBookingMailService::WRITTEN_NOT_KEPT, $e->getMessage());
        }

        $this->assertSame([], $this->mails);
        $journal = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $journal->execute(['rental_written_message_not_kept']);
        $this->assertSame(1, (int) $journal->fetchColumn());
    }

    /**
     * The ceiling is checked where the place is taken: a message written
     * by a colleague between the first check and the reservation takes the
     * last place, and this one is refused with nothing sent.
     */
    public function testTheLastPlaceTakenMeanwhileRefusesTheMessage(): void
    {
        $booking = $this->booking();
        for ($i = 1; $i < RentalThreadService::MAX_WRITTEN_PER_HOUR; $i++) {
            $this->service()
                ->writeToRenter($booking, $this->asset, new WrittenBy('M' . $i, 42, null), 'Marie', $this->now());
        }
        $sentSoFar = count($this->mails);
        $racingLog = new class ($this->pdo, $this->encryption) extends RentalSentEmailRepository {
            private bool $colleagueWrote = false;

            public function countSince(int $bookingId, string $kind, \DateTimeImmutable $since): int
            {
                $count = parent::countSince($bookingId, $kind, $since);
                if (!$this->colleagueWrote) {
                    // Right after this request's first look, another one
                    // takes the last place.
                    $this->colleagueWrote = true;
                    $this->record($bookingId, $kind, 'jeanne@example.be', 'S', 'T', 'H', [], '<x@test>',
                        SentEmail::STATUS_SENT, new \DateTimeImmutable(), new WrittenBy('Collègue', 7, null));
                }

                return $count;
            }
        };

        try {
            $this->service($racingLog)
                ->writeToRenter($booking, $this->asset, new WrittenBy('Un de trop', 42, null), 'Marie', $this->now());
            $this->fail('the last place was taken meanwhile');
        } catch (RentalException $e) {
            $this->assertStringContainsString('réessayez plus tard', $e->getMessage());
        }

        $this->assertCount($sentSoFar, $this->mails);
        $this->assertCount(RentalThreadService::MAX_WRITTEN_PER_HOUR, $this->sentEmails->findForBooking($booking->id));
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
        $pageId = (int) $this->scalar(
            'SELECT id FROM rental_booking_renter_messages WHERE booking_id = ?',
            [$booking->id]
        );
        $this->assertContains('page:' . $pageId, array_column($thread, 'key'));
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

    /**
     * The page reads what it showed and nothing else: a message filed
     * after its thread was put together stays unread, and a key that names
     * no message of the booking's is ignored.
     */
    public function testOnlyWhatThePageShowedIsRead(): void
    {
        $booking = $this->booking();
        $this->service()->postRenterMessage($booking, 'Affiché', new \DateTimeImmutable('2026-12-19 10:00:00'));
        $keys = array_keys(array_filter(array_column($this->service()->managerThread($booking), 'unread', 'key')));
        $this->assertCount(1, $keys);

        $this->service()->postRenterMessage(
            $booking,
            'Arrivé entre-temps',
            new \DateTimeImmutable('2026-12-19 10:05:00')
        );
        $this->service()->markShownRead($booking, [...$keys, 'page:abc', 'nowhere:1']);

        $this->assertSame(1, $this->service()->unreadSummary($booking)['count']);
        $unread = array_filter(array_column($this->service()->managerThread($booking), 'unread', 'text'));
        $this->assertSame(['Arrivé entre-temps'], array_keys($unread));
    }

    /**
     * An address the AI taught the booking never widens what the renter's
     * page shows: its choice of booking was nobody's decision. A typed
     * address, or one learned from a message a person attached, does; the
     * managers' side keeps all three.
     */
    public function testTheRenterPageIgnoresAnAddressOnlyTheAiTaught(): void
    {
        $booking = $this->booking();
        $this->bookings->addRenterEmail($booking->id, 'ia@ailleurs.be', 31);
        $this->bookings->addRenterEmail($booking->id, 'tresorier@groupe.be', 32);
        $this->bookings->addRenterEmail($booking->id, 'tape@groupe.be');
        $communication = $this->createStub(RentalCommunicationService::class);
        $communication->method('timeline')->willReturn([
            $this->filed(31, 'ia@ailleurs.be', LinkOrigin::AI, 'Classé par l\'IA'),
            $this->filed(32, 'tresorier@groupe.be', LinkOrigin::MANUAL, 'Rattaché à la main'),
            $this->filed(33, 'tape@groupe.be', LinkOrigin::SENDER, 'Adresse tapée'),
        ]);
        $service = $this->service(communication: $communication);

        $this->assertSame(
            ['Rattaché à la main', 'Adresse tapée'],
            array_column($service->renterThread($booking), 'text')
        );
        $filed = ['Classé par l\'IA', 'Rattaché à la main', 'Adresse tapée'];
        $shown = array_values(array_intersect(array_column($service->managerThread($booking), 'text'), $filed));
        sort($shown);
        sort($filed);
        $this->assertSame($filed, $shown);
    }

    private function filed(
        int $id,
        string $from,
        LinkOrigin $origin,
        string $body,
        ?\DateTimeImmutable $filedAt = null
    ): InboundMessage {
        return new InboundMessage(
            id: $id,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-K7Q2MX',
            linkOrigin: $origin,
            subject: 'Question',
            fromEmail: $from,
            fromName: null,
            messageId: '<m' . $id . '@example.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable('2027-01-02 10:0' . ($id - 30) . ':00'),
            bodyText: $body,
            bodyHtml: '',
            links: $filedAt === null
                ? []
                : [new MessageLink('rental', 'LOC-K7Q2MX', $origin, createdAt: $filedAt)],
            senderVerified: true
        );
    }

    private function service(
        ?RentalSentEmailRepository $sentEmails = null,
        ?JournalService $journal = null,
        ?RentalCommunicationService $communication = null
    ): RentalThreadService {
        $journal ??= new JournalService(new JournalRepository($this->pdo));
        $notifier = $this->createStub(NewMessageNotifier::class);
        $notifier->method('messageWritten')->willReturnCallback(function (): void {
            $this->announced++;
        });

        return new RentalThreadService(
            new RentalRenterMessageRepository($this->pdo, $this->encryption),
            $this->unread,
            $this->visibility,
            $sentEmails ?? $this->sentEmails,
            $this->bookings,
            $this->mailService($journal, $sentEmails),
            $journal,
            $communication,
            $notifier
        );
    }

    private function mailService(
        JournalService $journal,
        ?RentalSentEmailRepository $sentEmails = null
    ): RentalBookingMailService
    {
        $transport = $this->createStub(MailService::class);
        $transport->method('send')->willReturnCallback(
            function (string $to, string $subject, string $html, string $text, ?string $replyTo = null): void {
                if ($this->onSend !== null) {
                    ($this->onSend)();
                }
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
        return new RentalBookingMailService(
            $transport,
            EmailTemplateRendererFactory::shippedOnlyForModule(TestTwig::create(['rental']), 'rental'),
            $settings,
            $journal,
            sentEmails: $sentEmails ?? $this->sentEmails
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

    /** @param list<scalar> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /** The clock the sent-mail log itself writes with. */
    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
