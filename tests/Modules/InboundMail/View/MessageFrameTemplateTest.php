<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\View;

use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageDirection;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * Issue #1917: the HTML body of a received message is shown in a sandboxed
 * frame, never written into the page. The partial is the one every screen
 * showing a received message goes through (§8.58), so testing it covers
 * the inbox, the triage, finance's receipts, a booking's mail and a camp.
 */
final class MessageFrameTemplateTest extends TestCase
{
    public function testTheHtmlBodyIsInAFrameWhereNothingRuns(): void
    {
        $frame = $this->frame($this->render('<p>Bonjour</p>'));

        $sandbox = $frame->getAttribute('sandbox');
        $this->assertSame(
            ['allow-same-origin', 'allow-popups', 'allow-popups-to-escape-sandbox'],
            preg_split('/\s+/', trim($sandbox))
        );
        $this->assertStringNotContainsString('allow-scripts', $sandbox);
        $this->assertStringNotContainsString('allow-forms', $sandbox);
        $this->assertStringNotContainsString('allow-top-navigation', $sandbox);
        $this->assertSame('no-referrer', $frame->getAttribute('referrerpolicy'));
        $this->assertSame('Contenu du message', $frame->getAttribute('title'));
    }

    public function testTheBodyIsInsideTheFrameAndNowhereElse(): void
    {
        $html = $this->render('<p>Bonjour <strong>Jeanne</strong></p>');

        $this->assertStringNotContainsString('<strong>Jeanne</strong>', $html);
        $srcdoc = $this->frame($html)->getAttribute('srcdoc');
        $this->assertStringContainsString('<body><p>Bonjour <strong>Jeanne</strong></p></body>', $srcdoc);
    }

    public function testTheFrameDocumentOpensLinksOutsideAndSendsNoReferrer(): void
    {
        $srcdoc = $this->frame($this->render('<p>x</p>'))->getAttribute('srcdoc');

        $this->assertStringContainsString('<base target="_blank">', $srcdoc);
        $this->assertStringContainsString('<title>Contenu du message</title>', $srcdoc);
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $srcdoc);
        $this->assertMatchesRegularExpression(
            '#<link rel="stylesheet" href="/assets/css/inbound-message-frame\.css(\?v=[^"]*)?">#',
            $srcdoc
        );
    }

    /**
     * A quote in the body must not end the attribute: what follows it would
     * otherwise be read as attributes of the frame itself — an
     * `allow-scripts` added to its sandbox, or an `onload`.
     */
    public function testAQuoteInTheBodyCannotLeaveTheAttribute(): void
    {
        $body = '<p title="&quot; onload=&quot;alert(1)">a "b" \'c\' &amp; d</p>';
        $html = $this->render($body);

        $frame = $this->frame($html);
        $this->assertFalse($frame->hasAttribute('onload'));
        $this->assertStringContainsString($body, $frame->getAttribute('srcdoc'));
        $this->assertSame(1, substr_count($html, '<iframe'));
    }

    public function testAPlainTextBodyIsStillPartOfThePage(): void
    {
        $html = $this->render('', 'Bonjour,');

        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringContainsString('Bonjour,', $html);
    }

    private function frame(string $html): \DOMElement
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR);
        $frames = $dom->getElementsByTagName('iframe');
        $this->assertSame(1, $frames->length);

        $frame = $frames->item(0);
        $this->assertInstanceOf(\DOMElement::class, $frame);

        return $frame;
    }

    private function render(string $bodyHtml, string $bodyText = ''): string
    {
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
            bodyText: $bodyText,
            bodyHtml: $bodyHtml,
            direction: MessageDirection::RECEIVED,
            senderVerified: true
        );

        return TestTwig::create(['inbound_mail'])
            ->render('@inbound_mail/partials/message_text.html.twig', ['message' => $message]);
    }
}
