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

    /** The version archived last, which a purge never removes. */
    public function latestVersion(): ?string
    {
        $statement = $this->pdo->query(
            'SELECT version FROM privacy_policy_versions ORDER BY created_at DESC, version DESC LIMIT 1'
        );
        $version = $statement === false ? false : $statement->fetchColumn();

        return $version === false ? null : (string) $version;
    }

    /**
     * Delete the versions archived before $createdBefore that nothing cites:
     * no acknowledgement (the foreign key would refuse it anyway), none of
     * $cited — the versions a module's rows cite, such as a rental
     * booking's —, and not the version archived last.
     *
     * @param list<string> $cited
     * @return int versions deleted
     */
    public function deleteUncited(\DateTimeImmutable $createdBefore, array $cited): int
    {
        $latest = $this->latestVersion();
        $keep = array_values(array_unique(array_filter(
            [...$cited, ...($latest === null ? [] : [$latest])],
            static fn(string $version): bool => $version !== ''
        )));
        $parameters = [$createdBefore->format('Y-m-d H:i:s')];
        $notKept = '';
        if ($keep !== []) {
            $notKept = ' AND version NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')';
            array_push($parameters, ...$keep);
        }
        $statement = $this->pdo->prepare(
            'DELETE FROM privacy_policy_versions
             WHERE created_at < ?' . $notKept . '
               AND NOT EXISTS (SELECT 1 FROM privacy_policy_acknowledgements a
                               WHERE a.policy_version = privacy_policy_versions.version)'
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
