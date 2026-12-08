<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Repository;

use Core\Config\AppClock;
use Core\Security\EncryptionService;

/**
 * Every read and write of `presences_family_notes` (issue #1713) for the
 * module's own pages, and the only place a family's word is encrypted. It
 * is decrypted here and in Repository\PresencePrivacyRepository (the RGPD
 * export and the account's own copy), both under COMMENT_CONTEXT and both
 * in the Repository layer (SECURITY.md §5).
 *
 * Same shapes and the same two write rules as Repository\PresenceRepository,
 * on purpose: the excuse and the word are written separately, by one
 * statement each, so two parents changing one each at the same moment
 * never overwrite the other's; and a row left carrying neither is deleted
 * rather than kept, « no row » meaning « the family said nothing ».
 */
class FamilyNoteRepository
{
    /** AES-GCM context binding a ciphertext to this column. */
    public const COMMENT_CONTEXT = 'presences_family_notes.comment';

    /**
     * Bounded server-side for the reason PresenceRepository::MAX_COMMENT_LENGTH
     * gives: the write endpoint takes JSON, and an unbounded text would one
     * day overflow the BLOB and break every later read of the row.
     */
    public const MAX_COMMENT_LENGTH = 500;

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    public function find(int $eventId, int $memberId): ?FamilyNote
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM presences_family_notes WHERE calendar_event_id = ? AND member_id = ?'
        );
        $stmt->execute([$eventId, $memberId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * One meeting's notes, keyed by member id.
     *
     * @return array<int, FamilyNote>
     */
    public function findByEvent(int $eventId): array
    {
        return $this->findByEvents([$eventId])[$eventId] ?? [];
    }

    /**
     * Many meetings at once, keyed `[eventId][memberId]`, in one statement.
     * Every requested id is present, an empty array when nobody wrote.
     *
     * @param list<int> $eventIds
     * @return array<int, array<int, FamilyNote>>
     */
    public function findByEvents(array $eventIds): array
    {
        $eventIds = self::ids($eventIds);
        if ($eventIds === []) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT * FROM presences_family_notes WHERE calendar_event_id IN (' . self::in($eventIds) . ')'
        );
        $stmt->execute($eventIds);

        $byEvent = array_fill_keys($eventIds, []);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $note = $this->hydrate($row);
            $byEvent[$note->calendarEventId][$note->memberId] = $note;
        }

        return $byEvent;
    }

    /**
     * One animé's notes across a set of meetings, keyed by event id — the
     * animé's own page and the register.
     *
     * @param list<int> $eventIds
     * @return array<int, FamilyNote>
     */
    public function findByMemberAndEvents(int $memberId, array $eventIds): array
    {
        $eventIds = self::ids($eventIds);
        if ($eventIds === []) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT * FROM presences_family_notes
              WHERE member_id = ? AND calendar_event_id IN (' . self::in($eventIds) . ')'
        );
        $stmt->execute([$memberId, ...$eventIds]);

        $notes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $note = $this->hydrate($row);
            $notes[$note->calendarEventId] = $note;
        }

        return $notes;
    }

    /**
     * Record or withdraw the family's excuse, touching nothing else on the
     * row. Withdrawing clears its author and date as well: « excusé par
     * Marie le … » describes an excuse that stands, and there is none.
     */
    public function saveExcused(int $eventId, int $memberId, bool $excused, ?int $accountId): void
    {
        $now = AppClock::now()->format('Y-m-d H:i:s');
        $this->upsert(
            'INSERT INTO presences_family_notes
                (calendar_event_id, member_id, excused, excused_by, excused_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            'excused = excluded.excused, excused_by = excluded.excused_by,
             excused_at = excluded.excused_at, updated_at = excluded.updated_at',
            'excused = VALUES(excused), excused_by = VALUES(excused_by),
             excused_at = VALUES(excused_at), updated_at = VALUES(updated_at)',
            [$eventId, $memberId, $excused ? 1 : 0, $excused ? $accountId : null, $excused ? $now : null, $now, $now]
        );
        $this->deleteWhenNothingLeft($eventId, $memberId);
    }

    /**
     * Record the family's word, touching nothing else on the row.
     *
     * @param string|null $comment null or blank both erase it
     */
    public function saveComment(int $eventId, int $memberId, ?string $comment, ?int $accountId): void
    {
        $comment = self::normalize($comment);
        $now = AppClock::now()->format('Y-m-d H:i:s');
        $encrypted = $comment !== null ? $this->encryption->encrypt($comment, self::COMMENT_CONTEXT) : null;

        $this->upsert(
            'INSERT INTO presences_family_notes
                (calendar_event_id, member_id, comment_encrypted, comment_by, comment_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            'comment_encrypted = excluded.comment_encrypted, comment_by = excluded.comment_by,
             comment_at = excluded.comment_at, updated_at = excluded.updated_at',
            'comment_encrypted = VALUES(comment_encrypted), comment_by = VALUES(comment_by),
             comment_at = VALUES(comment_at), updated_at = VALUES(updated_at)',
            [
                $eventId,
                $memberId,
                $encrypted,
                $comment !== null ? $accountId : null,
                $comment !== null ? $now : null,
                $now,
                $now,
            ]
        );
        $this->deleteWhenNothingLeft($eventId, $memberId);
    }

    /**
     * The word as it would be stored: trimmed, bounded, null when blank. Public
     * so the service compares what is stored with what was sent before it
     * decides whether anything changed.
     */
    public static function normalize(?string $comment): ?string
    {
        if ($comment === null || trim($comment) === '') {
            return null;
        }

        // Trimmed again after the cut, so normalising a normalised word
        // changes nothing: a cut landing on a space would otherwise store
        // one character less than what the service compared.
        return rtrim(mb_substr(trim($comment), 0, self::MAX_COMMENT_LENGTH));
    }

    /** Every trace of one meeting, for when the meeting itself is deleted. */
    public function deleteByEvent(int $eventId): void
    {
        $this->pdo->prepare('DELETE FROM presences_family_notes WHERE calendar_event_id = ?')->execute([$eventId]);
    }

    /**
     * Erase the words written about the given animés, keeping the excuses —
     * the same distinction as PresenceRepository::eraseComments(): that a
     * child was excused is not a narrative, what was written beside it is.
     * A row left with nothing is deleted.
     *
     * @param list<int> $memberIds
     */
    public function eraseComments(array $memberIds): int
    {
        $memberIds = self::ids($memberIds);
        if ($memberIds === []) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE presences_family_notes SET comment_encrypted = NULL, comment_by = NULL, comment_at = NULL
              WHERE member_id IN (' . self::in($memberIds) . ') AND comment_encrypted IS NOT NULL'
        );
        $stmt->execute($memberIds);
        $erased = $stmt->rowCount();

        $this->pdo->prepare(
            'DELETE FROM presences_family_notes
              WHERE member_id IN (' . self::in($memberIds) . ') AND excused = 0 AND comment_encrypted IS NULL'
        )->execute($memberIds);

        return $erased;
    }

    public function countForMember(int $memberId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM presences_family_notes WHERE member_id = ?');
        $stmt->execute([$memberId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Moves every note written under $duplicateMemberId onto $keptMemberId
     * (issue #1462). A meeting noted under both ids ends as one row: the
     * excuse is the one given last, and so is the word — each half keeps
     * its own author and date, as it would have had the parent written it
     * on the surviving record. Nothing a family wrote is lost unless a
     * later word from the same family replaced it.
     *
     * The caller owns the transaction.
     *
     * @return array{handled: int, collisions: int}
     */
    public function mergeMember(int $keptMemberId, int $duplicateMemberId): array
    {
        $forUpdate = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare(
            'SELECT d.id AS d_id, k.id AS k_id,
                    d.excused AS d_excused, d.excused_by AS d_excused_by, d.excused_at AS d_excused_at,
                    k.excused AS k_excused, k.excused_by AS k_excused_by, k.excused_at AS k_excused_at,
                    d.comment_encrypted AS d_comment, d.comment_by AS d_comment_by, d.comment_at AS d_comment_at,
                    k.comment_encrypted AS k_comment, k.comment_by AS k_comment_by, k.comment_at AS k_comment_at,
                    d.updated_at AS d_updated, k.updated_at AS k_updated
               FROM presences_family_notes d
               JOIN presences_family_notes k ON k.calendar_event_id = d.calendar_event_id AND k.member_id = ?
              WHERE d.member_id = ?' . $forUpdate
        );
        $stmt->execute([$keptMemberId, $duplicateMemberId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $delete = $this->pdo->prepare('DELETE FROM presences_family_notes WHERE id = ?');
        $update = $this->pdo->prepare(
            'UPDATE presences_family_notes
                SET excused = ?, excused_by = ?, excused_at = ?,
                    comment_encrypted = ?, comment_by = ?, comment_at = ?, updated_at = ?
              WHERE id = ?'
        );
        foreach ($rows as $row) {
            // An excuse withdrawn carries no date, so the dated half wins
            // over the undated one; between two dated halves, the later.
            $excuse = (string) ($row['d_excused_at'] ?? '') > (string) ($row['k_excused_at'] ?? '') ? 'd' : 'k';
            $word = (string) ($row['d_comment_at'] ?? '') > (string) ($row['k_comment_at'] ?? '') ? 'd' : 'k';
            $updated = max((string) $row['d_updated'], (string) $row['k_updated']);

            $delete->execute([(int) $row['d_id']]);
            $update->execute([
                (int) $row[$excuse . '_excused'],
                $row[$excuse . '_excused_by'],
                $row[$excuse . '_excused_at'],
                self::blob($row[$word . '_comment']),
                $row[$word . '_comment_by'],
                $row[$word . '_comment_at'],
                $updated,
                (int) $row['k_id'],
            ]);
        }

        $move = $this->pdo->prepare('UPDATE presences_family_notes SET member_id = ? WHERE member_id = ?');
        $move->execute([$keptMemberId, $duplicateMemberId]);

        return ['handled' => $move->rowCount() + count($rows), 'collisions' => count($rows)];
    }

    /**
     * The single-statement insert-or-update — see
     * PresenceRepository::upsert() for why a read-then-branch would lose a
     * race, and for the SQLite spelling.
     *
     * @param list<int|string|null> $values
     */
    private function upsert(string $insert, string $sqliteAssignments, string $mysqlAssignments, array $values): void
    {
        $sql = $insert . ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? ' ON CONFLICT(calendar_event_id, member_id) DO UPDATE SET ' . $sqliteAssignments
            : ' ON DUPLICATE KEY UPDATE ' . $mysqlAssignments);

        $this->pdo->prepare($sql)->execute($values);
    }

    /**
     * A conditional DELETE rather than a read-then-decide, so that a word
     * saved by the other parent between the two never disappears.
     */
    private function deleteWhenNothingLeft(int $eventId, int $memberId): void
    {
        $this->pdo->prepare(
            'DELETE FROM presences_family_notes
              WHERE calendar_event_id = ? AND member_id = ? AND excused = 0 AND comment_encrypted IS NULL'
        )->execute([$eventId, $memberId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): FamilyNote
    {
        $encrypted = self::blob($row['comment_encrypted'] ?? null);
        $comment = $encrypted !== null ? $this->encryption->decrypt($encrypted, self::COMMENT_CONTEXT) : null;

        return new FamilyNote(
            calendarEventId: (int) $row['calendar_event_id'],
            memberId: (int) $row['member_id'],
            excused: (bool) $row['excused'],
            excusedBy: $row['excused_by'] !== null ? (int) $row['excused_by'] : null,
            excusedAt: $row['excused_at'] !== null ? (string) $row['excused_at'] : null,
            comment: $comment !== null && $comment !== '' ? $comment : null,
            commentBy: $row['comment_by'] !== null ? (int) $row['comment_by'] : null,
            commentAt: $row['comment_at'] !== null ? (string) $row['comment_at'] : null
        );
    }

    /** A BLOB column as a string, or null when empty (some drivers hand a stream). */
    private static function blob(mixed $value): ?string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<int, int|string> $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** @param list<int> $ids */
    private static function in(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }
}
