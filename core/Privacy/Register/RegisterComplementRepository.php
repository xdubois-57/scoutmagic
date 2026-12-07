<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Database\AdvisoryLock;
use Core\Database\TransactionScope;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `privacy_register_complements`: the only place a complement of the
 * register is encrypted or decrypted (chantier RGPD, IT-08). Each field is
 * a text a superadmin typed and may name somebody, so nothing above this
 * class sees the ciphertext, and nothing here writes to the journal.
 */
class RegisterComplementRepository
{
    private const TABLE = 'privacy_register_complements';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /**
     * The complements of these processings, and of no other: a complement
     * of a disabled module or of a declaration that went stays stored
     * but unread — a row that would not decrypt any more cannot break the
     * page or an export for a processing nobody sees.
     *
     * @param list<array{string, string}> $processings each a module id and a processing key
     * @return list<RegisterComplement>
     */
    public function findFor(array $processings): array
    {
        if ($processings === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT module_id, processing_key, data_categories_encrypted, recipients_encrypted,
                    transfers_encrypted, retention_encrypted, notes_encrypted, updated_at
             FROM privacy_register_complements
             WHERE ' . implode(' OR ', array_fill(0, count($processings), '(module_id = ? AND processing_key = ?)')) . '
             ORDER BY module_id, processing_key'
        );
        $statement->execute(array_merge(...array_map(
            static fn (array $processing): array => [$processing[0], $processing[1]],
            $processings
        )));

        return array_map(
            fn (array $row): RegisterComplement => $this->hydrate($row),
            $statement->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    public function find(string $moduleId, string $processingKey): ?RegisterComplement
    {
        return $this->findOne($moduleId, $processingKey, '');
    }

    /**
     * {@see find()} as a locking read, inside {@see atomically()}: the row
     * committed last, held until the transaction ends, so a second
     * superadmin's save waits for this one rather than comparing against a
     * complement about to change.
     */
    public function findForUpdate(string $moduleId, string $processingKey): ?RegisterComplement
    {
        return $this->findOne($moduleId, $processingKey, $this->forUpdate());
    }

    /**
     * Runs $work in one transaction on this repository's connection, or in
     * the caller's if one is open.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed
    {
        return TransactionScope::run($this->pdo, $work);
    }

    /**
     * Takes the save of one processing's complement for this connection:
     * false when another save of the same complement is under way. The row
     * lock of {@see findForUpdate()} cannot do this alone — a complement
     * not yet written has no row to lock, and under READ COMMITTED no gap
     * lock either, so two first saves would each compare against nothing.
     * Released by {@see releaseSave()}, after the transaction has ended.
     */
    public function claimSave(string $moduleId, string $processingKey): bool
    {
        return AdvisoryLock::acquire($this->pdo, self::saveLock($moduleId, $processingKey));
    }

    public function releaseSave(string $moduleId, string $processingKey): void
    {
        AdvisoryLock::release($this->pdo, self::saveLock($moduleId, $processingKey));
    }

    /** The advisory lock of one complement's save; AdvisoryLock scopes and hashes it. */
    public static function saveLock(string $moduleId, string $processingKey): string
    {
        return 'privacy_register_complement:' . $moduleId . '/' . $processingKey;
    }

    /**
     * Writes the complement of its processing, replacing the one there was:
     * one row per processing, held by the unique index, so two superadmins
     * saving at once leave one complement — the last — and never a
     * duplicate-key error.
     */
    public function save(RegisterComplement $complement, \DateTimeImmutable $at): void
    {
        $now = $at->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO privacy_register_complements
                (module_id, processing_key, data_categories_encrypted, recipients_encrypted,
                 transfers_encrypted, retention_encrypted, notes_encrypted, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                data_categories_encrypted = VALUES(data_categories_encrypted),
                recipients_encrypted = VALUES(recipients_encrypted),
                transfers_encrypted = VALUES(transfers_encrypted),
                retention_encrypted = VALUES(retention_encrypted),
                notes_encrypted = VALUES(notes_encrypted),
                updated_at = VALUES(updated_at)'
        )->execute([
            $complement->moduleId,
            $complement->processingKey,
            $this->seal('data_categories', $complement->values['data_categories']),
            $this->seal('recipients', $complement->values['recipients']),
            $this->seal('transfers', $complement->values['transfers']),
            $this->seal('retention', $complement->values['retention']),
            $this->seal('notes', $complement->values['notes']),
            $now,
            $now,
        ]);
    }

    /** Whether there was a complement to delete. */
    public function delete(string $moduleId, string $processingKey): bool
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM privacy_register_complements WHERE module_id = ? AND processing_key = ?'
        );
        $statement->execute([$moduleId, $processingKey]);

        return $statement->rowCount() > 0;
    }

    private function findOne(string $moduleId, string $processingKey, string $lock): ?RegisterComplement
    {
        $statement = $this->pdo->prepare(
            'SELECT module_id, processing_key, data_categories_encrypted, recipients_encrypted,
                    transfers_encrypted, retention_encrypted, notes_encrypted, updated_at
             FROM privacy_register_complements WHERE module_id = ? AND processing_key = ?' . $lock
        );
        $statement->execute([$moduleId, $processingKey]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * ` FOR UPDATE`, or nothing on SQLite, which has no such clause and
     * serialises its writers itself (the convention of
     * Core\Security\PasswordResetRepository).
     */
    private function forUpdate(): string
    {
        return $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }

    /** An empty field is NULL: nothing to encrypt, nothing to read back. */
    private function seal(string $field, string $value): ?string
    {
        return $value === '' ? null : $this->encryption->encrypt($value, self::TABLE . '.' . $field);
    }

    private function open(string $field, mixed $value): string
    {
        return is_string($value) && $value !== ''
            ? $this->encryption->decrypt($value, self::TABLE . '.' . $field)
            : '';
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): RegisterComplement
    {
        $values = [];
        foreach (array_keys(RegisterComplement::FIELDS) as $field) {
            $values[$field] = $this->open($field, $row[$field . '_encrypted'] ?? null);
        }

        return new RegisterComplement(
            (string) $row['module_id'],
            (string) $row['processing_key'],
            $values,
            DateInput::requireFromStorage((string) $row['updated_at'], self::TABLE . '.updated_at')
        );
    }
}
