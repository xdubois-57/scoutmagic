<?php

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\InlineImageGuard;
use Core\Mail\MailService;
use Core\Mail\MailTransportInterface;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * An image carried inside a message never reaches the reader as an image
 * (issue #1765): Gmail strips `data:`, Outlook shows `cid:` as an
 * attachment. MailService::send() removes both and says so in the journal.
 */
final class InlineImageGuardTest extends TestCase
{
    public function testADataImageIsRemoved(): void
    {
        $result = InlineImageGuard::strip('<p>Avant</p><img src="data:image/png;base64,AAAA" alt="QR"><p>Après</p>');

        $this->assertSame('<p>Avant</p><p>Après</p>', $result['html']);
        $this->assertSame(1, $result['removed']);
    }

    public function testACidImageIsRemovedWhateverTheQuotingAndCase(): void
    {
        $html = "<IMG alt='x' SRC='cid:logo@site'>|<img width=10 src=cid:a>|<img\nsrc = \"DATA:image/gif;base64,R0\" />";
        $result = InlineImageGuard::strip($html);

        $this->assertSame('||', $result['html']);
        $this->assertSame(3, $result['removed']);
    }

    /**
     * Review of PR #1791: a mail client strips a leading form feed and
     * decodes character references before reading the scheme, so the
     * guard does too.
     *
     * @return array<string, array{string}>
     */
    public static function disguisedEmbeds(): array
    {
        return [
            'leading form feed' => ["<p>a</p><img src=\"\x0Cdata:image/png;base64,AAAA\">"],
            'leading NUL' => ["<img src=\"\x00data:image/png;base64,AAAA\">"],
            'tab inside the scheme' => ["<img src=\"da\tta:image/png;base64,AAAA\">"],
            'entity-encoded scheme' => ['<img src="&#100;ata:image/png;base64,AAAA">'],
            'entity-encoded tab' => ['<img src="ci&#9;d:logo@unite">'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('disguisedEmbeds')]
    public function testADisguisedEmbedIsRemovedToo(string $html): void
    {
        $result = InlineImageGuard::strip($html);

        $this->assertSame(1, $result['removed']);
        $this->assertStringNotContainsString('<img', $result['html']);
    }

    /**
     * Review of PR #1791: removing an inner tag must not splice an outer
     * one back together — the guard repeats until nothing is left to cut.
     */
    public function testANestedEmbedCannotBeSplicedBackTogether(): void
    {
        $result = InlineImageGuard::strip('<p><im<img src="data:a">g src="data:image/png;base64,AAAA"></p>');

        $this->assertSame(2, $result['removed']);
        $this->assertStringNotContainsString('<img', $result['html']);
        $this->assertStringNotContainsString('data:', $result['html']);
    }

    public function testAHostedImageAndEverythingElseIsLeftAlone(): void
    {
        $html = '<img src="https://example.be/news/qr/X/Y" alt="data: cid: in alt">'
            . '<a href="data:text/plain,x">lien</a><p>cid: dans le texte</p>';

        $this->assertSame(['html' => $html, 'removed' => 0], InlineImageGuard::strip($html));
    }

    public function testAnAltMentioningDataDoesNotHideAHostedSrc(): void
    {
        $html = '<img alt="src=data:" src="https://example.be/a.png">';

        $this->assertSame(0, InlineImageGuard::strip($html)['removed']);
    }

    /**
     * The net under every sender: what leaves has no embedded image, and
     * the journal says which code tried — never the body itself.
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testSendStripsTheImageAndJournalsAWarning(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $journal = new JournalRepository($pdo);
        $dir = sys_get_temp_dir() . '/inlineimage_' . uniqid();
        mkdir($dir, 0700, true);

        $transport = new class () implements MailTransportInterface {
            public ?string $body = null;

            public function deliver(PHPMailer $mail, \Core\Mail\MailPurpose $purpose): void
            {
                $this->body = $mail->Body;
            }
        };

        $service = new MailService(
            mode: 'local',
            fromAddress: 'noreply@example.be',
            fromName: 'Unité Exemple',
            shortName: '25SV',
            dkimManager: new DkimManager($dir),
            dkimSelector: 'mail',
            transport: $transport,
            journal: new JournalService($journal)
        );

        try {
            $service->send(
                'famille@example.be',
                'Billet',
                '<p>Votre billet</p><img src="data:image/png;base64,SECRETQR">',
                'Votre billet'
            );
        } finally {
            @rmdir($dir);
        }

        $this->assertSame('<p>Votre billet</p>', $transport->body);

        $entries = array_values(array_filter(
            $journal->search(),
            static fn (array $entry): bool => $entry['event_type'] === 'mail_inline_image_removed'
        ));
        $this->assertCount(1, $entries);
        $this->assertSame('warning', $entries[0]['level']);
        $this->assertStringNotContainsString('SECRETQR', (string) $entries[0]['context']);
        $this->assertSame(1, json_decode((string) $entries[0]['context'], true)['count']);
    }

    public function testAnOrdinaryBodyIsSentUnchangedAndNothingIsJournaled(): void
    {
        $this->assertSame(
            ['html' => '<p>Bonjour</p>', 'removed' => 0],
            InlineImageGuard::strip('<p>Bonjour</p>')
        );
    }

    /**
     * Issue #2041: the guard reads the string after every sanitizing pass.
     * A « <img » inside a value was taken for a tag, its removal cut the
     * quote, and the next value left as a live form in a family's mailbox.
     * The body is as a site stored it before the sanitizer escaped values,
     * with a real embedded image next to it.
     */
    public function testAnImageWrittenInAnAttributeIsNotATag(): void
    {
        $stored = '<p><a title="<img src=data:a y=\'">x\'<b>k</b></a>'
            . '<a title="><form action=https://evil.example/><input name=a style=color:red>">z</a></p>';

        $this->assertSame(['html' => $stored, 'removed' => 0], InlineImageGuard::strip($stored));

        $withImage = InlineImageGuard::strip($stored . '<img src="data:image/png;base64,AAAA">');
        $this->assertSame(1, $withImage['removed']);
        $this->assertStringNotContainsString('<form', $withImage['html']);
        $this->assertStringNotContainsString('<input', $withImage['html']);
        $this->assertStringContainsString('title="&gt;&lt;form action', $withImage['html']);
    }

    /** What leaves is what the sanitizer said, for a body that came from it. */
    public function testASanitizedBodyReachesTheTransportUnchanged(): void
    {
        $sanitizer = new \Core\Security\HtmlSanitizer();
        $body = $sanitizer->sanitize(
            '<p><a title="<img src=data:a y=\'">x\'<b>k</b></a>'
            . '<a title="><form action=https://evil.example/><input name=a style=color:red>">z</a></p>'
        );
        $dir = sys_get_temp_dir() . '/inlineimage_' . uniqid();
        mkdir($dir, 0700, true);
        $transport = new class () implements MailTransportInterface {
            public ?string $body = null;

            public function deliver(PHPMailer $mail, \Core\Mail\MailPurpose $purpose): void
            {
                $this->body = $mail->Body;
            }
        };

        try {
            (new MailService(
                mode: 'local',
                fromAddress: 'noreply@example.be',
                fromName: 'Unité Exemple',
                shortName: '25SV',
                dkimManager: new DkimManager($dir),
                dkimSelector: 'mail',
                transport: $transport
            ))->send('famille@example.be', 'Camp', $body, 'Bonjour');
        } finally {
            @rmdir($dir);
        }

        $sent = (string) $transport->body;
        $this->assertSame($body, $sent);
        $this->assertSame($sent, $sanitizer->sanitize($sent));
        foreach (['<form', '<input', ' style="'] as $active) {
            $this->assertStringNotContainsString($active, $sent);
        }
    }
}
