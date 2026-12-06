<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Policy;

use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `privacy_policy_acknowledgements` (chantier RGPD #1672, IT-06): one row
 * per sign-in, saying which version of the privacy policy the person took
 * note of. Read back only for the « Protection des données » card of a
 * member's page, by address — never as a list of who is « late », which
 * the roadmap rules out.
 *
 * The address is stored encrypted with the core's `email` blind index,
 * the one `user_accounts`, `member_years` and `member_emails` share, so a
 * member's addresses find their rows without decrypting anything.
 */
class PolicyAcknowledgementRepository
{
    public const EMAIL_CONTEXT = 'privacy_policy_acknowledgements.email';

    private const EMAIL_PURPOSE = 'email';

    /** How many ids one purge statement deletes. */
    private const PURGE_BATCH = 500;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    public function record(
        ?int $userAccountId,
        string $email,
        string $policyVersion,
        \DateTimeImmutable $acknowledgedAt
    ): void {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        $this->pdo->prepare(
            'INSERT INTO privacy_policy_acknowledgements
                (user_account_id, email_encrypted, email_blind_index, policy_version, acknowledged_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $userAccountId,
            $this->encryption->encrypt($normalized, self::EMAIL_CONTEXT),
            $this->encryption->blindIndex($normalized, self::EMAIL_PURPOSE),
            $policyVersion,
            $acknowledgedAt->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * The latest acknowledgement of each of these addresses, keyed by the
     * address as given; an address with none is absent.
     *
     * @param list<string> $emails
     * @return array<string, array{version: string, acknowledged_at: \DateTimeImmutable}>
     */
    public function latestForAddresses(array $emails): array
    {
        $byIndex = [];
        foreach ($emails as $email) {
            $normalized = EncryptionService::normalizeEmailForIndex($email);
            if ($normalized !== '') {
                $byIndex[$this->encryption->blindIndex($normalized, self::EMAIL_PURPOSE)][] = $email;
            }
        }
        if ($byIndex === []) {
            return [];
        }

        $indexes = array_keys($byIndex);
        $statement = $this->pdo->prepare(
            'SELECT email_blind_index, policy_version, acknowledged_at FROM privacy_policy_acknowledgements
             WHERE email_blind_index IN (' . implode(',', array_fill(0, count($indexes), '?')) . ')
             ORDER BY acknowledged_at DESC, id DESC'
        );
        $statement->execute($indexes);

        $latest = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            foreach ($byIndex[(string) $row['email_blind_index']] ?? [] as $email) {
                $latest[$email] ??= [
                    'version' => (string) $row['policy_version'],
                    'acknowledged_at' => DateInput::requireFromStorage(
                        (string) $row['acknowledged_at'],
                        'acknowledged_at'
                    ),
                ];
            }
        }

        return $latest;
    }

    /**
     * The retention the roadmap set (IT-06, « Décidé »): every row older
     * than $before goes, except the latest row of an address that a member
     * of the current scout year is attached to — by the address of one of
     * their years, or by a confirmed address added to their record (status
     * `valid`, the addresses the member's page reads too).
     *
     * **The current year is $currentYearId**, the public year the caller
     * resolved (Core\ScoutYear\ScoutYearResolver::getCurrentPublicYear()),
     * never `scout_years.is_current`: ScoutYearService::ensureYear() writes
     * 1 there on every row and nothing clears it, so it would keep every
     * former member's address exempt for ever.
     *
     * Selected first, then deleted by id: one statement that deleted from
     * this table while reading it to find each address's latest row is
     * what MySQL refuses (error 1093). The two reasons are selected apart,
     * because only one of them can change meanwhile:
     *
     * - a row that has a newer row for its address stays superseded — rows
     *   are only ever added — so it is deleted by id alone;
     * - an address's latest row that no current member was attached to may
     *   become attached between the select and the delete (a member
     *   confirms that address), so its delete re-checks the attachment in
     *   the same statement, which reads only the member tables.
     *
     * @return int rows deleted
     */
    public function purgeOlderThan(\DateTimeImmutable $before, int $currentYearId): int
    {
        ['superseded' => $superseded, 'unattached' => $unattached] = $this->purgeCandidates($before, $currentYearId);

        $deleted = 0;
        foreach (array_chunk($superseded, self::PURGE_BATCH) as $chunk) {
            $delete = $this->pdo->prepare(
                'DELETE FROM privacy_policy_acknowledgements WHERE id IN (' . self::placeholders($chunk) . ')'
            );
            $delete->execute($chunk);
            $deleted += $delete->rowCount();
        }
        foreach (array_chunk($unattached, self::PURGE_BATCH) as $chunk) {
            $delete = $this->pdo->prepare(
                'DELETE FROM privacy_policy_acknowledgements
                 WHERE id IN (' . self::placeholders($chunk) . ')
                   AND NOT ' . self::attachedToACurrentMember('privacy_policy_acknowledgements')
            );
            $delete->execute([...$chunk, $currentYearId, $currentYearId, 'valid']);
            $deleted += $delete->rowCount();
        }

        return $deleted;
    }

    /**
     * The rows {@see purgeOlderThan()} would delete, by reason. Its own
     * step so a test can attach an address between this select and the
     * deletes, as a concurrent request would.
     *
     * @return array{superseded: list<int>, unattached: list<int>}
     */
    protected function purgeCandidates(\DateTimeImmutable $before, int $currentYearId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.id,
                    EXISTS (SELECT 1 FROM privacy_policy_acknowledgements b
                            WHERE b.email_blind_index = a.email_blind_index
                              AND (b.acknowledged_at > a.acknowledged_at
                                   OR (b.acknowledged_at = a.acknowledged_at AND b.id > a.id))) AS superseded
             FROM privacy_policy_acknowledgements a
             WHERE a.acknowledged_at < ?
               AND (
                   EXISTS (SELECT 1 FROM privacy_policy_acknowledgements b
                           WHERE b.email_blind_index = a.email_blind_index
                             AND (b.acknowledged_at > a.acknowledged_at
                                  OR (b.acknowledged_at = a.acknowledged_at AND b.id > a.id)))
                   OR NOT ' . self::attachedToACurrentMember('a') . '
               )'
        );
        $statement->execute([$before->format('Y-m-d H:i:s'), $currentYearId, $currentYearId, 'valid']);

        $candidates = ['superseded' => [], 'unattached' => []];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $candidates[(int) $row['superseded'] === 1 ? 'superseded' : 'unattached'][] = (int) $row['id'];
        }

        return $candidates;
    }

    /**
     * Whether a member of the current year (first parameter, twice) is
     * attached to the address of the row $alias names: by the address of
     * their year, or by a confirmed address of their record (third
     * parameter, the status). Reads no row of this table, so a DELETE on it
     * may use it.
     */
    private static function attachedToACurrentMember(string $alias): string
    {
        return '(EXISTS (SELECT 1 FROM member_years my
                         WHERE my.scout_year_id = ?
                           AND my.email_blind_index = ' . $alias . '.email_blind_index)
                 OR EXISTS (SELECT 1 FROM member_emails me
                            JOIN member_years my2 ON my2.member_id = me.member_id AND my2.scout_year_id = ?
                            WHERE me.email_blind_index = ' . $alias . '.email_blind_index
                              AND me.status = ?))';
    }

    /** @param list<int> $ids */
    private static function placeholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }
}
