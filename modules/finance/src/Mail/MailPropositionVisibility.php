<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Mail;

use Core\Security\RoleResolver;
use Core\Security\Role;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Service\TreasurerScope;
use Modules\Finance\Service\TreasurerScopeService;

/**
 * « Which of these propositions could this account act on in « Courrier à
 * trier » ? » — asked for a RECIPIENT, not for the session, so that
 * FinanceMailNotifier tells a treasurer only of the accounts the receipts
 * page would show them (#2015).
 *
 * Not a second copy of the rule: it builds the same AccountVisibility the
 * receipts page asks, narrowed against the recipient's treasurer members
 * and judged on the recipient's own role, exactly as ExpenseReceiptService
 * does for an actor another module names. The page lists active accounts
 * only (FinanceService::getAccountsForUser()), so this does too.
 *
 * The members passed are the treasurer members whose accounts reached this
 * one. A section is only ever granted through a member holding the badge
 * (TreasurerScopeService), so the other members an address may link to add
 * nothing to the answer.
 */
class MailPropositionVisibility
{
    public function __construct(
        private AccountRepository $accounts,
        private TreasurerScopeService $treasurerScopes,
        private RoleResolver $roles,
        private int $scoutYearId
    ) {
    }

    /**
     * @param int[] $treasurerMemberIds
     * @param string[] $references FinanceMessageConsumer business references
     * @return string[] the references this account may see, in the order given
     */
    public function visibleReferences(string $email, array $treasurerMemberIds, array $references): array
    {
        $role = Role::fromString($this->roles->resolve($email, $this->scoutYearId));
        $visibility = new AccountVisibility(
            TreasurerScope::forSession($this->treasurerScopes, $treasurerMemberIds, $this->scoutYearId)
        );

        $visible = [];
        foreach ($references as $reference) {
            if ($reference === FinanceMessageConsumer::REFERENCE_UNKNOWN) {
                if ($visibility->isUnassignedReceiptVisibleTo($role)) {
                    $visible[] = $reference;
                }
                continue;
            }

            $accountId = FinanceMessageConsumer::accountIdFromReference($reference);
            $account = $accountId === null ? null : $this->accounts->findById($accountId);
            if ($account !== null
                && $account->status === Account::STATUS_ACTIVE
                && $visibility->isVisibleTo($account, $role)
            ) {
                $visible[] = $reference;
            }
        }

        return $visible;
    }
}
