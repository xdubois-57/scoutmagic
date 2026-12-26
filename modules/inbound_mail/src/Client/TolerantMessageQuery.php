<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Client;

use Illuminate\Support\Collection;
use Modules\InboundMail\Mailbox\MailboxCredentials;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Query\WhereQuery;

/**
 * The library's query, except that one message it cannot parse never fails
 * the batch it arrived in.
 *
 * `webklex/php-imap` parses every message inside `get()`, and a parse error
 * there throws for the WHOLE batch: the good messages beside the bad one are
 * not returned either, the sync records a failure, its cursor does not move,
 * and every later pass meets the same message again. Anybody who knows the
 * address can send that message — a `Date:` the library cannot read
 * (`Date: pas une date`), or two `Date:` headers — and stop the box for good.
 *
 * Its `soft_fail` option is not the answer, for three reasons: it is read
 * from the library's global configuration, never from the account options
 * `ImapMailboxClient::connect()` passes; it catches only four exception
 * classes, and the two-`Date:` case — where the PHP release refuses it —
 * escapes as a Carbon exception that is none of them; and what it does
 * catch it drops without a word.
 *
 * So the one per-message step, `make()`, is guarded here instead:
 *
 * - a message that does not parse is parsed again **without its `Date:`
 *   lines** — which is the only header the library parses eagerly enough
 *   to fail on. It comes back with no date, and
 *   `ImapMailboxClient::sentAt()` already stores such a message, dated at
 *   the sync that reads it, rather than losing it. Its reception date is
 *   the server's `INTERNALDATE` either way (issue #1534). Its raw header
 *   block is put back as the server wrote it, since the sender's
 *   authentication is read from it later;
 * - a message that still does not parse is left out, and its UID is kept
 *   so the client can say so. The batch carries on either way.
 *
 * **And a message the library could not survive is never handed to it**
 * (issue #2102): {@see MessageShapeGuard} walks each one first, its header
 * before its body is even fetched. Such a UID is kept apart, for the client
 * to answer with what its header alone says.
 *
 * Network and protocol errors are untouched: they are raised by the
 * SEARCH and FETCH commands before `make()` is reached, and still fail the
 * batch as the connection problems they are.
 */
final class TolerantMessageQuery extends WhereQuery
{
    /** @var int[] UIDs stored without their unreadable `Date:` */
    private array $undated = [];

    /** @var int[] UIDs that could not be parsed at all */
    private array $unreadable = [];

    /** @var array<int, string> UIDs never handed to the library => their header block, cut to a bound */
    private array $refused = [];

    /**
     * How much of a body one command asks for (issue #2102). The library
     * reads an answer line by line and keeps every line beside the whole: a
     * body made of empty lines weighs twenty-four times its size there.
     */
    private const BODY_SLICE_BYTES = 512 * 1024;

    /** How often a slice is asked for before the server is taken not to give it. */
    private const SECTION_ATTEMPTS = 3;

    /** What is read of the header of a message the site does not read. */
    public const HEADER_ONLY_BYTES = 64 * 1024;

    /** @var array<int, string> each fetched UID's `INTERNALDATE`, as the server wrote it */
    private array $internalDates = [];

    /**
     * What `Folder::query()` does, building this class instead of the
     * library's own.
     */
    public static function on(Folder $folder, ?MailboxCredentials $credentials = null): self
    {
        $client = $folder->getClient();
        $client->checkConnection();
        // EXAMINE, not the library's `openFolder()`, which SELECTs (#1231).
        // Marking the folder active afterwards keeps every later call of
        // the library from opening it again, read-write.
        ImapFolderReader::examine($folder, $credentials);
        $client->setActiveFolder($folder->path);

        return new self($client, $client->extensions);
    }

