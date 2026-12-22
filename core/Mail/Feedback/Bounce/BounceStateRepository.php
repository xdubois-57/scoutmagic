<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Bounce;

use Core\Security\EncryptionService;
use Core\Service\DateInput;
use PDO;

/**
 * Reads and writes `mail_bounce_states` — the only place the stored
 * address is decrypted (roadmap IT-05, AGENTS.md checklist point 3).
 */
class BounceStateRepository
{
    /** The encryption context for the stored address. */
    private const CONTEXT = 'mail_bounce_states.email';

    /**
     * The SHARED identity purpose, not one of this table's own.
     *
     * `EncryptionService::blindIndex()` states the rule: indexes
     * deliberately compared across tables must share one purpose. This one
     * is compared against `member_emails`, to answer « qui possède cette
     * adresse » when a bounce arrives naming nothing but a mailbox.
     */
    private const BLIND_INDEX_PURPOSE = 'email';

    /** How many rows the screens list before asking for a narrower question. */
    public const RECENT_LIMIT = 100;

    /**
     * How old a send may be and still be what a bounce report answers.
     *
     * One month, generous on purpose: a delivery-status report follows
     * its message by minutes, and the mailbox poll adds at most a day
     * (`SyncMailboxesHandler::MAX_INTERVAL_MINUTES`). The slack is there
     * so a genuinely delayed report is never thrown away — erring long
     * costs a slightly wider window, erring short discards real bounces.
     */
    public const RECEIPT_MAX_AGE = 'P1M';

    public function __construct(private PDO $pdo, private EncryptionService $encryption)
    {
    }

