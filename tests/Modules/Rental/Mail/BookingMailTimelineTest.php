<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Mail;

use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageDirection;
use Modules\Rental\Mail\BookingMailTimeline;
use Modules\Rental\Mail\RenterMessage;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Mail\ThreadSources;
use PHPUnit\Framework\TestCase;

/**
 * The one assembler of a booking's thread (#1966, lot C) and its two views:
 * the managers' — everything, each entry said visible to the renter or not
 * — and the renter's (D10), which never shows the unit writing to anybody
 * else, a stranger, or an unverified sender as the renter.
 */
class BookingMailTimelineTest extends TestCase
{
    private const RENTER = 'j.leroy@example.be';
    private const TREASURER = 'tresorier@groupe.be';

    /** Oldest first since « Messages » (#1966, D9): a conversation, opened at the bottom. */
    public function testTheManagersSeeEverythingOldestFirstWithWhatTheRenterSees(): void
    {
        $entries = BookingMailTimeline::forManager($this->sources());

        $this->assertSame(
            ['sent:10', 'inbound:21', 'inbound:22', 'inbound:23', 'inbound:24', 'sent:11', 'sent:12', 'page:3'],
            array_column($entries, 'key')
        );
        $visible = array_combine(array_column($entries, 'key'), array_column($entries, 'visible_to_renter'));
        $this->assertSame([
            'sent:10' => true,
            'inbound:21' => true,   // the renter
            'inbound:22' => false,  // a stranger quoting the reference
            'inbound:23' => true,   // the unit's box to the renter's other address
            'inbound:24' => false,  // the unit's box to the caretaker
            'sent:11' => false,     // automatic, and it never left
            'sent:12' => true,      // written, even though its e-mail failed
            'page:3' => true,
        ], $visible);
    }

    public function testUnreadAndAuthorAreCarriedOnTheManagersEntries(): void
    {
        $entries = BookingMailTimeline::forManager($this->sources());
        $byKey = array_combine(array_column($entries, 'key'), $entries);

        $this->assertTrue($byKey['page:3']['unread']);
        $this->assertTrue($byKey['inbound:21']['unread']);
        $this->assertFalse($byKey['inbound:22']['unread']);
        $this->assertSame('Marie Dupont', $byKey['sent:12']['author_name']);
        $this->assertSame('Pouvons-nous arriver à 18h ?', $byKey['sent:12']['text']);
        $this->assertSame(BookingMailTimeline::CHANNEL_PAGE, $byKey['page:3']['channel']);
        $this->assertTrue($byKey['page:3']['from_renter']);
        $this->assertSame('Une question sur les clés', $byKey['page:3']['excerpt']);  // flattened
    }

    public function testTheRenterSeesOnlyTheirOwnExchangeOldestFirst(): void
    {
        $entries = BookingMailTimeline::forRenter($this->sources());

        $this->assertSame(
            ['unit', 'renter', 'unit', 'unit', 'renter'],
            array_column($entries, 'side')
        );
        $texts = implode(' | ', array_column($entries, 'text'));
        $this->assertStringNotContainsString('gardien', $texts);
        $this->assertStringNotContainsString('inconnu', $texts);
        $this->assertStringContainsString('Pouvons-nous arriver à 18h ?', $texts);
        // The automatic e-mail is its subject, never its body.
        $this->assertSame('Nous avons bien reçu votre demande', $entries[0]['subject']);
        $this->assertTrue($entries[0]['automatic']);
        $this->assertSame('', $entries[0]['text']);
        $this->assertSame(BookingMailTimeline::CHANNEL_PAGE, $entries[4]['channel']);
    }

    public function testAnUnverifiedSenderNeverSpeaksAsTheRenterOnTheirPage(): void
    {
        $sources = new ThreadSources(
            [$this->received(30, self::RENTER, '2027-09-01 09:00', 'Je me présente comme vous', verified: false)],
            renterAddresses: [self::RENTER]
        );

        $this->assertSame([], BookingMailTimeline::forRenter($sources));
        $this->assertFalse(BookingMailTimeline::forManager($sources)[0]['visible_to_renter']);
    }

    public function testTheRenterAddressIsMatchedWhateverItsCase(): void
    {
        $sources = new ThreadSources(
            [$this->received(31, 'J.Leroy@Example.BE', '2027-09-01 09:00', 'Bonjour')],
            renterAddresses: [' j.leroy@example.be ']
        );

        $this->assertCount(1, BookingMailTimeline::forRenter($sources));
    }

    /**
     * A reply sent as HTML alone reads as its text on both sides — escaped
     * where it is printed, like any text — rather than as an empty bubble;
     * a message with a text part keeps that part, whatever its HTML says.
     */
    public function testAnHtmlOnlyMessageReadsAsItsText(): void
    {
        $sources = new ThreadSources(
            [
                $this->received(
                    40,
                    self::RENTER,
                    '2027-09-01 09:00',
                    '',
                    html: '<p>Bonjour,</p><p>Arriv&eacute;e <b>vers 18h</b>.</p><style>p{color:red}</style>'
                ),
                $this->received(41, self::RENTER, '2027-09-01 10:00', 'Texte seul', html: '<p>Autre chose</p>'),
            ],
            renterAddresses: [self::RENTER]
        );

        $renter = BookingMailTimeline::forRenter($sources);
        $this->assertSame("Bonjour,\n\nArrivée vers 18h.", $renter[0]['text']);
        $this->assertSame('Texte seul', $renter[1]['text']);

        $byKey = array_column(BookingMailTimeline::forManager($sources), null, 'key');
        $this->assertSame('Bonjour, Arrivée vers 18h.', $byKey['inbound:40']['excerpt']);
        $this->assertSame('Texte seul', $byKey['inbound:41']['text']);
    }

