<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Member\SectionService;
use Modules\Finance\Repository\Account;

/**
 * Gives each section's default account the name its section has now, read in
 * one query, for {@see Account::label()} (issue #2159). The stored name is
 * left as it is: only what a page shows follows the section. Only an account
 * still named by its section's Desk code (or already by its name) follows it:
 * one created by hand with a section is flagged default too
 * (backfillDefaultAccountFlag()), and nothing else tells it apart, so the name
 * somebody chose for it stays.
 *
 * Shared by Finance's own pages ({@see FinanceService::withSectionNames()})
 * and by the account picker it lends to other modules
 * ({@see FinanceAccountService::getConfiguredAccounts()}, issue #2246).
 */
class AccountSectionNames
{
    public function __construct(private SectionService $sectionService)
    {
    }

    /**
     * @param  Account[] $accounts
     * @return Account[]
     */
    public function apply(array $accounts): array
    {
        $sectionIds = [];
        foreach ($accounts as $account) {
            if ($account->isDefault && $account->sectionId !== null) {
                $sectionIds[] = $account->sectionId;
            }
        }
        if ($sectionIds === []) {
            return $accounts;
        }

        $sections = $this->sectionService->findByIds($sectionIds);

        return array_map(
            static function (Account $account) use ($sections): Account {
                $section = $account->isDefault && $account->sectionId !== null
                    ? $sections[$account->sectionId] ?? null
                    : null;
                $stored = trim($account->name);
                $namedAfterIt = $section !== null
                    && ($stored === $section['desk_code'] || $stored === trim((string) $section['name']));
                if (!$namedAfterIt) {
                    return $account;
                }

                return $account->withSectionName($section['name']);
            },
            $accounts
        );
    }
}
