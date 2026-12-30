<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Mail;

use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Mail\SendTracking;
use Core\Mail\Transport\DeferredMailAbandonment;
use Core\Mail\Transport\MailLane;
use Core\Notification\NotificationService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Rental\Mail\DeferredSentEmailListener;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalException;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * An e-mail to a renter that the site's outgoing queue kept (issue #2188):
 * « En attente » on its booking, then « Envoyé » with the date it really
 * left, or « Échec d'envoi » with why — and the managers told once.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class DeferredSentEmailListenerTest extends TestCase
{
    private const TOKEN = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0a1b2';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalSentEmailRepository $log;
    private int $assetId;
    private int $bookingId;

    /** @var list<array{type: string, recipients: array<int, mixed>, payload: array<string, mixed>}> */
    private array $notified = [];

    /** @var list<SendTracking|null> */
    private array $trackings = [];

    private bool $deferEverything = true;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->log = new RentalSentEmailRepository($this->pdo, $this->encryption);

        $this->pdo->prepare('INSERT INTO rental_assets (asset_type, name, slug) VALUES (?, ?, ?)')
            ->execute(['hall', 'Le Chalet', 'le-chalet']);
        $this->assetId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO rental_bookings
                (asset_id, reference, arrival_date, departure_date, units, status,
                 renter_name_encrypted, renter_email_encrypted, renter_email_blind_index, tracking_token_encrypted)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?)'
        )->execute([
            $this->assetId,
            'LOC-K7Q2MX',
            '2027-08-14',
            '2027-08-17',
            'confirmed',
            $this->encryption->encrypt('Camille Renard', 'rental_bookings.renter_name'),
            $this->encryption->encrypt('camille@example.test', 'rental_bookings.renter_email'),
            $this->encryption->blindIndex('camille@example.test', 'email'),
            $this->encryption->encrypt(self::TOKEN, 'rental_bookings.tracking_token'),
        ]);
        $this->bookingId = (int) $this->pdo->lastInsertId();
    }

    // ── sent while no provider takes it ───────────────────────────────

    /** The row is written first, the e-mail goes under its origin, and it reads « En attente ». */
    public function testAnEmailNoProviderTookIsPendingUnderItsOwnOrigin(): void
    {
        $id = $this->sendAcknowledgement();

        $sent = $this->log->findById($id);
        $this->assertSame(SentEmail::STATUS_PENDING, $sent?->status);
        $this->assertTrue($sent->isPending());
        $this->assertFalse($sent->failed(), 'not a failure: no « Renvoyer » while it waits');
        $this->assertSame($this->originOf($id), $this->trackings[0]?->origin);
    }

    public function testAnEmailThatLeftAtOnceIsSentAsBefore(): void
    {
        $this->deferEverything = false;

        $id = $this->sendAcknowledgement();

        $this->assertSame(SentEmail::STATUS_SENT, $this->log->findById($id)?->status);
    }

    /** « Renvoyer » refuses an e-mail the queue still holds: a second copy would follow it. */
    public function testRenvoyerIsRefusedWhileItWaits(): void
    {
        $id = $this->sendAcknowledgement();
        $sent = $this->log->findById($id);
        $this->assertNotNull($sent);

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage(SentEmail::PENDING_RESEND_REFUSAL);
        $this->mailService()->resend($sent, $this->booking(), self::TOKEN, static fn(int $id): ?array => null);
    }

    // ── before the replay ─────────────────────────────────────────────

    public function testAWaitingEmailIsLetGo(): void
    {
        $id = $this->sendAcknowledgement();

        $this->assertNull($this->listener()->deferredMailWithdrawn($this->originOf($id), $this->context()));
    }

    /** A booking deleted meanwhile takes its log with it: nothing is sent. */
    public function testAnEmailOfADeletedBookingIsWithdrawn(): void
    {
        $id = $this->sendAcknowledgement();
        $this->pdo->prepare('DELETE FROM rental_bookings WHERE id = ?')->execute([$this->bookingId]);

        $this->assertSame(
            DeferredMailAbandonment::Withdrawn,
            $this->listener()->deferredMailWithdrawn($this->originOf($id), $this->context())
        );
    }

    /** Even should the cascade not have run, the booking is looked for. */
    public function testAnEmailWhoseBookingIsGoneIsWithdrawnEvenWithItsRowLeft(): void
    {
        $id = $this->sendAcknowledgement();
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        $this->pdo->prepare('DELETE FROM rental_bookings WHERE id = ?')->execute([$this->bookingId]);
        $this->assertNotNull($this->log->findById($id));

        $this->assertSame(
            DeferredMailAbandonment::Withdrawn,
            $this->listener()->deferredMailWithdrawn($this->originOf($id), $this->context())
        );
    }

    public function testAnEmailNoLongerWaitingIsWithdrawn(): void
    {
        $this->deferEverything = false;
        $id = $this->sendAcknowledgement();

        $this->assertSame(
            DeferredMailAbandonment::Withdrawn,
            $this->listener()->deferredMailWithdrawn($this->originOf($id), $this->context())
        );
    }

    /** An origin under this listener's prefix that names no row is never sent blind. */
    public function testAnOriginNamingNoRowIsWithdrawn(): void
    {
        foreach (['rental.sent_email:0', 'rental.sent_email:x', 'rental.sent_email:42'] as $origin) {
            $this->assertSame(
                DeferredMailAbandonment::Withdrawn,
                $this->listener()->deferredMailWithdrawn($origin, $this->context()),
                $origin
            );
        }
    }

    /**
     * Another rental feature's origin is not this listener's: let go, as
     * the interface says, rather than silently discarded.
     */
    public function testAnOriginThisListenerDidNotWriteIsLetGo(): void
    {
        $this->assertNull($this->listener()->deferredMailWithdrawn('rental.other:3', $this->context()));
    }

    /**
     * « Relancer » on the outgoing mail revives an abandoned message: the
     * row already reads « Échec d'envoi », and the message is still sent —
     * then settles as sent, reason cleared, nobody told a second time.
     */
    public function testARelaunchedEmailIsSentAndSettlesTheFailedRow(): void
    {
        $id = $this->sendAcknowledgement();
        $origin = $this->originOf($id);
        $this->listener()->deferredMailAbandoned($origin, DeferredMailAbandonment::Expired, $this->context());

        $this->assertNull($this->listener()->deferredMailWithdrawn($origin, $this->context()));
        $this->listener()->deferredMailSent($origin, $this->context());

        $sent = $this->log->findById($id);
        $this->assertSame(SentEmail::STATUS_SENT, $sent?->status);
        $this->assertNull($sent->undeliveredReason);
        $this->assertCount(1, $this->notified);
    }

    /**
     * The relaunched copy claims its row back before it goes: « Renvoyer »
     * clicked in between is refused rather than sending a second copy.
     */
    public function testARelaunchedEmailIsClaimedSoRenvoyerCannotDoubleIt(): void
    {
        $id = $this->sendAcknowledgement();
        $origin = $this->originOf($id);
        $this->listener()->deferredMailAbandoned($origin, DeferredMailAbandonment::Expired, $this->context());

        $this->assertNull($this->listener()->deferredMailWithdrawn($origin, $this->context()));

        $this->assertSame(SentEmail::STATUS_PENDING, $this->log->findById($id)?->status);
        $this->assertFalse($this->log->claimForRetry($id, new \DateTimeImmutable()), 'Renvoyer cannot take it');
    }

    /**
     * Resent from the booking since: the older copy still in the queue no
     * longer names the row's attempt — withdrawn, and it settles nothing,
     * even while the newer attempt waits in its turn.
     */
    public function testAnOlderAttemptNeitherSendsNorSettlesTheNewerOne(): void
    {
        $id = $this->sendAcknowledgement();
        $older = $this->originOf($id);
        $this->listener()->deferredMailAbandoned($older, DeferredMailAbandonment::Expired, $this->context());
        $sent = $this->log->findById($id);
        $this->assertNotNull($sent);
        $this->mailService()->resend($sent, $this->booking(), self::TOKEN, static fn(int $id): ?array => null);
        $this->assertSame(SentEmail::STATUS_PENDING, $this->log->findById($id)?->status);
        $this->assertNotSame($older, $this->originOf($id));

        $this->assertSame(
            DeferredMailAbandonment::Withdrawn,
            $this->listener()->deferredMailWithdrawn($older, $this->context())
        );
        $this->listener()->deferredMailAbandoned($older, DeferredMailAbandonment::Expired, $this->context());
        $this->listener()->deferredMailSent($older, $this->context());

        $this->assertSame(SentEmail::STATUS_PENDING, $this->log->findById($id)?->status, 'the newer attempt waits');
        $this->assertCount(1, $this->notified, 'nobody told about the newer one');
    }

    /**
     * Queued, but its « En attente » could not be written: the row still
     * reads `sending`, and the queue still sends it and settles it.
     */
    public function testAQueuedEmailWhoseOutcomeWasNotWrittenStillGoes(): void
    {
        $id = $this->sendAcknowledgement();
        $this->pdo->prepare('UPDATE rental_booking_sent_emails SET status = ? WHERE id = ?')
            ->execute([SentEmail::STATUS_SENDING, $id]);
        $origin = $this->originOf($id);

        $this->assertNull($this->listener()->deferredMailWithdrawn($origin, $this->context()));
        $this->listener()->deferredMailSent($origin, $this->context());

        $this->assertSame(SentEmail::STATUS_SENT, $this->log->findById($id)?->status);
    }

    // ── after ─────────────────────────────────────────────────────────

    /** Sent, with the date it really left rather than the date it was first tried. */
    public function testALeftEmailIsSentWithTheDateItReallyLeft(): void
    {
        $id = $this->sendAcknowledgement();
        $this->pdo->prepare('UPDATE rental_booking_sent_emails SET sent_at = ? WHERE id = ?')
            ->execute(['2026-01-01 08:00:00', $id]);

        $this->listener()->deferredMailSent($this->originOf($id), $this->context());

        $sent = $this->log->findById($id);
        $this->assertSame(SentEmail::STATUS_SENT, $sent?->status);
        $this->assertGreaterThan(new \DateTimeImmutable('-1 minute'), $sent->sentAt);
        $this->assertSame([], $this->notified);
    }

    /**
     * Abandoned: failed with why, « Renvoyer » offered, and the managers
     * told once — naming the booking, never the address or the content.
     */
    public function testAnAbandonedEmailFailsAndItsManagersAreToldOnce(): void
    {
        $id = $this->sendAcknowledgement();
        $origin = $this->originOf($id);

        $this->listener()->deferredMailAbandoned($origin, DeferredMailAbandonment::Expired, $this->context());
        $this->listener()->deferredMailAbandoned($origin, DeferredMailAbandonment::Expired, $this->context());

        $sent = $this->log->findById($id);
        $this->assertSame(SentEmail::STATUS_FAILED, $sent?->status);
        $this->assertTrue($sent->failed(), '« Renvoyer » is offered from now on');
        $this->assertCount(1, $this->notified, 'once per abandoned attempt');
        $this->assertSame(DeferredSentEmailListener::TYPE, $this->notified[0]['type']);
        $this->assertSame([['userAccountId' => 5, 'memberId' => null]], $this->notified[0]['recipients']);
        $payload = $this->notified[0]['payload'];
        $this->assertSame('/mes-locations/le-chalet/reservations/' . $this->bookingId . '/messages', $payload['url']);
        $this->assertStringContainsString('LOC-K7Q2MX', $payload['body']);
        $text = implode(' ', [$payload['title'], $payload['body'], $payload['url']]);
        $this->assertStringNotContainsString('camille@example.test', $text);
        $this->assertStringNotContainsString('Camille', $text);
        $this->assertStringNotContainsString((string) $sent->subject, $text);
    }

    /** A suspended address says so beside « Échec d'envoi ». */
    public function testASuspendedAddressShowsThatReason(): void
    {
        $id = $this->sendAcknowledgement();

        $this->listener()->deferredMailAbandoned(
            $this->originOf($id),
            DeferredMailAbandonment::Suppressed,
            $this->context()
        );

        $this->assertSame('Adresse suspendue après des refus répétés', $this->log->findById($id)?->undeliveredReasonLabel());
    }

    /** « Renvoyer » after the failure: the reason goes, and the new attempt is the row's. */
    public function testRenvoyerAfterTheFailureSendsAgainAndClearsTheReason(): void
    {
        $id = $this->sendAcknowledgement();
        $this->listener()->deferredMailAbandoned(
            $this->originOf($id),
            DeferredMailAbandonment::Expired,
            $this->context()
        );
        $this->deferEverything = false;
        $sent = $this->log->findById($id);
        $this->assertNotNull($sent);

        $this->mailService()->resend($sent, $this->booking(), self::TOKEN, static fn(int $id): ?array => null);

        $again = $this->log->findById($id);
        $this->assertSame(SentEmail::STATUS_SENT, $again?->status);
        $this->assertNull($again->undeliveredReason);
        $this->assertSame($this->originOf($id), $this->trackings[1]?->origin);
        $this->assertCount(1, $this->log->findForBooking($this->bookingId), 'one e-mail, not two');
    }

    /** A notification that cannot go never unsettles the row. */
    public function testANotificationThatFailsLeavesTheFailureOnTheRow(): void
    {
        $id = $this->sendAcknowledgement();
        $listener = new DeferredSentEmailListener(static function (int $assetId): array {
            throw new \RuntimeException('resolver down');
        });

        $listener->deferredMailAbandoned(
            $this->originOf($id),
            DeferredMailAbandonment::Expired,
            $this->context()
        );

        $this->assertSame(SentEmail::STATUS_FAILED, $this->log->findById($id)?->status);
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $statement->execute(['rental_email_not_sent_unannounced']);
        $this->assertSame(1, (int) $statement->fetchColumn());
    }

    /** The row and a digest of the attempt's Message-ID, nothing else — no address. */
    public function testTheOriginIsTheRowAndTheAttemptAndNothingElse(): void
    {
        $origin = DeferredSentEmailListener::originFor(42, '<abc@example.test>');

        $this->assertMatchesRegularExpression('/^rental\.sent_email:42:[0-9a-f]{16}\z/', $origin);
        $this->assertStringNotContainsString('example', $origin);
        $this->assertNotSame($origin, DeferredSentEmailListener::originFor(42, '<def@example.test>'));
        $this->assertSame(42, DeferredSentEmailListener::attemptOf($origin)[0] ?? null);
        $this->assertNull(DeferredSentEmailListener::attemptOf('mass_mail.delivery:42'));
        $this->assertNull(DeferredSentEmailListener::attemptOf('rental.sent_email:42'));
        $this->assertNull(DeferredSentEmailListener::attemptOf($origin . 'x'));
    }

    // ── helpers ───────────────────────────────────────────────────────

    /** The origin of the row's current attempt, as the mail service gave it. */
    private function originOf(int $id): string
    {
        $statement = $this->pdo->prepare('SELECT message_id FROM rental_booking_sent_emails WHERE id = ?');
        $statement->execute([$id]);

        return DeferredSentEmailListener::originFor($id, (string) $statement->fetchColumn());
    }

    private function sendAcknowledgement(): int
    {
        $this->mailService()->sendAcknowledgement($this->booking(), $this->asset(), self::TOKEN);
        $logged = $this->log->findForBooking($this->bookingId);
        $this->assertCount(1, $logged);

        return $logged[0]->id;
    }

    private function listener(): DeferredSentEmailListener
    {
        return new DeferredSentEmailListener(
            static fn(int $assetId): array => [['userAccountId' => 5, 'memberId' => null]]
        );
    }

    private function mailService(): RentalBookingMailService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key): ?string => match ($key) {
                'site_name' => 'Unité Test',
                'base_url' => 'https://unite.test',
                default => null,
            }
        );
        $twig = \Core\View\TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views']
        );

        return new RentalBookingMailService(
            $this->transport(),
            EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'rental'),
            $settings,
            new JournalService(new JournalRepository($this->pdo)),
            sentEmails: $this->log
        );
    }

    /** A MailService whose queue keeps everything while `$deferEverything` holds. */
    private function transport(): MailService
    {
        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(function (mixed ...$arguments): bool {
            $tracking = null;
            foreach ($arguments as $argument) {
                if ($argument instanceof SendTracking) {
                    $tracking = $argument;
                }
            }
            $this->trackings[] = $tracking;
            if ($this->deferEverything) {
                $tracking?->markDeferred(MailLane::Transactional);
            }

            return true;
        });

        return $mail;
    }

    private function context(): TaskContext
    {
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('dispatch')->willReturnCallback(
            function (string $type, array $recipients, array $payload): void {
                $this->notified[] = ['type' => $type, 'recipients' => $recipients, 'payload' => $payload];
            }
        );

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->createStub(SettingService::class),
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            $notifications
        );
    }

    private function booking(): \Modules\Rental\Booking\RentalBooking
    {
        $booking = (new RentalBookingRepository($this->pdo, $this->encryption))->findById($this->bookingId);
        $this->assertNotNull($booking);

        return $booking;
    }

    private function asset(): \Modules\Rental\Repository\RentalAsset
    {
        $asset = (new RentalAssetRepository($this->pdo, $this->encryption))->findById($this->assetId);
        $this->assertNotNull($asset);

        return $asset;
    }
}
