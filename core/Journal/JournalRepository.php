<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Journal;

use Core\Database\LikePattern;

class JournalRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function insert(
        string $category,
        string $type,
        string $level,
        string $description,
        ?string $contextJson,
        ?int $userId,
        ?string $ipAddress = null
    ): void {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO event_log (logged_at, user_account_id, ip_address, category, event_type, level, description, '
                . 'context)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        try {
            $stmt->execute([$now, $userId, $ipAddress, $category, $type, $level, $description, $contextJson]);
        } catch (\PDOException $e) {
            // A session can outlive the account it points to — e.g. a
            // database wipe-and-reinstall (Core\Http\Controller\
            // SetupController::backupAndEmptyDatabase()) leaves old
            // browser sessions holding a user_account_id that no longer
            // exists once the schema is recreated. Journal logging must
            // never be the reason a page fatals — retry once without the
            // (evidently stale) user reference rather than losing the
            // event entirely.
            if ($e->getCode() !== '23000' || $userId === null) {
                throw $e;
            }
            $stmt->execute([$now, null, $ipAddress, $category, $type, $level, $description, $contextJson]);
        }
    }

    /**
     * One page of the journal, newest first.
     *
     * `$eventType` comes last so that the positional calls written before
     * it existed keep their meaning (issue #1450).
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(
        ?string $category = null,
        ?string $level = null,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $ip = null,
        ?int $userAccountId = null,
        int $limit = 50,
        int $offset = 0,
        ?string $eventType = null
    ): array {
        $where = [];
        $params = [];
        $this->buildFilters(
            $category,
            $level,
            $search,
            $dateFrom,
            $dateTo,
            $ip,
            $userAccountId,
            $eventType,
            $where,
            $params
        );

        // `id` breaks the tie: `logged_at` has one-second precision, and a
        // pass that writes several lines in the same second would otherwise
        // come back in whatever order the engine likes — differently from
        // one page to the next, so that a line could appear on two pages
        // and another on none (issue #1450).
        $sql = 'SELECT * FROM event_log'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY logged_at DESC, id DESC LIMIT ? OFFSET ?';
        $params[] = $limit;
        $params[] = $offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    public function count(
        ?string $category = null,
        ?string $level = null,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $ip = null,
        ?int $userAccountId = null,
        ?string $eventType = null
    ): int {
        $where = [];
        $params = [];
        $this->buildFilters(
            $category,
            $level,
            $search,
            $dateFrom,
            $dateTo,
            $ip,
            $userAccountId,
            $eventType,
            $where,
            $params
        );

        $sql = 'SELECT COUNT(*) FROM event_log'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * How many times one specific event happened since a moment.
     *
     * `search()`'s filters match a description with LIKE, which is the
     * wrong instrument for this: descriptions are French sentences written
     * for a reader and they change without anybody thinking of it as a
     * behaviour change. `event_type` is the stable identifier, and an
     * alert that counts occurrences has to key off the stable one.
     *
     * Read by `Core\Alert\Check\MailDeliveryCheck`.
     *
     * @param string $since 'Y-m-d H:i:s'
     */
    public function countEventsSince(string $category, string $eventType, string $since): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM event_log WHERE category = ? AND event_type = ? AND logged_at >= ?'
        );
        $stmt->execute([$category, $eventType, $since]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * How many times one specific event was journaled for one account
     * since a moment, optionally at one level — countEventsSince() for a
     * single account. Read by Core\Security\AccountSecurityAlertService
     * to bound the alerts one account receives about new notification
     * devices (issue #1531): the journal already holds every registration,
     * so it is the counter, and no table of its own is needed.
     *
     * @param string $since 'Y-m-d H:i:s'
     */
    public function countAccountEventsSince(
        string $category,
        string $eventType,
        int $userAccountId,
        string $since,
        ?string $level = null
    ): int {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM event_log WHERE category = ? AND event_type = ? AND user_account_id = ? '
                . 'AND logged_at >= ?' . ($level !== null ? ' AND level = ?' : '')
        );
        $stmt->execute(array_merge(
            [$category, $eventType, $userAccountId, $since],
            $level !== null ? [$level] : []
        ));

        return (int) $stmt->fetchColumn();
    }

    /**
     * Whether an event of this type was already journaled with exactly this
     * description — « this line was written already ». Lets a caller that
     * runs on every request (a settings declaration at boot) say a thing
     * once rather than once per request: the journal is the memory, and a
     * retention purge simply lets it be said again.
     *
     * Compared on the description, never searched for in the JSON context:
     * MySQL re-serialises a JSON column on the way out (spaces after `:` and
     * `,`), so no fragment of what was inserted can be relied on to be found
     * again, while MariaDB and SQLite keep the bytes. A plain text column
     * behaves the same on all three.
     */
    public function existsEventWithDescription(string $category, string $eventType, string $description): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM event_log WHERE category = ? AND event_type = ? AND description = ? LIMIT 1'
        );
        $stmt->execute([$category, $eventType, $description]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The most recent occurrence of one specific event, or null when the
     * journal holds none (never logged, or purged by the retention).
     * Keyed on `event_type`, the stable identifier, for the same reason as
     * countEventsSince().
     *
     * Read by `Core\ScoutYear\ScoutYearTransitionService` for the
     * « Dernière bascule » line of the Année scoute page.
     *
     * @return array<string, mixed>|null
     */
    public function findLatestEvent(string $category, string $eventType): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM event_log WHERE category = ? AND event_type = ? ORDER BY logged_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute([$category, $eventType]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * The client addresses these events were written for since a moment, each
     * once — for Core\Security\Firewall\FirewallOverview, which keeps none
     * of its own (#2108).
     *
     * @param list<string> $eventTypes
     * @param string $since 'Y-m-d H:i:s'
     * @return list<string>
     */
    public function findAddresses(string $category, array $eventTypes, string $since): array
    {
        if ($eventTypes === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($eventTypes), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT ip_address FROM event_log WHERE category = ? AND event_type IN (' . $placeholders . ')'
                . ' AND logged_at >= ? AND ip_address IS NOT NULL ORDER BY ip_address'
        );
        $stmt->execute([$category, ...$eventTypes, $since]);

        return array_map(strval(...), array_values($stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * One page of the entries of the given event types, oldest first, after
     * `$afterId` — for a one-time rewrite of what such entries said
     * (Core\Debug\RequestTimelinePathScrub,
     * Core\Journal\RgpdFailureTraceScrub). Keyset by id, so a caller
     * rewriting the page it was given never sees a row twice.
     *
     * @param list<string> $eventTypes
     * @return list<array{id: int, description: string, context: ?string}>
     */
    public function findEntriesOfTypesAfter(string $category, array $eventTypes, int $afterId, int $limit): array
    {
        if ($eventTypes === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($eventTypes), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT id, description, context FROM event_log WHERE category = ?'
                . ' AND event_type IN (' . $placeholders . ') AND id > ? ORDER BY id LIMIT ?'
        );
        $position = 1;
        foreach ([$category, ...$eventTypes] as $value) {
            $stmt->bindValue($position++, $value);
        }
        $stmt->bindValue($position++, $afterId, \PDO::PARAM_INT);
        $stmt->bindValue($position, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'description' => (string) $row['description'],
                'context' => $row['context'] === null ? null : (string) $row['context'],
            ];
        }

        return $rows;
    }

    /**
     * Replaces what one entry SAYS — its description and context — leaving
     * when, by whom and what kind of event it was untouched. Only for a
     * redaction of something an entry should never have held
     * (Core\Debug\RequestTimelinePathScrub,
     * Core\Journal\RgpdFailureTraceScrub); the journal is otherwise
     * written once.
     */
    public function redactEntry(int $id, string $description, ?string $contextJson): void
    {
        $this->pdo->prepare('UPDATE event_log SET description = ?, context = ? WHERE id = ?')
            ->execute([$description, $contextJson, $id]);
    }

    public function deleteOlderThan(int $days): int
    {
        $cutoff = (new \DateTimeImmutable("-{$days} days"))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('DELETE FROM event_log WHERE logged_at < ?');
        $stmt->execute([$cutoff]);
        return $stmt->rowCount();
    }

    /**
     * @return array<int, string>
     */
    public function getDistinctCategories(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT category FROM event_log ORDER BY category');
        return $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [];
    }

    /**
     * Every event key the journal holds, for the page's « Type » filter —
     * the same shape as getDistinctCategories(). `event_type` is the stable
     * identifier of what happened (see countEventsSince()), so it is what
     * isolates one kind of failure from everything else the site did.
     *
     * @return array<int, string>
     */
    public function getDistinctEventTypes(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT event_type FROM event_log ORDER BY event_type');
        return $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [];
    }

    /**
     * @param array<int, string> $where
     * @param array<int, mixed> $params
     */
    private function buildFilters(
        ?string $category,
        ?string $level,
        ?string $search,
        ?string $dateFrom,
        ?string $dateTo,
        ?string $ip,
        ?int $userAccountId,
        ?string $eventType,
        array &$where,
        array &$params
    ): void {
        if ($category !== null && $category !== '') {
            $where[] = 'category = ?';
            $params[] = $category;
        }
        // A trailing star asks for a family of types: « waf_* » is every key
        // that starts with « waf_ », the underscore taken literally.
        if ($eventType !== null && str_ends_with($eventType, '*')) {
            $where[] = 'event_type LIKE ?' . LikePattern::ESCAPE;
            $params[] = LikePattern::escape(substr($eventType, 0, -1)) . '%';
        } elseif ($eventType !== null && $eventType !== '') {
            $where[] = 'event_type = ?';
            $params[] = $eventType;
        }
        if ($level !== null && $level !== '') {
            $where[] = 'level = ?';
            $params[] = $level;
        }
        if ($search !== null && $search !== '') {
            $where[] = 'description LIKE ?' . LikePattern::ESCAPE;
            $params[] = LikePattern::contains($search);
        }
        if ($dateFrom !== null && $dateFrom !== '') {
            $where[] = 'logged_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== null && $dateTo !== '') {
            $where[] = 'logged_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }
        if ($ip !== null && $ip !== '') {
            $where[] = 'ip_address LIKE ?' . LikePattern::ESCAPE;
            $params[] = LikePattern::contains($ip);
        }
        if ($userAccountId !== null) {
            $where[] = 'user_account_id = ?';
            $params[] = $userAccountId;
        }
    }
}