    /**
     * The library's fetch, made passive (#1231).
     *
     * The library reads a body with `RFC822.TEXT`, which a real server
     * answers by setting `\Seen`, then — asked to « leave unread » —
     * sends a `STORE -FLAGS \Seen` for each message that had been unread,
     * and fetches its flags once more. The box was changed and put back:
     * a mail client open at the same moment saw the message turn read.
     *
     * Here the header comes from `BODY.PEEK[HEADER]`, the body from
     * `BODY.PEEK[TEXT]`, neither of which sets a flag, both a bounded slice
     * at a time (issue #2102), and the flags are not fetched at all — this
     * module has no use for them. Each message is handed to `make()` as
     * already seen, which is what stops the library's own `peek()` from
     * sending a STORE to undo a read that never happened.
     *
     * @param Collection<int, int> $available_messages
     * @return array{uids: array<int, int>, flags: array<int, string[]>, headers: array<int, string>,
     *     contents: array<int, string>, extensions: array<int, mixed>}
     */
    protected function fetch(Collection $available_messages): array
    {
        $connection = $this->client->getConnection();
        if (!$connection instanceof ImapProtocol) {
            // The PHP-extension protocol, which connect() never asks for.
            return parent::fetch($available_messages);
        }

        if ($this->fetch_order === 'desc') {
            $available_messages = $available_messages->reverse();
        }

        /** @var array<int, int> $uids */
        $uids = $available_messages->forPage($this->page, $this->limit)->toArray();
        if ($uids === []) {
            return ['uids' => [], 'flags' => [], 'headers' => [], 'contents' => [], 'extensions' => []];
        }

        $headers = [];
        foreach ($uids as $uid) {
            $header = self::section($connection, (int) $uid, 'HEADER', 0, MessageShapeGuard::MAX_HEADER_BYTES + 1);
            if (is_array($header)) {
                $headers[(int) $uid] = $header[0];
            } elseif ($header === false) {
                // There, but never given: said unread, with nothing to show
                // of it, rather than passed over in silence.
                $this->refuse((int) $uid, '');
            }
        }

        // The server's reception date (issue #1534), which the sender does
        // not write and so cannot move. Asked alone, for the reason
        // ImapMailboxClient::mostRecentlyReceived() gives: with one item
        // the library skips an unsolicited FETCH that lacks it. A server
        // that refuses it costs the date, never the batch — the
        // synchronisation then stamps its own clock.
        try {
            $dates = $connection->fetch(['INTERNALDATE'], $uids, null, $this->sequence)->validatedData();
            foreach (is_array($dates) ? $dates : [] as $uid => $date) {
                if (is_string($date)) {
                    $this->internalDates[(int) $uid] = $date;
                }
            }
        } catch (\Throwable) {
            $this->internalDates = [];
        }

        $contents = [];
        if ($this->getFetchBody()) {
            // One body per command (#1542): a set of fifty in one answer
            // is fifty bodies held at once, and one large message among
            // them used to be enough to exhaust the host's memory.
            foreach ($headers as $uid => $header) {
                if (MessageShapeGuard::refusesHeader($header)) {
                    $this->refuse($uid, $header);
                    continue;
                }
                $body = self::body($connection, $uid);
                if ($body === null) {
                    // Deleted while it was read: its first slices are not
                    // the message.
                    $this->unreadable[] = $uid;
                } elseif ($body === false) {
                    $this->refuse($uid, $header);
                } else {
                    $contents[$uid] = $body;
                }
            }
        }

        return [
            'uids' => $uids,
            'flags' => array_fill_keys(array_keys($headers), ['\\Seen']),
            'headers' => $headers,
            'contents' => $contents,
            'extensions' => [],
        ];
    }

    /**
     * A whole body, one slice after another until one comes back short —
     * never the part of one that stopped coming: null and false as
     * `section()` answers them.
     */
    private static function body(ImapProtocol $connection, int $uid): string|false|null
    {
        $body = '';
        do {
            $slice = self::section($connection, $uid, 'TEXT', strlen($body), self::BODY_SLICE_BYTES);
            if (!is_array($slice)) {
                return $slice;
            }
            $body .= $slice[0];
        } while ($slice[1] && strlen($slice[0]) === self::BODY_SLICE_BYTES);

        return $body;
    }

