<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Core\Config\AppClock;
use Modules\Rental\Document\DocumentType;

/**
 * The one previous version of each of an asset's templates (issue #1921):
 * the text as it stood before the last change, when it was replaced and by
 * whom. A second change overwrites it.
 */
class RentalTemplateVersionRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Runs a template save holding the asset's row, as one transaction: the
     * text in force, its replacement and the kept version are read and
     * written together, one save after the other.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function serialised(int $assetId, callable $work): mixed
    {
        return AssetLock::run($this->pdo, $assetId, $work);
    }

    public function keep(
        int $assetId,
        DocumentType $type,
        string $bodyHtml,
        ?int $replacedByMemberId,
        ?int $replacedByAccountId
    ): void {
        // Delete then insert, inside the caller's serialised(): one upsert
        // statement for MariaDB and SQLite alike does not exist.
        $delete = $this->pdo->prepare(
            'DELETE FROM rental_template_versions WHERE asset_id = ? AND document_type = ?'
        );
        $delete->execute([$assetId, $type->value]);

        $insert = $this->pdo->prepare(
            'INSERT INTO rental_template_versions '
            . '(asset_id, document_type, body_html, replaced_at, replaced_by_member_id, replaced_by_account_id) '
            . 'VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $assetId,
            $type->value,
            $bodyHtml,
            AppClock::now()->format('Y-m-d H:i:s'),
            $replacedByMemberId,
            $replacedByAccountId,
        ]);
    }

    /**
     * @return array{body_html: string, replaced_at: string, replaced_by_member_id: ?int,
     *     replaced_by_account_id: ?int}|null
     */
    public function find(int $assetId, DocumentType $type): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT body_html, replaced_at, replaced_by_member_id, replaced_by_account_id '
            . 'FROM rental_template_versions '
            . 'WHERE asset_id = ? AND document_type = ?'
        );
        $stmt->execute([$assetId, $type->value]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'body_html' => (string) $row['body_html'],
            'replaced_at' => (string) $row['replaced_at'],
            'replaced_by_member_id' => $row['replaced_by_member_id'] === null
                ? null
                : (int) $row['replaced_by_member_id'],
            'replaced_by_account_id' => $row['replaced_by_account_id'] === null
                ? null
                : (int) $row['replaced_by_account_id'],
        ];
    }
}
