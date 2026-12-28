<?php

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Mail\DkimManager;
use Core\Mail\Feedback\Bounce\SendMarker;
use Core\Mail\MailPurpose;
use Core\Mail\MailService;
use Core\Mail\MailTransportInterface;
use Core\Mail\VerbatimHeaderMailer;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The message as it actually leaves, not the header array (#2141): PHPMailer
 * encodes long values, with a lower limit over `mail()`.
 */
class MailHeaderOutputTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return ['mail()' => ['local'], 'SMTP' => ['smtp']];
    }

    #[DataProvider('modes')]
    public function testHeadersMachinesReadLeaveUnencodedWithOneMessageId(string $mode): void
    {
        $transport = new class implements MailTransportInterface {
            public string $raw = '';

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $mail->preSend();
                $this->raw = $mail->getSentMIMEMessage();
            }
        };
        $url = '<https://unite.example.be/desinscription/' . str_repeat('a1b2c3', 12) . '>';

        (new MailService(
            mode: $mode,
            fromAddress: 'noreply@example.be',
            fromName: 'Unité',
            shortName: '25SV',
            dkimManager: new DkimManager(sys_get_temp_dir() . '/nodkim_' . uniqid()),
            dkimSelector: 'mail',
            smtpHost: 'smtp.example.be',
            transport: $transport
        ))->send(
            to: 'parent@example.be',
            subject: 'Bonjour',
            bodyHtml: '<p>Bonjour</p>',
            bodyText: 'Bonjour',
            extraHeaders: [
                'List-Unsubscribe' => $url,
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                'Message-ID' => '<loc-0123456789abcdef@unite.example.be>',
            ]
        );

        $this->assertStringContainsString('List-Unsubscribe: ' . $url, $transport->raw);
        $this->assertStringContainsString('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $transport->raw);
        $this->assertSame(1, preg_match_all('/^Message-ID:/mi', $transport->raw));
        $this->assertStringContainsString('Message-ID: <loc-0123456789abcdef@unite.example.be>', $transport->raw);
    }

    public function testTheSendMarkerStaysWholeOverMail(): void
    {
        $mail = new VerbatimHeaderMailer(true);
        $mail->isMail();
        $mail->setFrom('noreply@example.be');
        $mail->addAddress('parent@example.be');
        $mail->Body = 'x';
        $marker = '1767000000-0123456789ab-' . str_repeat('f', 32);
        $mail->addVerbatimHeader(SendMarker::HEADER, $marker);
        $mail->preSend();

        $this->assertStringContainsString(SendMarker::HEADER . ': ' . $marker, $mail->getSentMIMEMessage());
    }

    public function testAValueWithALineBreakInjectsNothing(): void
    {
        $mail = new VerbatimHeaderMailer(true);

        $this->expectException(\PHPMailer\PHPMailer\Exception::class);
        $mail->addVerbatimHeader('List-Unsubscribe', "<a>\r\nBcc: autre@example.be");
    }
}
