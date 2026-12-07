<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Repository;

use Core\Privacy\BusinessReference;
use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the stored mail holds on one person, for its RGPD provider
 * (docs/privacy/inventory.md, « inbound_mail »).
 *
 * A message is found two ways: by its sender (`from_email_blind_index`,
 * purpose `email` — {@see InboundMessageRepository::store()}), and by the
 * business records it is filed under (`inbound_message_links`) that other
 * modules' providers report deleted. The recipients of a message the unit
 * sent are encrypted as one list with no index: they cannot be searched,
 * and are not.
 *
 * Attachment files are this module's while their owner type is
 * `inbound_message` (`Service\InboundMessageAccessRegistry::OWNER_TYPE`,
 * written literally: the statements stay whole, for the SQL audit). A file
 * a consumer took over as a document of its own is that consumer's.
 */
class InboundMailPrivacyRepository
{
    /** The blind-index purpose of `inbound_messages.from_email_blind_index`. */
    public const SENDER_PURPOSE = 'email';

    private PrivacyRows $rows;

    public function __construct(private readonly \PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<string> $senderIndexes
     * @return list<int>
     */
    public function messagesFrom(array $senderIndexes): array
    {
        return $this->rows->ids(
            'SELECT id FROM inbound_messages WHERE from_email_blind_index IN ({in}) ORDER BY id',
            $senderIndexes
        );
    }

    /**
     * The messages filed under one of $references, whoever sent them.
     *
     * @param list<BusinessReference> $references
     * @return list<int>
     */
    public function messagesFiledUnder(array $references): array
    {
        $ids = [];
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT message_id FROM inbound_message_links WHERE consumer_id = ? AND business_reference = ?'
        );
        foreach ($references as $reference) {
            $statement->execute([$reference->consumerId, $reference->reference]);
            foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $ids[(int) $id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Each message's links, as `consumer_id|business_reference` keys.
     *
     * @param list<int> $messageIds
     * @return array<int, list<array{consumer: string, reference: string}>>
     */
    public function linksOf(array $messageIds): array
    {
        $links = [];
        foreach ($this->rows->fetchAll(
            'SELECT message_id, consumer_id, business_reference FROM inbound_message_links'
                . ' WHERE message_id IN ({in}) ORDER BY id',
            $messageIds
        ) as $row) {
            $links[(int) $row['message_id']][] = [
                'consumer' => (string) $row['consumer_id'],
                'reference' => (string) $row['business_reference'],
            ];
        }

        return $links;
    }

    /**
     * @param list<int> $messageIds
     * @return list<array{direction: string, sent_at: string, from_name: ?string, subject: ?string, body: ?string}>
     */
    public function messages(array $messageIds): array
    {
        return array_map(fn(array $row): array => [
            'direction' => (string) $row['direction'],
            'sent_at' => (string) $row['sent_at'],
            'from_name' => $this->rows->decrypt($row['from_name_encrypted'], 'inbound_messages.from_name'),
            'subject' => $this->rows->decrypt($row['subject_encrypted'], 'inbound_messages.subject'),
            'body' => $this->rows->decrypt($row['body_text_encrypted'], 'inbound_messages.body_text'),
        ], $this->rows->fetchAll(
            'SELECT direction, sent_at, from_name_encrypted, subject_encrypted, body_text_encrypted
               FROM inbound_messages WHERE id IN ({in}) ORDER BY sent_at, id',
            $messageIds
        ));
    }

    /**
     * The stored files of $messageIds' attachments, as this module owns
     * them. A file a consumer took over as a document of its own carries
     * that consumer's owner type and is that consumer's to answer for.
     *
     * @param list<int> $messageIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string, filename: ?string}>
     */
    public function attachmentFilesOf(array $messageIds): array
    {
        return array_map(fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
            'filename' => $this->rows->decrypt($row['filename_encrypted'], 'inbound_message_attachments.filename'),
        ], $this->rows->fetchAll(
            "SELECT f.id, f.relative_path, f.encrypted, f.mime_type, MIN(a.filename_encrypted) AS filename_encrypted
               FROM inbound_message_attachments a JOIN files f ON f.id = a.file_id
              WHERE a.message_id IN ({in}) AND f.owner_type = 'inbound_message'
              GROUP BY f.id, f.relative_path, f.encrypted, f.mime_type ORDER BY f.id",
            $messageIds
        ));
    }

    /**
     * Removes the links to $references from every message, and the
     * propositions, exclusions and sent-message ids filed under them.
     *
     * @param list<BusinessReference> $references
     */
    public function forgetReferences(array $references): int
    {
        $removed = 0;
        $links = $this->pdo->prepare(
            'DELETE FROM inbound_message_links WHERE consumer_id = ? AND business_reference = ?'
        );
        $candidates = $this->pdo->prepare(
            'DELETE FROM inbound_message_candidates WHERE consumer_id = ? AND business_reference = ?'
        );
        $exclusions = $this->pdo->prepare(
            'DELETE FROM inbound_message_exclusions WHERE consumer_id = ? AND business_reference = ?'
        );
        $outbound = $this->pdo->prepare(
            'DELETE FROM inbound_outbound_message_ids WHERE consumer_id = ? AND business_reference = ?'
        );
        foreach ($references as $reference) {
            $parameters = [$reference->consumerId, $reference->reference];
            $links->execute($parameters);
            $removed += $links->rowCount();
            $candidates->execute($parameters);
            $exclusions->execute($parameters);
            $outbound->execute($parameters);
        }

        return $removed;
    }

    /**
     * The files of $messageIds' attachments that no other message holds —
     * those an erasure of these messages removes.
     *
     * @param list<int> $messageIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function releasableFilesOf(array $messageIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            "SELECT DISTINCT f.id, f.relative_path, f.encrypted, f.mime_type
               FROM inbound_message_attachments a JOIN files f ON f.id = a.file_id
              WHERE a.message_id IN ({in}) AND f.owner_type = 'inbound_message'
                AND NOT EXISTS (SELECT 1 FROM inbound_message_attachments o
                                 WHERE o.file_id = f.id AND o.message_id NOT IN ({in}))
              ORDER BY f.id",
            $messageIds
        ));
    }

    /**
     * Deletes $messageIds with everything hanging off them (the links,
     * propositions, dismissals and exclusions cascade or go here), and the
     * `files` rows of $releasedFileIds ({@see releasableFilesOf()}, read
     * before). A file another message deduplicated onto is handed over to
     * that message, as `StoredMessageRemover` does, so its readers keep it.
     *
     * @param list<int> $messageIds
     * @param list<int> $releasedFileIds
     */
    public function deleteMessages(array $messageIds, array $releasedFileIds): int
    {
        $held = $this->rows->ids(
            'SELECT DISTINCT file_id FROM inbound_message_attachments'
                . ' WHERE message_id IN ({in}) AND file_id IS NOT NULL',
            $messageIds
        );
        $this->rows->execute('DELETE FROM inbound_message_links WHERE message_id IN ({in})', $messageIds);
        $this->rows->execute('DELETE FROM inbound_message_candidates WHERE message_id IN ({in})', $messageIds);
        $this->rows->execute('DELETE FROM inbound_message_attachments WHERE message_id IN ({in})', $messageIds);
        $deleted = $this->rows->execute('DELETE FROM inbound_messages WHERE id IN ({in})', $messageIds);

        $holder = $this->pdo->prepare(
            'SELECT message_id FROM inbound_message_attachments WHERE file_id = ? ORDER BY id LIMIT 1'
        );
        $handOver = $this->pdo->prepare(
            "UPDATE files SET owner_id = ? WHERE id = ? AND owner_type = 'inbound_message'"
        );
        foreach (array_diff($held, $releasedFileIds) as $fileId) {
            $holder->execute([$fileId]);
            $survivor = $holder->fetchColumn();
            if ($survivor !== false) {
                $handOver->execute([(int) $survivor, $fileId]);
            }
        }
        $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $releasedFileIds);

        return $deleted;
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{consumer: string, reference: string, created_at: string}>
     */
    public function linksMadeBy(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'consumer' => (string) $row['consumer_id'],
            'reference' => (string) $row['business_reference'],
            'created_at' => (string) $row['created_at'],
        ], $this->rows->fetchAll(
            'SELECT consumer_id, business_reference, created_at FROM inbound_message_links
              WHERE created_by_user_account_id IN ({in}) ORDER BY created_at, id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function countSortingActionsOf(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM inbound_message_links WHERE created_by_user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->count(
            'SELECT COUNT(*) FROM inbound_message_dismissals WHERE dismissed_by_user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->count(
            'SELECT COUNT(*) FROM inbound_message_exclusions WHERE excluded_by_user_account_id IN ({in})',
            $accountIds
        );
    }

    /**
     * The foreign keys would do it when the account goes; done here so the
     * preview's count is what happened.
     *
     * @param list<int> $accountIds
     */
    public function unlinkSortingActionsOf(array $accountIds): int
    {
        return $this->rows->execute(
            'UPDATE inbound_message_links SET created_by_user_account_id = NULL'
                . ' WHERE created_by_user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->execute(
            'UPDATE inbound_message_dismissals SET dismissed_by_user_account_id = NULL'
                . ' WHERE dismissed_by_user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->execute(
            'UPDATE inbound_message_exclusions SET excluded_by_user_account_id = NULL'
                . ' WHERE excluded_by_user_account_id IN ({in})',
            $accountIds
        );
    }
}
