<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Mail;

use Core\Badge\BadgeRepository;
use Core\Badge\BadgeService;
use Core\Badge\MemberBadgeRepository;
use Core\Member\MemberAccountResolver;
use Core\Notification\NotificationService;
use Core\Security\UserAccountRepository;

/**
 * Tells the unit's treasurers that a receipt arrived by e-mail and waits
 * for their confirmation on the receipts page
 * (`finance.mail_proposition`).
 *
 * The treasurers are whoever holds the treasurer badge this scout year
 * and has an account here — the same people « Courrier à trier » is
 * shown to. A treasurer is a MEMBER: every account of theirs is told
 * (#2015) — the one of the address on the badge's year record, and each
 * one MemberAccountResolver finds for them — each once. Nothing personal travels: the account's name, never the
 * sender, the subject or the amount.
 */
class FinanceMailNotifier
{
    public const TYPE_PROPOSITION = 'finance.mail_proposition';

    /** Added to a notification about a message whose sender nobody vouched for (issue #1121). */
    public const UNVERIFIED_SENDER = 'Son expéditeur n\'a pas été vérifié par le serveur de réception : '
        . 'ne vous fiez pas à l\'adresse affichée.';

    public function __construct(
        private NotificationService $notifications,
        private \PDO $pdo,
        private BadgeRepository $badges,
        private MemberBadgeRepository $memberBadges,
        private UserAccountRepository $userAccounts,
        private MemberAccountResolver $memberAccounts,
        private int $scoutYearId
    ) {
    }

    /**
     * @param string[] $accountLabels how a treasurer names each account proposed
     * @param bool $senderVerified false when the receiving server did not
     *                             vouch for the sender (issue #1121): the
     *                             notification says so
     */
    public function proposed(array $accountLabels, bool $senderVerified): void
    {
        $recipients = $this->treasurers();
        if ($recipients === [] || $accountLabels === []) {
            return;
        }

        $this->notifications->dispatch(
            self::TYPE_PROPOSITION,
            $recipients,
            [
                'title' => 'Un reçu reçu par e-mail attend votre confirmation',
                'body' => (count($accountLabels) === 1
                    ? 'Une pièce jointe pourrait être un reçu du compte « ' . $accountLabels[0]
                        . ' ». Confirmez ou écartez la proposition dans « Courrier à trier ».'
                    : 'Une pièce jointe pourrait être un reçu de l\'un de ces comptes : « '
                        . implode(' », « ', $accountLabels) . ' ». Tranchez dans « Courrier à trier ».')
                    . ($senderVerified ? '' : ' ' . self::UNVERIFIED_SENDER),
                'url' => '/finance/receipts',
            ]
        );
    }

    /**
     * @return array<int, array{userAccountId: int, memberId: ?int}>
     */
    private function treasurers(): array
    {
        $badge = $this->badges->findByName(BadgeService::BADGE_TREASURER);
        if ($badge === null || !$badge->isActive) {
            return [];
        }

        $memberYearIds = $this->memberBadges->findMemberYearIdsForBadgeAndYear($badge->id, $this->scoutYearId);
        if ($memberYearIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($memberYearIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT member_id, email_blind_index FROM member_years
              WHERE id IN ({$placeholders}) AND is_active = 1"
        );
        $stmt->execute(array_map('intval', $memberYearIds));

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $recipients = [];
        foreach ($rows as $row) {
            $index = (string) ($row['email_blind_index'] ?? '');
            if ($index === '') {
                continue;
            }
            $account = $this->userAccounts->findByBlindIndex($index);
            if ($account === null) {
                continue;
            }
            $recipients[$account->id] ??= ['userAccountId' => $account->id, 'memberId' => (int) $row['member_id']];
        }
        $memberIds = array_map(static fn(array $row): int => (int) $row['member_id'], $rows);
        foreach ($this->memberAccounts->accountIdsForMembers($memberIds) as $memberId => $accountIds) {
            foreach ($accountIds as $accountId) {
                $recipients[$accountId] ??= ['userAccountId' => $accountId, 'memberId' => $memberId];
            }
        }

        return array_values($recipients);
    }
}
