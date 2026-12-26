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

/**
 * Reading a remote mailbox, abstracted away from IMAP (§7.2).
 *
 * **Every method on this interface is a read.** There is no `markSeen()`,
 * no `move()`, no `delete()` and no `createFolder()`, and that is the
 * point: ScoutMagic is a gateway onto somebody's mailbox, not a mail
 * client, and the way to guarantee it never touches their mail is to give
 * it no vocabulary for doing so (§7.5). An implementation that fetched a
 * body without PEEK would still violate the rule — see `ImapMailboxClient`
 * for how that is pinned.
 *
 * Implementations must never log a message's content or a credential
 * (§8.6), and must never swallow a TLS failure: an invalid certificate is
 * an error, never a silent downgrade.
 */
interface IncomingMailboxClientInterface
{
    /**
     * Open the mailbox. Throws `MailboxConnectionException` on failure —
     * including on a certificate that does not verify.
     */
    public function connect(Mailbox $mailbox, MailboxCredentials $credentials): void;

    public function disconnect(): void;

    /**
     * The folders actually present, so the configuration page can show what
     * is there rather than making the operator type folder names blind —
     * and which of them the server marks as the box's sent mail, which the
     * synchronisation reads for the consumers that ask for it (#720).
     *
     * @return RemoteFolder[]
     */
    public function listFolders(): array;

    public function folderState(string $folder): FolderState;

    /**
     * The UIDs in $folder strictly greater than $sinceUid, oldest first, at
     * most $limit of them — a search, no message fetched.
     *
     * Bounded on purpose: a first sync of a five-year-old mailbox must not
     * try to pull five years in one request that the host's
     * max_execution_time will kill halfway. The caller reads them one at a
     * time with `fetchUids()`, moving its cursor after each, and comes back
     * for the rest (#1542).
     *
     * @return list<int>
     */
    public function uidsSince(string $folder, int $sinceUid, int $limit): array;

    /**
     * Each UID's size on the server (`RFC822.SIZE`), in bytes — metadata
     * only, no body, no flag. Read before a message is, so a message above
     * the site's ceiling is never fetched at all (#1542). A UID the server
     * does not answer for is left out, and the sync then does not fetch it.
     *
     * @param int[] $uids
     * @return array<int, int>
     */
    public function messageSizes(string $folder, array $uids): array;

    /**
     * Which messages the first read of $folder takes (D11): those the server
     * received on or after $since, at most $limit of them, the most recent
     * by reception date (`INTERNALDATE`) — never by UID.
     *
     * A read like the others: the folder is EXAMINEd, the server searched,
     * and at most the reception dates fetched. No body, no flag.
     */
    public function firstReadSelection(string $folder, \DateTimeImmutable $since, int $limit): FirstReadSelection;

    /**
     * The messages of $folder carrying these UIDs, oldest UID first. A UID
     * no longer in the folder, or a message that cannot be parsed, is
     * simply not in the answer: the caller moves past every UID it asked
     * for either way, so none is read twice and none blocks the rest.
     *
     * A message too complex to be parsed safely comes back with its header
     * only and `FetchedMessage::$unreadReason` set (issue #2102).
     *
     * @param int[] $uids
     * @return FetchedMessage[]
     */
    public function fetchUids(string $folder, array $uids): array;

    /**
     * What the header of one message says, and nothing below it — a bounded
     * read, for a message the site does not read (issue #2102). Null when it
     * is no longer in the folder.
     */
    public function fetchUnread(string $folder, int $uid, UnreadReason $reason): ?FetchedMessage;
}
