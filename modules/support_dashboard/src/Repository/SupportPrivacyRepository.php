<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the support desk holds on one person, for its RGPD provider
 * (docs/privacy/inventory.md, « support_dashboard »): the tickets whose
 * contact address is theirs (`contact_email_blind_index`, purpose `email`
 * — {@see SupportTicketRepository}), and each ticket's diagnostic archive.
 */
class SupportPrivacyRepository
{
    /** The blind-index purpose of `support_tickets.contact_email_blind_index`. */
    public const CONTACT_PURPOSE = 'email';

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<string> $contactIndexes
     * @return list<int>
     */
    public function ticketIdsOf(array $contactIndexes): array
    {
        return $this->rows->ids(
            'SELECT id FROM support_tickets WHERE contact_email_blind_index IN ({in}) ORDER BY id',
            $contactIndexes
        );
    }

    /**
     * The tickets, with what the person wrote. The maintainer's resolution
     * note is said to exist, never copied: it is the maintainer's own words
     * about somebody's installation, kept for the support desk and never
     * sent back, and staff free text about a person stays out of any copy —
     * it is not even read here.
     *
     * @param list<int> $ticketIds
     * @return list<array{
     *     reference: string, category: string, status: string, created_at: string, description: ?string,
     *     has_resolution: bool
     * }>
     */
    public function tickets(array $ticketIds): array
    {
        return array_map(fn(array $row): array => [
            'reference' => (string) $row['reference'],
            'category' => (string) $row['category'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
            'description' => $this->rows->decrypt($row['description_encrypted'], 'support_tickets.description'),
            'has_resolution' => (bool) $row['has_resolution'],
        ], $this->rows->fetchAll(
            'SELECT reference, category, status, created_at, description_encrypted,
                    resolution_note_encrypted IS NOT NULL AS has_resolution
               FROM support_tickets WHERE id IN ({in}) ORDER BY created_at, id',
            $ticketIds
        ));
    }

    /** @param list<int> $ticketIds */
    public function countLinkedToAnIssue(array $ticketIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM support_tickets WHERE id IN ({in}) AND github_issue_number IS NOT NULL',
            $ticketIds
        );
    }

    /**
     * @param list<int> $ticketIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function archivesOf(array $ticketIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            'SELECT f.id, f.relative_path, f.encrypted, f.mime_type
               FROM support_tickets t JOIN files f ON f.id = t.archive_file_id
              WHERE t.id IN ({in}) ORDER BY f.id',
            $ticketIds
        ));
    }

    /**
     * The tickets, then their archives' `files` rows — the bytes go once
     * the erasure is committed.
     *
     * @param list<int> $ticketIds
     * @param list<int> $archiveFileIds
     */
    public function deleteTickets(array $ticketIds, array $archiveFileIds): int
    {
        $deleted = $this->rows->execute('DELETE FROM support_tickets WHERE id IN ({in})', $ticketIds);
        $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $archiveFileIds);

        return $deleted;
    }
}
