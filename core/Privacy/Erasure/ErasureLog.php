<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Erasure;

use Core\Privacy\ErasureOrigin;

/**
 * The list of what was erased (decision D7, `privacy_erasures`): internal
 * ids, the date, the origin — never a name nor an address.
 *
 * Written in the erasure's own transaction, so a rollback leaves no entry
 * for a person still there. Carried across a restore
 * (Core\Maintenance\Restore\RestoreStateSnapshot) and replayed by the
 * retention task: {@see stillPresent()} lists the erased records a restored
 * database brought back.
 *
 * A record is designated by its id AND its own `created_at`: an id that a
 * later import happened to reuse, on a database restored from before the
 * erasure, is somebody else's, and is never erased in their place. So an
 * entry is never written without that stamp — {@see record()} refuses a
 * record that is not there — and an entry without one matches nothing.
 */
class ErasureLog
{
    public const KIND_MEMBER = 'member';
    public const KIND_USER_ACCOUNT = 'user_account';

    /** Per kind: the erased records still there, and one record's creation stamp. Literal SQL only. */
    private const STILL_PRESENT = [
        self::KIND_MEMBER => 'SELECT DISTINCT t.id FROM privacy_erasures e
             JOIN members t ON t.id = e.subject_id
             WHERE e.subject_kind = ? AND t.created_at = e.subject_created_at
             ORDER BY t.id',
        self::KIND_USER_ACCOUNT => 'SELECT DISTINCT t.id FROM privacy_erasures e
             JOIN user_accounts t ON t.id = e.subject_id
             WHERE e.subject_kind = ? AND t.created_at = e.subject_created_at
             ORDER BY t.id',
    ];

    private const CREATED_AT = [
        self::KIND_MEMBER => 'SELECT created_at FROM members WHERE id = ?',
        self::KIND_USER_ACCOUNT => 'SELECT created_at FROM user_accounts WHERE id = ?',
    ];

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Notes the records about to be erased — call it before deleting them,
     * since it reads their `created_at`.
     *
     * @param list<int> $memberIds
     * @param list<int> $userAccountIds
     * @throws ErasureRefusedException when one of them no longer exists: an
     *         entry without its creation stamp would designate whoever gets
     *         the id next
     */
    public function record(array $memberIds, array $userAccountIds, ErasureOrigin $origin, \DateTimeImmutable $at): void
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ([self::KIND_MEMBER => $memberIds, self::KIND_USER_ACCOUNT => $userAccountIds] as $kind => $ids) {
            foreach ($ids as $id) {
                $createdAt = $this->createdAt($kind, $id) ?? throw ErasureRefusedException::subjectGone();
                $insert->execute([$kind, $id, $createdAt, $origin->value, $at->format('Y-m-d H:i:s')]);
            }
        }
    }

    /**
     * The erased records that exist again, with the same creation stamp —
     * what a restore brought back.
     *
     * @return array{member: list<int>, user_account: list<int>}
     */
    public function stillPresent(): array
    {
        $found = [self::KIND_MEMBER => [], self::KIND_USER_ACCOUNT => []];
        foreach (self::STILL_PRESENT as $kind => $sql) {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([$kind]);
            $found[$kind] = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
        }

        return $found;
    }

    /** Whether anything was erased at or after $since. */
    public function anySince(\DateTimeImmutable $since): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM privacy_erasures WHERE erased_at >= ? LIMIT 1');
        $statement->execute([$since->format('Y-m-d H:i:s')]);

        return $statement->fetchColumn() !== false;
    }

    public function count(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM privacy_erasures');

        return $statement !== false ? (int) $statement->fetchColumn() : 0;
    }

    private function createdAt(string $kind, int $id): ?string
    {
        $statement = $this->pdo->prepare(self::CREATED_AT[$kind]);
        $statement->execute([$id]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }
}
