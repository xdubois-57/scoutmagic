<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Member\Duplicate\RepointingMergeListener;

/**
 * Brings what a family owes along when two identities of a member are
 * merged (issue #1462): a receivable or a campaign row recorded under the
 * absorbed identity is read under the kept one, on the member's page and
 * in the family payment banner — which look the literal member id up.
 * Neither column is unique: rows simply follow.
 */
final class FinanceMergeListener extends RepointingMergeListener
{
    protected const PLAIN = [
        'finance_expected_receivables' => ['member_id'],
        'finance_campaign_rows' => ['member_id'],
    ];

    protected const PREVIEW = [
        'montant(s) attendu(s) en finances' => ['finance_expected_receivables', 'member_id'],
        'ligne(s) de campagne de paiement' => ['finance_campaign_rows', 'member_id'],
    ];

    public function moduleId(): string
    {
        return 'finance';
    }
}
