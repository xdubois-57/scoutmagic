<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\TestTools\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the mail sandbox holds on one person, for its RGPD provider
 * (docs/privacy/inventory.md, « test_tools »): the captured messages
 * addressed to them (`recipient_blind_index`, purpose `email` —
 * {@see CapturedEmailRepository}), and the stored files of each — the raw
 * message, its bodies, its attachments. A copy (`cc`) is encrypted with no
 * index: not searchable.
 */
class TestToolsPrivacyRepository
{
    /** The blind-index purpose of `captured_emails.recipient_blind_index`. */
    public const RECIPIENT_PURPOSE = 'email';

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<string> $recipientIndexes
     * @return list<array{id: int, captured_at: string, subject: string, from: string}>
     */
    public function capturedFor(array $recipientIndexes): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'captured_at' => (string) $row['captured_at'],
            'subject' => (string) $row['subject'],
            'from' => (string) $row['from_address'],
        ], $this->rows->fetchAll(
            'SELECT id, captured_at, subject, from_address FROM captured_emails
              WHERE recipient_blind_index IN ({in}) ORDER BY captured_at, id',
            $recipientIndexes
        ));
    }

    /**
     * Every stored file of $emailIds: the raw message, its two bodies and
     * its attachments.
     *
     * @param list<int> $emailIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function filesOf(array $emailIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            'SELECT id, relative_path, encrypted, mime_type FROM files
              WHERE id IN (SELECT mime_file_id FROM captured_emails WHERE id IN ({in}))
                 OR id IN (SELECT body_html_file_id FROM captured_emails WHERE id IN ({in}))
                 OR id IN (SELECT body_text_file_id FROM captured_emails WHERE id IN ({in}))
                 OR id IN (SELECT file_id FROM captured_email_attachments WHERE captured_email_id IN ({in}))
              ORDER BY id',
            $emailIds
        ));
    }

    /**
     * The messages (their attachment rows cascade), then the `files` rows —
     * the bytes go once the erasure is committed.
     *
     * @param list<int> $emailIds
     * @param list<int> $fileIds
     */
    public function delete(array $emailIds, array $fileIds): int
    {
        $deleted = $this->rows->execute('DELETE FROM captured_emails WHERE id IN ({in})', $emailIds);
        $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $fileIds);

        return $deleted;
    }
}
