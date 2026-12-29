<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

use Core\Database\AdvisoryLock;

/**
 * `url_redirects`. The addresses are typed by a superadmin and may name
 * somebody (`/members/42`, `email=…`): they stay until the rule is deleted
 * from the screen. The counter says nothing about who followed one.
 */
final class RedirectRuleRepository
{
    private const LOCK_NAME = 'url_redirects_write';

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Reserves the writing of rules, so that what a check read is still true
     * when its rule is written. One lock for the whole table: a chain joins
     * two paths. False when somebody else is writing; no wait.
     */
    public function lock(): bool
    {
        return AdvisoryLock::acquire($this->pdo, self::LOCK_NAME);
    }

    public function unlock(): void
    {
        AdvisoryLock::release($this->pdo, self::LOCK_NAME);
    }

    /** @return list<RedirectRule> */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM url_redirects ORDER BY source_path, id');

        return $stmt === false ? [] : array_map(self::hydrate(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function findById(int $id): ?RedirectRule
    {
        $stmt = $this->pdo->prepare('SELECT * FROM url_redirects WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::hydrate($row);
    }

    /**
     * The one read a visitor's request makes, on the index: every address
     * the site does not have goes through it.
     *
     * @return list<RedirectRule>
     */
    public function findActiveByPath(string $path): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM url_redirects WHERE source_hash = ? AND is_active = 1');
        $stmt->execute([self::hash($path)]);

        return array_values(array_filter(
            array_map(self::hydrate(...), $stmt->fetchAll(\PDO::FETCH_ASSOC)),
            static fn (RedirectRule $rule): bool => $rule->sourcePath === $path
        ));
    }

    public function insert(RedirectRule $rule): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO url_redirects (source_path, source_hash, required_params, params_hash, destination, is_active)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $params = self::encode($rule->params);
        $stmt->execute([
            $rule->sourcePath,
            self::hash($rule->sourcePath),
            $params,
            self::hash($params),
            $rule->destination,
            $rule->isActive ? 1 : 0,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** The counter is left alone: it says whether the old link is still followed. */
    public function update(RedirectRule $rule): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE url_redirects
             SET source_path = ?, source_hash = ?, required_params = ?, params_hash = ?, destination = ?,
                 is_active = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $params = self::encode($rule->params);
        $stmt->execute([
            $rule->sourcePath,
            self::hash($rule->sourcePath),
            $params,
            self::hash($params),
            $rule->destination,
            $rule->isActive ? 1 : 0,
            $rule->id,
        ]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->pdo->prepare('UPDATE url_redirects SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$active ? 1 : 0, $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM url_redirects WHERE id = ?')->execute([$id]);
    }

    /** @param string $day `Y-m-d` — the day is all that is kept */
    public function countUse(int $id, string $day): void
    {
        $this->pdo->prepare('UPDATE url_redirects SET use_count = use_count + 1, last_used_on = ? WHERE id = ?')
            ->execute([$day, $id]);
    }

    private static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    /** @param array<string, string> $params */
    private static function encode(array $params): string
    {
        ksort($params, SORT_STRING);

        return json_encode((object) $params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): RedirectRule
    {
        $params = [];
        $decoded = json_decode((string) $row['required_params'], true, 4, JSON_THROW_ON_ERROR);
        foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
            $params[(string) $name] = is_string($value) ? $value : '';
        }

        return new RedirectRule(
            id: (int) $row['id'],
            sourcePath: (string) $row['source_path'],
            params: $params,
            destination: (string) $row['destination'],
            isActive: (bool) $row['is_active'],
            useCount: (int) $row['use_count'],
            lastUsedOn: $row['last_used_on'] === null ? null : (string) $row['last_used_on'],
        );
    }
}
