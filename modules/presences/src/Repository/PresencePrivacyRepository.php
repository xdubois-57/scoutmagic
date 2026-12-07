<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * The presences one person has, for the module's RGPD provider
 * (`Modules\Presences\Privacy\PresencesPersonalDataProvider`): read,
 * counted and deleted by member id — every id of the person, records
 * absorbed by a merge included.
 */
class PresencePrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * Whether a remark exists, never its text: it is written by a leader
     * about the child and never shown to the family, and SECURITY.md keeps
     * the staff's free text about a person out of any copy — the body is
     * not even read here.
     *
     * @return list<array{event_id: int, status: string, has_comment: bool, created_at: string, updated_at: string}>
     */
    public function recordsOf(array $memberIds): array
    {
        return array_map(static fn(array $row): array => [
            'event_id' => (int) $row['calendar_event_id'],
            'status' => (string) $row['status'],
            'has_comment' => (bool) $row['has_comment'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ], $this->rows->fetchAll(
            'SELECT calendar_event_id, status, comment_encrypted IS NOT NULL AS has_comment, created_at, updated_at
             FROM presences_records WHERE member_id IN ({in}) ORDER BY created_at, id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countRecordsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM presences_records WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function deleteRecordsOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM presences_records WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * What the family said about the person's meetings (issue #1713). The
     * word is the family's own and is copied in full; one that no longer
     * decrypts reads « (illisible) » rather than blocking the whole copy.
     *
     * @param list<int> $memberIds
     * @return list<array{event_id: int, excused: bool, excused_at: ?string, comment: ?string, comment_at: ?string}>
     */
    public function familyNotesOf(array $memberIds): array
    {
        return array_map(fn(array $row): array => [
            'event_id' => (int) $row['calendar_event_id'],
            'excused' => (bool) $row['excused'],
            'excused_at' => $row['excused_at'] !== null ? (string) $row['excused_at'] : null,
            'comment' => $row['comment_encrypted'] !== null
                ? ($this->rows->decrypt($row['comment_encrypted'], FamilyNoteRepository::COMMENT_CONTEXT)
                    ?? PrivacyRows::UNREADABLE)
                : null,
            'comment_at' => $row['comment_at'] !== null ? (string) $row['comment_at'] : null,
        ], $this->rows->fetchAll(
            'SELECT calendar_event_id, excused, excused_at, comment_encrypted, comment_at
             FROM presences_family_notes WHERE member_id IN ({in}) ORDER BY created_at, id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countFamilyNotesOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM presences_family_notes WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function deleteFamilyNotesOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM presences_family_notes WHERE member_id IN ({in})', $memberIds);
    }
}
