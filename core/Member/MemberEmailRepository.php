<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * Same convention as Core\Security\MagicLinkRepository/
 * PasswordResetRepository: every timestamp comparison is computed in PHP
 * and bound as a parameter, never MySQL's NOW(), so this repository (and
 * its tests) work unmodified against the SQLite test database too.
 */
class MemberEmailRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Creates a new 'manual' address, always 'pending'. Caller
     * (MemberEmailService::addEmail()) has already checked no row exists
     * for this (member, address) pair — the unique index is the last-
     * resort safety net, not the primary dedupe path.
     */
    public function create(
        int $memberId,
        string $email,
        string $source,
        string $status,
        ?string $confirmationTokenHash,
        ?\DateTimeImmutable $confirmationExpiresAt
    ): int {
        $normalized = strtolower(trim($email));
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_emails
                (member_id, email_encrypted, email_blind_index, source, status,
                 confirmation_token_hash, confirmation_expires_at, last_confirmation_sent_at, confirmed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt->execute([
            $memberId,
            $this->encryption->encrypt($normalized, 'member_emails.email'),
            $this->encryption->blindIndex($normalized, 'email'),
            $source,
            $status,
            $confirmationTokenHash,
            $confirmationExpiresAt?->format('Y-m-d H:i:s'),
            $confirmationTokenHash !== null ? $now : null,
            $status === MemberEmail::STATUS_VALID ? $now : null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Creates a secondary address that is confirmed from the start — one
     * brought over from another site by the data migration (issue #1766):
     * `manual`, `valid`, with no confirmation token and no expiry, so
     * nothing can ever be sent or clicked for it.
     *
     * `$createdAt` is when the old site recorded the address (shown as the
     * date it was added); `$confirmedAt` is the moment of the import. Both
     * are bound from PHP, never the engine's clock, like every timestamp
     * here.
     */
    public function createConfirmed(
        int $memberId,
        string $email,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $confirmedAt
    ): int {
        $normalized = strtolower(trim($email));
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_emails
                (member_id, email_encrypted, email_blind_index, source, status,
                 confirmation_token_hash, confirmation_expires_at, last_confirmation_sent_at, confirmed_at,
                 created_at)
             VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $this->encryption->encrypt($normalized, 'member_emails.email'),
            $this->encryption->blindIndex($normalized, 'email'),
            MemberEmail::SOURCE_MANUAL,
            MemberEmail::STATUS_VALID,
            $confirmedAt->format('Y-m-d H:i:s'),
            $createdAt->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * The keyed blind index of an already normalised address — what
     * `member_emails.email_blind_index` holds, and the only form in which a
     * caller outside this repository may keep a trace of an address (an
     * unkeyed hash of a guessable value is a confirmation oracle).
     */
    public function addressKey(string $normalized): string
    {
        return $this->encryption->blindIndex($normalized, 'email');
    }

    /**
     * Whether `$email` is the Desk address on the member's LATEST record —
     * the one a member has by right and never as a secondary address. The
     * latest record is the one of the latest scout year, read even when it
     * carries no address, so an address Desk removed is not « current »
     * (the rule of {@see \Core\Member\MemberService}, issue #1101).
     */
    public function isCurrentDeskAddress(int $memberId, string $email): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT my.email_blind_index
             FROM member_years my
             JOIN scout_years sy ON sy.id = my.scout_year_id
             WHERE my.member_id = ?
             ORDER BY sy.start_date DESC
             LIMIT 1'
        );
        $stmt->execute([$memberId]);
        $latest = $stmt->fetchColumn();
        if (!is_string($latest) || $latest === '') {
            return false;
        }

        return hash_equals(
            $latest,
            $this->encryption->blindIndex(strtolower(trim($email)), 'email')
        );
    }

    public function findById(int $id): ?MemberEmail
    {
        $stmt = $this->pdo->prepare('SELECT * FROM member_emails WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * @return MemberEmail[] every address for this member (any status/
     *         source), most recently created first — the member page lists
     *         them all, synthesizing the Desk row separately (see
     *         MemberEmailService::listForMember()).
     */
    public function findByMember(int $memberId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM member_emails WHERE member_id = ? ORDER BY created_at DESC, id '
            . 'DESC');
        $stmt->execute([$memberId]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Batch variant of findValidByMember() — every currently-'valid'
     * 'manual' row for a whole list of members in ONE query, grouped by
     * member id. Added for pages that list many members at once (e.g. a
     * whole unit's roster) and would otherwise call findValidByMember()
     * once per member.
     *
     * @param int[] $memberIds
     * @return array<int, MemberEmail[]> keyed by member_id; a member with
     *         no valid secondary address is simply absent from the array
     */
    public function findValidByMemberIds(array $memberIds): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM member_emails
             WHERE member_id IN ($placeholders) AND status = 'valid' AND source = 'manual'
             ORDER BY member_id, created_at ASC, id ASC"
        );
        $stmt->execute($memberIds);

        $grouped = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $memberId = (int) $row['member_id'];
            $grouped[$memberId][] = $this->hydrate($row);
        }

        return $grouped;
    }

    /**
     * The dedupe check behind "duplicate email within the same member
     * (any status) must reuse the existing row" — and the lookup behind
     * resolving the Desk address's own status override row.
     */
    public function findByMemberAndEmail(int $memberId, string $email): ?MemberEmail
    {
        $blindIndex = $this->encryption->blindIndex(strtolower(trim($email)), 'email');
        $stmt = $this->pdo->prepare('SELECT * FROM member_emails WHERE member_id = ? AND email_blind_index = ?');
        $stmt->execute([$memberId, $blindIndex]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * Every member_emails row (any member, any source) sharing this exact
     * address — module addendum: unsubscribing an address must apply to
     * the address itself, not only the one member profile a particular
     * mass-mail send happened to be tied to. The same address can
     * legitimately be linked to several members (e.g. a parent's address
     * added to more than one child). The group-mail unsubscribe notification
     * lists those members without changing the rows' login validity.
     *
     * @return MemberEmail[]
     */
    public function findAllByEmail(string $email): array
    {
        $blindIndex = $this->encryption->blindIndex(strtolower(trim($email)), 'email');
        $stmt = $this->pdo->prepare('SELECT * FROM member_emails WHERE email_blind_index = ?');
        $stmt->execute([$blindIndex]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every member_id with at least one currently-'valid' 'manual' row
     * matching this email's blind index — Core\Security\RoleResolver's
     * extension point for login-by-secondary-email. A 'pending'/'inactive'
     * row must never resolve a login.
     *
     * **Nor must a 'desk' row** (issue #1100). One is only a status
     * override for an address Desk imported, written the first time a
     * mailing resolves it (findOrCreateDeskOverride()), and it outlives a
     * later change of that address in Desk. Counting it here made the
     * FORMER address a login of its own for ever: linked to the member,
     * holding its health record, inheriting its role — after the unit had
     * changed the address precisely to cut it off. The CURRENT Desk
     * address needs no row to log in: it is matched on member_years
     * directly, per scout year, which is the only place that says which
     * address Desk gives a member that year.
     *
     * @return int[]
     */
    public function findMemberIdsByValidBlindIndex(string $blindIndex): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT member_id FROM member_emails
             WHERE email_blind_index = ? AND status = 'valid' AND source = 'manual'"
        );
        $stmt->execute([$blindIndex]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Every currently-'valid' 'manual' row matching this blind index,
     * decrypted — the plaintext twin of findMemberIdsByValidBlindIndex(),
     * under the same rule (a 'desk' row is no identity), for the one
     * caller that needs the address itself and not just the members it
     * reaches: Core\Security\AuthService, which gives a secondary address
     * logging in for the first time its own user_accounts row and has
     * nothing but the magic link's blind index to go on.
     *
     * @return MemberEmail[]
     */
    public function findValidByBlindIndex(string $blindIndex): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM member_emails
             WHERE email_blind_index = ? AND status = 'valid' AND source = 'manual' ORDER BY id"
        );
        $stmt->execute([$blindIndex]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The batched twin of findValidBlindIndexesByMember(): the login blind
     * index of every confirmed secondary address of each of these members,
     * oldest first, derived the same way (from the decrypted address).
     *
     * @param int[] $memberIds
     * @return array<int, list<string>> member id => blind indexes
     */
    public function findValidBlindIndexesByMemberIds(array $memberIds): array
    {
        $indexes = [];
        foreach ($this->findValidByMemberIds($memberIds) as $memberId => $emails) {
            foreach ($emails as $email) {
                $indexes[$memberId][] = $this->encryption->blindIndex(strtolower(trim($email->email)), 'email');
            }
        }

        return $indexes;
    }

    /**
     * The batched twin of isBlindIndexInactiveForMember(): every (member,
     * address) pair of these members that is explicitly inactive.
     *
     * @param int[] $memberIds
     * @return array<int, list<string>> member id => inactive blind indexes
     */
    public function findInactiveBlindIndexesByMemberIds(array $memberIds): array
    {
        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT member_id, email_blind_index FROM member_emails
             WHERE member_id IN ($placeholders) AND status = 'inactive'"
        );
        $stmt->execute($memberIds);

        $indexes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $indexes[(int) $row['member_id']][] = (string) $row['email_blind_index'];
        }

        return $indexes;
    }

    /**
     * Whether this exact (member, address) pair is explicitly inactive.
     * RoleResolver excludes it for login; group-mail opt-outs never set
     * this status. Pure blind-index lookup, no decryption needed.
     */
    public function isBlindIndexInactiveForMember(int $memberId, string $blindIndex): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM member_emails WHERE member_id = ? AND email_blind_index = ? AND status = 'inactive'"
        );
        $stmt->execute([$memberId, $blindIndex]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return MemberEmail[] every currently-'valid' row for this member
     *         (source-agnostic) — Modules\MassMail\Service\MassMailService's
     *         recipient expansion reads secondary addresses from here; the
     *         Desk address itself is resolved separately (it's not stored
     *         here unless it has an override row, see
     *         resolveOrCreateDeskOverride()).
     */
    public function findValidByMember(int $memberId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM member_emails WHERE member_id = ? AND status = 'valid' AND source "
            . "= 'manual'");
        $stmt->execute([$memberId]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The login blind index of every address findValidByMember() returns,
     * in the same order.
     *
     * Derived here, from the decrypted address, rather than by the caller:
     * the purpose string `'email'` is the one part of a blind index a second
     * layer must never write from memory, because a wrong one does not fail —
     * it silently matches no account (issue #629). Recomputed rather than
     * read from `email_blind_index` so the answer is the one
     * findByMemberAndEmail() would look the address up under.
     *
     * @return string[]
     */
    public function findValidBlindIndexesByMember(int $memberId): array
    {
        return array_map(
            fn(MemberEmail $email): string => $this->encryption->blindIndex(strtolower(trim($email->email)), 'email'),
            $this->findValidByMember($memberId)
        );
    }

    /**
     * Find-or-create the 'desk'-sourced status-override row for this
     * exact Desk address (module addendum, see schema/core.sql's
     * member_emails comment) — lazily materialized only when mass-mail
     * resolution or an unsubscribe action first needs one to exist,
     * defaulting to 'valid' (the Desk address is otherwise always usable).
     * Never created at Desk import time. A later change of the member's
     * Desk address starts fresh with no row here, and the row of the
     * former address is deleted by the next import
     * (StaleDeskEmailCleanup) — until then it grants nothing, since
     * no login or access lookup reads a 'desk' row (issue #1100). This is
     * not rare: it happens to every member whose address changes after
     * they received one mailing.
     */
    public function findOrCreateDeskOverride(int $memberId, string $email): MemberEmail
    {
        $existing = $this->findByMemberAndEmail($memberId, $email);
        if ($existing !== null) {
            return $existing;
        }

        try {
            $id = $this->create($memberId, $email, MemberEmail::SOURCE_DESK, MemberEmail::STATUS_VALID, null, null);
        } catch (\PDOException $e) {
            // Only a unique-key violation can be the race: findByMemberAndEmail
            // found nothing, but a concurrent request created the row in
            // between — re-select rather than fail. Any other refusal (a
            // trigger's SIGNAL 45000, a constraint, an outage) is a write
            // that failed, and re-reading for it found nothing and ended in an
            // \Error that hid the database's own (#1237).
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            $existing = $this->findByMemberAndEmail($memberId, $email);
            if ($existing === null) {
                // A 23000 that is not our duplicate (SQLite reports a trigger's
                // refusal under it too): nothing to return, so say why.
                throw $e;
            }

            return $existing;
        }

        $created = $this->findById($id);
        \assert($created !== null);
        return $created;
    }

    /**
     * Deletes every 'desk' row whose address is no longer the Desk address
     * of its member in any of $keptYearIds nor in any scout year that has
     * not ended on $today — the leftovers of a Desk address that changed
     * (issue #1100). Returns how many went. Callers go through
     * StaleDeskEmailCleanup, which supplies the years.
     *
     * Deleted rather than set 'inactive': an 'inactive' row on an address
     * that becomes the member's Desk address again would silently refuse
     * that address its login (RoleResolver reads the pair), and a 'desk'
     * row carries nothing else worth keeping — group-mail consent and
     * bounces are recorded per address, elsewhere. A mailing that went to
     * the row keeps its delivery (mass_mail_deliveries.member_email_id is
     * ON DELETE SET NULL).
     *
     * $keptYearIds are the years login reads (AuthorizationYears): an
     * address that is the member's Desk address in one of them still logs
     * in through it, and its row — an 'inactive' one above all — still
     * applies. That set includes a public year whose end date has passed,
     * on a site whose transition has not been run yet in September.
     * Every year not yet ended is kept on top, for a year being prepared
     * before it enters that set. Never scout_years.is_current: it is
     * written 1 on every row and never updated, so it would keep every
     * past year's address alive.
     *
     * A correlated subquery the engine decides:
     * MemberEmailRepositoryOnMysqlTest holds it on the production engine.
     *
     * @param int[] $keptYearIds
     */
    public function deleteStaleDeskOverrides(\DateTimeImmutable $today, array $keptYearIds): int
    {
        // 0 names no scout year: it keeps the IN list non-empty, so the
        // statement has one shape whatever the caller passes.
        $keptYearIds = array_values(array_unique([0, ...array_map('intval', $keptYearIds)]));
        $placeholders = implode(',', array_fill(0, count($keptYearIds), '?'));

        $stmt = $this->pdo->prepare(
            "DELETE FROM member_emails
             WHERE source = 'desk'
               AND NOT EXISTS (
                   SELECT 1
                     FROM member_years my
                     JOIN scout_years sy ON sy.id = my.scout_year_id
                    WHERE my.member_id = member_emails.member_id
                      AND my.email_blind_index = member_emails.email_blind_index
                      AND (sy.end_date >= ? OR my.scout_year_id IN ({$placeholders}))
               )"
        );
        $stmt->execute([$today->format('Y-m-d'), ...$keptYearIds]);

        return $stmt->rowCount();
    }

    public function markValid(int $id): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "UPDATE member_emails SET status = 'valid', confirmed_at = ?, confirmation_token_hash = NULL, "
                . "confirmation_expires_at = NULL WHERE id = ?"
        );
        $stmt->execute([$now, $id]);
    }

    /**
     * Reactivate (member's own page action, or a Desk-address override
     * row): straight back to 'valid', no reconfirmation.
     */
    public function reactivate(int $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE member_emails SET status = 'valid' WHERE id = ?");
        $stmt->execute([$id]);
    }

    /** @return list<array{id: int, member_id: int}> Rows actually restored, never pending addresses. */
    public function reactivateInactiveByEmail(string $email): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, member_id FROM member_emails WHERE email_blind_index = ? AND status = 'inactive' ORDER BY id"
        );
        $stmt->execute([$this->encryption->blindIndex(strtolower(trim($email)), 'email')]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $update = $this->pdo->prepare(
            "UPDATE member_emails SET status = 'valid', deactivated_at = NULL WHERE id = ? AND status = 'inactive'"
        );
        $restored = [];
        foreach ($rows as $row) {
            $update->execute([(int) $row['id']]);
            if ($update->rowCount() === 1) {
                $restored[] = ['id' => (int) $row['id'], 'member_id' => (int) $row['member_id']];
            }
        }
        return $restored;
    }

    /**
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function atomically(callable $action): mixed
    {
        return \Core\Database\TransactionScope::run($this->pdo, $action);
    }

    /**
     * Unsubscribe (mass-mail mechanism only — never reachable from the
     * member's own page directly).
     */
    public function markInactive(int $id): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare("UPDATE member_emails SET status = 'inactive', deactivated_at = ? WHERE id = ?");
        $stmt->execute([$now, $id]);
    }

    /**
     * Regenerates the confirmation token for a resend — same row, new
     * hash/expiry, cooldown timestamp bumped.
     */
    public function refreshConfirmation(
        int $id,
        string $confirmationTokenHash,
        \DateTimeImmutable $confirmationExpiresAt
    ): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE member_emails SET confirmation_token_hash = ?, confirmation_expires_at = ?, '
                . 'last_confirmation_sent_at = ? WHERE id = ?'
        );
        $stmt->execute([$confirmationTokenHash, $confirmationExpiresAt->format('Y-m-d H:i:s'), $now, $id]);
    }

    /**
     * Hard delete — a pending address cancels outright, a valid/inactive
     * secondary address is permanently removed (module addendum: never
     * for a 'desk'-sourced row, enforced by the caller).
     */
    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM member_emails WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): MemberEmail
    {
        return new MemberEmail(
            id: (int) $row['id'],
            memberId: (int) $row['member_id'],
            email: $this->encryption->decrypt($row['email_encrypted'], 'member_emails.email'),
            source: (string) $row['source'],
            status: (string) $row['status'],
            confirmationTokenHash: $row['confirmation_token_hash'] !== null
                ? (string) $row['confirmation_token_hash']
                : null,
            confirmationExpiresAt: DateInput::fromStorage(
                $row['confirmation_expires_at'] === null ? null : (string) $row['confirmation_expires_at']
            ),
            lastConfirmationSentAt: DateInput::fromStorage(
                $row['last_confirmation_sent_at'] === null ? null : (string) $row['last_confirmation_sent_at']
            ),
            confirmedAt: DateInput::fromStorage($row['confirmed_at'] === null ? null : (string) $row['confirmed_at']),
            deactivatedAt: DateInput::fromStorage(
                $row['deactivated_at'] === null ? null : (string) $row['deactivated_at']
            ),
            createdAt: DateInput::requireFromStorage((string) $row['created_at'], 'created_at')
        );
    }
}