    /**
     * Lot F: the renter's page folds what a reply quotes, as the managers'
     * side does, and never signs a message of the unit's box with its From
     * name — a surname or an address a mail client put there: the unit
     * alone signs it.
     */
    public function testTheRenterViewFoldsQuotesAndSignsTheBoxWithTheUnitAlone(): void
    {
        $reply = "Merci !\n\nLe 03/09/2027 à 09:00, Les Scouts a écrit :\n> La facture suit.";
        $named = $this->sentFromBox(23, [self::RENTER], '2027-09-03 09:00', 'La facture suit.');
        $addressed = new InboundMessage(
            id: 25,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-K7Q2MX',
            linkOrigin: LinkOrigin::RECIPIENT,
            subject: 'Envoyé',
            fromEmail: 'xavier@unite.be',
            fromName: 'xavier@unite.be',
            messageId: '<s25@unite.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable('2027-09-03 10:00'),
            bodyText: 'Bonjour',
            bodyHtml: '',
            toEmails: [self::RENTER],
            direction: MessageDirection::SENT
        );
        $entries = BookingMailTimeline::forRenter(new ThreadSources(
            [$named, $addressed, $this->received(26, self::RENTER, '2027-09-03 11:00', $reply)],
            renterAddresses: [self::RENTER]
        ));

        $this->assertSame([null, null, null], array_column($entries, 'author_name'));
        $this->assertSame('Merci !', $entries[2]['parts']['shown']);
        $this->assertSame('Le 03/09/2027 à 09:00, Les Scouts a écrit :', $entries[2]['parts']['quote_intro']);
        $this->assertStringContainsString('> La facture suit.', $entries[2]['parts']['quoted']);
        $this->assertSame($reply, $entries[2]['text']);
    }

    public function testOfKeepsTheMailOnlyShapeForItsCallers(): void
    {
        $entries = BookingMailTimeline::of([$this->received(21, self::RENTER, '2027-09-02 10:00', 'Bonjour')]);

        $this->assertSame('received', $entries[0]['direction']);
        $this->assertNull($entries[0]['sent']);
        $this->assertInstanceOf(InboundMessage::class, $entries[0]['message']);
    }

    private function sources(): ThreadSources
    {
        return new ThreadSources(
            [
                $this->received(21, self::RENTER, '2027-09-02 10:00', 'Faut-il apporter des draps ?'),
                $this->received(22, 'inconnu@ailleurs.be', '2027-09-02 11:00', 'Message inconnu'),
                $this->sentFromBox(23, [self::TREASURER], '2027-09-03 09:00', 'La facture suit.'),
                $this->sentFromBox(24, ['gardien@unite.be'], '2027-09-03 10:00', 'Pour le gardien'),
            ],
            [
                $this->sent(10, 'rental.acknowledgement', SentEmail::STATUS_SENT, '2027-09-01 08:00'),
                $this->sent(11, 'rental.decision', SentEmail::STATUS_FAILED, '2027-09-04 08:00'),
                $this->sent(
                    12,
                    SentEmail::KIND_WRITTEN,
                    SentEmail::STATUS_FAILED,
                    '2027-09-05 08:00',
                    'Pouvons-nous arriver à 18h ?'
                ),
            ],
            [],
            [new RenterMessage(3, 1, "Une question\nsur les clés", new \DateTimeImmutable('2027-09-06 08:00'))],
            [self::RENTER, self::TREASURER],
            ['inbound:21', 'page:3'],
            [12 => 'Marie Dupont']
        );
    }

    private function received(
        int $id,
        string $from,
        string $at,
        string $body,
        bool $verified = true,
        string $html = ''
    ): InboundMessage {
        return new InboundMessage(
            id: $id,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-K7Q2MX',
            linkOrigin: LinkOrigin::SENDER,
            subject: 'Question',
            fromEmail: $from,
            fromName: null,
            messageId: '<m' . $id . '@example.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable($at),
            bodyText: $body,
            bodyHtml: $html,
            senderVerified: $verified
        );
    }

    /** @param list<string> $to */
    private function sentFromBox(int $id, array $to, string $at, string $body): InboundMessage
    {
        return new InboundMessage(
            id: $id,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-K7Q2MX',
            linkOrigin: LinkOrigin::RECIPIENT,
            subject: 'Envoyé',
            fromEmail: 'locations@unite.be',
            fromName: 'Les Scouts',
            messageId: '<s' . $id . '@unite.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable($at),
            bodyText: $body,
            bodyHtml: '',
            toEmails: $to,
            direction: MessageDirection::SENT
        );
    }

    private function sent(int $id, string $kind, string $status, string $at, ?string $written = null): SentEmail
    {
        return new SentEmail(
            $id,
            1,
            $kind,
            self::RENTER,
            $kind === 'rental.acknowledgement' ? 'Nous avons bien reçu votre demande' : 'Un message',
            'Corps automatique',
            '',
            [],
            '<x' . $id . '@unite.be>',
            $status,
            new \DateTimeImmutable($at),
            $written === null ? null : 5,
            null,
            $written
        );
    }
}
