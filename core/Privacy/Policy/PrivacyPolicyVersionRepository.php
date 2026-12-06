<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Policy;

use Core\Database\ConstraintViolation;
use Core\Service\DateInput;

/**
 * `privacy_policy_versions` (chantier RGPD #1672, IT-06): insert only.
 * A version is never rewritten; it goes, once nothing cites it any more,
 * through {@see deleteUncited()}.
 */
class PrivacyPolicyVersionRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function find(string $version): ?PrivacyPolicyVersion
    {
        return $this->one('SELECT * FROM privacy_policy_versions WHERE version = ?', $version);
    }

    public function findByHash(string $textHash): ?PrivacyPolicyVersion
    {
        return $this->one('SELECT * FROM privacy_policy_versions WHERE text_hash = ?', $textHash);
    }

    /**
     * {@see findByHash()}, as a locking read: the row committed last, not
     * the one the transaction's snapshot saw. For the loser of an insert
     * race, whose earlier look-up fixed a REPEATABLE READ snapshot in which
     * the winner's row does not exist yet — a plain read would answer null
     * there. ` FOR UPDATE` on MySQL and MariaDB, nothing on SQLite, which
     * has no such clause and serialises its writers itself (the convention
     * of Core\Security\PasswordResetRepository).
     */
    public function findByHashLatest(string $textHash): ?PrivacyPolicyVersion
    {
        return $this->one(
            $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? 'SELECT * FROM privacy_policy_versions WHERE text_hash = ?'
                : 'SELECT * FROM privacy_policy_versions WHERE text_hash = ? FOR UPDATE',
            $textHash
        );
    }

    /**
     * Archive a version. Returns false when the unique index on the hash —
     * or the version's own key — already holds it: two requests archiving
     * the same text at once both get here, and the loser reads the
     * winner's row back (PrivacyPolicyService::current()). Any other
     * refusal is thrown.
     */
    public function insert(PrivacyPolicyVersion $version): bool
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO privacy_policy_versions
                    (version, text_hash, body_html, created_at, created_by_user_account_id)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $version->version,
                $version->textHash,
                $version->bodyHtml,
                $version->createdAt->format('Y-m-d H:i:s'),
                $version->createdByUserAccountId,
            ]);
        } catch (\PDOException $e) {
            if (ConstraintViolation::isDuplicateKey($e)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * The versions archived last, which a purge never removes: every one
     * that holds the newest `created_at`. The column keeps the second only,
     * and two texts archived within the same second cannot be told apart
     * by anything else stored — the hash is no order —, so a tie keeps
     * them all.
     *
     * @return list<string>
     */
    public function latestVersions(): array
    {
        $statement = $this->pdo->query(
            'SELECT version FROM privacy_policy_versions
             WHERE created_at = (SELECT MAX(created_at) FROM privacy_policy_versions)'
        );

        return $statement === false ? [] : array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Delete the versions archived before $createdBefore that nothing cites:
     * no acknowledgement (the foreign key would refuse it anyway), no magic
     * link still able to open a session — it carries the version its box
     * ticked, recorded when the session opens —, none of $kept — the
     * versions a module's rows cite, such as a rental booking's, and the
     * one in force —, and none of the versions archived last.
     *
     * A link counts while it is neither collected nor expired, on the clock
     * Core\Security\MagicLinkRepository writes and collects it with.
     *
     * @param list<string> $kept
     * @return int versions deleted
     */
    public function deleteUncited(\DateTimeImmutable $createdBefore, array $kept): int
    {
        $keep = array_values(array_unique(array_filter(
            [...$kept, ...$this->latestVersions()],
            static fn(string $version): bool => $version !== ''
        )));
        $parameters = [$createdBefore->format('Y-m-d H:i:s')];
        $notKept = '';
        if ($keep !== []) {
            $notKept = ' AND version NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')';
            array_push($parameters, ...$keep);
        }
        $parameters[] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $statement = $this->pdo->prepare(
            'DELETE FROM privacy_policy_versions
             WHERE created_at < ?' . $notKept . '
               AND NOT EXISTS (SELECT 1 FROM privacy_policy_acknowledgements a
                               WHERE a.policy_version = privacy_policy_versions.version)
               AND NOT EXISTS (SELECT 1 FROM magic_links m
                               WHERE m.policy_version = privacy_policy_versions.version
                                 AND m.collected_at IS NULL AND m.expires_at >= ?)'
        );
        $statement->execute($parameters);

        return $statement->rowCount();
    }

    private function one(string $sql, string $value): ?PrivacyPolicyVersion
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$value]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): PrivacyPolicyVersion
    {
        return new PrivacyPolicyVersion(
            (string) $row['version'],
            (string) $row['text_hash'],
            (string) $row['body_html'],
            DateInput::requireFromStorage((string) $row['created_at'], 'created_at'),
            isset($row['created_by_user_account_id']) ? (int) $row['created_by_user_account_id'] : null
        );
    }
}
