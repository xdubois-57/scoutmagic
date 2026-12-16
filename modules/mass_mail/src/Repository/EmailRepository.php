<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Repository;

use Core\Database\LikePattern;

/**
 * mass_mail_emails — subject/body hold no personal data (module spec:
 * admin-authored content, not imported data) so this repository never
 * touches EncryptionService, unlike Repository\DeliveryRepository.
 *
 * An email's scout year(s) live in the mass_mail_email_scout_years
 * junction table (module addendum: an email may target several years at
 * once) — handled here directly, same precedent as Repository\
 * MailingListRepository folding its own function/section junction tables
 * into itself rather than a separate repository class.
 */
class EmailRepository
{
    private const PER_PAGE = 50;

    public function __construct(private \PDO $pdo)
    {
    }

    public function findById(int $id): ?Email
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mass_mail_emails WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * The email, read under a lock on its row (issue #1684): a second
     * caller asking for the same lock waits until the first transaction
     * ends, and then reads what it left. The one place a « Renvoyer » and
     * the flip from 'sending' to 'sent' meet — both take it first, so one
     * decides entirely before the other reads, instead of each acting on a
     * state the other is changing.
     *
     * Only meaningful inside a transaction ({@see atomically()}); outside
     * one the lock is released as soon as the statement ends. SQLite, which
     * the other tests run on, has no such clause: it reads the row and
     * serialises writers on its own.
     */
    public function findByIdForUpdate(int $id): ?Email
    {
        $lock = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare('SELECT * FROM mass_mail_emails WHERE id = ?' . $lock);
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @param int[] $scoutYearIds At least one.
     */
    public function create(
        string $subject,
        string $bodyHtml,
        int $sectionId,
        string $listType,
        ?int $listId,
        ?int $listSectionId,
        array $scoutYearIds,
        ?int $createdBy,
        ?int $audienceId = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO mass_mail_emails
                (subject, body_html, section_id, list_type, list_id, list_section_id, audience_id, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$subject, $bodyHtml, $sectionId, $listType, $listId, $listSectionId, $audienceId,
            Email::STATUS_DRAFT, $createdBy]);
        $id = (int) $this->pdo->lastInsertId();

        $this->replaceScoutYears($id, $scoutYearIds);

        return $id;
    }

    /**
     * @param int[] $scoutYearIds At least one.
     */
    public function update(
        int $id,
        string $subject,
        string $bodyHtml,
        int $sectionId,
        string $listType,
        ?int $listId,
        ?int $listSectionId,
        array $scoutYearIds,
        ?int $audienceId = null
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE mass_mail_emails
             SET subject = ?, body_html = ?, section_id = ?, list_type = ?, list_id = ?, list_section_id = ?, '
                . 'audience_id = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $stmt->execute([$subject, $bodyHtml, $sectionId, $listType, $listId, $listSectionId, $audienceId, $id]);

        $this->replaceScoutYears($id, $scoutYearIds);
    }

    /**
     * Runs $work in one transaction on the connection every repository of
     * this module shares — the start of a sending (issue #755): the claim
     * and the recipients frozen with it are seen together or not at all.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $work();
        }

        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Moves an email from one status to another only if it is still in the
     * first — the compare-and-set that lets a deletion and a start race
     * without both winning (issue #755). False when somebody else changed
     * or deleted it first.
     */
    public function transitionStatus(int $id, string $from, string $to): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE mass_mail_emails SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = ?'
        );
        $stmt->execute([$to, $id, $from]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Deletes an email whose real sending has not started — draft or test —
     * and everything that is only its own: its scout years, its frozen
     * recipients, its attachment links (issue #755).
     *
     * Conditional on the status in the DELETE itself: if a start moved it
     * to `sending` first, nothing is deleted and this answers false. The
     * dependents are deleted explicitly as well as by the schema's cascades,
     * so an engine without them is left with nothing dangling either.
     * Shared things — a mailing list, a mail-merge audience — are only
     * referenced and stay, under their own retention.
     */
    public function deleteIfNotStarted(int $id): bool
    {
        $this->pdo->beginTransaction();
        try {
            // An imported email is never deleted from here, whatever its
            // status (D11) — the service refuses first, and this refuses
            // again for any other caller.
            $stmt = $this->pdo->prepare(
                'DELETE FROM mass_mail_emails WHERE id = ? AND status IN (?, ?) AND imported_at IS NULL'
            );
            $stmt->execute([$id, Email::STATUS_DRAFT, Email::STATUS_TEST]);
            if ($stmt->rowCount() !== 1) {
                $this->pdo->rollBack();

                return false;
            }
            $this->pdo->prepare('DELETE FROM mass_mail_email_scout_years WHERE email_id = ?')->execute([$id]);
            // Nothing is frozen before 'sending', so these find nothing —
            // deleted all the same, for an engine without the cascades.
            $this->pdo->prepare(
                'DELETE FROM mass_mail_delivery_targets
                 WHERE delivery_id IN (SELECT id FROM mass_mail_deliveries WHERE email_id = ?)'
            )->execute([$id]);
            $this->pdo->prepare('DELETE FROM mass_mail_deliveries WHERE email_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM mass_mail_targets WHERE email_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM mass_mail_notified_accounts WHERE email_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM mass_mail_attachments WHERE email_id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return true;
    }

    public function updateStatus(int $id, string $status, bool $setSentAt = false): void
    {
        if ($setSentAt) {
            $stmt = $this->pdo->prepare(
                'UPDATE mass_mail_emails SET status = ?, sent_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP '
                    . 'WHERE id = ?'
            );
        } else {
            $stmt = $this->pdo->prepare('UPDATE mass_mail_emails SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE '
                . 'id = ?');
        }
        $stmt->execute([$status, $id]);
    }

    /**
     * Every email shown « Envoi en cours » that still has messages waiting,
     * with how many — what Service\MassMailAttentionProvider reports when
     * no `send_batch` is alive to send them (issue #1443). One aggregate
     * query, oldest email first.
     *
     * @return list<array{id: int, subject: string, pending: int}>
     */
    public function findSendingWithPendingMessages(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT e.id, e.subject, COUNT(d.id) AS pending
             FROM mass_mail_emails e
             JOIN mass_mail_deliveries d ON d.email_id = e.id AND d.status = 'pending'
             WHERE e.status = ?
             GROUP BY e.id, e.subject
             ORDER BY e.id ASC"
        );
        $stmt->execute([Email::STATUS_SENDING]);

        return array_map(
            static fn(array $row): array => [
                'id' => (int) $row['id'],
                'subject' => (string) $row['subject'],
                'pending' => (int) $row['pending'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * @return int[]
     */
    public function getScoutYearIds(int $emailId): array
    {
        $stmt = $this->pdo->prepare('SELECT scout_year_id FROM mass_mail_email_scout_years WHERE email_id = ? ORDER '
            . 'BY scout_year_id ASC');
        $stmt->execute([$emailId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param int[] $scoutYearIds
     */
    private function replaceScoutYears(int $emailId, array $scoutYearIds): void
    {
        $this->pdo->prepare('DELETE FROM mass_mail_email_scout_years WHERE email_id = ?')->execute([$emailId]);

        $stmt = $this->pdo->prepare('INSERT INTO mass_mail_email_scout_years (email_id, scout_year_id) VALUES (?, ?)');
        foreach (array_unique($scoutYearIds) as $scoutYearId) {
            $stmt->execute([$emailId, $scoutYearId]);
        }
    }

    /**
     * Server-side paginated, filtered list for the "Envoi de mails" page —
     * module spec: 50/page, most recent first, free-text search across
     * subject/sender-section-name/list-name (both custom-list names and
     * the fixed default-list labels, matched in PHP since they're not a
     * real column — see the $matchedDefaultListTypes param).
     *
     * @param string[] $matchedDefaultListTypes default list types whose label matches $search
     * @param int[]|null $visibleSectionIds null = every section (a chef d'unité and above)
     * @return array{emails: Email[], total: int}
     */
    public function findFiltered(
        string $search,
        ?string $status,
        ?int $sectionId,
        array $matchedDefaultListTypes,
        int $page,
        // The sections this session may see mailings of, or null for
        // "every one of them" (a chef d'unité and above). An empty array
        // is not the same thing as null: it means "no section at all",
        // and only this account's own mailings that already left then show
        // (issue #1262: a draft of a section it no longer animates is not
        // its own any more).
        ?array $visibleSectionIds = null,
        ?int $ownAccountId = null
    ): array {
        $where = [];
        $params = [];

        // The subject of another section's mailing is that section's
        // business — the same boundary the detail page applies. Without it
        // the list named every draft of the whole unit to any animateur.
        if ($visibleSectionIds !== null) {
            $scope = [];
            if ($visibleSectionIds !== []) {
                $scope[] = 'e.section_id IN (' . implode(',', array_fill(0, count($visibleSectionIds), '?')) . ')';
                array_push($params, ...array_map('intval', $visibleSectionIds));
            }
            if ($ownAccountId !== null) {
                // The history of what this account sent stays readable
                // after it leaves the section; a draft does not (issue #1262,
                // Controller\MassMailController::findReadableEmail()).
                $scope[] = '(e.created_by = ? AND e.status IN (?, ?))';
                $params[] = $ownAccountId;
                $params[] = Email::STATUS_SENDING;
                $params[] = Email::STATUS_SENT;
            }
            // Nothing visible and no account: a WHERE that matches nothing,
            // never a missing clause.
            $where[] = $scope === [] ? '1 = 0' : '(' . implode(' OR ', $scope) . ')';
        }

        if ($search !== '') {
            $like = LikePattern::contains($search);
            // original_audience_name: an imported email's list is only a
            // name, and that name is what a chief remembers it by.
            $searchConditions = [
                'e.subject LIKE ?' . LikePattern::ESCAPE,
                'sender.name LIKE ?' . LikePattern::ESCAPE,
                'list_sec.name LIKE ?' . LikePattern::ESCAPE,
                'ml.name LIKE ?' . LikePattern::ESCAPE,
                'e.original_audience_name LIKE ?' . LikePattern::ESCAPE,
            ];
            array_push($params, $like, $like, $like, $like, $like);
            foreach ($matchedDefaultListTypes as $listType) {
                $searchConditions[] = 'e.list_type = ?';
                $params[] = $listType;
            }
            $where[] = '(' . implode(' OR ', $searchConditions) . ')';
        }
        if ($status !== null) {
            $where[] = 'e.status = ?';
            $params[] = $status;
        }
        if ($sectionId !== null) {
            $where[] = 'e.section_id = ?';
            $params[] = $sectionId;
        }

        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM mass_mail_emails e
             JOIN sections sender ON sender.id = e.section_id
             LEFT JOIN sections list_sec ON list_sec.id = e.list_section_id
             LEFT JOIN mass_mail_lists ml ON ml.id = e.list_id
             {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $page = max(1, $page);
        $offset = (max(1, $page) - 1) * self::PER_PAGE;

        $stmt = $this->pdo->prepare(
            "SELECT e.* FROM mass_mail_emails e
             JOIN sections sender ON sender.id = e.section_id
             LEFT JOIN sections list_sec ON list_sec.id = e.list_section_id
             LEFT JOIN mass_mail_lists ml ON ml.id = e.list_id
             {$whereSql}
             ORDER BY e.created_at DESC, e.id DESC
             LIMIT " . self::PER_PAGE . " OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Scout years batch-fetched separately (one IN() query) rather than
        // joined/aggregated in SQL, which differs too much between MySQL
        // (GROUP_CONCAT) and the SQLite test database to keep portable.
        $emailIds = array_map(fn(array $row) => (int) $row['id'], $rows);
        $scoutYearsByEmailId = $this->getScoutYearIdsForEmails($emailIds);

        return [
            'emails' => array_map(
                fn(array $row) => $this->hydrate($row, $scoutYearsByEmailId[(int) $row['id']] ?? []),
                $rows
            ),
            'total' => $total,
        ];
    }

    public static function perPage(): int
    {
        return self::PER_PAGE;
    }

    /**
     * @param int[] $emailIds
     * @return array<int, int[]>
     */
    private function getScoutYearIdsForEmails(array $emailIds): array
    {
        if ($emailIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($emailIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT email_id, scout_year_id FROM mass_mail_email_scout_years WHERE email_id IN ({$placeholders}) "
                . "ORDER BY scout_year_id ASC"
        );
        $stmt->execute($emailIds);

        $map = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['email_id']][] = (int) $row['scout_year_id'];
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param int[]|null $scoutYearIds Pre-fetched (e.g. by findFiltered()'s batch query) — fetched fresh when omitted.
     */
    private function hydrate(array $row, ?array $scoutYearIds = null): Email
    {
        return new Email(
            id: (int) $row['id'],
            subject: (string) $row['subject'],
            bodyHtml: (string) $row['body_html'],
            sectionId: (int) $row['section_id'],
            listType: (string) $row['list_type'],
            listId: $row['list_id'] !== null ? (int) $row['list_id'] : null,
            listSectionId: $row['list_section_id'] !== null ? (int) $row['list_section_id'] : null,
            audienceId: $row['audience_id'] !== null ? (int) $row['audience_id'] : null,
            scoutYearIds: $scoutYearIds ?? $this->getScoutYearIds((int) $row['id']),
            status: (string) $row['status'],
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
            sentAt: $row['sent_at'] !== null ? (string) $row['sent_at'] : null,
            createdBy: $row['created_by'] !== null ? (int) $row['created_by'] : null,
            importedAt: isset($row['imported_at']) ? (string) $row['imported_at'] : null,
            originalAudienceName: isset($row['original_audience_name']) ? (string) $row['original_audience_name'] : null
        );
    }
}
