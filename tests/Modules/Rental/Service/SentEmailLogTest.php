<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RenterDecision;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Mail\ReplyCall;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalSentEmailRepository;
use Modules\Rental\Service\RentalBookingMailService;
use Modules\Rental\Service\RentalException;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The booking's log of what the site sent the renter (#720, step 2): every
 * e-mail recorded, sent or failed, encrypted, with the tracking link
 * masked — and « Renvoyer » putting a valid link back.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class SentEmailLogTest extends TestCase
{
    private const TOKEN = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0a1b2';
    private const FRESH_TOKEN = 'ffffeeeeddddccccbbbbaaaa99998888777766665555444433332222111100aa';

    private \PDO $pdo;
    private MailService $mailService;
    private SettingService $settings;
    private \Core\Mail\Template\EmailTemplateRenderer $renderer;
    private RentalSentEmailRepository $log;
    /** @var list<array{to: string, subject: string, html: string, text: string, attachments: array<int, mixed>}> */
    private array $outbox = [];
    private bool $smtpUp = true;
    private RentalBookingMailService $service;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->log = new RentalSentEmailRepository($this->pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));

        $twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['rental' => dirname(__DIR__, 4) . '/modules/rental/views', 'inbound_mail' => dirname(__DIR__, 4) . '/modules/inbound_mail/views']
        );
        $settings = $this->settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key): ?string => match ($key) {
                'site_name' => 'Unité Test',
                'base_url' => 'https://unite.test',
                default => null,
            }
        );

        $mail = $this->mailService = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(
            function (string $to, string $subject, string $html, string $text, ?string $replyTo = null, array $attachments = []): void {
                if (!$this->smtpUp) {
                    throw new MailException('SMTP connect() failed.');
                }
                $this->outbox[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text, 'attachments' => $attachments];
            }
        );

        $this->renderer = EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'rental');
        $this->service = new RentalBookingMailService(
            $mail,
            $this->renderer,
            $settings,
            $this->createStub(JournalService::class),
            sentEmails: $this->log
        );
    }

    /**
     * One test per kind of e-mail: each is in the log, under its own kind,
     * to the renter, with its own subject.
     *
     * @return array<string, array{string, \Closure(RentalBookingMailService, RentalBooking, RentalAsset, string): mixed}>
     */
    public static function everyEmail(): array
    {
        $pdf = __FILE__;

        return [
            'acknowledgement' => ['rental.acknowledgement', static fn($s, $b, $a, $t) => $s->sendAcknowledgement($b, $a, $t)],
            'decision' => ['rental.decision', static fn($s, $b, $a, $t) => $s->sendDecision($b, $a, RenterDecision::CONFIRMED, $t)],
            'document' => ['rental.document', static fn($s, $b, $a, $t) => $s->sendDocument($b, $a, 'Facture', $pdf, 'facture.pdf', false, DocumentType::INVOICE, 5)],
            'contract' => ['rental.contract', static fn($s, $b, $a, $t) => $s->sendContract($b, $a, 'Contrat', $pdf, 'contrat.pdf', false, $t, null, 6)],
            'signed copy reminder' => ['rental.signed_copy_reminder', static fn($s, $b, $a, $t) => $s->sendSignedCopyReminder($b, $a, $t)],
            'copy refused' => ['rental.copy_refused', static fn($s, $b, $a, $t) => $s->sendCopyRefused($b, $a, 'Illisible', $t)],
            'signed contract' => ['rental.signed_contract', static fn($s, $b, $a, $t) => $s->sendSignedContract($b, $a, $pdf, 'contrat-signe.pdf', $t, 7)],
            'practical info' => ['rental.practical_info', static fn($s, $b, $a, $t) => $s->sendPracticalInfo($b, $a)],
            'tracking link' => ['rental.tracking_link', static fn($s, $b, $a, $t) => $s->sendTrackingLink($b, $a, $t)],
        ];
    }

    /**
     * @param \Closure(RentalBookingMailService, RentalBooking, RentalAsset, string): mixed $send
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('everyEmail')]
    public function testEveryEmailToTheRenterIsLoggedAsSent(string $kind, \Closure $send): void
    {
        $send($this->service, $this->booking(), $this->asset(), self::TOKEN);

        $logged = $this->log->findForBooking(42);
        $this->assertCount(1, $logged);
        $this->assertSame($kind, $logged[0]->kind);
        $this->assertSame('camille@example.test', $logged[0]->recipient);
        $this->assertSame($this->outbox[0]['subject'], $logged[0]->subject);
        $this->assertSame(SentEmail::STATUS_SENT, $logged[0]->status);
        $this->assertStringContainsString('[LOC-K7Q2MX]', $logged[0]->subject);
        // The token is never kept, wherever the e-mail carried it.
        $this->assertStringNotContainsString(self::TOKEN, $logged[0]->bodyText . $logged[0]->bodyHtml);
    }

    public function testTheLogIsEncryptedAtRest(): void
    {
        $this->service->sendAcknowledgement($this->booking(), $this->asset(), self::TOKEN);

        $raw = $this->pdo->query('SELECT * FROM rental_booking_sent_emails')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($raw);
        foreach (['recipient_encrypted', 'subject_encrypted', 'body_text_encrypted', 'body_html_encrypted'] as $column) {
            $this->assertStringNotContainsString('camille@example.test', (string) $raw[$column]);
            $this->assertStringNotContainsString('LOC-K7Q2MX', (string) $raw[$column]);
        }
        // The Message-ID stays readable: it is what a copy in « Envoyés » is
        // recognised by.
        $this->assertNotSame('', (string) $raw['message_id']);
    }

    public function testTheTrackingLinkIsMaskedInTheStoredText(): void
    {
        $this->service->sendAcknowledgement($this->booking(), $this->asset(), self::TOKEN);

        $logged = $this->log->findForBooking(42)[0];
        $this->assertStringContainsString(self::TOKEN, $this->outbox[0]['text'], 'the renter did get the link');
        $this->assertTrue($logged->carriesTheTrackingLink());
        $this->assertStringContainsString(SentEmail::MASKED_LINK_LABEL, $logged->displayText());
    }

    /** « Écrire au locataire » opens the conversation itself (#2003), sent or sent again. */
    public function testAWrittenMessageLinksToMessagesAndItsMaskReadsWhole(): void
    {
        $this->smtpUp = false;
        try {
            $this->service->sendWrittenMessage(
                $this->booking(),
                $this->asset(),
                new \Modules\Rental\Mail\WrittenBy('Bonjour', 7, null),
                'Xavier',
                self::TOKEN
            );
            $this->fail('The caller hears of the failure.');
        } catch (MailException) {
        }
        $logged = $this->log->findForBooking(42)[0];
        $this->assertStringNotContainsString(self::TOKEN, $logged->bodyText . $logged->bodyHtml);
        $this->assertStringContainsString(SentEmail::MASKED_LINK_LABEL, $logged->displayText());
        $this->assertStringNotContainsString(SentEmail::MASKED_LINK_LABEL . '/', $logged->displayText());

        $this->smtpUp = true;
        $this->service->resend($logged, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);
        $this->assertStringContainsString('/' . self::FRESH_TOKEN . '/messages', $this->outbox[0]['text']);
        $this->assertStringContainsString('/' . self::FRESH_TOKEN . '/messages"', $this->outbox[0]['html']);
    }

    public function testAFailedSendIsLoggedAsNotSentAndTheCallerStillHearsOfIt(): void
    {
        $this->smtpUp = false;

        $this->assertFalse($this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN));
        try {
            $this->service->sendAcknowledgement($this->booking(), $this->asset(), self::TOKEN);
            $this->fail('The acknowledgement still reports its failure.');
        } catch (MailException) {
        }

        $logged = $this->log->findForBooking(42);
        $this->assertCount(2, $logged);
        $this->assertTrue($logged[0]->failed());
        $this->assertTrue($logged[1]->failed());
    }

    public function testRenvoyerSendsTheSameTextWithTheCurrentLink(): void
    {
        $this->smtpUp = false;
        $this->assertFalse($this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN));
        $failed = $this->log->findForBooking(42)[0];

        $this->smtpUp = true;
        $this->service->resend($failed, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);

        $this->assertCount(1, $this->outbox);
        $this->assertSame($failed->subject, $this->outbox[0]['subject']);
        $this->assertStringContainsString(self::FRESH_TOKEN, $this->outbox[0]['text']);
        $this->assertStringContainsString(self::FRESH_TOKEN, $this->outbox[0]['html']);
        $this->assertStringNotContainsString(SentEmail::MASKED_LINK, $this->outbox[0]['text'] . $this->outbox[0]['html']);

        // One e-mail on the page, that eventually went out: the entry it
        // retried, not a second one next to a red « Non envoyé ».
        $logged = $this->log->findForBooking(42);
        $this->assertCount(1, $logged);
        $this->assertSame($failed->id, $logged[0]->id);
        $this->assertSame(SentEmail::STATUS_SENT, $logged[0]->status);
        $this->assertNotSame($failed->messageId, $logged[0]->messageId, 'the attempt that went out is the one recorded');
        $this->assertStringNotContainsString(self::FRESH_TOKEN, $logged[0]->bodyText . $logged[0]->bodyHtml);
    }

    /**
     * How to answer is the route of the attempt (#1966, D5): an e-mail that
     * failed while no signed reply address existed says « depuis votre
     * page » in the log, and goes out naming the e-mail too once one does.
     */
    public function testRenvoyerSaysHowToAnswerForItsOwnRoute(): void
    {
        $this->smtpUp = false;
        $this->assertFalse($this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN));
        $failed = $this->log->findForBooking(42)[0];
        $this->assertStringContainsString(ReplyCall::PAGE_ONLY, $failed->bodyText);

        $inboundMail = new class implements \Modules\InboundMail\Api\InboundMailInterface {
            use \Tests\Modules\InboundMail\InertInboundMail;

            public function replyAddressFor(string $consumerId, string $businessReference): ?string
            {
                return 'locations+rental.' . $businessReference . '.abcdef012345@unite.test';
            }
        };
        $this->smtpUp = true;
        (new RentalBookingMailService(
            $this->mailService,
            $this->renderer,
            $this->settings,
            $this->createStub(JournalService::class),
            $inboundMail,
            sentEmails: $this->log
        ))->resend($failed, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);

        $this->assertCount(1, $this->outbox);
        foreach (['text', 'html'] as $part) {
            $this->assertStringContainsString(ReplyCall::EMAIL_OR_PAGE, $this->outbox[0][$part]);
            $this->assertStringNotContainsString(ReplyCall::PAGE_ONLY, $this->outbox[0][$part]);
        }
    }

    public function testARenvoyerThatFailsAgainAddsNoSecondEntry(): void
    {
        $this->smtpUp = false;
        $this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN);
        $failed = $this->log->findForBooking(42)[0];

        try {
            $this->service->resend($failed, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);
            $this->fail('The second failure still reaches the manager.');
        } catch (MailException) {
        }

        $logged = $this->log->findForBooking(42);
        $this->assertCount(1, $logged);
        $this->assertTrue($logged[0]->failed());
    }

    public function testAnEmailThatWentOutIsNotSentAgain(): void
    {
        // The page only offers « Renvoyer » on a failure; the server says
        // the same thing to a request naming an e-mail that went out.
        $this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN);
        $sent = $this->log->findForBooking(42)[0];
        $this->assertFalse($sent->failed());

        try {
            $this->service->resend($sent, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);
            $this->fail('An e-mail already received must not be sent twice.');
        } catch (RentalException $e) {
            $this->assertStringContainsString('déjà parti', $e->getMessage());
        }

        $this->assertCount(1, $this->outbox);
    }

    /**
     * #1966, D12 b: the refusal of a copy asks for another one — once it
     * came, « Renvoyer » would ask for what is done. Refused by the service
     * itself, before the e-mail is claimed, whatever the page offered.
     */
    public function testAnEmailAskingForWhatIsDoneIsNotResent(): void
    {
        $this->smtpUp = false;
        $this->assertFalse($this->service->sendCopyRefused(
            $this->booking(status: BookingStatus::CONTRACT_SENT),
            $this->asset(),
            'Illisible',
            self::TOKEN
        ));
        $failed = $this->log->findForBooking(42)[0];
        $this->smtpUp = true;
        $copyCame = $this->booking(
            status: BookingStatus::CONTRACT_SENT,
            copyReceivedAt: $failed->sentAt->modify('+4 days')
        );

        try {
            $this->service->resend($failed, $copyCame, self::FRESH_TOKEN, static fn(int $id): ?array => null);
            $this->fail('A refusal answered by a new copy is no longer to send.');
        } catch (RentalException $e) {
            $this->assertStringContainsString('plus à renvoyer : une nouvelle copie est arrivée le', $e->getMessage());
        }

        $this->assertSame([], $this->outbox);
        $this->assertSame(SentEmail::STATUS_FAILED, $this->log->findById($failed->id)?->status, 'never claimed');
    }

    /**
     * An e-mail that only informs goes again whatever became of the
     * booking — its text as written, its tracking link the current one.
     */
    public function testAnInformativeEmailIsResentEvenAfterTheBookingEnded(): void
    {
        $this->smtpUp = false;
        $this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN);
        $failed = $this->log->findForBooking(42)[0];
        $this->smtpUp = true;

        $this->service->resend(
            $failed,
            $this->booking(status: BookingStatus::CANCELLED, finalAt: $failed->sentAt->modify('+1 day')),
            self::FRESH_TOKEN,
            static fn(int $id): ?array => null
        );

        $this->assertCount(1, $this->outbox);
        $this->assertStringContainsString(self::FRESH_TOKEN, $this->outbox[0]['text']);
    }

    public function testTwoClicksAtOnceSendItOnce(): void
    {
        // Both requests read the entry while it was still failed; only the
        // one that claims it sends.
        $this->smtpUp = false;
        $this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN);
        $first = $this->log->findForBooking(42)[0];
        $second = $this->log->findById($first->id);
        $this->assertNotNull($second);
        $this->smtpUp = true;

        $this->service->resend($first, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);
        try {
            $this->service->resend($second, $this->booking(), self::FRESH_TOKEN, static fn(int $id): ?array => null);
            $this->fail('The second click must not send the e-mail again.');
        } catch (RentalException $e) {
            $this->assertStringContainsString('déjà', $e->getMessage());
        }

        $this->assertCount(1, $this->outbox);
    }

    public function testAClaimOnlyTakesAFailedEntryOrAnAbandonedOne(): void
    {
        $now = new \DateTimeImmutable('2027-07-02 11:00:00');
        $failed = $this->log->record(42, 'rental.tracking_link', 'jeanne@example.be', 'Objet', 'Texte', '', [], '<a@site>', SentEmail::STATUS_FAILED, new \DateTimeImmutable('2027-07-01 10:00:00'));
        $sent = $this->log->record(42, 'rental.tracking_link', 'jeanne@example.be', 'Objet', 'Texte', '', [], '<b@site>', SentEmail::STATUS_SENT, new \DateTimeImmutable('2027-07-01 10:00:00'));

        $this->assertTrue($this->log->claimForRetry($failed, $now));
        $this->assertFalse($this->log->claimForRetry($failed, $now), 'a claim is taken once');
        $this->assertFalse($this->log->claimForRetry($sent, $now), 'what went out is never claimed');

        $claimed = $this->log->findById($failed);
        $this->assertNotNull($claimed);
        $this->assertTrue($claimed->beingResent($now));
        $this->assertFalse($claimed->failed($now));

        // A request that died after claiming: the entry comes back within reach.
        $later = $now->modify('+' . (SentEmail::STALE_CLAIM_MINUTES + 1) . ' minutes');
        $this->assertTrue($claimed->failed($later));
        $this->assertTrue($this->log->claimForRetry($failed, $later));
    }

    public function testALogThatCannotBeWrittenNorJournaledLeavesTheResultAlone(): void
    {
        // Both writes failing after the e-mail went out must not turn a
        // delivered e-mail into a failure for the caller.
        $log = $this->createStub(RentalSentEmailRepository::class);
        $log->method('record')->willThrowException(new \PDOException('table gone'));
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(static function (string $category, string $type): void {
            // Only the fallback write fails: the one this test is about.
            if ($type === 'rental_sent_email_not_recorded') {
                throw new \PDOException('journal gone');
            }
        });
        $service = new RentalBookingMailService(
            $this->mailService,
            $this->renderer,
            $this->settings,
            $journal,
            sentEmails: $log
        );

        $this->assertTrue($service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN));
        $this->assertCount(1, $this->outbox);
    }

    public function testAnAttemptRewritesOnlyWhoWhenHowAndWhichId(): void
    {
        $id = $this->log->record(42, 'rental.tracking_link', 'ancienne@example.be', 'Objet', 'Texte', '<p>Texte</p>', [5], '<a@site>', SentEmail::STATUS_FAILED, new \DateTimeImmutable('2027-07-01 10:00:00'));

        $this->log->recordAttempt($id, 'jeanne@example.be', '<b@site>', SentEmail::STATUS_SENT, new \DateTimeImmutable('2027-07-02 11:00:00'));

        $entry = $this->log->findById($id);
        $this->assertNotNull($entry);
        $this->assertSame('jeanne@example.be', $entry->recipient);
        $this->assertSame('<b@site>', $entry->messageId);
        $this->assertSame(SentEmail::STATUS_SENT, $entry->status);
        $this->assertSame('2027-07-02 11:00:00', $entry->sentAt->format('Y-m-d H:i:s'));
        $this->assertSame(['Objet', 'Texte', [5]], [$entry->subject, $entry->bodyText, $entry->documentIds]);
    }

    public function testRenvoyerWithoutALinkToPutBackIsRefusedInFrench(): void
    {
        $this->smtpUp = false;
        $this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN);
        $failed = $this->log->findForBooking(42)[0];
        $this->smtpUp = true;

        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('régénérez-le');
        $this->service->resend($failed, $this->booking(), null, static fn(int $id): ?array => null);
    }

    public function testRenvoyerAttachesTheDocumentsAgain(): void
    {
        $this->smtpUp = false;
        try {
            $this->service->sendDocument($this->booking(), $this->asset(), 'Facture', __FILE__, 'facture.pdf', false, DocumentType::INVOICE, 5);
        } catch (MailException) {
        }
        $failed = $this->log->findForBooking(42)[0];
        $this->assertSame([5], $failed->documentIds);
        $this->smtpUp = true;

        $this->service->resend(
            $failed,
            $this->booking(),
            null,
            static fn(int $id): ?array => $id === 5 ? ['path' => __FILE__, 'name' => 'facture.pdf'] : null
        );

        $this->assertSame([['path' => __FILE__, 'name' => 'facture.pdf']], $this->outbox[0]['attachments']);
    }

    public function testADocumentGoneSinceCannotBeResentAsItWas(): void
    {
        $this->smtpUp = false;
        try {
            $this->service->sendDocument($this->booking(), $this->asset(), 'Facture', __FILE__, 'facture.pdf', false, DocumentType::INVOICE, 5);
        } catch (MailException) {
        }
        $failed = $this->log->findForBooking(42)[0];
        $this->smtpUp = true;

        $this->expectException(RentalException::class);
        $this->service->resend($failed, $this->booking(), null, static fn(int $id): ?array => null);
    }

    public function testAnotherBookingsEmailIsNotResentFromThisOne(): void
    {
        $this->smtpUp = false;
        $this->service->sendTrackingLink($this->booking(), $this->asset(), self::TOKEN);
        $failed = $this->log->findForBooking(42)[0];
        $this->smtpUp = true;

        $this->expectException(RentalException::class);
        $this->service->resend($failed, $this->booking(43), self::TOKEN, static fn(int $id): ?array => null);
    }

    private function booking(
        int $id = 42,
        BookingStatus $status = BookingStatus::CONFIRMED,
        ?\DateTimeImmutable $finalAt = null,
        ?\DateTimeImmutable $copyReceivedAt = null
    ): RentalBooking {
        return new RentalBooking(
            id: $id,
            assetId: 7,
            reference: 'LOC-K7Q2MX',
            arrivalDate: '2027-08-14',
            departureDate: '2027-08-17',
            units: 1,
            estimatedPersons: 25,
            renterCategoryId: null,
            renterName: 'Camille Renard',
            renterEmail: 'camille@example.test',
            renterPhone: null,
            renterOrganisation: null,
            purpose: null,
            renterComment: null,
            status: $status,
            receivedAt: new \DateTimeImmutable('2027-05-01 10:00:00'),
            finalAt: $finalAt,
            holdUntil: null,
            holdOrigin: null,
            estimatedPrice: null,
            estimatedTotalCents: null,
            agreedPrice: null,
            agreedTotalCents: null,
            conditionsVersion: null,
            conditionsHash: null,
            conditionsAcceptedAt: null,
            privacyVersion: null,
            privacyHash: null,
            privacyAcknowledgedAt: null,
            signedCopyReceivedAt: $copyReceivedAt
        );
    }

    private function asset(): RentalAsset
    {
        return new RentalAsset(
            id: 7,
            assetType: 'hall',
            name: 'Le Chalet',
            slug: 'le-chalet',
            capacity: 40,
            quantity: 1,
            arrivalTime: '16:00',
            departureTime: '11:00',
            emergencyPhone: null,
            isArchived: false,
            isPublic: true
        );
    }

    // ── « Régénérer le lien de suivi » (issue #2037) ────────────────────

    public function testAReplacedLinkIsOneEntryOfTheLogSentWithItsLinkMasked(): void
    {
        $this->assertTrue(
            $this->service->replaceTrackingLink($this->booking(), $this->asset(), static fn(): string => self::TOKEN)
        );

        $logged = $this->log->findForBooking($this->booking()->id);
        $this->assertCount(1, $logged);
        $this->assertSame(SentEmail::STATUS_SENT, $logged[0]->status);
        $this->assertNotSame('', $logged[0]->messageId);
        $this->assertStringContainsString(SentEmail::MASKED_LINK, $logged[0]->bodyText);
        $this->assertStringNotContainsString(self::TOKEN, $logged[0]->bodyText . $logged[0]->bodyHtml);
        $this->assertStringContainsString(self::TOKEN, $this->outbox[0]['text']);
    }

    /**
     * The link goes to the booking as read under the lock, after the
     * minting: an address replaced meanwhile by another manager never
     * receives it, nor is it the one logged (issue #2076, review of #2083).
     */
    public function testTheLinkGoesToTheAddressReadUnderTheLock(): void
    {
        $stale = $this->booking();
        $current = $stale->withRenterEmail('nouvelle@example.be');

        $this->assertTrue($this->service->replaceTrackingLink(
            $stale,
            $this->asset(),
            static fn(): string => self::TOKEN,
            static fn(): RentalBooking => $current
        ));

        $this->assertSame('nouvelle@example.be', $this->outbox[0]['to']);
        $this->assertSame('nouvelle@example.be', $this->log->findForBooking($stale->id)[0]->recipient);
    }

    /** A journal that fails after the acknowledgement left is no failed delivery (review of #2083). */
    public function testAJournalFailureAfterTheAcknowledgementLeftIsNotAFailure(): void
    {
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \PDOException('server has gone away'));
        $service = new RentalBookingMailService(
            $this->mailService,
            $this->renderer,
            $this->settings,
            $journal,
            sentEmails: $this->log
        );

        $service->sendAcknowledgement($this->booking(), $this->asset(), self::TOKEN);

        $this->assertCount(1, $this->outbox);
        $this->assertSame(SentEmail::STATUS_SENT, $this->log->findForBooking($this->booking()->id)[0]->status);
    }

    /** An e-mail that failed counts too, and past the ceiling no link is minted. */
    public function testPastTheCeilingNoLinkIsMintedAndNothingIsSent(): void
    {
        $minted = 0;
        $mint = static function () use (&$minted): string {
            $minted++;

            return self::TOKEN;
        };
        $this->smtpUp = false;
        $this->assertFalse($this->service->replaceTrackingLink($this->booking(), $this->asset(), $mint));
        $this->smtpUp = true;
        for ($i = 1; $i < RentalBookingMailService::MAX_TRACKING_LINKS_PER_HOUR; $i++) {
            $this->assertTrue($this->service->replaceTrackingLink($this->booking(), $this->asset(), $mint));
        }

        try {
            $this->service->replaceTrackingLink($this->booking(), $this->asset(), $mint);
            $this->fail('the ceiling was passed');
        } catch (\Modules\Rental\Service\RentalException $e) {
            $this->assertStringContainsString('réessayez plus tard', $e->getMessage());
        }
        $this->assertSame(RentalBookingMailService::MAX_TRACKING_LINKS_PER_HOUR, $minted);
        $this->assertCount(RentalBookingMailService::MAX_TRACKING_LINKS_PER_HOUR - 1, $this->outbox);

        // An hour later, there is room again — even when « Renvoyer » has just
        // tried them all once more, which regenerates nothing.
        $this->pdo->exec("UPDATE rental_booking_sent_emails SET recorded_at = '2020-01-01 00:00:00', status = 'failed'");
        foreach ($this->log->findForBooking($this->booking()->id) as $failed) {
            $this->assertTrue($this->log->claimForRetry($failed->id, new \DateTimeImmutable()));
        }
        $this->assertTrue($this->service->replaceTrackingLink($this->booking(), $this->asset(), $mint));
    }
}
