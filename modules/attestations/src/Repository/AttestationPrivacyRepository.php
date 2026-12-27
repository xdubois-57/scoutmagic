<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * The certificate lines one person has, for the module's RGPD provider:
 * the lines matched to one of their member ids, and the candidate rows
 * that name them on somebody else's ambiguous line.
 */
class AttestationPrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{
     *     batch: string, category: string, year: string, read_name: ?string, pages: string,
     *     section: ?string, delivery_state: string, sent_at: ?string
     * }>
     */
    public function linesOf(array $memberIds): array
    {
        return array_map(fn(array $row): array => [
            'batch' => (string) $row['label'],
            'category' => (string) $row['category'],
            'year' => (string) $row['year_label'],
            'read_name' => $this->rows->decrypt($row['read_name_encrypted'], BatchLineRepository::ENCRYPTION_CONTEXT),
            'pages' => $row['first_page'] === $row['last_page']
                ? (string) $row['first_page']
                : $row['first_page'] . '-' . $row['last_page'],
            'section' => (bool) $row['several_sections']
                ? 'Plusieurs'
                : ($row['section_code'] === null ? null : (string) $row['section_code']),
            'delivery_state' => (string) $row['delivery_state'],
            'sent_at' => $row['sent_at'] === null ? null : (string) $row['sent_at'],
        ], $this->rows->fetchAll(
            'SELECT b.label, b.category, y.label AS year_label, l.read_name_encrypted, l.first_page, l.last_page,
                    l.section_code, l.several_sections, l.delivery_state, l.sent_at
             FROM attestation_batch_lines l
             JOIN attestation_batches b ON b.id = l.batch_id
             JOIN scout_years y ON y.id = b.scout_year_id
             WHERE l.member_id IN ({in}) ORDER BY y.start_date, b.id, l.position',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countLinesOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM attestation_batch_lines WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * The stored certificate of each line of these members that the core
     * will NOT delete with the member — a file not owned by one of them
     * (`files.owner_member_id`). The files they own are the core's.
     *
     * @param list<int> $memberIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function unownedLineFilesOf(array $memberIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            'SELECT f.id, f.relative_path, f.encrypted, f.mime_type
             FROM attestation_batch_lines l JOIN files f ON f.id = l.file_id
             WHERE l.member_id IN ({in}) AND (f.owner_member_id IS NULL OR f.owner_member_id NOT IN ({in}))
             ORDER BY f.id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function deleteLinesOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM attestation_batch_lines WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $fileIds */
    public function deleteFileRows(array $fileIds): int
    {
        return $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $fileIds);
    }

    /**
     * Candidate rows naming these members on lines that are not theirs.
     *
     * @param list<int> $memberIds
     */
    public function countCandidaciesOf(array $memberIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM attestation_line_candidates c JOIN attestation_batch_lines l ON l.id = c.line_id
             WHERE c.member_id IN ({in}) AND (l.member_id IS NULL OR l.member_id NOT IN ({in}))',
            $memberIds
        );
    }

    /** @param list<int> $memberIds */
    public function deleteCandidaciesOf(array $memberIds): int
    {
        return $this->rows->execute(
            'DELETE c FROM attestation_line_candidates c JOIN attestation_batch_lines l ON l.id = c.line_id
             WHERE c.member_id IN ({in}) AND (l.member_id IS NULL OR l.member_id NOT IN ({in}))',
            $memberIds
        );
    }
}
