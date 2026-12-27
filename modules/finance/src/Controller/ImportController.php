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
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Repository\Account;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\AccountImportOutcome;
use Modules\Finance\Service\EuroAmount;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\ImportService;
use Modules\Finance\Service\StatementFormatNotRecognized;

/**
 * The bank statement import screen. There is no account to choose: the
 * file's own IBANs decide where each line goes (Service\ImportService), and
 * the result page reports what happened, account by account.
 */
class ImportController extends AbstractController
{
    public function __construct(
        protected \Twig\Environment $twig,
        private FinanceService $financeService,
        private ImportService $importService,
        private BankStatementParserFactory $parserFactory
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function form(Request $request, array $params): Response
    {
        return $this->renderForm(null);
    }

    /**
     * @param array<string, string> $params
     */
    public function upload(Request $request, array $params): Response
    {
        if (!CsrfGuard::validateToken((string) $request->getBody('_csrf_token', ''))) {
            return $this->renderResult(['error' => self::SESSION_EXPIRED_MESSAGE]);
        }

        // Empty unless the list was offered, after detection failed.
        $bankCode = trim((string) $request->getBody('bank_code', ''));
        $file = $request->getFile('statement');
        $balanceRaw = trim((string) $request->getBody('balance', ''));
        $balance = $balanceRaw !== '' ? EuroAmount::parseTyped($balanceRaw) : null;
        if ($balanceRaw !== '' && $balance === null) {
            // It would become the account's reference: never a guess.
            return $this->renderResult([
                'error' => 'Le montant du champ « Solde après ce relevé » n\'est pas lisible :'
                    . ' écrivez-le comme 1234,56. Rien n\'a été importé.',
            ]);
        }

        if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->renderResult(['error' => 'Aucun fichier fourni ou erreur lors du téléversement.']);
        }

        // The route's own role_min ('intendant') is only the module floor —
        // each account carries its own role_min_view AND, since the
        // treasurer rule, its own section. A file naming an account this
        // session may not use has that account's lines set aside, exactly
        // as if its IBAN were unknown: nothing is written into it, not even
        // a balance checkpoint.
        $role = Role::fromString(AuthSession::getRole());

        try {
            $result = $this->importService->import(
                $bankCode !== '' ? $bankCode : null,
                (string) $file['tmp_name'],
                (string) $file['name'],
                $balance,
                AuthSession::getUserAccountId(),
                fn (Account $account): bool => $this->financeService->isAccountVisibleTo($account, $role)
            );
        } catch (StatementFormatNotRecognized $e) {
            return $this->renderForm($e->getMessage());
        } catch (FinanceException $e) {
            return $this->renderResult(['error' => $e->getMessage()]);
        }

        return $this->renderResult([
            'result' => $result,
            'account_labels' => $this->accountLabels(array_map(
                static fn (AccountImportOutcome $outcome): Account => $outcome->account,
                $result->accounts
            )),
        ]);
    }

    /**
     * GET /finance/import/history — « Historique des imports », one account
     * at a time (issue #1455). The bookkeeping rows were kept « as an audit
     * trail » and read by nothing but the dashboard's « Dernier extrait
     * importé ».
     *
     * The account comes through resolveSelectedAccount(), the dashboard's
     * own resolution: only an active account this session may see, its
     * treasurer rule included, and an id outside them falls back to the
     * first one the session may see — never to the account it named.
     *
     * @param array<string, string> $params
     */
    public function history(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->resolveSelectedAccount($role, $request->getQuery('account_id'));

        return $this->render('@finance/import/history.html.twig', [
            'accounts' => $this->financeService->getAccountsForUser($role),
            'selected_account' => $account,
            'imports' => $account !== null ? $this->importService->historyForAccount($account->id) : [],
            'formats' => $this->parserFactory->getFormatLabels(),
        ]);
    }

    /**
     * The format list is only ever on screen after a failed detection
     * ($unrecognized set): a choice always offered would be taken out of
     * habit, including wrongly — BNP picked for a CODA file.
     */
    private function renderForm(?string $unrecognized): Response
    {
        return $this->render('@finance/import/form.html.twig', [
            'unrecognized' => $unrecognized,
            'formats' => $unrecognized !== null ? $this->parserFactory->getFormatLabels() : [],
        ]);
    }

    /**
     * What each account of the result is shown as: its section's current
     * name for a section's default account (issue #2159), as on every other
     * finance page.
     *
     * @param  Account[] $accounts
     * @return array<int, string>
     */
    private function accountLabels(array $accounts): array
    {
        $labels = [];
        foreach ($this->financeService->withSectionNames($accounts) as $account) {
            $labels[$account->id] = $account->label();
        }

        return $labels;
    }

    /**
     * Every outcome of upload() — error or success — renders the same
     * result page; the breadcrumb trail back to the import form is added
     * here once so no branch can forget it (design.md §7.3 — the trail
     * replaced the page's own « Retour » button).
     *
     * @param array<string, mixed> $context
     */
    private function renderResult(array $context): Response
    {
        return $this->render(
            '@finance/import/result.html.twig',
            $context + [
                'breadcrumb_trail' => [
                    ['label' => 'Importer', 'url' => '/finance/import'],
                ],
            ]
        );
    }
}
