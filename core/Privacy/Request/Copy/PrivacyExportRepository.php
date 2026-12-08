<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

use Core\Database\TransactionScope;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `privacy_exports`: the only place the password and the reviewed data of a copy
 * are encrypted or decrypted (chantier RGPD, IT-11).
 *
 * Every change of state is a guarded `UPDATE` decided on its row count —
 * from the status it expects — so that a request closed, a copy replaced or
 * a download made meanwhile is noticed rather than overwritten: the build
 * task, the page and the purge never hold a lock across the archive's
 * writing.
 */
class PrivacyExportRepository
{
    private const TABLE = 'privacy_exports';

    private const COLUMNS = 'id, request_id, status, requested_by_user_account_id, content_fingerprint, archive_name,
        failure, created_at, finished_at, downloaded_at, expires_at';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed
    {
        return TransactionScope::run($this->pdo, $work);
    }

    public function find(int $id): ?PrivacyExport
    {
        $statement = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM privacy_exports WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * The copy of one request, read plainly or, inside {@see atomically()},
     * as a locking read (` FOR UPDATE`, except on SQLite — two literal
     * statements, Tests\Security\SqlInjectionAuditTest).
     */
    public function findByRequest(int $requestId, bool $lock = false): ?PrivacyExport
    {
        $statement = $lock && $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            ? $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM privacy_exports WHERE request_id = ? FOR UPDATE')
            : $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM privacy_exports WHERE request_id = ?');
        $statement->execute([$requestId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * Queues a copy: the reviewed data and the password encrypted, until the build
     * task empties them. Call inside {@see atomically()}, after the
     * request's row was locked and any previous copy deleted: the unique
     * key on `request_id` refuses a second one.
     *
     * @return int the new copy's id
     */
    public function create(
        int $requestId,
        ?int $requestedBy,
        string $fingerprint,
        string $copyJson,
        string $password,
        \DateTimeImmutable $at
    ): int {
        $this->pdo->prepare(
            'INSERT INTO privacy_exports
                (request_id, status, requested_by_user_account_id, content_fingerprint, copy_encrypted,
                 password_encrypted, archive_name, failure, created_at, finished_at, downloaded_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?, NULL, NULL, ?)'
        )->execute([
            $requestId,
            PrivacyExportStatus::Pending->value,
            $requestedBy,
            $fingerprint,
            $this->encryption->encrypt($copyJson, self::TABLE . '.copy'),
            $this->encryption->encrypt($password, self::TABLE . '.password'),
            $at->format('Y-m-d H:i:s'),
            $at->add(new \DateInterval('PT' . PrivacyExport::LIFETIME_HOURS . 'H'))->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** True when this call moved the copy from pending to building — the task's claim. */
    public function claimForBuild(int $id): bool
    {
        $statement = $this->pdo->prepare('UPDATE privacy_exports SET status = ? WHERE id = ? AND status = ?');
        $statement->execute([PrivacyExportStatus::Building->value, $id, PrivacyExportStatus::Pending->value]);

        return $statement->rowCount() === 1;
    }

    /**
     * The reviewed data and the password of a copy being built, decrypted for the
     * task that writes it; null once they were emptied.
     *
     * @return array{copy: string, password: string}|null
     */
    public function secretsOf(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT copy_encrypted, password_encrypted FROM privacy_exports WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (
            !is_array($row)
            || !is_string($row['copy_encrypted'] ?? null)
            || !is_string($row['password_encrypted'] ?? null)
        ) {
            return null;
        }

        return [
            'copy' => $this->encryption->decrypt($row['copy_encrypted'], self::TABLE . '.copy'),
            'password' => $this->encryption->decrypt($row['password_encrypted'], self::TABLE . '.password'),
        ];
    }

    /**
     * The archive is written: the copy is ready, and its password and
     * reviewed data are emptied in the same statement. False when the copy is no
     * longer the one being built (deleted by a closing, replaced): the
     * caller then deletes the archive it wrote.
     */
    public function markReady(int $id, string $archiveName, \DateTimeImmutable $at): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE privacy_exports
             SET status = ?, archive_name = ?, copy_encrypted = NULL, password_encrypted = NULL, finished_at = ?
             WHERE id = ? AND status = ?'
        );
        $statement->execute([
            PrivacyExportStatus::Ready->value,
            $archiveName,
            $at->format('Y-m-d H:i:s'),
            $id,
            PrivacyExportStatus::Building->value,
        ]);

        return $statement->rowCount() === 1;
    }

    /** The build failed: the reason's code kept, the password and the reviewed data emptied. */
    public function markFailed(int $id, string $failure, \DateTimeImmutable $at): void
    {
        $this->pdo->prepare(
            'UPDATE privacy_exports
             SET status = ?, failure = ?, copy_encrypted = NULL, password_encrypted = NULL, archive_name = NULL,
                 finished_at = ?
             WHERE id = ? AND status IN (?, ?)'
        )->execute([
            PrivacyExportStatus::Failed->value,
            $failure,
            $at->format('Y-m-d H:i:s'),
            $id,
            PrivacyExportStatus::Pending->value,
            PrivacyExportStatus::Building->value,
        ]);
    }

    /**
     * The download's claim: only one request takes a ready archive, only
     * the account that asked for it, only before it expires. The archive
     * name is cleared in the same statement — the file is the caller's to
     * stream and delete.
     */
    public function claimDownload(int $id, string $archiveName, int $userAccountId, \DateTimeImmutable $at): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE privacy_exports SET status = ?, archive_name = NULL, downloaded_at = ?
             WHERE id = ? AND status = ? AND archive_name = ? AND requested_by_user_account_id = ? AND expires_at > ?'
        );
        $now = $at->format('Y-m-d H:i:s');
        $statement->execute([
            PrivacyExportStatus::Downloaded->value,
            $now,
            $id,
            PrivacyExportStatus::Ready->value,
            $archiveName,
            $userAccountId,
            $now,
        ]);

        return $statement->rowCount() === 1;
    }

    /**
     * Deletes the copy of a request — its row, with its password and reviewed data
     * if it still held them — and answers the archive it named, for the
     * caller to delete once the transaction holds.
     */
    public function deleteForRequest(int $requestId): ?string
    {
        $export = $this->findByRequest($requestId);
        if ($export === null) {
            return null;
        }
        $this->pdo->prepare('DELETE FROM privacy_exports WHERE id = ?')->execute([$export->id]);

        return $export->archiveName;
    }

    /**
     * Deletes every copy past its lifetime, whatever its state, and answers
     * the archives they named.
     *
     * @return array{deleted: int, archives: list<string>}
     */
    public function deleteExpired(\DateTimeImmutable $now): array
    {
        $at = $now->format('Y-m-d H:i:s');
        $statement = $this->pdo->prepare('SELECT id, archive_name FROM privacy_exports WHERE expires_at <= ?');
        $statement->execute([$at]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $archives = [];
        $deleted = 0;
        $delete = $this->pdo->prepare('DELETE FROM privacy_exports WHERE id = ? AND expires_at <= ?');
        foreach ($rows as $row) {
            $delete->execute([(int) $row['id'], $at]);
            $deleted += $delete->rowCount();
            if (is_string($row['archive_name'] ?? null)) {
                $archives[] = $row['archive_name'];
            }
        }

        return ['deleted' => $deleted, 'archives' => $archives];
    }

    /**
     * The archive names a copy still owns, or may still write: what the
     * sweep of the directory leaves alone.
     *
     * @return list<string>
     */
    public function liveArchiveNames(): array
    {
        $statement = $this->pdo->query('SELECT archive_name FROM privacy_exports WHERE archive_name IS NOT NULL');
        $names = $statement !== false ? $statement->fetchAll(\PDO::FETCH_COLUMN) : [];

        return array_values(array_filter($names, 'is_string'));
    }

    /** Whether a copy is queued or being written — the sweep then leaves recent files alone. */
    public function hasUnderWay(): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM privacy_exports WHERE status IN (?, ?)');
        $statement->execute([PrivacyExportStatus::Pending->value, PrivacyExportStatus::Building->value]);

        return (int) $statement->fetchColumn() > 0;
    }

    /** The earliest moment a copy expires, or null when none is left. */
    public function nextExpiry(): ?\DateTimeImmutable
    {
        $statement = $this->pdo->query('SELECT MIN(expires_at) FROM privacy_exports');
        $value = $statement !== false ? $statement->fetchColumn() : null;

        return is_string($value) && $value !== ''
            ? DateInput::requireFromStorage($value, self::TABLE . '.expires_at')
            : null;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): PrivacyExport
    {
        return new PrivacyExport(
            (int) $row['id'],
            (int) $row['request_id'],
            PrivacyExportStatus::tryFrom((string) $row['status']),
            $row['requested_by_user_account_id'] === null ? null : (int) $row['requested_by_user_account_id'],
            (string) $row['content_fingerprint'],
            is_string($row['archive_name'] ?? null) ? $row['archive_name'] : null,
            is_string($row['failure'] ?? null) ? $row['failure'] : null,
            DateInput::requireFromStorage((string) $row['created_at'], self::TABLE . '.created_at'),
            self::optionalDate($row['finished_at'] ?? null),
            self::optionalDate($row['downloaded_at'] ?? null),
            DateInput::requireFromStorage((string) $row['expires_at'], self::TABLE . '.expires_at')
        );
    }

    private static function optionalDate(mixed $value): ?\DateTimeImmutable
    {
        return is_string($value) && $value !== '' ? DateInput::requireFromStorage($value, self::TABLE) : null;
    }
}
