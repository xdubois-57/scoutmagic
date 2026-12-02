<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\OfficialDocuments\Repository;

use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\OfficialDocuments\Value\HealthSheet;

/**
 * The only place a health sheet is encrypted or decrypted (SECURITY.md §5),
 * and the only place its JSON shape is ever a string.
 *
 * Everything above this class works with `HealthSheet`, a value object of
 * plain answers. Nothing above it sees ciphertext, nothing above it knows
 * the sheet is stored as JSON, and nothing in here writes to the journal or
 * builds a message out of what it read — which matters here more than
 * almost anywhere on the site: this is the one table holding health data
 * about children.
 *
 * Keyed on `members.id`, the persistent identity, with one row per member
 * replaced in place. A child's allergies do not restart every September,
 * which is why there is no scout year here (AGENTS.md § Database allows the
 * exception; `member_notes` is the same shape).
 */
class HealthSheetRepository
{
    private const ENCRYPTION_CONTEXT = 'official_documents_health_sheets.content';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * This member's sheet, or null when they have none.
     *
     * A row whose content cannot be decrypted answers null rather than
     * throwing: the key was rotated, or the row predates a restore. A
     * family then sees an empty form they can fill in again, which is a
     * far better screen than an error page — and the next save replaces
     * the unreadable row.
     */
    public function findForMember(int $memberId): ?HealthSheet
    {
        $stmt = $this->pdo->prepare(
            'SELECT content_encrypted, last_used_at FROM official_documents_health_sheets WHERE member_id = ?'
        );
        $stmt->execute([$memberId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        try {
            $json = $this->encryption->decrypt((string) $row['content_encrypted'], self::ENCRYPTION_CONTEXT);
        } catch (\Throwable) {
            // Deliberately swallowed, and deliberately not journaled: the
            // only thing worth saying would name the member, and there is
            // nothing an administrator could do with it anyway.
            return null;
        }

        $decoded = json_decode($json, true);

        return HealthSheet::fromArray(is_array($decoded) ? $decoded : []);
    }

    /**
     * Write this member's sheet, replacing whatever was there, creating the
     * row when there is none.
     *
     * `last_used_at` moves on every save, because saving IS using it. It
     * also moves when a document is generated from it (IT-04), which is
     * what `touch()` is for.
     *
     * **The consent is recorded only when the row is created** (issue
     * #1671): `$consented` writes `consent_given_at` and `consent_given_by`
     * on the INSERT, and a row that already exists keeps whatever it had —
     * a later save never moves a consent, and never invents one on a sheet
     * saved before the box existed. A caller that has no consent to record
     * and must not create anything uses `replace()`.
     *
     * @return bool whether a row was created (and so whether a consent, if
     *              there was one, was recorded)
     */
    public function save(
        int $memberId,
        HealthSheet $sheet,
        \DateTimeImmutable $now,
        bool $consented = false,
        ?int $consentedBy = null
    ): bool {
        $content = $this->encryption->encrypt(
            (string) json_encode($sheet->toArray(), JSON_UNESCAPED_UNICODE),
            self::ENCRYPTION_CONTEXT
        );
        $stamp = $now->format('Y-m-d H:i:s');

        // One statement rather than a read-then-branch: two households
        // saving the same child's sheet at once would otherwise race into
        // a duplicate-key error on the unique index.
        $stmt = $this->pdo->prepare(
            'INSERT INTO official_documents_health_sheets
                 (member_id, content_encrypted, last_used_at, created_at, updated_at,
                  consent_given_at, consent_given_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                 content_encrypted = VALUES(content_encrypted),
                 last_used_at = VALUES(last_used_at),
                 updated_at = VALUES(updated_at)'
        );
        $stmt->execute([
            $memberId,
            $content,
            $stamp,
            $stamp,
            $stamp,
            $consented ? $stamp : null,
            $consented ? $consentedBy : null,
        ]);

        // This application does not set MYSQL_ATTR_FOUND_ROWS: an INSERT …
        // ON DUPLICATE KEY UPDATE reports 1 for a row it created and 2 (or 0)
        // for one it updated, on MySQL and MariaDB alike.
        return $stmt->rowCount() === 1;
    }

    /**
     * Replace the content of a sheet that already exists, and create
     * nothing (issue #1671).
     *
     * What a save without the consent box ticked is allowed to do: a family
     * editing a sheet they already hold may do so, and a request that finds
     * no row — never consented, or erased since the form was opened — writes
     * nothing at all. One `UPDATE`, so the « no row, no write » decision is
     * the engine's and not a read followed by a write another request can
     * slip between.
     *
     * @return bool whether a row was written (true only for a sheet that exists)
     */
    public function replace(int $memberId, HealthSheet $sheet, \DateTimeImmutable $now): bool
    {
        $content = $this->encryption->encrypt(
            (string) json_encode($sheet->toArray(), JSON_UNESCAPED_UNICODE),
            self::ENCRYPTION_CONTEXT
        );
        $stamp = $now->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'UPDATE official_documents_health_sheets
                SET content_encrypted = ?, last_used_at = ?, updated_at = ?
              WHERE member_id = ?'
        );
        $stmt->execute([$content, $stamp, $stamp, $memberId]);

        // The engine's own answer, and nothing asked afterwards: encrypt()
        // starts every ciphertext with a fresh random IV, so a row that
        // matches is ALWAYS changed and « 0 rows » can only mean « no row ».
        // A follow-up exists() would reopen the race this method closes — a
        // row created in between would make a write that stored nothing
        // report success, and the family's typed sheet would be lost.
        return $stmt->rowCount() > 0;
    }

    /**
     * When the consent to keep this member's sheet was given, or null when
     * there is no sheet or it predates the consent box.
     *
     * Read without decrypting anything, like `lastUsedAt()`.
     */
    public function consentGivenAt(int $memberId): ?\DateTimeImmutable
    {
        $stmt = $this->pdo->prepare(
            'SELECT consent_given_at FROM official_documents_health_sheets WHERE member_id = ?'
        );
        $stmt->execute([$memberId]);
        $value = $stmt->fetchColumn();

        return ($value === false || $value === null) ? null : DateInput::fromStorage((string) $value);
    }

    /**
     * Say that this sheet is still in use, without touching its content.
     *
     * Generating a document from a sheet is a family relying on it, so it
     * postpones the retention purge exactly as retyping it would (IT-05).
     * A member with no sheet is a no-op rather than an error.
     */
    public function touch(int $memberId, \DateTimeImmutable $now): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE official_documents_health_sheets SET last_used_at = ? WHERE member_id = ?'
        );
        $stmt->execute([$now->format('Y-m-d H:i:s'), $memberId]);
    }