    public function find(string $email): ?BounceState
    {
        $statement = $this->pdo->prepare($this->selectClause() . ' WHERE email_blind_index = ?');
        $statement->execute([$this->blindIndex($email)]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findById(int $id): ?BounceState
    {
        $statement = $this->pdo->prepare($this->selectClause() . ' WHERE id = ?');
        $statement->execute([$id]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * Record one bounce against one address, creating the row or adding to
     * it.
     *
     * `$failures` only ever counts PERMANENT failures: a transient bounce
     * updates what is known — category, code, when — without moving the
     * address any closer to being blocked. That asymmetry is the whole of
     * « un temporaire est réessayé ».
     *
     * @param list<string> $citedMarkers what the report quotes of the
     *        message it returns ({@see SendMarker::citedIn()}); a report
     *        citing none that this site signed for this address is refused
     */
    public function record(
        string $email,
        BounceCategory $category,
        BounceSeverity $severity,
        string $statusCode,
        \DateTimeImmutable $now,
        array $citedMarkers
    ): ?BounceState {
        $existing = $this->find($email);
        $stamp = $now->format('Y-m-d H:i:s');

        // **The security boundary, and it belongs here rather than in the
        // parser.** A bounce report is written by whoever sent it, and a
        // watched mailbox is one anybody can write to — so a well-formed
        // report proves nothing on its own. A parser recognises a shape
        // and has no way to establish an origin; a guard there would only
        // look like one.
        //
        // The rule is one sentence: **a report counts only when a message
        // has gone out since the last report that counted.** A bounce is
        // an answer, and an answer needs a question more recent than the
        // last answer.
        //
        // That single rule does the work of three:
        //
        // - An address the site has never written to has no receipt at
        //   all, so nothing about it can ever be recorded.
        // - One message carrying the same failed recipient twice — two
        //   blank-line-separated groups, which costs an attacker nothing
        //   to write — counts once: the second finds `last_seen_at`
        //   already at or past the send it answers. So does a message
        //   re-read, which `MailboxSyncService` expects (a UIDVALIDITY
        //   reset, or the same message in two watched folders) and which
        //   reaches `analyze()` BEFORE its Message-ID check.
        // - And an old receipt authorises exactly one report rather than
        //   an endless supply. Otherwise knowing one address the unit has
        //   ever mailed would be enough to forge its way to a block.
        //
        // What it deliberately does NOT refuse is the honest sequence the
        // feature exists for: send, bounce, send, bounce, blocked. Each
        // send re-opens the door for exactly one answer.
        $lastSendAt = $this->lastSendAt($email);
        if ($lastSendAt === null) {
            return null;
        }

        // **And it has to answer THAT message** (issue #1920). A recent
        // send is true of every recipient the day after a mailing, so the
        // receipt alone let two forged reports around two mailings suspend
        // a chosen parent. A real report returns the headers of the message
        // it refused, with the marker the site signed for this very
        // recipient; a forged one has none to quote.
        //
        // The earlier of the two dates is what the rules below judge: the
        // marker says which message is answered — an old marker answers an
        // old message, however recent the last send — and the receipt says
        // the site chose to write there, which a marker alone does not: a
        // sign-in link typed by anybody carries one too.
        $citedSendAt = $this->citedSendAt($email, $citedMarkers);
        if ($citedSendAt === null) {
            return null;
        }
        $lastSendAt = min($lastSendAt, $citedSendAt);

        // **And the send has to be recent enough to be what this report
        // answers.** A real delivery-status report follows its message by
        // minutes and reaches us within one mailbox poll after that; a
        // report naming a send from two years ago answers nothing.
        //
        // Without this the gate read « has the site EVER written here »,
        // which is true of every member address the unit has ever mailed.
        if ($lastSendAt->add(new \DateInterval(self::RECEIPT_MAX_AGE)) < $now) {
            return null;
        }

        if ($existing !== null && $existing->lastSeenAt >= $lastSendAt) {
            return null;
        }

        if ($existing === null) {
            $statement = $this->pdo->prepare(
                'INSERT INTO mail_bounce_states
                    (email_encrypted, email_blind_index, category, severity, status_code,
                     failures, first_seen_at, last_seen_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $this->encryption->encrypt($email, self::CONTEXT),
                $this->blindIndex($email),
                $category->value,
                $severity->value,
                $statusCode,
                $severity === BounceSeverity::Permanent ? 1 : 0,
                $stamp,
                $stamp,
            ]);

            $state = $this->find($email);
            if ($state === null) {
                throw new \RuntimeException('The bounce state was written and could not be read back.');
            }

            return $state;
        }

        $failures = $existing->failures + ($severity === BounceSeverity::Permanent ? 1 : 0);

        $statement = $this->pdo->prepare(
            // `settling_since` back to NULL: this bounce is the answer
            // the clock was waiting for, so whatever was settling is
            // settled the other way and the next send starts a new one.
            'UPDATE mail_bounce_states
                SET category = ?, severity = ?, status_code = ?, failures = ?, last_seen_at = ?,
                    settling_since = NULL
              WHERE id = ?'
        );
        $statement->execute([
            $category->value,
            $severity->value,
            $statusCode,
            $failures,
            $stamp,
            $existing->id,
        ]);

        return new BounceState(
            $existing->id,
            $email,
            $category,
            $severity,
            $statusCode,
            $failures,
            $existing->firstSeenAt,
            $now,
            $existing->blockedAt,
            $existing->notifiedCode,
            null
        );
    }

    /** Stop writing to this address. */
    public function block(int $id, \DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE mail_bounce_states SET blocked_at = ? WHERE id = ? AND blocked_at IS NULL'
        );
        $statement->execute([$now->format('Y-m-d H:i:s'), $id]);
    }

    /**
     * Lift the block and put the counter back to zero.
     *
     * Both, together, and that is the point: unblocking without resetting
     * would re-block on the very next bounce, so the member's gesture
     * would buy them one message. It takes N failures again, exactly as if
     * the address had never bounced.
     *
     * `notified_code` is cleared too — an error the member has just acted
     * on is an error they should be told about again if it comes back.
     */
    public function unblock(int $id): void
    {
        $statement = $this->pdo->prepare(
            // `AND blocked_at IS NOT NULL`, exactly as `block()` guards
            // itself with the mirror condition: lifting is for an address
            // that IS blocked, and a row merely sitting at one failure
            // must not have its counter wiped by a stray POST.
            'UPDATE mail_bounce_states
                SET blocked_at = NULL, failures = 0, notified_code = NULL, settling_since = NULL
              WHERE id = ? AND blocked_at IS NOT NULL'
        );
        $statement->execute([$id]);
    }

    /** Remember that the member has been told about this particular error. */
    public function markNotified(int $id, string $statusCode): void
    {
        $statement = $this->pdo->prepare('UPDATE mail_bounce_states SET notified_code = ? WHERE id = ?');
        $statement->execute([$statusCode, $id]);
    }

    /**
     * Note that a message for this address has just gone to a relay, and
     * advance the « is it working again? » clock while we are here.
     *
     * **A send cannot clear the counter at the moment it happens**, and
     * getting that wrong would have disabled the whole mechanism in a way
     * no test of the blocking rule would have caught: the relay accepting
     * a message says nothing about delivery, and the bounce for that very
     * send arrives seconds later. Clearing on acceptance would therefore
     * wipe the count before every single bounce, and no address would ever
     * reach the threshold.
     *
     * **Nor can it be judged by the send that follows it.** A bounce
     * waits for the mailbox poll, up to a full day, so the interesting
     * question is how long one particular send has been quiet — not how
     * far apart the last two sends were. Asked the second way, two
     * messages in one batch (siblings sharing a parent's mailbox) settled
     * each other seconds apart and deleted the row at every mailing,
     * while an address mailed more often than the settling period never
     * settled at all and carried one stale failure for ever.
     *
     * So the first send after a bounce starts a clock — `settling_since`
     * — the sends that follow leave it alone, any new bounce clears it,
     * and once it has run its course the address has shown it works. The
     * row is then deleted rather than zeroed: a state recording no
     * failure, no block and no pending notification says nothing, and
     * keeping one would grow a table with an entry per address the unit
     * has ever written to.
     */
    public function recordSend(string $email, \DateTimeImmutable $now, bool $vouchedFor = false): void
    {
        // **Who the site writes to is DERIVED, never declared.** A receipt
        // is what lets a bounce naming an address be believed, so minting
        // one for an address a visitor typed hands the forgery gate to
        // whoever asked: claim it or post it into a public form, deliver a
        // forged report, repeat.
        //
        // An earlier attempt said this with a parameter on
        // `MailService::send()`, defaulting to « yes, this vouches ». That
        // was the wrong shape twice over — a security default that fails
        // OPEN, and one that 42 call sites had to remember, plus the
        // deferred-mail queue which replays a message without carrying it.
        // Every path missed was a hole, and several were.
        //
        // So the question is asked of the ADDRESS instead: is this one the
        // site already holds? `$vouchedFor` exists for the one case that
        // cannot be: a mailing-list address a staff member entered, which
        // lives in a module's table and which the module vouches for
        // itself at its own send.
        if (!$vouchedFor && !$this->isOnFile($email)) {
            return;
        }

        $this->stampReceipt($email, $now);

        $existing = $this->find($email);
        if ($existing === null) {
            // Nothing has bounced here. The receipt above is the whole of
            // what this send had to record.
            return;
        }

        // **A send never lifts a block.** A blocked address should not be
        // written to at all, but the module's own list-address path can
        // still reach one — and a clean-looking send silently deleting the
        // block would be an automatic unblock nobody asked for. A block is
        // lifted by the member or the super-admin, and by nobody else.
        if ($existing->isBlocked()) {
            return;
        }

        if ($existing->hasSettledBy($now)) {
            $this->forget($email);

            return;
        }

        if ($existing->startsSettling($now)) {
            $statement = $this->pdo->prepare(
                'UPDATE mail_bounce_states SET settling_since = ? WHERE id = ? AND settling_since IS NULL'
            );
            $statement->execute([$now->format('Y-m-d H:i:s'), $existing->id]);
        }
    }

    /**
     * Does the site already hold this address, rather than having been
     * handed it just now?
     *
     * A confirmed `member_emails` row or a `user_accounts` row: the two
     * core places an address earns its way into before the site writes to
     * it of its own accord. Both index under the shared `'email'` purpose,
     * which is what makes one lookup answer for both.
     *
     * `status = 'valid'` and not merely « present »: `addEmail()` accepts
     * any syntactically valid address as a `pending` row from any signed-in
     * member — that is what claiming an address IS — and a claim is not
     * proof. The confirmation sent to such a row therefore mints nothing,
     * and nothing real is lost, since a `pending` address is never resolved
     * for a mailing and that confirmation is the only message it can ever
     * receive.
     */
    private function isOnFile(string $email): bool
    {
        $blindIndex = $this->encryption->blindIndex(
            EncryptionService::normalizeEmailForIndex($email),
            self::BLIND_INDEX_PURPOSE
        );

        // **`member_years` is the third arm, and leaving it out made this
        // whole feature blind to the people it exists for.**
        //
        // The Desk address lives there and nowhere else: a member only
        // gets a `member_emails` row lazily, once they unsubscribe, and
        // then it is `inactive` rather than `valid`. A parent who never
        // signs in has no `user_accounts` row either. So the commonest
        // address on the site — the one the federation's roster carries,
        // the one `MemberDocumentMailer` mails an attestation to — was not
        // « on file » by this test, no receipt was minted for it, and
        // `record()` then dropped every bounce it ever produced. The site
        // would have gone on writing to a dead mailbox for ever, which is
        // precisely the reputation damage this iteration exists to stop.
        //
        // It belongs here on the merits, not as a patch: a Desk address is
        // imported from the roster, never typed by a visitor, so it is
        // exactly the « address the site already holds » this method asks
        // about. The blind index is directly comparable — `member_years`
        // and `user_accounts` share the one `'email'` purpose, which
        // `Core\Security\UserAccountRepository` already relies on by
        // joining the two columns to each other.
        $statement = $this->pdo->prepare(
            "SELECT 1
               FROM member_emails
              WHERE email_blind_index = ? AND status = 'valid'
              UNION ALL
             SELECT 1 FROM user_accounts WHERE email_blind_index = ?
              UNION ALL
             SELECT 1 FROM member_years WHERE email_blind_index = ?
              LIMIT 1"
        );
        $statement->execute([$blindIndex, $blindIndex, $blindIndex]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * The marker a message to this address leaves with, so that its bounce
     * can be told from a forged one ({@see SendMarker}).
     */
    public function markerFor(string $email, \DateTimeImmutable $now): string
    {
        return SendMarker::mint($this->encryption, $email, $now);
    }

    /**
     * When the latest message these markers prove was sent to this address,
     * or null when none of them does.
     *
     * @param list<string> $markers
     */
    private function citedSendAt(string $email, array $markers): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($markers as $marker) {
            $sentAt = SendMarker::sentAt($this->encryption, $marker, $email);
            if ($sentAt !== null && ($latest === null || $sentAt > $latest)) {
                $latest = $sentAt;
            }
        }

        return $latest;
    }

    /** When this site last wrote to this address, or null if it never has. */
    public function lastSendAt(string $email): ?\DateTimeImmutable
    {
        $statement = $this->pdo->prepare(
            'SELECT last_send_at FROM mail_send_receipts WHERE email_blind_index = ?'
        );
        $statement->execute([$this->blindIndex($email)]);

        $value = $statement->fetchColumn();

        return $value === false ? null : DateInput::fromStorage($value);
    }

    /**
     * Note that a message for this address has gone to a relay.
     *
     * An upsert spelled as several statements rather than one
     * vendor-specific clause: this runs on MySQL, MariaDB and SQLite, and
     * the unique index is what actually keeps it to one row per address.
     *
     * **Existence is asked for, never inferred from `rowCount()`.** This
     * application does not set `PDO::MYSQL_ATTR_FOUND_ROWS`, so MySQL
     * counts rows it CHANGED rather than rows it matched — the hazard
     * `Core\Config\SettingRepository::replaceIfUnchanged()` already
     * documents for itself. `last_send_at` is a `DATETIME`, one-second
     * resolution, and two messages to one address inside the same second
     * are routine: siblings share a parent's mailbox, and a batch walks
     * them back to back. The second write is identical, so `rowCount()`
     * answers 0, an UPDATE-then-INSERT falls through to the INSERT, and
     * the unique index raises a `PDOException` that the send loop — which
     * catches `MailException` only — would carry out of the whole batch,
     * halfway through a mailing.
     */
    private function stampReceipt(string $email, \DateTimeImmutable $now): void
    {
        $stamp = $now->format('Y-m-d H:i:s');
        $blindIndex = $this->blindIndex($email);

        $existing = $this->pdo->prepare('SELECT 1 FROM mail_send_receipts WHERE email_blind_index = ?');
        $existing->execute([$blindIndex]);

        if ($existing->fetchColumn() !== false) {
            $update = $this->pdo->prepare(
                'UPDATE mail_send_receipts SET last_send_at = ? WHERE email_blind_index = ?'
            );
            $update->execute([$stamp, $blindIndex]);

            return;
        }

        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO mail_send_receipts (email_blind_index, last_send_at) VALUES (?, ?)'
            );
            $insert->execute([$blindIndex, $stamp]);
        } catch (\PDOException) {
            // Another process inserted between the SELECT and here — two
            // scheduler passes, or a page view alongside one. The row now
            // exists, which is all this method wanted; bringing its date
            // forward is the same write as above.
            $update = $this->pdo->prepare(
                'UPDATE mail_send_receipts SET last_send_at = ? WHERE email_blind_index = ?'
            );
            $update->execute([$stamp, $blindIndex]);
        }
    }

    /**
     * Drop everything known about an address — used when a send settles a
     * clean one, and by the tests that need a blank slate.
     */
    public function forget(string $email): void
    {
        $statement = $this->pdo->prepare('DELETE FROM mail_bounce_states WHERE email_blind_index = ?');
        $statement->execute([$this->blindIndex($email)]);
    }

    /**
     * Every address currently blocked, newest first — what the super-admin
     * screen lists.
     *
     * @return list<BounceState>
     */
    public function blocked(int $limit = self::RECENT_LIMIT): array
    {
        $statement = $this->pdo->prepare(
            $this->selectClause() . ' WHERE blocked_at IS NOT NULL ORDER BY blocked_at DESC LIMIT ?'
        );
        $statement->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $statement->execute();

        return array_map(
            fn(array $row): BounceState => $this->hydrate($row),
            $statement->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    public function countBlocked(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM mail_bounce_states WHERE blocked_at IS NOT NULL');
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * The active members of a year one of whose addresses is suspended —
     * the Desk one, or a confirmed secondary one: the addresses the site
     * would otherwise write to. A `pending` claim is left out for the reason
     * {@see self::isOnFile()} gives.
     *
     * @return array<int, int> member id => that year's `member_years` id,
     *         which is what the member page's address takes
     */
    public function membersWithBlockedAddress(int $scoutYearId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT my.member_id, my.id
               FROM mail_bounce_states b
               JOIN member_years my ON my.email_blind_index = b.email_blind_index
              WHERE b.blocked_at IS NOT NULL AND my.scout_year_id = ? AND my.is_active = 1
              UNION
             SELECT my.member_id, my.id
               FROM mail_bounce_states b
               JOIN member_emails me ON me.email_blind_index = b.email_blind_index AND me.status = 'valid'
               JOIN member_years my ON my.member_id = me.member_id
              WHERE b.blocked_at IS NOT NULL AND my.scout_year_id = ? AND my.is_active = 1"
        );
        $statement->execute([$scoutYearId, $scoutYearId]);

        $members = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$memberId, $memberYearId]) {
            $members[(int) $memberId] = (int) $memberYearId;
        }

        return $members;
    }

    private function blindIndex(string $email): string
    {
        return $this->encryption->blindIndex(
            EncryptionService::normalizeEmailForIndex($email),
            self::BLIND_INDEX_PURPOSE
        );
    }

    private function selectClause(): string
    {
        return 'SELECT id, email_encrypted, category, severity, status_code, failures,
                       first_seen_at, last_seen_at, blocked_at, notified_code, settling_since
                  FROM mail_bounce_states';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): BounceState
    {
        return new BounceState(
            (int) $row['id'],
            $this->encryption->decrypt((string) $row['email_encrypted'], self::CONTEXT),
            BounceCategory::from((string) $row['category']),
            BounceSeverity::from((string) $row['severity']),
            (string) $row['status_code'],
            (int) $row['failures'],
            DateInput::requireFromStorage($row['first_seen_at'], 'mail_bounce_states.first_seen_at'),
            DateInput::requireFromStorage($row['last_seen_at'], 'mail_bounce_states.last_seen_at'),
            DateInput::fromStorage($row['blocked_at']),
            $row['notified_code'] === null ? null : (string) $row['notified_code'],
            DateInput::fromStorage($row['settling_since'])
        );
    }
}
