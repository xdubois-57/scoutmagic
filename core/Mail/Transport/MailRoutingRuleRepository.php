<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Database\AdvisoryLock;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `mail_routing_rules` (issue #1831): the manual exceptions of the page
 * « Acheminement » and the proposals of the seed boxes, one row per target
 * and per origin.
 *
 * **Two writers that never share a row.** The superadmin writes `manual`
 * rows, the seed boxes `seed` rows, and the unique key on (`target_key`,
 * `origin`) keeps them apart: a write is one row, atomic on its own, so the
 * daily task and a page cannot overwrite each other the way two writers of
 * one JSON setting could (option (a) of the analysis, rejected for that).
 *
 * **Two ceilings, and only one of them evicts.** Proposals of the seed
 * boxes are bounded at {@see SEED_MAXIMUM}, the oldest making way — they are
 * suggestions the boxes will make again if they still hold. Manual
 * exceptions are bounded at {@see MANUAL_MAXIMUM} and **never evicted**: a
 * person's decision does not disappear because somebody else's arrived; past
 * the ceiling the page refuses the new one, and says so.
 *
 * **The domain is encrypted, with a blind index** (SECURITY.md §5), as in
 * `mail_domain_providers` — its own context, the same blind-index purpose,
 * so the two tables answer the same exact-match question about a domain.
 */
class MailRoutingRuleRepository
{
    public const MANUAL_MAXIMUM = 200;
    public const SEED_MAXIMUM = 50;

    /**
     * What {@see all()} reads at most: twice the two ceilings. The manual
     * ceiling is held under a lock since #1844, but the seed ceiling is not
     * (its proposals are suggestions, and the oldest making way is a
     * best-effort trim), and a table can be written by something other than
     * this class — a read bounded at the exact sum would then drop a rule the
     * send path should follow. The headroom keeps such a row read; the bound
     * still guards against a table grown by something other than this class.
     */
    public const READ_MAXIMUM = 2 * (self::MANUAL_MAXIMUM + self::SEED_MAXIMUM);

    /** The advisory lock around « count the manual exceptions, then insert one » (#1844). */
    public const MANUAL_CEILING_LOCK = 'mail_routing_manual_ceiling';

    private const CONTEXT = 'mail_routing_rules.domain';
    private const BLIND_INDEX_PURPOSE = 'mail_domain';

    private const LANE_COLUMNS = [
        'authentication' => 'authentication_provider_id',
        'transactional' => 'transactional_provider_id',
        'bulk' => 'bulk_provider_id',
    ];

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    /**
     * Runs $writes in one transaction, joining the caller's when there is
     * one: a rule change, the proposal it replaces and its journal line
     * stand or fall together. Whatever $writes throws rolls back and
     * propagates.
     *
     * @template T
     * @param callable(): T $writes
     * @return T
     */
    public function transactionally(callable $writes): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $writes();
        }

        $this->pdo->beginTransaction();
        try {
            $result = $writes();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $failure) {
            $this->pdo->rollBack();

            throw $failure;
        }
    }

    /**
     * Every rule, manual first, then by id. Bounded by {@see READ_MAXIMUM},
     * so the whole table is a few hundred rows at most.
     *
     * @return list<MailRoutingRule>
     */
    public function all(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM mail_routing_rules
              ORDER BY CASE WHEN origin = :manual THEN 0 ELSE 1 END, id ASC
              LIMIT :limit'
        );
        $statement->bindValue(':manual', MailRoutingRule::ORIGIN_MANUAL);
        $statement->bindValue(':limit', self::READ_MAXIMUM, \PDO::PARAM_INT);
        $statement->execute();

        $rules = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rule = $this->hydrate($row);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    public function find(int $id): ?MailRoutingRule
    {
        $statement = $this->pdo->prepare('SELECT * FROM mail_routing_rules WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findFor(MailRoutingTarget $target, string $origin): ?MailRoutingRule
    {
        $statement = $this->pdo->prepare('SELECT * FROM mail_routing_rules WHERE target_key = ? AND origin = ?');
        $statement->execute([$this->targetKey($target), $origin]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function countByOrigin(string $origin): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM mail_routing_rules WHERE origin = ?');
        $statement->execute([$origin]);

        return (int) $statement->fetchColumn();
    }

    /**
     * A new manual exception.
     *
     * Counting and inserting are two statements, and two superadmins saving
     * at the same instant could both count {@see MANUAL_MAXIMUM} - 1 and both
     * insert (issue #1844). A named advisory lock
     * ({@see \Core\Database\AdvisoryLock} — timeout 0, never a wait) puts the
     * pair under one holder; the one that cannot have it is told to try again
     * a moment later rather than queued behind the other. A row lock would not
     * do here: the ceiling is a count over the whole origin, not over a row
     * both writers would touch.
     *
     * The writes that belong with the new row — the journal line, the
     * proposal it replaces — go in $alongside: they run with it in one
     * transaction, and the lock is let go only once that transaction is
     * committed or rolled back. Released any earlier, a second save could
     * count before the first row is visible to it, and the ceiling would
     * fail exactly as it did before #1844. (Called inside a transaction
     * already open, it joins that one, and the lock then ends before the
     * caller's commit: open none around it.)
     *
     * @param array<string, ?int> $providers lane value => relay id or null
     * @param (callable(int): void)|null $alongside given the new id
     * @throws MailRoutingRuleException when the target already has one, the
     *         ceiling is reached — never by evicting another — or another
     *         exception is being saved at this very moment
     */
    public function createManual(
        MailRoutingTarget $target,
        array $providers,
        ?int $accountId,
        \DateTimeImmutable $now,
        ?callable $alongside = null
    ): int {
        if (!AdvisoryLock::acquire($this->pdo, self::MANUAL_CEILING_LOCK)) {
            throw MailRoutingRuleException::busy();
        }

        try {
            return $this->transactionally(function () use ($target, $providers, $accountId, $now, $alongside): int {
                if ($this->countByOrigin(MailRoutingRule::ORIGIN_MANUAL) >= self::MANUAL_MAXIMUM) {
                    throw MailRoutingRuleException::limitReached();
                }

                try {
                    $id = $this->insert($target, MailRoutingRule::ORIGIN_MANUAL, $providers, $accountId, $now);
                } catch (\PDOException $failure) {
                    if (self::isDuplicateKey($failure)) {
                        throw MailRoutingRuleException::duplicate();
                    }

                    throw $failure;
                }

                if ($alongside !== null) {
                    $alongside($id);
                }

                return $id;
            });
        } finally {
            AdvisoryLock::release($this->pdo, self::MANUAL_CEILING_LOCK);
        }
    }

    /**
     * New relays for an existing manual exception; its target never changes.
     *
     * @param array<string, ?int> $providers
     * @return bool whether a manual rule with this id existed
     */
    public function updateManual(int $id, array $providers, ?int $accountId, \DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE mail_routing_rules
                SET authentication_provider_id = ?, transactional_provider_id = ?, bulk_provider_id = ?,
                    updated_at = ?, updated_by = ?
              WHERE id = ? AND origin = ?'
        );
        $statement->execute([
            ...$this->laneValues($providers),
            $now->format('Y-m-d H:i:s'),
            $accountId,
            $id,
            MailRoutingRule::ORIGIN_MANUAL,
        ]);

        // rowCount() is « changed », not « matched », on MySQL: asked again.
        return $statement->rowCount() > 0 || $this->manualExists($id);
    }

    public function deleteManual(int $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM mail_routing_rules WHERE id = ? AND origin = ?');
        $statement->execute([$id, MailRoutingRule::ORIGIN_MANUAL]);

        return $statement->rowCount() > 0;
    }

    /**
     * The seed boxes' proposal for a target, on the mailing lane: written
     * or replaced, and the oldest proposals evicted past the ceiling.
     *
     * @return bool whether anything changed
     */
    public function putSeed(MailRoutingTarget $target, int $providerId, \DateTimeImmutable $now): bool
    {
        return $this->writeSeed($target, $providerId, $now, true);
    }

    private function writeSeed(
        MailRoutingTarget $target,
        int $providerId,
        \DateTimeImmutable $now,
        bool $mayRetry
    ): bool {
        $existing = $this->findFor($target, MailRoutingRule::ORIGIN_SEED);
        if ($existing !== null) {
            if ($existing->providerFor(MailLane::Bulk) === $providerId) {
                return false;
            }

            $statement = $this->pdo->prepare(
                'UPDATE mail_routing_rules SET bulk_provider_id = ?, updated_at = ? WHERE id = ?'
            );
            $statement->execute([$providerId, $now->format('Y-m-d H:i:s'), $existing->id]);

            return true;
        }

        try {
            $this->insert(
                $target,
                MailRoutingRule::ORIGIN_SEED,
                [MailLane::Bulk->value => $providerId],
                null,
                $now
            );
        } catch (\PDOException $failure) {
            if (!$mayRetry || !self::isDuplicateKey($failure)) {
                throw $failure;
            }

            // The daily task and the page wrote a proposal for this target
            // at once. The other one may name another relay: written over
            // through the update branch, so the relay this call reports is
            // the one stored — never a loser's « done » on a row it lost.
            return $this->writeSeed($target, $providerId, $now, false);
        }

        $this->evictOldestSeeds();

        return true;
    }

    public function deleteSeed(MailRoutingTarget $target): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM mail_routing_rules WHERE target_key = ? AND origin = ?');
        $statement->execute([$this->targetKey($target), MailRoutingRule::ORIGIN_SEED]);

        return $statement->rowCount() > 0;
    }

    /** @param array<string, ?int> $providers */
    private function insert(
        MailRoutingTarget $target,
        string $origin,
        array $providers,
        ?int $accountId,
        \DateTimeImmutable $now
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO mail_routing_rules
                (target_key, target_kind, family, domain_encrypted, domain_blind_index,
                 authentication_provider_id, transactional_provider_id, bulk_provider_id,
                 origin, updated_at, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $this->targetKey($target),
            $target->kind,
            $target->family?->value,
            $target->domain === null ? null : $this->encryption->encrypt($target->domain, self::CONTEXT),
            $target->domain === null ? null : $this->blindIndex($target->domain),
            ...$this->laneValues($providers),
            $origin,
            $now->format('Y-m-d H:i:s'),
            $accountId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function evictOldestSeeds(): void
    {
        $count = $this->countByOrigin(MailRoutingRule::ORIGIN_SEED);
        if ($count <= self::SEED_MAXIMUM) {
            return;
        }

        $statement = $this->pdo->prepare(
            'SELECT id FROM mail_routing_rules WHERE origin = :seed ORDER BY updated_at ASC, id ASC LIMIT :excess'
        );
        $statement->bindValue(':seed', MailRoutingRule::ORIGIN_SEED);
        $statement->bindValue(':excess', $count - self::SEED_MAXIMUM, \PDO::PARAM_INT);
        $statement->execute();
        $ids = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
        if ($ids === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $this->pdo->prepare("DELETE FROM mail_routing_rules WHERE id IN ({$placeholders})")->execute($ids);
    }

    private function manualExists(int $id): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM mail_routing_rules WHERE id = ? AND origin = ?');
        $statement->execute([$id, MailRoutingRule::ORIGIN_MANUAL]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * @param array<string, ?int> $providers
     * @return list<?int> in the column order of LANE_COLUMNS
     */
    private function laneValues(array $providers): array
    {
        $values = [];
        foreach (array_keys(self::LANE_COLUMNS) as $lane) {
            $id = $providers[$lane] ?? null;
            $values[] = $id === null ? null : (int) $id;
        }

        return $values;
    }

    private function targetKey(MailRoutingTarget $target): string
    {
        return $target->family !== null
            ? 'family:' . $target->family->value
            : 'domain:' . $this->blindIndex((string) $target->domain);
    }

    private function blindIndex(string $domain): string
    {
        return $this->encryption->blindIndex($domain, self::BLIND_INDEX_PURPOSE);
    }

    /**
     * A row this code cannot read — an unknown family, a domain that no
     * longer decrypts — is left out rather than thrown: the send path reads
     * this table, and a damaged row must cost its own rule, not a message.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ?MailRoutingRule
    {
        try {
            if ((string) $row['target_kind'] === MailRoutingTarget::KIND_FAMILY) {
                $family = MailFamily::tryFrom((string) ($row['family'] ?? ''));
                if ($family === null) {
                    return null;
                }
                $target = MailRoutingTarget::family($family);
            } else {
                $target = MailRoutingTarget::domain(
                    $this->encryption->decrypt((string) $row['domain_encrypted'], self::CONTEXT)
                );
            }
        } catch (\Throwable) {
            return null;
        }

        $providers = [];
        foreach (self::LANE_COLUMNS as $lane => $column) {
            $providers[$lane] = $row[$column] === null ? null : (int) $row[$column];
        }

        // A date that does not read costs this rule, like an unreadable
        // domain, never the whole list.
        $updatedAt = DateInput::fromStorage((string) $row['updated_at']);
        if ($updatedAt === null) {
            return null;
        }

        return new MailRoutingRule(
            (int) $row['id'],
            $target,
            (string) $row['origin'],
            $providers,
            $updatedAt,
            $row['updated_by'] === null ? null : (int) $row['updated_by']
        );
    }

    /** MySQL/MariaDB 1062, SQLite 19 — the same test `MailboxProviderRepository` uses. */
    private static function isDuplicateKey(\PDOException $exception): bool
    {
        if (($exception->errorInfo[0] ?? '') !== '23000') {
            return false;
        }

        return in_array($exception->errorInfo[1] ?? null, [1062, 19, 7], true);
    }
}