    /** Whether this member id holds a sheet, readable or not. */
    public function exists(int $memberId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM official_documents_health_sheets WHERE member_id = ?');
        $stmt->execute([$memberId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Brings the sheet held by $duplicateMemberId to $keptMemberId (issue
     * #1462, Service\HealthSheetMergeListener). One sheet per member is the
     * table's rule, so when both hold one the most recently USED is kept
     * (`last_used_at`; the kept member's on a tie) and the other deleted.
     *
     * @return 'none'|'moved'|'kept_duplicate'|'kept_existing'
     */
    public function mergeMember(int $keptMemberId, int $duplicateMemberId): string
    {
        // Locked: a family's save or a document's touch() committing
        // between this read and the delete below would otherwise have the
        // newer sheet deleted in favour of the older one. The caller — the
        // merge, or its catch-up — owns the transaction.
        $stmt = $this->pdo->prepare(
            'SELECT member_id, last_used_at FROM official_documents_health_sheets
             WHERE member_id IN (?, ?) FOR UPDATE'
        );
        $stmt->execute([$keptMemberId, $duplicateMemberId]);
        $lastUsed = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $lastUsed[(int) $row['member_id']] = (string) $row['last_used_at'];
        }

        if (!isset($lastUsed[$duplicateMemberId])) {
            return 'none';
        }

        $delete = $this->pdo->prepare('DELETE FROM official_documents_health_sheets WHERE member_id = ?');
        $move = $this->pdo->prepare('UPDATE official_documents_health_sheets SET member_id = ? WHERE member_id = ?');

        if (!isset($lastUsed[$keptMemberId])) {
            $move->execute([$keptMemberId, $duplicateMemberId]);

            return 'moved';
        }

        if ($lastUsed[$duplicateMemberId] > $lastUsed[$keptMemberId]) {
            $delete->execute([$keptMemberId]);
            $move->execute([$keptMemberId, $duplicateMemberId]);

            return 'kept_duplicate';
        }

        $delete->execute([$duplicateMemberId]);

        return 'kept_existing';
    }

    /**
     * Remove this member's sheet entirely — « Tout effacer ».
     *
     * A delete rather than a blanked row: what the family asked for is that
     * the site stop holding their child's health data, and a row full of
     * empty strings is still a row. Answers whether there was anything to
     * remove, so the caller can journal the fact — with the member id and
     * nothing else.
     */
    public function delete(int $memberId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM official_documents_health_sheets WHERE member_id = ?');
        $stmt->execute([$memberId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * When this member's sheet was last used, or null when they have none.
     *
     * Reads the date WITHOUT decrypting anything: the screen wants to say
     * « mise à jour le 12 mars » beside a link, which is not a reason to
     * put a child's health data through a cipher.
     */
    /**
     * Delete every sheet that has not been used since the cutoff, and
     * answer whose they were.
     *
     * **Nothing is decrypted.** `last_used_at` is a plain DATETIME column
     * with an index of its own (see `schema.sql`), so the retention purge
     * decides what to delete without a single sheet going through the
     * cipher. A purge that had to open sixty fields of health data to read
     * one date would be the one job on this installation that touches
     * every family's medical answers in a single pass, at four in the
     * morning, with nobody watching.
     *
     * **Each row is deleted under its own re-checked condition**, and that
     * is not a detail of style. Selecting the ids and then deleting by id
     * alone leaves a window: a family that saves the sheet or prints the
     * document between the two statements has their data erased anyway,
     * because the delete no longer knows what it was deleting for — and
     * the journal then records a purge for a sheet that was in active use
     * at the moment it went. The erasure is permanent and the data is
     * nowhere else.
     *
     * The ids are still read first, and that half also matters both ways:
     * deleting on the date alone would take rows that went stale after the
     * read, without naming them, and an unjournalled deletion is one no
     * family can ever get an answer about.
     *
     * @return list<int> the member ids whose sheets were actually removed
     */
    public function deleteUnusedSince(\DateTimeImmutable $cutoff): array
    {
        // Never a sheet still held by an identity merged into another
        // (issue #1462): nobody could reach it there, so nobody could have
        // used it — it waits for the merge's catch-up to bring it to the
        // kept identity, rather than being purged as abandoned.
        $stmt = $this->pdo->prepare(
            'SELECT member_id FROM official_documents_health_sheets
             WHERE last_used_at < ?
               AND member_id NOT IN (SELECT id FROM members WHERE merged_into_member_id IS NOT NULL)'
        );
        $stmt->execute([$cutoff->format('Y-m-d H:i:s')]);

        /** @var list<int> $candidates */
        $candidates = array_map(intval(...), $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $removed = [];
        foreach ($candidates as $memberId) {
            if ($this->deleteIfUnusedSince($memberId, $cutoff)) {
                $removed[] = $memberId;
            }
        }

        return $removed;
    }

    /**
     * Delete one sheet **only if it is still unused** at this instant, and
     * say whether it went.
     *
     * The whole retention guarantee lives in this one statement: the
     * condition that chose the row is re-evaluated by the engine as it
     * deletes, under the row's own lock. A `touch()` that committed first
     * makes the row stop matching and it survives; a delete that goes
     * first simply wins, which is the legitimate outcome of that race.
     *
     * A statement per member rather than one `IN (…)` over the lot: these
     * are rows nobody has opened in eighteen months, so a daily pass has a
     * handful, and `rowCount()` is then the truth about what actually went
     * — which is what the journal carries. A single bulk delete would
     * answer a total, and « une fiche a été effacée » answers no family's
     * question about their own child.
     *
     * Deliberately NOT a transaction with `SELECT … FOR UPDATE`: that
     * holds a lock on every stale sheet for the length of the pass, and it
     * takes a transaction scope this repository does not own — its caller
     * may already be in one, and PDO does not nest. The re-checked
     * condition gives the same guarantee while holding nothing.
     */
    public function deleteIfUnusedSince(int $memberId, \DateTimeImmutable $cutoff): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM official_documents_health_sheets
             WHERE member_id = ? AND last_used_at < ?'
        );
        $stmt->execute([$memberId, $cutoff->format('Y-m-d H:i:s')]);

        return $stmt->rowCount() > 0;
    }

    public function lastUsedAt(int $memberId): ?\DateTimeImmutable
    {
        $stmt = $this->pdo->prepare(
            'SELECT last_used_at FROM official_documents_health_sheets WHERE member_id = ?'
        );
        $stmt->execute([$memberId]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : DateInput::fromStorage((string) $value);
    }
}
