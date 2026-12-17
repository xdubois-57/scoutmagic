<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

use Core\Database\Connection;

class FileRepository
{
    private const RECORD_COLUMNS = 'id, relative_path, original_name, mime_type, size_bytes, role_min, '
        . 'custom_resolver, encrypted, owner_member_id, owner_type, owner_id, public_id';

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Built from a task's connection, so a handler composing its
     * collaborators never has to reach for the PDO itself (issue #629).
     */
    public static function fromConnection(Connection $connection): self
    {
        return new self($connection->getPdo());
    }

    public function findById(int $id): ?FileRecord
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::RECORD_COLUMNS . ' FROM files WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * The file served under $publicId (issue #1109, Core\File\FilePublicIds).
     * A malformed value never reaches the database.
     */
    public function findByPublicId(string $publicId): ?FileRecord
    {
        if (!FilePublicIds::isWellFormed($publicId)) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT ' . self::RECORD_COLUMNS . ' FROM files WHERE public_id = ?');
        $stmt->execute([$publicId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        // A collation that folds case would match « abc » to « ABC »: the
        // id is compared exactly here, whatever the column's collation.
        if (!$row || !hash_equals((string) $row['public_id'], $publicId)) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * The public id of each of $fileIds that has one, keyed by file id —
     * one query for a whole page's addresses (FilePublicIds::prime()).
     *
     * @param list<int> $fileIds
     * @return array<int, string>
     */
    public function publicIdsFor(array $fileIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $fileIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT id, public_id FROM files WHERE public_id IS NOT NULL AND id IN (' . $placeholders . ')'
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[(int) $row['id']] = (string) $row['public_id'];
            }
        }

        return $found;
    }

    /**
     * Give each of $fileIds that exists but has no public id yet one now,
     * and return the public id of each that exists, keyed by file id
     * (issue #1109). A page naming a file that predates the column then
     * still gets its opaque address, rather than an empty one, without
     * waiting for the scheduled backfill to reach that row.
     *
     * @param list<int> $fileIds
     * @return array<int, string>
     */
    public function mintPublicIdsFor(array $fileIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $fileIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT id FROM files WHERE public_id IS NULL AND id IN (' . $placeholders . ')'
            );
            $stmt->execute($chunk);
            $this->mintPublicIds(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        }

        // Read back rather than trust what was minted here: a concurrent
        // request or the backfill may have given the row its id first.
        return $this->publicIdsFor($ids);
    }

    /**
     * Give up to $limit files that predate the column a public id, and say
     * how many were done (issue #1109).
     */
    public function backfillPublicIds(int $limit = 500): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM files WHERE public_id IS NULL ORDER BY id LIMIT ?');
        $stmt->bindValue(1, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $this->mintPublicIds($ids);

        return count($ids);
    }

    /**
     * Each id is minted on its own, never derived from the row; a collision
     * with an existing id (2^-128) is retried rather than reported.
     *
     * « AND public_id IS NULL »: the backfill and a page resolving its
     * addresses can reach the same row at once; the second must not
     * replace an id the first already handed out.
     *
     * @param list<int> $ids
     */
    private function mintPublicIds(array $ids): void
    {
        $update = $this->pdo->prepare('UPDATE files SET public_id = ? WHERE id = ? AND public_id IS NULL');
        foreach ($ids as $id) {
            for ($attempt = 0; ; $attempt++) {
                try {
                    $update->execute([FilePublicIds::generate(), $id]);
                    break;
                } catch (\PDOException $e) {
                    if ($attempt >= 2) {
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): FileRecord
    {
        return new FileRecord(
            id: (int) $row['id'],
            relativePath: $row['relative_path'],
            originalName: $row['original_name'],
            mimeType: $row['mime_type'],
            sizeBytes: (int) $row['size_bytes'],
            roleMin: $row['role_min'],
            customResolver: $row['custom_resolver'],
            encrypted: (bool) $row['encrypted'],
            ownerMemberId: $row['owner_member_id'] !== null ? (int) $row['owner_member_id'] : null,
            ownerType: $row['owner_type'] !== null ? (string) $row['owner_type'] : null,
            ownerId: $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
            publicId: $row['public_id'] !== null ? (string) $row['public_id'] : null
        );
    }

    public function create(
        string $relativePath,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        string $roleMin,
        ?string $moduleId,
        ?int $createdBy,
        bool $encrypted = false,
        ?int $ownerMemberId = null,
        ?string $ownerType = null,
        ?int $ownerId = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min, module_id, created_by, '
                . 'encrypted, owner_member_id, owner_type, owner_id, public_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$relativePath, $originalName, $mimeType, $sizeBytes, $roleMin, $moduleId, $createdBy,
            $encrypted ? 1 : 0, $ownerMemberId, $ownerType, $ownerId, FilePublicIds::generate()]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Ids of every file whose relative_path starts with $prefix — for
     * maintenance passes over one storage subdirectory (e.g. the news
     * module backfilling image derivatives for files uploaded before its
     * variant pipeline existed). $prefix is a code-supplied directory
     * prefix, never request input; its LIKE metacharacters are escaped
     * anyway so a literal '_' in a path cannot widen the match.
     *
     * @return int[]
     */
    public function findIdsByPathPrefix(string $prefix): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);
        $stmt = $this->pdo->prepare('SELECT id FROM files WHERE relative_path LIKE ? ORDER BY id');
        $stmt->execute([$escaped . '%']);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Every file a module's owner row holds, by the generic owner_type /
     * owner_id pair — for a purge that must also reach the files nothing
     * else lists (Modules\Rental\Service\RentalRetentionService, #1538).
     *
     * @return int[]
     */
    public function findIdsByOwner(string $ownerType, int $ownerId): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM files WHERE owner_type = ? AND owner_id = ? ORDER BY id');
        $stmt->execute([$ownerType, $ownerId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The files stored at exactly this path, relative to `storage/`.
     *
     * Equality rather than {@see findIdsByPathPrefix()}'s `LIKE`: the answer
     * must not depend on how an engine reads an escaped `_`, and the caller
     * (Core\Maintenance\AbandonedBackup) removes what this returns.
     *
     * @return int[]
     */
    public function findIdsByRelativePath(string $relativePath): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM files WHERE relative_path = ? ORDER BY id');
        $stmt->execute([$relativePath]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM files WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * Lets a module re-sync a file's access floor after the fact — e.g.
     * Modules\Finance\Controller\ConfigAccountController keeping a
     * receipt's file in sync with its account's role_min_view whenever
     * that changes.
     */
    public function updateRoleMin(int $id, string $roleMin): void
    {
        $stmt = $this->pdo->prepare('UPDATE files SET role_min = ? WHERE id = ?');
        $stmt->execute([$roleMin, $id]);
    }

    /**
     * Sets the generic owner_type/owner_id after the fact — needed when
     * the owning row's own id doesn't exist yet at store() time (e.g.
     * Core\Member\SectionDocumentService: the file must exist before
     * section_documents.file_id can reference it, but owner_id needs to
     * be that same section_documents row's id).
     */
    public function updateOwner(int $id, string $ownerType, int $ownerId): void
    {
        $stmt = $this->pdo->prepare('UPDATE files SET owner_type = ?, owner_id = ? WHERE id = ?');
        $stmt->execute([$ownerType, $ownerId, $id]);
    }

    /**
     * Sets (or clears) the owner-scoping `owner_member_id` after the fact —
     * needed when the file exists before its owner is known.
     *
     * `Modules\Attestations` is the case it was added for: a batch of
     * certificates is cut and stored at deposit, but a line the parser
     * could not resolve — a homonym, a name Desk spells differently — gets
     * its member from a human minutes later. Storing the file unowned until
     * then is deliberate and is the safe direction: an unowned file is
     * reachable by NOBODY through owner scoping (§8.3's fail-closed rule),
     * so a certificate waiting for a decision is not a certificate anybody
     * can read by guessing its id.
     *
     * Narrowing only, in practice: `role_min` is still checked first and
     * independently, so this can never widen what a role already reaches.
     * Passing null clears the scoping, which is what a caller undoing an
     * assignment needs; it does not make the file public, it makes it
     * `role_min`-gated again.
     */
    public function updateOwnerMember(int $id, ?int $memberId): void
    {
        $stmt = $this->pdo->prepare('UPDATE files SET owner_member_id = ? WHERE id = ?');
        $stmt->execute([$memberId, $id]);
    }

    /**
     * Reflects an in-place content swap (Core\File\EncryptedFileStorageService
     * ::replace(), used by the PDF compression background task — same
     * file id/relative_path, smaller content).
     */
    public function updateSizeBytes(int $id, int $sizeBytes): void
    {
        $stmt = $this->pdo->prepare('UPDATE files SET size_bytes = ? WHERE id = ?');
        $stmt->execute([$sizeBytes, $id]);
    }

    /**
     * A file `Core\File\FileEncryptionMigrator` has just encrypted in
     * place (issue #1733): same id and path, the bytes on disk are now
     * ciphertext, and `size_bytes` stays the plaintext's — as
     * `EncryptedFileStorageService::store()` records it.
     */
    /** False when no row has this id any more — deleted meanwhile. */
    public function markEncrypted(int $id, int $plaintextSizeBytes): bool
    {
        $stmt = $this->pdo->prepare('UPDATE files SET encrypted = 1, size_bytes = ? WHERE id = ?');
        $stmt->execute([$plaintextSizeBytes, $id]);

        return $stmt->rowCount() > 0 || $this->findById($id) !== null;
    }
}
