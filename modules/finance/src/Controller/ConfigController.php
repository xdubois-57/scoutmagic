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
use Modules\Finance\Service\FinanceService;

/**
 * GET /config/finance — landing page: summary counts linking to the four
 * sub-pages (accounts/categories/rules/fiscal-years, each its own
 * controller+view), plus the "zone de danger" at the bottom (module spec
 * §"Page de configuration") since there is no dedicated view for it.
 *
 * It arms no recurring task. The module's chains (reconciliation, movement
 * and campaign-file retentions) are seeded by public/scheduler-bootstrap.php
 * on every request and cron pass: armed here, they ran only on a unit whose
 * superadmin happened to open this page (issue #1445).
 */
class ConfigController extends AbstractController
{
    public function __construct(
        protected \Twig\Environment $twig,
        private FinanceService $financeService
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $this->financeService->ensureDefaultAccountsForSections();

        $accounts = $this->financeService->getAllAccountsForConfig();

        return $this->render('@finance/config/index.html.twig', [
            'account_count' => count($accounts),
            'category_count' => count($this->financeService->getAllCategories()),
            'fiscal_year_count' => count($this->financeService->getFiscalYears()),
            'current_fiscal_year' => $this->financeService->getCurrentFiscalYear(),
            'accounts' => $accounts,
        ]);
    }
}
