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
     * Selected first, then deleted by id: one statement that deleted from
     * this table while reading it to find each address's latest row is
     * what MySQL refuses (error 1093).
     *
     * @return int rows deleted
     */
    public function purgeOlderThan(\DateTimeImmutable $before): int
    {
        $statement = $this->pdo->prepare(
            'SELECT a.id FROM privacy_policy_acknowledgements a
             WHERE a.acknowledged_at < ?
               AND (
                   EXISTS (SELECT 1 FROM privacy_policy_acknowledgements b
                           WHERE b.email_blind_index = a.email_blind_index
                             AND (b.acknowledged_at > a.acknowledged_at
                                  OR (b.acknowledged_at = a.acknowledged_at AND b.id > a.id)))
                   OR NOT (
                       EXISTS (SELECT 1 FROM member_years my
                               JOIN scout_years sy ON sy.id = my.scout_year_id AND sy.is_current = 1
                               WHERE my.email_blind_index = a.email_blind_index)
                       OR EXISTS (SELECT 1 FROM member_emails me
                                  JOIN member_years my2 ON my2.member_id = me.member_id
                                  JOIN scout_years sy2 ON sy2.id = my2.scout_year_id AND sy2.is_current = 1
                                  WHERE me.email_blind_index = a.email_blind_index
                                    AND me.status = ?)
                   )
               )'
        );
        $statement->execute([$before->format('Y-m-d H:i:s'), 'valid']);
        $ids = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));

        $deleted = 0;
        foreach (array_chunk($ids, self::PURGE_BATCH) as $chunk) {
            $delete = $this->pdo->prepare(
                'DELETE FROM privacy_policy_acknowledgements WHERE id IN ('
                    . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $delete->execute($chunk);
            $deleted += $delete->rowCount();
        }

        return $deleted;
    }
}
