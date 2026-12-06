<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Privacy\LegalBasis;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `privacy_register_processings`: the only place a processing the unit
 * declared itself is encrypted or decrypted (chantier RGPD, IT-08). Every
 * text is a superadmin's and may name somebody; the legal basis alone is
 * in clear, a value of a closed list.
 */
class UnitProcessingRepository
{
    private const TABLE = 'privacy_register_processings';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /**
     * Oldest first: the names are encrypted, so the database cannot sort
     * them, and the order the unit wrote them in is a stable one.
     *
     * @return list<UnitProcessing>
     */
    public function findAll(): array
    {
        $statement = $this->pdo->query(
            'SELECT id, name_encrypted, purpose_encrypted, legal_basis, data_subjects_encrypted,
                    data_categories_encrypted, medium_encrypted, recipients_encrypted, transfers_encrypted,
                    retention_encrypted, security_encrypted, updated_at
             FROM privacy_register_processings ORDER BY id'
        );
        $rows = $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];

        return array_map(fn (array $row): UnitProcessing => $this->hydrate($row), $rows);
    }

    public function find(int $id): ?UnitProcessing
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name_encrypted, purpose_encrypted, legal_basis, data_subjects_encrypted,
                    data_categories_encrypted, medium_encrypted, recipients_encrypted, transfers_encrypted,
                    retention_encrypted, security_encrypted, updated_at
             FROM privacy_register_processings WHERE id = ?'
        );
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @param array<string, string> $values by key of UnitProcessing::FIELDS
     * @return int the new processing's id
     */
    public function create(array $values, LegalBasis $legalBasis, \DateTimeImmutable $at): int
    {
        $now = $at->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO privacy_register_processings
                (name_encrypted, purpose_encrypted, legal_basis, data_subjects_encrypted, data_categories_encrypted,
                 medium_encrypted, recipients_encrypted, transfers_encrypted, retention_encrypted,
                 security_encrypted, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$this->sealedValues($values, $legalBasis), $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, string> $values by key of UnitProcessing::FIELDS
     * @return bool whether the processing still existed
     */
    public function update(int $id, array $values, LegalBasis $legalBasis, \DateTimeImmutable $at): bool
    {
        // Existence first, and not rowCount() after the UPDATE: MySQL
        // counts the rows CHANGED, and a processing saved unchanged — same
        // second, same texts — would read as gone.
        if ($this->find($id) === null) {
            return false;
        }
        $this->pdo->prepare(
            'UPDATE privacy_register_processings
             SET name_encrypted = ?, purpose_encrypted = ?, legal_basis = ?, data_subjects_encrypted = ?,
                 data_categories_encrypted = ?, medium_encrypted = ?, recipients_encrypted = ?,
                 transfers_encrypted = ?, retention_encrypted = ?, security_encrypted = ?, updated_at = ?
             WHERE id = ?'
        )->execute([...$this->sealedValues($values, $legalBasis), $at->format('Y-m-d H:i:s'), $id]);

        return true;
    }

    /** Whether there was a processing to delete. */
    public function delete(int $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM privacy_register_processings WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    /**
     * The values in the column order of create() and update(), the name to
     * the security measures.
     *
     * @param array<string, string> $values
     * @return list<string|null>
     */
    private function sealedValues(array $values, LegalBasis $legalBasis): array
    {
        $required = static fn (string $field): string => ($values[$field] ?? '') !== ''
            ? $values[$field]
            : throw new \InvalidArgumentException("A unit processing needs a {$field}.");

        return [
            $this->encryption->encrypt($required('name'), self::TABLE . '.name'),
            $this->encryption->encrypt($required('purpose'), self::TABLE . '.purpose'),
            $legalBasis->value,
            $this->seal('data_subjects', $values['data_subjects'] ?? ''),
            $this->seal('data_categories', $values['data_categories'] ?? ''),
            $this->seal('medium', $values['medium'] ?? ''),
            $this->seal('recipients', $values['recipients'] ?? ''),
            $this->seal('transfers', $values['transfers'] ?? ''),
            $this->seal('retention', $values['retention'] ?? ''),
            $this->seal('security', $values['security'] ?? ''),
        ];
    }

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
    private function hydrate(array $row): UnitProcessing
    {
        $values = [];
        foreach (array_keys(UnitProcessing::FIELDS) as $field) {
            $values[$field] = $this->open($field, $row[$field . '_encrypted'] ?? null);
        }
        // A value the list no longer knows is shown as unknown, never as
        // another basis: a register stating the wrong one is worse than a
        // gap the next save fills.
        $basis = LegalBasis::tryFrom((string) $row['legal_basis']);

        return new UnitProcessing(
            (int) $row['id'],
            $basis,
            $values,
            DateInput::requireFromStorage((string) $row['updated_at'], self::TABLE . '.updated_at')
        );
    }
}
