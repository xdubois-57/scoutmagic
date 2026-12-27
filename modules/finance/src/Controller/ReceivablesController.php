<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthSession;
use Core\Security\Role;
use Modules\Finance\Api\ReceivableViewer;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\ReceivablesOverviewService;
use Twig\Environment;

class ReceivablesController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private ReceivablesOverviewService $overviewService,
        /** For the account's label (issue #2159); null names it by its stored name. */
        private ?FinanceService $financeService = null
    ) {
    }

    /**
     * GET /finance/receivables — « Contrôle des créances » (issue #836).
     * ?source=news&id={form_id} pre-expands the matching level-1/level-2
     * accordion sections (handled client-side — the ids are simply passed
     * through to the template). ?account_id={id} narrows it to one account
     * (issue #838: the dashboard tile that links here counts one account).
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $requestedAccountId = $request->getQuery('account_id');
        $accountId = is_numeric($requestedAccountId) ? (int) $requestedAccountId : null;
        $accountName = $accountId !== null ? $this->overviewService->visibleAccountName($role, $accountId) : null;
        if ($accountName === null) {
            $accountId = null;
        } else {
            $accountName = $this->accountLabel($accountId) ?? $accountName;
        }

        return $this->render('@finance/receivables.html.twig', [
            // role_min: intendant only proves the caller may open the page —
            // which accounts' receivables they may actually see is a
            // per-account decision (role_min_view), made in the service.
            'overview' => $this->overviewService->buildOverview(
                $role,
                // Who is looking, for the « Ouvrir … » links: each source
                // module offers one only when its own screen would open for
                // this person (issue #836).
                new ReceivableViewer(AuthSession::getEmail(), $role),
                $accountId
            ),
            'account_filter_name' => $accountName,
            'focus_source' => (string) $request->getQuery('source', ''),
            'focus_id' => (int) $request->getQuery('id', 0),
        ]);
    }

    /** The account as every finance page names it: its section's current name for a section's own. */
    private function accountLabel(?int $accountId): ?string
    {
        $account = $accountId !== null ? $this->financeService?->getAccount($accountId) : null;

        return $account === null ? null : $this->financeService->withSectionNames([$account])[0]->label();
    }
}
