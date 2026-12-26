<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Client;

use Modules\InboundMail\Api\UnreadReason;
use Modules\InboundMail\Mailbox\Mailbox;
use Modules\InboundMail\Mailbox\MailboxCredentials;
use Modules\InboundMail\Mime\MimeMessageParser;

/**
 * A mailbox held in memory, fed with raw RFC 5322 messages.
 *
 * **This is what makes the sync path testable in CI with no network**
 * (§ iteration 10). It is not a stub that returns canned `FetchedMessage`
 * objects: it runs real raw messages through `Mime\MimeMessageParser`.
 *
 * **That is not the parser production reads a message with** (issue #2102):
 * `ImapMailboxClient` hands the whole message to `webklex/php-imap`, and
 * uses this one only for encoded words and for the header of a message it
 * does not read. This one is bounded where the library is not, so a test
 * about what a hostile message does to a collection proves nothing here: it
 * belongs on `ImapMailboxClient` over a `ScriptedImapServer`
 * (`Tests\Modules\InboundMail\HostileMail`).
 *
 * It also **records what was asked of it**, so a test can assert the sync
 * loop's behaviour — that a folder was examined before being read, that the
 * cursor was respected — rather than only its output.
 */
class FakeMailboxClient implements IncomingMailboxClientInterface
{
    /** @var array<string, list<array{uid: int, raw: string, receivedAt: ?\DateTimeImmutable}>> */
    private array $foldersByPath = [];

    /** @var array<string, int> */
    private array $uidValidityByFolder = [];

    /** @var array<string, int> */
    private array $renumberBeforeFirstRead = [];

    /** @var array<string, true> */
    private array $sentFolders = [];

    /** @var array<string, list<string>> */
    private array $attributesByFolder = [];

    private bool $connected = false;

    /** @var list<string> */
    public array $calls = [];

    private ?\Throwable $connectFailure = null;

    /** @var (\Closure(): void)|null */
    private ?\Closure $onConnect = null;

    /** @var array<string, array<int, int>> sizes the server reports instead of the raw length */
    private array $sizes = [];

    /** @var array<string, array<int, true>> UIDs whose size the server leaves unanswered */
    private array $withheldSizes = [];

    /** @var (\Closure(string, int): void)|null */
    private ?\Closure $onFetch = null;

    /**
     * Every UID a fetch handed back, folder by folder and in order — so a
     * test can say that a message was read once, or never.
     *
     * @var array<string, list<int>>
     */
    public array $fetchedUids = [];

    public function __construct(private MimeMessageParser $parser = new MimeMessageParser())
    {
    }

    // ── Scripting the fixture ───────────────────────────────────────────

    /**
     * $receivedAt is the server's reception date (`INTERNALDATE`), which is
     * what a first read judges by (D11). Left out, the message counts as
     * just arrived: newer than any date a first read asks about, and among
     * such messages the higher UID is the more recent.
     */
    public function addRawMessage(
        string $folder,
        int $uid,
        string $raw,
        ?\DateTimeImmutable $receivedAt = null
    ): void {
        $this->foldersByPath[$folder][] = ['uid' => $uid, 'raw' => $raw, 'receivedAt' => $receivedAt];
        $this->uidValidityByFolder[$folder] ??= 1;
    }

    /**
     * Renumber a folder the way a server does after a restore or a
     * migration — the case a cursor that remembered only a UID would lose
     * mail over (§7.5).
     */
    public function setUidValidity(string $folder, int $uidValidity): void
    {
        $this->uidValidityByFolder[$folder] = $uidValidity;
    }

    /**
     * Have the server mark $folder `\Sent` (RFC 6154), as most do for the
     * folder their webmail files sent mail in. The folder exists, empty,
     * even before a message is added to it.
     */
    public function markSent(string $folder): void
    {
        $this->sentFolders[$folder] = true;
        $this->foldersByPath[$folder] ??= [];
        $this->uidValidityByFolder[$folder] ??= 1;
    }