    /**
     * One slice of a message, read without setting a flag.
     *
     * Two items asked for, so the library keys each answer by its name: the
     * server answers `BODY[TEXT]<0>` to a `BODY.PEEK[TEXT]<0.512>` (RFC 3501,
     * FETCH response), which a single-item request would never match. One that
     * answers without the offset gave the whole section.
     *
     * With two items the library files under the UID the last answer it got,
     * so an unsolicited FLAGS one (another client changed them) takes the
     * place of the bytes: they are then asked for again. Such an update is
     * sent once.
     *
     * @return array{0: string, 1: bool}|false|null the bytes, and whether they
     *         are a slice; null when the server has no such message any more;
     *         false when it answers for it but never with the bytes
     */
    private static function section(
        ImapProtocol $connection,
        int $uid,
        string $section,
        int $offset,
        int $length
    ): array|false|null {
        for ($attempt = 1; $attempt <= self::SECTION_ATTEMPTS; $attempt++) {
            $answers = $connection
                ->fetch(['UID', "BODY.PEEK[{$section}]<{$offset}.{$length}>"], [$uid], null, IMAP::ST_UID)
                ->validatedData();
            $parts = is_array($answers) ? ($answers[$uid] ?? null) : null;
            if (!is_array($parts)) {
                return null;
            }
            foreach (["BODY[{$section}]<{$offset}>" => true, "BODY[{$section}]" => false] as $name => $isSlice) {
                if (array_key_exists($name, $parts)) {
                    // An empty section is `NIL` for some servers.
                    $bytes = is_string($parts[$name]) && $parts[$name] !== 'NIL' ? $parts[$name] : '';

                    return [$bytes, $isSlice];
                }
            }
        }

        return false;
    }

    /**
     * The header block alone of a message the site will not read, cut to a
     * bound; null when the server no longer has it, or does not give it.
     */
    public static function headerOnly(ImapProtocol $connection, int $uid): ?string
    {
        $header = self::section($connection, $uid, 'HEADER', 0, self::HEADER_ONLY_BYTES);

        return is_array($header) ? self::cutHeader($header[0]) : null;
    }

    /** Cut at a line's end: a half line would read as another header. */
    private static function cutHeader(string $header): string
    {
        if (strlen($header) < self::HEADER_ONLY_BYTES) {
            return $header;
        }
        $header = substr($header, 0, self::HEADER_ONLY_BYTES);

        return substr($header, 0, (int) strrpos($header, "\n") + 1);
    }

    private function refuse(int $uid, string $header): void
    {
        $this->refused[$uid] = self::cutHeader($header);
    }

    /** @return array<int, string> UID => its header block, cut to a bound */
    public function refusedHeaders(): array
    {
        return $this->refused;
    }

    /** @return int[] */
    public function undatedUids(): array
    {
        return $this->undated;
    }

    /** The `INTERNALDATE` the server gave for $uid, null when it gave none. */
    public function internalDateOf(int $uid): ?string
    {
        return $this->internalDates[$uid] ?? null;
    }

    /** @return int[] */
    public function unreadableUids(): array
    {
        return $this->unreadable;
    }

    /**
     * @param array<mixed> $flags as the library's own `make()` receives them
     */
    protected function make(int $uid, int $msglist, string $header, string $content, array $flags): ?Message
    {
        if (isset($this->refused[$uid]) || in_array($uid, $this->unreadable, true)) {
            return null;
        }
        if (MessageShapeGuard::refuses($header, $content)) {
            $this->refuse($uid, $header);

            return null;
        }

        try {
            $message = parent::make($uid, $msglist, $header, $content, $flags);
            if ($message !== null) {
                return $message;
            }
        } catch (\Throwable) {
            // Read again below, without the header that fails.
        }

        try {
            $message = parent::make($uid, $msglist, self::withoutDate($header), $content, $flags);
        } catch (\Throwable) {
            $message = null;
        }

        if ($message === null) {
            $this->unreadable[] = $uid;

            return null;
        }

        $parsedHeader = $message->getHeader();
        if ($parsedHeader !== null) {
            $parsedHeader->raw = $header;
        }
        $this->undated[] = $uid;

        return $message;
    }

    /**
     * The header block without any `Date:` field, folded continuation lines
     * included. Nothing else is touched: `Resent-Date:` and the like are
     * other fields, and the library does not parse them.
     */
    public static function withoutDate(string $header): string
    {
        $lines = preg_split('/(?<=\n)/', $header, -1, PREG_SPLIT_NO_EMPTY) ?: [$header];
        $kept = '';
        $inDate = false;

        foreach ($lines as $line) {
            // A line opening on whitespace continues the field above it,
            // so it goes or stays with that field.
            if ($line[0] !== ' ' && $line[0] !== "\t") {
                $inDate = preg_match('/^date[ \t]*:/i', $line) === 1;
            }
            if (!$inDate) {
                $kept .= $line;
            }
        }

        return $kept;
    }
}
