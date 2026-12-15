<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Help\Discovery\HelpAudienceProvider;
use Core\Security\UserAccountRepository;

/**
 * The tip audience this module answers for (ARCHITECTURE.md §8.95, #1813),
 * declared in its module.json as `help.audiences`:
 *
 * - `asset_manager` — an account that manages at least one asset, which is
 *   exactly who sees « Gérer mes locations » (RentalMenuHookService asks
 *   the same question). The management topics are `role_min: identified`
 *   because anybody may be named a manager, and without this every parent
 *   would be offered tips about a space they do not have.
 *
 * Registered into Core\Help\Discovery\HelpAudienceRegistry by this
 * module's block of the composition root. An audience decides whom a tip
 * is pushed to and nothing else: each managed page re-checks per-asset
 * authority itself (RentalAuthorizationService).
 */
class RentalHelpAudienceProvider implements HelpAudienceProvider
{
    public const ASSET_MANAGER = 'asset_manager';

    public function __construct(
        private readonly RentalAuthorizationService $authorizationService,
        private readonly UserAccountRepository $accounts,
        private readonly int $scoutYearId,
    ) {
    }

    public function includes(string $audience, int $accountId): bool
    {
        if ($audience !== self::ASSET_MANAGER) {
            return false;
        }

        // Managers are named by member, members are linked by e-mail: the
        // account's own address is the way in, as for the menu entry.
        $account = $this->accounts->findById($accountId);

        return $account !== null
            && $this->authorizationService->managesAnyAsset($account->email, $this->scoutYearId);
    }
}