    /**
     * Have the server list $folder with these attributes (`\Junk`,
     * `\Noselect`…). The folder exists, empty, from then on.
     */
    public function markAttributes(string $folder, string ...$attributes): void
    {
        $this->attributesByFolder[$folder] = array_values($attributes);
        $this->foldersByPath[$folder] ??= [];
        $this->uidValidityByFolder[$folder] ??= 1;
    }

    /**
     * Run $callback every time the box is opened — what happens elsewhere
     * on the site while a connection is under way, such as the box being
     * disabled from the list while its edit is being verified.
     *
     * @param \Closure(): void $callback
     */
    public function onConnect(\Closure $callback): void
    {
        $this->onConnect = $callback;
    }

    /**
     * Report $bytes as the size of $folder's message $uid (`RFC822.SIZE`),
     * whatever its raw length — a 40 MB message without writing one.
     */
    public function reportSize(string $folder, int $uid, int $bytes): void
    {
        $this->sizes[$folder][$uid] = $bytes;
    }

    /** Leave $folder's message $uid out of the `RFC822.SIZE` answer, as a server may. */
    public function withholdSize(string $folder, int $uid): void
    {
        $this->withheldSizes[$folder][$uid] = true;
    }

    /**
     * Run $callback just before each message is fetched — to look at what
     * the synchronisation wrote before reading it, or to fail that read.
     *
     * @param \Closure(string, int): void $callback
     */
    public function onFetch(\Closure $callback): void
    {
        $this->onFetch = $callback;
    }

    public function failNextConnect(\Throwable $failure): void
    {
        $this->connectFailure = $failure;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    // ── The client contract ─────────────────────────────────────────────

    public function connect(Mailbox $mailbox, MailboxCredentials $credentials): void
    {
        $this->calls[] = 'connect';

        if ($this->onConnect !== null) {
            ($this->onConnect)();
        }

        if ($this->connectFailure !== null) {
            $failure = $this->connectFailure;
            $this->connectFailure = null;

            throw new MailboxConnectionException($failure->getMessage(), 0, $failure);
        }

        $this->connected = true;
    }

    public function disconnect(): void
    {
        $this->calls[] = 'disconnect';
        $this->connected = false;
    }

    /**
     * @return RemoteFolder[]
     */
    public function listFolders(): array
    {
        $this->calls[] = 'listFolders';

        return array_map(
            fn(string $path): RemoteFolder => new RemoteFolder(
                $path,
                isset($this->sentFolders[$path]),
                $this->attributesByFolder[$path] ?? []
            ),
            array_keys($this->foldersByPath)
        );
    }

    public function folderState(string $folder): FolderState
    {
        $this->calls[] = 'folderState:' . $folder;

        $uids = array_map(static fn(array $entry) => $entry['uid'], $this->foldersByPath[$folder] ?? []);

        return new FolderState(
            $folder,
            $this->uidValidityByFolder[$folder] ?? 1,
            $uids === [] ? 0 : max($uids)
        );
    }

    /**
     * @return list<int>
     */
    public function uidsSince(string $folder, int $sinceUid, int $limit): array
    {
        $this->calls[] = 'uidsSince:' . $folder . ':' . $sinceUid;

        $uids = array_values(array_filter(
            array_map(static fn(array $entry): int => $entry['uid'], $this->foldersByPath[$folder] ?? []),
            static fn(int $uid): bool => $uid > $sinceUid
        ));
        sort($uids);

        return array_slice($uids, 0, max(0, $limit));
    }

    /**
     * @param int[] $uids
     * @return array<int, int>
     */
    public function messageSizes(string $folder, array $uids): array
    {
        $this->calls[] = 'messageSizes:' . $folder . ':' . count($uids);

        $wanted = array_flip($uids);
        $sizes = [];
        foreach ($this->foldersByPath[$folder] ?? [] as $entry) {
            if (isset($wanted[$entry['uid']]) && !isset($this->withheldSizes[$folder][$entry['uid']])) {
                $sizes[$entry['uid']] = $this->sizes[$folder][$entry['uid']] ?? strlen($entry['raw']);
            }
        }

        return $sizes;
    }

    /**
     * What the IMAP client does with `UID SEARCH SINCE` and the reception
     * dates, over the same messages: since $since by reception date, the
     * $limit most recent of them, never judged by UID.
     */
    /**
     * The folder is renumbered to $uidValidity just before its next first-read
     * selection — after the folder state of the same pass was read.
     */
    public function renumberBeforeFirstRead(string $folder, int $uidValidity): void
    {
        $this->renumberBeforeFirstRead[$folder] = $uidValidity;
    }

    public function firstReadSelection(string $folder, \DateTimeImmutable $since, int $limit): FirstReadSelection
    {
        $this->calls[] = 'firstReadSelection:' . $folder . ':' . $since->format('Y-m-d') . ':' . $limit;
        if (isset($this->renumberBeforeFirstRead[$folder])) {
            $this->uidValidityByFolder[$folder] = $this->renumberBeforeFirstRead[$folder];
            unset($this->renumberBeforeFirstRead[$folder]);
        }

        $entries = $this->foldersByPath[$folder] ?? [];
        $recent = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['receivedAt'] === null
                || $entry['receivedAt']->format('Y-m-d') >= $since->format('Y-m-d')
        ));
        usort($recent, static function (array $a, array $b): int {
            if ($a['receivedAt'] === null || $b['receivedAt'] === null) {
                $byDate = ($a['receivedAt'] === null ? 1 : 0) <=> ($b['receivedAt'] === null ? 1 : 0);
            } else {
                $byDate = $a['receivedAt'] <=> $b['receivedAt'];
            }

            return $byDate !== 0 ? -$byDate : $b['uid'] <=> $a['uid'];
        });
        $retained = array_map(static fn(array $entry): int => $entry['uid'], array_slice($recent, 0, max(0, $limit)));
        $uids = array_map(static fn(array $entry): int => $entry['uid'], $entries);

