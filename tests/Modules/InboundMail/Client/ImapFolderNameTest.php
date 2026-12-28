<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Client;

use Core\Mail\ImapFolderName;
use Modules\InboundMail\Client\ImapMailboxClient;
use Modules\InboundMail\Client\RemoteFolder;
use Modules\InboundMail\Mailbox\Mailbox;
use Modules\InboundMail\Mailbox\MailboxCredentials;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Mailbox\SyncState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Folders whose names the server spells in modified UTF-7 (#2141): stored as
 * listed, they were encoded a second time and never found again.
 */
class ImapFolderNameTest extends TestCase
{
    /**
     * @return array<string, array{string, string}> server spelling, readable
     */
    public static function names(): array
    {
        return [
            'accent and ampersand' => ['&AMk-t&AOk- &- camps', 'Été & camps'],
            'Gmail sent folder' => ['[Gmail]/Messages envoy&AOk-s', '[Gmail]/Messages envoyés'],
            'plain' => ['Archives', 'Archives'],
        ];
    }

    #[DataProvider('names')]
    public function testAFolderListsReadsAndDisplays(string $path, string $readable): void
    {
        $server = new ScriptedImapServer();
        $server->folders = ['INBOX' => [], $path => [3 => "Subject: ici\r\n\r\nCorps\r\n"]];
        $client = new ImapMailboxClient(new ScriptedImapManager($server));
        $client->connect(
            new Mailbox(1, ProviderType::IMAP, 'imap.example.be', 993, 'ssl', 'info@unite.be', [$path], true, SyncState::OK),
            new MailboxCredentials('info@unite.be', 'secret')
        );

        $this->assertContains($path, RemoteFolder::paths($client->listFolders()));
        $this->assertSame('ici', $client->fetchUids($path, [3])[0]->subject);
        // A name stored readable, typed before the fix, is still found.
        $this->assertSame('ici', $client->fetchUids($readable, [3])[0]->subject);
        $this->assertSame($readable, ImapFolderName::display($path));
    }

    public function testAnAmpersandThatIsNotAnEncodingIsShownAsItStands(): void
    {
        $this->assertSame('R&D', ImapFolderName::display('R&D'));
    }
}
