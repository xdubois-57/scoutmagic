<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Security\DecryptionException;
use Core\Security\EncryptionService;

/**
 * The few statements every module's RGPD repository runs over and over:
 * count, read, update or delete the rows whose key is one of the subject's
 * (chantier #1672, IT-03).
 *
 * A repository-layer helper, built by a module's own privacy repository
 * from its connection — it holds no table name and decides nothing: the
 * SQL is the module's, written next to the schema it reads. What it saves
 * is the same three lines in every module, and one rule kept everywhere:
 * **an empty key list touches nothing and counts zero**, so a subject that
 * has no account never turns `IN ()` into a syntax error, nor a missing
 * condition into « every row ».
 *
 * `{in}` in a statement stands for the placeholders of the key list;
 * the keys are bound after any parameter written before them.
 */
final class PrivacyRows
{
    /** Shown in a copy for a value that no longer decrypts, rather than failing the whole copy. */
    public const UNREADABLE = '(illisible)';

    private const IN = '{in}';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /**
     * @param list<int|string> $keys
     * @param list<int|string|null> $before parameters bound ahead of the keys
     */
    public function count(string $sql, array $keys, array $before = []): int
    {
        if ($keys === []) {
            return 0;
        }

        return (int) $this->run($sql, $keys, $before)->fetchColumn();
    }

    /**
     * @param list<int|string> $keys
     * @param list<int|string|null> $before
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $keys, array $before = []): array
    {
        if ($keys === []) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return $this->run($sql, $keys, $before)->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * The first column of every row, as integers — the ids of rows found.
     *
     * @param list<int|string> $keys
     * @param list<int|string|null> $before
     * @return list<int>
     */
    public function ids(string $sql, array $keys, array $before = []): array
    {
        if ($keys === []) {
            return [];
        }

        return array_values(array_unique(array_map(
            'intval',
            $this->run($sql, $keys, $before)->fetchAll(\PDO::FETCH_COLUMN)
        )));
    }

    /**
     * An UPDATE or DELETE; the rows it changed.
     *
     * @param list<int|string> $keys
     * @param list<int|string|null> $before
     */
    public function execute(string $sql, array $keys, array $before = []): int
    {
        if ($keys === []) {
            return 0;
        }

        return $this->run($sql, $keys, $before)->rowCount();
    }

    /** A decrypted value, null for nothing stored, {@see UNREADABLE} for a value that no longer decrypts. */
    public function decrypt(mixed $encrypted, string $context): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }
        try {
            return $this->encryption->decrypt((string) $encrypted, $context);
        } catch (DecryptionException) {
            return self::UNREADABLE;
        }
    }

    /**
     * @param list<int|string> $keys
     * @param list<int|string|null> $before
     */
    private function run(string $sql, array $keys, array $before): \PDOStatement
    {
        $occurrences = substr_count($sql, self::IN);
        if ($occurrences < 1) {
            throw new \InvalidArgumentException('A privacy statement says where its keys go: ' . self::IN);
        }
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $parameters = $before;
        for ($i = 0; $i < $occurrences; $i++) {
            array_push($parameters, ...$keys);
        }
        $statement = $this->pdo->prepare(str_replace(self::IN, $placeholders, $sql));
        $statement->execute($parameters);

        return $statement;
    }
}
