<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\View;

use Core\Mail\SenderAuthentication;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageDirection;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * Issue #1121: the one partial every screen showing a received message
 * includes (rentals' Courrier, a camp's correspondence, finance's « Courrier
 * à trier », the triage and mailbox screens) says « Expéditeur non
 * vérifié » exactly when nobody vouched for the sender.
 */
final class SenderBadgeTemplateTest extends TestCase
{
    public function testAnUnverifiedSenderIsMarked(): void
    {
        $this->assertStringContainsString('Expéditeur non vérifié', $this->render(senderVerified: false));
    }

    public function testAVerifiedSenderIsNot(): void
    {
        $this->assertSame('', trim($this->render(senderVerified: true)));
    }

    public function testAMessageTheBoxSentIsNever(): void
    {
        $this->assertSame('', trim($this->render(senderVerified: false, direction: MessageDirection::SENT)));
    }

    /** Issue #1964: no verdict, a verdict that proves nothing, and a failure do not read the same. */
    public function testEachStateOfAnUnverifiedSenderSaysItsOwnThingInItsOwnColour(): void
    {
        $unreported = $this->render(false, reading: SenderAuthentication::Unreported);
        $this->assertStringContainsString('Authentification non renseignée', $unreported);
        $this->assertStringContainsString('text-bg-warning', $unreported);
        $this->assertStringNotContainsString('Échec', $unreported);

        $inconclusive = $this->render(false, reading: SenderAuthentication::Inconclusive);
        $this->assertStringContainsString('Authentification non concluante', $inconclusive);
        $this->assertStringContainsString('text-bg-warning', $inconclusive);

        $failed = $this->render(false, reading: SenderAuthentication::Failed);
        $this->assertStringContainsString('Échec d&#039;authentification', $failed);
        $this->assertStringContainsString('text-bg-danger', $failed);
    }

    public function testEveryStateCarriesItsExplanationInTheTooltip(): void
    {
        $html = $this->render(false, reading: SenderAuthentication::Unreported);

        $this->assertStringContainsString('title="Le serveur de réception n&#039;a fourni aucun verdict', $html);
    }

    /** A message stored before the cause was kept keeps the generic wording: nothing is deduced from the old flag. */
    public function testAHistoricalMessageKeepsTheGenericWording(): void
    {
        $html = $this->render(false);

        $this->assertStringContainsString('Expéditeur non vérifié', $html);
        $this->assertStringContainsString('text-bg-warning', $html);
        $this->assertStringNotContainsString('Échec', $html);
    }

    /** A reading that says « failed » on a verified or sent message shows nothing: the flag decides. */
    public function testTheReadingNeverShowsOnAVerifiedOrSentMessage(): void
    {
        $this->assertSame('', trim($this->render(true, reading: SenderAuthentication::Failed)));
        $this->assertSame('', trim($this->render(
            false,
            MessageDirection::SENT,
            SenderAuthentication::Failed
        )));
    }

    private function render(
        bool $senderVerified,
        MessageDirection $direction = MessageDirection::RECEIVED,
        SenderAuthentication $reading = SenderAuthentication::Unknown
    ): string {
        $message = new InboundMessage(
            id: 1,
            mailboxId: 1,
            consumerId: 'rental',
            businessReference: 'LOC-K7Q2M4',
            linkOrigin: LinkOrigin::SENDER,
            subject: 'Nouvelle adresse pour la caution',
            fromEmail: 'jeanne@example.be',
            fromName: 'Jeanne Martin',
            messageId: '<m1@example.be>',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable('2027-07-01 10:00:00'),
            bodyText: 'Bonjour,',
            bodyHtml: '',
            direction: $direction,
            senderVerified: $senderVerified,
            senderAuthentication: $reading
        );

        return TestTwig::create(['inbound_mail'])
            ->render('@inbound_mail/partials/sender_badge.html.twig', ['message' => $message]);
    }
}