        return new FirstReadSelection(
            $retained,
            $uids === [] ? 0 : max($uids),
            count($entries) - count($retained),
            $this->uidValidityByFolder[$folder] ?? 1
        );
    }

    /**
     * @param int[] $uids
     * @return FetchedMessage[]
     */
    public function fetchUids(string $folder, array $uids): array
    {
        $this->calls[] = 'fetchUids:' . $folder . ':' . count($uids);

        $wanted = array_flip($uids);
        $entries = array_values(array_filter(
            $this->foldersByPath[$folder] ?? [],
            static fn(array $entry): bool => isset($wanted[$entry['uid']])
        ));
        usort($entries, static fn(array $a, array $b) => $a['uid'] <=> $b['uid']);

        $fetched = [];
        foreach ($entries as $entry) {
            if ($this->onFetch !== null) {
                ($this->onFetch)($folder, $entry['uid']);
            }
            // The same per-message guard the real client carries: a double
            // that loses a whole batch where production loses one message
            // is a double that tests the wrong thing.
            try {
                $fetched[] = $this->parse($folder, $entry);
            } catch (\Throwable) {
                continue;
            }
        }

        return $fetched;
    }

    public function fetchUnread(string $folder, int $uid, UnreadReason $reason): ?FetchedMessage
    {
        $this->calls[] = 'fetchUnread:' . $folder . ':' . $uid;

        foreach ($this->foldersByPath[$folder] ?? [] as $entry) {
            if ($entry['uid'] === $uid) {
                $header = explode("\r\n\r\n", $entry['raw'], 2)[0];

                return $this->parser->parse($header . "\r\n\r\n", $uid, $folder)
                    ->withReceivedAt($entry['receivedAt'])
                    ->unread($reason);
            }
        }

        return null;
    }

    /**
     * @param array{uid: int, raw: string, receivedAt: ?\DateTimeImmutable} $entry
     */
    private function parse(string $folder, array $entry): FetchedMessage
    {
        $message = $this->parser->parse($entry['raw'], $entry['uid'], $folder);
        $this->fetchedUids[$folder][] = $entry['uid'];

        // The server's reception date travels with the message, as
        // ImapMailboxClient reads it from `INTERNALDATE` (issue #1534).
        return $message->withReceivedAt($entry['receivedAt']);
    }
}
