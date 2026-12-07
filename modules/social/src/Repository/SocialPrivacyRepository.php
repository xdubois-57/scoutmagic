<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Social\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the social module holds on one account, for its RGPD provider
 * (docs/privacy/inventory.md, « social »): the publications it sent and the
 * communications it wrote. Neither column has a foreign key, so nothing
 * lets go of the account but this.
 */
class SocialPrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{
     *     title: ?string, destination: ?string, status: string, published_at: ?string, caption: ?string
     * }>
     */
    public function publicationsOf(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'title' => $row['source_title'] !== null ? (string) $row['source_title'] : null,
            'destination' => $row['destination_label'] !== null ? (string) $row['destination_label'] : null,
            'status' => (string) $row['status'],
            'published_at' => $row['published_at'] !== null ? (string) $row['published_at'] : null,
            'caption' => $row['caption'] !== null ? (string) $row['caption'] : null,
        ], $this->rows->fetchAll(
            'SELECT source_title, destination_label, status, published_at, caption FROM social_publications
             WHERE user_account_id IN ({in}) ORDER BY attempted_at, id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function countPublishedOf(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM social_publications WHERE user_account_id IN ({in}) AND remote_id IS NOT NULL',
            $accountIds
        );
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{title: string, body: string, created_at: string}>
     */
    public function communicationsOf(array $accountIds): array
    {
        return array_map(static fn(array $row): array => [
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'created_at' => (string) $row['created_at'],
        ], $this->rows->fetchAll(
            'SELECT title, body, created_at FROM social_communications'
                . ' WHERE created_by IN ({in}) ORDER BY created_at, id',
            $accountIds
        ));
    }

    /** @param list<int> $accountIds */
    public function countAuthoredOf(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM social_publications WHERE user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->count(
            'SELECT COUNT(*) FROM social_communications WHERE created_by IN ({in})',
            $accountIds
        );
    }

    /** @param list<int> $accountIds */
    public function unlinkAuthoredOf(array $accountIds): int
    {
        return $this->rows->execute(
            'UPDATE social_publications SET user_account_id = NULL WHERE user_account_id IN ({in})',
            $accountIds
        ) + $this->rows->execute(
            'UPDATE social_communications SET created_by = NULL WHERE created_by IN ({in})',
            $accountIds
        );
    }
}
