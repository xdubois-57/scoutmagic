<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Retention;

use Core\Config\SettingException;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;

/**
 * How long a former member and an unused account are kept (decisions D1,
 * D2, docs/privacy/inventory.md), and who is past it.
 *
 * - **A former member**: a persistent record (not merged into another)
 *   whose last scout year — of its own rows or of a record merged into it —
 *   ended more than {@see years()} ago. A record merged into it follows it
 *   (Core\Privacy\PrivacySubjectResolver::forMember()). A record with no
 *   scout year at all has no departure to count from, and is never
 *   selected.
 * - **An account**: kept while a member record not erased carries its
 *   address (`member_years.email_blind_index`, `member_emails.
 *   email_blind_index` — the same `email` blind index as the account's),
 *   or while it is superadmin; otherwise erased {@see years()} after its
 *   last sign-in, or its creation when it never signed in.
 *
 * Reads core tables only, one query per kind of subject.
 */
class FormerMemberRetention
{
    public const SETTING_KEY = 'privacy_former_member_retention_years';

    /**
     * The duration the superadmin confirmed on the preview page; until it
     * holds a value the purge erases nobody (« Aperçu avant la première
     * exécution »). Internal: written by the confirmation, never by hand.
     */
    public const CONFIRMED_SETTING_KEY = 'privacy_retention_confirmed_years';

    public const DEFAULT_YEARS = 5;

    /**
     * Where the purge stopped last, « member id:account id:replayed member
     * id:replayed account id » (internal, never by hand): the next pass
     * starts after it and wraps round, so subjects refused on every pass
     * cannot keep the ones after them waiting for ever.
     */
    public const CURSOR_SETTING_KEY = 'privacy_retention_cursor';

