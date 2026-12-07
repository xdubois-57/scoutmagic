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
        $rows = $this->rows->fetchAll(
            'SELECT calendar_event_id, excused, excused_at, comment_encrypted, comment_at
             FROM presences_family_notes WHERE member_id IN ({in}) ORDER BY created_at, id',
            $memberIds
        );

        return array_map(
            fn(array $row): array => [
                'event_id' => (int) $row['calendar_event_id'],
                'excused' => (bool) $row['excused'],
                'excused_at' => $row['excused_at'] !== null ? (string) $row['excused_at'] : null,
                'comment' => $row['comment_encrypted'] !== null
                    ? ($this->rows->decrypt($row['comment_encrypted'], FamilyNoteRepository::COMMENT_CONTEXT)
                        ?? PrivacyRows::UNREADABLE)
                    : null,
                'comment_at' => $row['comment_at'] !== null ? (string) $row['comment_at'] : null,
            ],
            $rows
        );
    }

    /**
     * What these accounts wrote, whatever the child — the account copy
     * (#1713). Each half is the author's own: an excuse given by this
     * account and a word written by another parent show the excuse only,
     * and the other way round.
     *
     * @param list<int> $accountIds
     * @return list<array{event_id: int, member_id: int, excused_at: ?string, comment: ?string, comment_at: ?string}>
     */
    public function familyNotesWrittenBy(array $accountIds): array
    {
        $rows = $this->rows->fetchAll(
            'SELECT calendar_event_id, member_id, excused, excused_by, excused_at,
                    comment_encrypted, comment_by, comment_at
               FROM presences_family_notes WHERE excused_by IN ({in}) OR comment_by IN ({in})
              ORDER BY created_at, id',
            $accountIds
        );

        $accounts = array_flip($accountIds);
        $notes = [];
        foreach ($rows as $row) {
            $excuseIsTheirs = (bool) $row['excused'] && isset($accounts[(int) $row['excused_by']]);
            $wordIsTheirs = $row['comment_encrypted'] !== null && isset($accounts[(int) $row['comment_by']]);
            $notes[] = [
                'event_id' => (int) $row['calendar_event_id'],
                'member_id' => (int) $row['member_id'],
                'excused_at' => $excuseIsTheirs ? (string) $row['excused_at'] : null,
                'comment' => $wordIsTheirs
                    ? ($this->rows->decrypt($row['comment_encrypted'], FamilyNoteRepository::COMMENT_CONTEXT)
                        ?? PrivacyRows::UNREADABLE)
                    : null,
                'comment_at' => $wordIsTheirs ? (string) $row['comment_at'] : null,
            ];
        }

        return $notes;
    }

    /**
     * The notes these accounts are named the author of, either half —
     * leaving out the notes about $memberIds: when the subject is a member
     * together with their own account, such a note is one row, counted and
     * deleted under the member, never twice.
     *
     * @param list<int> $accountIds
     * @param list<int> $memberIds
     */
    public function countFamilyNotesWrittenBy(array $accountIds, array $memberIds = []): int
    {
        $leftOut = array_flip($memberIds);
        $rows = $this->rows->fetchAll(
            'SELECT member_id FROM presences_family_notes
              WHERE excused_by IN ({in}) OR comment_by IN ({in})',
            $accountIds
        );

        return count(array_filter(
            $rows,
            static fn(array $row): bool => !isset($leftOut[(int) $row['member_id']])
        ));
    }

    /**
     * Drop these accounts as the author of an excuse or a word, keeping
     * both: they are about the child. What the user_accounts foreign key
     * does on its own when the account row goes, done here so it is counted.
     * The count leaves out the notes about $memberIds, as the preview does.
     *
     * @param list<int> $accountIds
     * @param list<int> $memberIds
     */
    public function forgetFamilyNoteAuthor(array $accountIds, array $memberIds = []): int
    {
        $rows = $this->countFamilyNotesWrittenBy($accountIds, $memberIds);
        $this->rows->execute(
            'UPDATE presences_family_notes SET excused_by = NULL WHERE excused_by IN ({in})',
            $accountIds
        );
        $this->rows->execute(
            'UPDATE presences_family_notes SET comment_by = NULL WHERE comment_by IN ({in})',
            $accountIds
        );

        return $rows;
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
