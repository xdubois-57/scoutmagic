<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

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
     * Every complement stored, whatever its module's state: the service
     * shows only those of a processing declared today.
     *
     * @return list<RegisterComplement>
     */
    public function findAll(): array
    {
        $statement = $this->pdo->query(
            'SELECT module_id, processing_key, data_categories_encrypted, recipients_encrypted,
                    transfers_encrypted, retention_encrypted, notes_encrypted, updated_at
             FROM privacy_register_complements ORDER BY module_id, processing_key'
        );
        $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];

        return array_map(fn (array $row): RegisterComplement => $this->hydrate($row), $rows);
    }

    public function find(string $moduleId, string $processingKey): ?RegisterComplement
    {
        $statement = $this->pdo->prepare(
            'SELECT module_id, processing_key, data_categories_encrypted, recipients_encrypted,
                    transfers_encrypted, retention_encrypted, notes_encrypted, updated_at
             FROM privacy_register_complements WHERE module_id = ? AND processing_key = ?'
        );
        $statement->execute([$moduleId, $processingKey]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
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