    /** The largest `INT UNSIGNED` id: « no upper bound ». */
    private const MAX_ID = 4294967295;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly SettingService $settings
    ) {
    }

    /**
     * Above this, a duration reads as this many years: a cutoff further back
     * selects nobody anyway, and PHP's date arithmetic on an absurd number
     * of years wraps round into a date in the future — which would select
     * everybody.
     */
    public const MAX_YEARS = 200;

    /**
     * The duration in whole years, never below one, read the way every
     * declared retention reads its setting ({@see RetentionRule::amount()}):
     * a strictly positive integer, the default otherwise. An absent setting
     * is the default, silently; a value that is not a whole number of at
     * least one year is the default too, and $journal says so — the same
     * rule as Finances' purge (#1442). Never zero: a cutoff of today would
     * erase every former member at once.
     */
    public function years(?JournalService $journal = null): int
    {
        $configured = $this->settings->get(self::SETTING_KEY);
        if ($configured === null) {
            return self::DEFAULT_YEARS;
        }
        $value = trim(is_scalar($configured) ? (string) $configured : '');
        $years = self::rule()->amount($value) ?? self::DEFAULT_YEARS;
        if ($years !== self::DEFAULT_YEARS || preg_match('/^0*' . self::DEFAULT_YEARS . '$/', $value) === 1) {
            return min($years, self::MAX_YEARS);
        }
        $journal?->log(
            'core',
            'privacy_retention_setting_invalid',
            'warning',
            'Effacement des anciens membres : la durée de conservation réglée n\'est pas un nombre entier '
                . 'd\'années supérieur ou égal à 1. L\'effacement applique ' . self::DEFAULT_YEARS . ' ans. '
                . 'Corrigez le réglage « Conservation des anciens membres (années) » dans Paramètres.',
            ['fallback_years' => self::DEFAULT_YEARS]
        );

        return self::DEFAULT_YEARS;
    }

    /** The rule the core declares for former members (CoreProcessingDeclarations), for its reading of the setting. */
    private static function rule(): RetentionRule
    {
        return RetentionRule::fromSetting(
            self::SETTING_KEY,
            self::DEFAULT_YEARS,
            RetentionUnit::Years,
            RetentionRule::DURATION_PLACEHOLDER
        );
    }

    /** The duration confirmed on the preview page, or null when nobody confirmed one yet. */
    public function confirmedYears(): ?int
    {
        $value = $this->settings->get(self::CONFIRMED_SETTING_KEY);
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^[1-9]\d*$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * Whether the purge may erase with the duration in force: a superadmin
     * confirmed it, or confirmed a shorter one — a longer duration erases
     * fewer people than what was seen. A duration shortened since is a new
     * first pass, and waits for a new confirmation.
     */
    public function isConfirmedFor(int $years): bool
    {
        $confirmed = $this->confirmedYears();

        return $confirmed !== null && $years >= $confirmed;
    }

    public function cutoff(\DateTimeImmutable $now, int $years): string
    {
        $years = max(1, min($years, self::MAX_YEARS));

        return $now->modify("-{$years} years")->format('Y-m-d');
    }

    /**
     * Persistent member records whose last scout year ended before $cutoff,
     * by id, within ($afterId, $upToId].
     *
     * @return list<int>
     */
    public function formerMembers(string $cutoff, int $limit, int $afterId = 0, int $upToId = self::MAX_ID): array
    {
        $statement = $this->pdo->prepare(
            'SELECT m.id
             FROM members m
             WHERE m.merged_into_member_id IS NULL
               AND EXISTS (
                   SELECT 1 FROM member_years my JOIN members x ON x.id = my.member_id
                   WHERE x.id = m.id OR x.merged_into_member_id = m.id
               )
               AND NOT EXISTS (
                   SELECT 1 FROM member_years my
                   JOIN members x ON x.id = my.member_id
                   JOIN scout_years sy ON sy.id = my.scout_year_id
                   WHERE (x.id = m.id OR x.merged_into_member_id = m.id) AND sy.end_date >= ?
               )
               AND m.id > ? AND m.id <= ?
             ORDER BY m.id
             LIMIT ' . max(1, $limit)
        );
        $statement->execute([$cutoff, $afterId, $upToId]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Accounts no member record carries any more, not superadmin, and not
     * used since $cutoff. Read after the members of the pass are erased:
     * an account their record kept becomes eligible in the same pass.
     *
     * By id, within ($afterId, $upToId].
     *
     * @return list<int>
     */
    public function unusedAccounts(string $cutoff, int $limit, int $afterId = 0, int $upToId = self::MAX_ID): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ua.id
             FROM user_accounts ua
             WHERE ua.is_super_admin = 0
               AND COALESCE(ua.last_login_at, ua.created_at) < ?
               AND NOT EXISTS (SELECT 1 FROM member_years my WHERE my.email_blind_index = ua.email_blind_index)
               AND NOT EXISTS (SELECT 1 FROM member_emails me WHERE me.email_blind_index = ua.email_blind_index)
               AND ua.id > ? AND ua.id <= ?
             ORDER BY ua.id
             LIMIT ' . max(1, $limit)
        );
        $statement->execute([$cutoff . ' 00:00:00', $afterId, $upToId]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Whether $memberId is still a former member past $cutoff — asked again
     * inside its erasure's transaction, where a new scout year imported
     * meanwhile waits for the commit (Core\Privacy\PrivacyOrchestrator::erase()).
     */
    public function isFormerMember(int $memberId, string $cutoff): bool
    {
        return $this->formerMembers($cutoff, 1, $memberId - 1, $memberId) === [$memberId];
    }

    /** The same for an account: not signed in since, not made superadmin, not carried by a record. */
    public function isUnusedAccount(int $accountId, string $cutoff): bool
    {
        return $this->unusedAccounts($cutoff, 1, $accountId - 1, $accountId) === [$accountId];
    }

    /**
     * Up to $limit of $ids' kind, starting after $afterId and wrapping round
     * to the start: a pass resumes where the last one stopped.
     *
     * @param \Closure(int, int, int): list<int> $select limit, after, up to
     * @return list<int>
     */
    public static function fromCursor(\Closure $select, int $limit, int $afterId): array
    {
        $ids = $select($limit, $afterId, self::MAX_ID);
        if (count($ids) < $limit && $afterId > 0) {
            array_push($ids, ...$select($limit - count($ids), 0, $afterId));
        }

        return $ids;
    }

    /**
     * Where the last pass stopped: the member and account ids of the
     * duration's loops, then those of the erasure list's replay. A value
     * of the earlier « member:account » form starts the replay from the
     * beginning.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    public function cursor(): array
    {
        $value = $this->settings->get(self::CURSOR_SETTING_KEY);
        $value = is_scalar($value) ? (string) $value : '';
        if (preg_match('/^(\d+):(\d+)(?::(\d+):(\d+))?$/', $value, $m) !== 1) {
            return [0, 0, 0, 0];
        }

        return [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0), (int) ($m[4] ?? 0)];
    }

    public function saveCursor(int $memberId, int $accountId, int $replayMemberId, int $replayAccountId): void
    {
        try {
            $this->settings->setInternal(
                self::CURSOR_SETTING_KEY,
                $memberId . ':' . $accountId . ':' . $replayMemberId . ':' . $replayAccountId
            );
        } catch (SettingException) {
            // Not registered yet (a cron before the first page): the next
            // pass starts from the beginning, as before this cursor existed.
        }
    }

    /** @return array{members: int, accounts: int} how many are past the duration right now */
    public function counts(string $cutoff): array
    {
        return [
            'members' => count($this->formerMembers($cutoff, PHP_INT_MAX)),
            'accounts' => $this->countUnusedAccounts($cutoff),
        ];
    }

    /**
     * Accounts eligible once the former members are gone: those the
     * members' records alone keep are counted too, since the same pass
     * erases them after the members. A record is kept by the same rule as
     * {@see formerMembers()}: its persistent record's years and those of
     * every record merged into it.
     */
    private function countUnusedAccounts(string $cutoff): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM user_accounts ua
             WHERE ua.is_super_admin = 0
               AND COALESCE(ua.last_login_at, ua.created_at) < ?
               AND NOT EXISTS (
                   SELECT 1 FROM member_years my
                   JOIN members x ON x.id = my.member_id
                   WHERE my.email_blind_index = ua.email_blind_index
                     AND EXISTS (
                         SELECT 1 FROM member_years ky
                         JOIN members kx ON kx.id = ky.member_id
                         JOIN scout_years sy ON sy.id = ky.scout_year_id
                         WHERE (kx.id = COALESCE(x.merged_into_member_id, x.id)
                                OR kx.merged_into_member_id = COALESCE(x.merged_into_member_id, x.id))
                           AND sy.end_date >= ?
                     )
               )
               AND NOT EXISTS (
                   SELECT 1 FROM member_emails me
                   JOIN members x ON x.id = me.member_id
                   WHERE me.email_blind_index = ua.email_blind_index
                     AND (
                         EXISTS (
                             SELECT 1 FROM member_years ky
                             JOIN members kx ON kx.id = ky.member_id
                             JOIN scout_years sy ON sy.id = ky.scout_year_id
                             WHERE (kx.id = COALESCE(x.merged_into_member_id, x.id)
                                    OR kx.merged_into_member_id = COALESCE(x.merged_into_member_id, x.id))
                               AND sy.end_date >= ?
                         )
                         OR NOT EXISTS (
                             SELECT 1 FROM member_years ky
                             JOIN members kx ON kx.id = ky.member_id
                             WHERE kx.id = COALESCE(x.merged_into_member_id, x.id)
                                OR kx.merged_into_member_id = COALESCE(x.merged_into_member_id, x.id)
                         )
                     )
               )'
        );
        $statement->execute([$cutoff . ' 00:00:00', $cutoff, $cutoff]);

        return (int) $statement->fetchColumn();
    }
}
