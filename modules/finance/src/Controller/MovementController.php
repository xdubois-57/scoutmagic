<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Controller;

use Core\Config\ScoutYearService;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Core\Service\DateInput;
use Modules\Finance\Repository\Attachment;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\MovementDescriptionService;
use Modules\Finance\Service\ReceiptService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class MovementController extends AbstractController
{
    private const PER_PAGE = 50;
    private const SUGGESTION_AMOUNT_TOLERANCE_RATIO = 0.10;
    private const SUGGESTION_DATE_TOLERANCE_DAYS = 3;
    private const MAX_ATTACHMENT_SIZE_BYTES = 15 * 1024 * 1024;

    public function __construct(
        protected \Twig\Environment $twig,
        private FinanceService $financeService,
        private TransactionRepository $transactionRepository,
        private CategoryRepository $categoryRepository,
        private FiscalYearRepository $fiscalYearRepository,
        private AttachmentRepository $attachmentRepository,
        private TransactionAttachmentRepository $transactionAttachmentRepository,
        private ReceiptService $receiptService,
        // The description and counterparty of every movement shown here —
        // list, export, search — from the one source of truth (issue #838).
        private MovementDescriptionService $descriptions,
        private JournalService $journalService,
        private ?\Modules\Finance\Service\ReceivablesOverviewService $receivablesOverview = null
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function list(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $visibleAccounts = $this->financeService->getAccountsForUser($role);
        $account = $this->financeService->resolveSelectedAccount($role, $request->getQuery('account_id'));

        if ($account === null) {
            return $this->render('@finance/movements/list.html.twig', ['accounts' => [], 'no_accounts' => true]);
        }

        $currentFiscalYear = $this->financeService->getCurrentFiscalYear();
        $fiscalYearParam = $request->getQuery('fiscal_year_id');
        if ($fiscalYearParam === null) {
            $fiscalYearId = $currentFiscalYear?->id;
        } elseif ($fiscalYearParam === 'all' || $fiscalYearParam === '') {
            $fiscalYearId = null;
        } else {
            $fiscalYearId = (int) $fiscalYearParam;
        }

        $categoryParam = (string) $request->getQuery('category_id', 'all');
        $uncategorizedOnly = $categoryParam === 'none';
        $categoryId = (!$uncategorizedOnly && $categoryParam !== 'all' && $categoryParam !== '')
            ? (int) $categoryParam
            : null;

        $search = trim((string) $request->getQuery('q', ''));

        $page = max(1, (int) $request->getQuery('page', 1));

        if ($search === '') {
            // The common case paginates in SQL: only the rows shown are
            // ever hydrated/decrypted. Free-text search below keeps the
            // full read — the searched fields are encrypted, so matching
            // cannot happen in SQL (same split as the receipts list,
            // AttachmentRepository::findFilteredForAccount()).
            $totalCount = $this->transactionRepository->countFiltered(
                $account->id,
                $fiscalYearId,
                $categoryId,
                $uncategorizedOnly
            );
            $totalPages = max(1, (int) ceil($totalCount / self::PER_PAGE));
            $page = min($page, $totalPages);
            $movements = $this->transactionRepository->findFilteredPage(
                $account->id,
                $fiscalYearId,
                $categoryId,
                $uncategorizedOnly,
                self::PER_PAGE,
                ($page - 1) * self::PER_PAGE
            );
        } else {
            $allMatches = $this->transactionRepository->findFiltered(
                [$account->id],
                $fiscalYearId,
                $categoryId,
                $search,
                $uncategorizedOnly
            );

            $totalCount = count($allMatches);
            $totalPages = max(1, (int) ceil($totalCount / self::PER_PAGE));
            $page = min($page, $totalPages);
            $movements = array_slice($allMatches, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        }

        $categoriesById = [];
        foreach ($this->categoryRepository->findAllOrdered() as $category) {
            $categoriesById[$category->id] = $category;
        }

        $movementIds = array_map(fn(Transaction $transaction) => $transaction->id, $movements);
        $attachmentCounts = $this->transactionAttachmentRepository->countByTransactionIds($movementIds);
        $presented = $this->descriptions->present($movements, [$account->id => $account->label()]);

        $pendingReceipts = $this->receiptService->listPending($account->id);

        $rows = [];
        foreach ($movements as $movement) {
            $count = $attachmentCounts[$movement->id] ?? 0;
            $rows[] = [
                'movement' => $movement,
                'attachment_count' => $count,
                'suggested_receipt' => $count === 0 ? $this->findSuggestedReceipt($movement, $pendingReceipts) : null,
                'counterparty' => $presented[$movement->id]['counterparty'],
                'description' => $presented[$movement->id]['description'],
            ];
        }

        return $this->render('@finance/movements/list.html.twig', [
            'accounts' => $visibleAccounts,
            'selected_account' => $account,
            'fiscal_years' => $this->fiscalYearRepository->findAllOrdered(),
            // The edit dialog greys out a year update() would refuse (#1533):
            // shown, so a movement already there keeps its value, but not
            // offered as a target.
            'fiscal_year_floor' => ScoutYearService::previousYearStart(new \DateTimeImmutable()),
            'categories' => $this->categoryRepository->findAllOrdered(),
            'categories_by_id' => $categoriesById,
            'rows' => $rows,
            'total_count' => $totalCount,
            'page' => $page,
            'total_pages' => $totalPages,
            'filter_fiscal_year_id' => $fiscalYearId,
            'filter_category_id' => $categoryParam,
            'filter_search' => $search,
            'pending_receipts' => $pendingReceipts,
        ]);
    }

    /**
     * GET /finance/movements/export — XLSX of every movement matching the
     * list page's current filters (account/fiscal year/category/search),
     * not just the current page — same filter-resolution as list(), kept
     * as a separate small duplication rather than a shared private method,
     * to avoid any risk of the two ever needing to diverge silently.
     *
     * @param array<string, string> $params
     */
    public function exportXlsx(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->resolveSelectedAccount($role, $request->getQuery('account_id'));
        if ($account === null) {
            return new Response('Not Found', 404);
        }

        $currentFiscalYear = $this->financeService->getCurrentFiscalYear();
        $fiscalYearParam = $request->getQuery('fiscal_year_id');
        if ($fiscalYearParam === null) {
            $fiscalYearId = $currentFiscalYear?->id;
        } elseif ($fiscalYearParam === 'all' || $fiscalYearParam === '') {
            $fiscalYearId = null;
        } else {
            $fiscalYearId = (int) $fiscalYearParam;
        }

        $categoryParam = (string) $request->getQuery('category_id', 'all');
        $uncategorizedOnly = $categoryParam === 'none';
        $categoryId = (!$uncategorizedOnly && $categoryParam !== 'all' && $categoryParam !== '')
            ? (int) $categoryParam
            : null;

        $search = trim((string) $request->getQuery('q', ''));

        $movements = $this->transactionRepository->findFiltered(
            [$account->id],
            $fiscalYearId,
            $categoryId,
            $search !== '' ? $search : null,
            $uncategorizedOnly
        );

        $categoriesById = [];
        foreach ($this->categoryRepository->findAllOrdered() as $category) {
            $categoriesById[$category->id] = $category;
        }

        $spreadsheet = $this->buildMovementsXlsx(
            $movements,
            $categoriesById,
            $this->descriptions->present($movements, [$account->id => $account->label()])
        );

        $this->journalService->log(
            'finance',
            'movements_exported',
            'info',
            'Export des mouvements en XLSX',
            ['account_id' => $account->id, 'count' => count($movements)],
            (int) AuthSession::getUserAccountId()
        );

        return \Core\Http\SpreadsheetResponse::download($spreadsheet, 'mouvements.xlsx');
    }

    /**
     * @param Transaction[] $movements
     * @param array<int, \Modules\Finance\Repository\Category> $categoriesById
     * @param array<int, array{counterparty: string, description: string}> $presented
     */
    private function buildMovementsXlsx(
        array $movements,
        array $categoriesById,
        array $presented
    ): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // « Description » is the same human description the list shows
        // (issue #838); « Libellé » keeps the bank's own text for audit.
        $columns = ['Date', 'Description', 'Libellé', 'Contrepartie', 'Montant', 'Catégorie', 'Commentaire'];
        foreach ($columns as $index => $header) {
            $sheet->setCellValueExplicit([$index + 1, 1], $header, DataType::TYPE_STRING);
        }

        $rowNum = 2;
        foreach ($movements as $movement) {
            $category = $movement->categoryId !== null ? ($categoriesById[$movement->categoryId] ?? null) : null;

            // Text columns forced to string: label, counterparty and
            // comment carry free text (the label/counterparty derive from an
            // imported bank statement, whose communication field an outsider
            // controls by sending a transfer), so a leading '=' must not turn
            // into a live formula in the treasurer's export.
            $sheet->setCellValueExplicit([1, $rowNum], $movement->transactionDate, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit(
                [2, $rowNum],
                $presented[$movement->id]['description'] ?? '',
                DataType::TYPE_STRING
            );
            $sheet->setCellValueExplicit([3, $rowNum], $movement->label, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit(
                [4, $rowNum],
                $presented[$movement->id]['counterparty'] ?? '',
                DataType::TYPE_STRING
            );
            $sheet->setCellValueExplicit([5, $rowNum], (string) $movement->amount, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([6, $rowNum], $category->name ?? '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([7, $rowNum], $movement->comment ?? '', DataType::TYPE_STRING);
            $rowNum++;
        }

        return $spreadsheet;
    }

    /**
     * PATCH /finance/movements/{id} — category_id/comment/fiscal_year_id
     * only (module spec: "Refuse toute modification de amount,
     * transaction_date, label, bank_reference" — enforced structurally,
     * since Repository\TransactionRepository::updateEditableFields()
     * has no columns for those).
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $data = $this->decodeAndAuthorize($request);
        if ($data instanceof Response) {
            return $data;
        }

        $id = (int) ($params['id'] ?? 0);
        $transaction = $this->transactionRepository->findById($id);
        if ($transaction === null) {
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->getAccount($transaction->accountId);
        if (!$this->financeService->isAccountVisibleTo($account, $role)) {
            // The SAME answer as "no such movement", deliberately. A 403
            // here and a 404 there tell a caller walking the id space which
            // ids exist — the movements the other accounts carry, and their
            // rhythm. Core\Http\Controller\AuditController::page() states
            // the rule ("One answer for […] \"not registered\" and \"not
            // yours\""); Modules\Rental\Controller\RentalManagementController
            // and Controller\ReceiptController::changeAccount() already
            // apply it.
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        $categoryId = $transaction->categoryId;
        if (array_key_exists('category_id', $data)) {
            $categoryId = $data['category_id'] !== null && $data['category_id'] !== ''
                ? (int) $data['category_id']
                : null;
            if ($categoryId !== null && $this->categoryRepository->findById($categoryId) === null) {
                return $this->json(['success' => false, 'error' => 'Catégorie invalide.'], 400);
            }
        }

        $comment = $transaction->comment;
        if (array_key_exists('comment', $data)) {
            $comment = trim((string) $data['comment']);
            $comment = $comment !== '' ? $comment : null;
        }

        $fiscalYearId = $transaction->fiscalYearId;
        if (array_key_exists('fiscal_year_id', $data)) {
            $fiscalYearId = (int) $data['fiscal_year_id'];
            $fiscalYear = $this->fiscalYearRepository->findById($fiscalYearId);
            if ($fiscalYear === null) {
                return $this->json(['success' => false, 'error' => 'Exercice invalide.'], 400);
            }
            // The fiscal year is what the movements' purge reads (#1533): a
            // movement moved into a year long closed went, with its
            // receipts, at the next monthly run. A movement may keep the
            // year it has, whatever it is; it may move to the previous
            // year, the current one or a later one — never further back,
            // where the retention could already have run out.
            if ($fiscalYearId !== $transaction->fiscalYearId
                && $fiscalYear->startDate < ScoutYearService::previousYearStart(new \DateTimeImmutable())
            ) {
                return $this->json([
                    'success' => false,
                    'error' => 'Un mouvement ne peut être rattaché qu\'à l\'exercice précédent, à l\'exercice '
                        . 'en cours ou à un exercice suivant.',
                ], 400);
            }
        }

        $this->transactionRepository->updateEditableFields($id, $categoryId, $comment, $fiscalYearId);

        // The fiscal year before and after when it changes: the one edit
        // that decides when the movement is purged (#1533).
        $context = ['transaction_id' => $id];
        if ($fiscalYearId !== $transaction->fiscalYearId) {
            $context['from_fiscal_year_id'] = $transaction->fiscalYearId;
            $context['to_fiscal_year_id'] = $fiscalYearId;
        }
        $this->journalService->log(
            'finance',
            'movement_updated',
            'info',
            'Mouvement modifié',
            $context,
            AuthSession::getUserAccountId()
        );

        return $this->json(['success' => true]);
    }

    /**
     * GET /finance/movements/{id}/attachments — receipts linked to a
     * movement, for the 📎 panel on the movements page.
     *
     * @param array<string, string> $params
     */
    public function attachments(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $transaction = $this->transactionRepository->findById($id);
        if ($transaction === null) {
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->getAccount($transaction->accountId);
        if (!$this->financeService->isAccountVisibleTo($account, $role)) {
            // Same answer as "no such movement" — see update() above.
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        $attachmentIds = $this->transactionAttachmentRepository->findAttachmentIdsForTransaction($id);
        $attachments = $this->attachmentRepository->findByIds($attachmentIds);

        return $this->json([
            'success' => true,
            'attachments' => array_map(
                fn(Attachment $attachment) => [
                    'id' => $attachment->id,
                    'file_id' => $attachment->fileId,
                    // The addresses, built here: the script never builds
                    // one from file_id (issue #1109).
                    'file_url' => \Core\File\FilePublicIds::urlFor($attachment->fileId),
                    'thumbnail_url' => \Core\File\FilePublicIds::urlFor($attachment->fileId, 'thumbnail'),
                    'original_filename' => $attachment->originalFilename,
                    'mime_type' => $attachment->mimeType,
                    'suggested_amount' => $attachment->suggestedAmount,
                    'suggested_date' => $attachment->suggestedDate,
                    'suggested_label' => $attachment->suggestedLabel,
                    'suggested_description' => $attachment->suggestedDescription,
                ],
                $attachments
            ),
        ]);
    }

    /**
     * GET /finance/movements/{id}/receivables — « Créances liées » in the
     * movement's details dialog (issue #838): what this movement pays, in
     * each source module's own words, with a link to where it is managed.
     *
     * @param array<string, string> $params
     */
    public function receivables(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $transaction = $this->transactionRepository->findById($id);
        $role = Role::fromString(AuthSession::getRole());
        $account = $transaction !== null ? $this->financeService->getAccount($transaction->accountId) : null;
        if ($transaction === null || !$this->financeService->isAccountVisibleTo($account, $role)) {
            // Same answer for « no such movement » and « not yours to see »
            // — see attachments() above.
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        return $this->json([
            'success' => true,
            'receivables' => $this->receivablesOverview?->linkedToMovement(
                $id,
                new \Modules\Finance\Api\ReceivableViewer(AuthSession::getEmail(), $role)
            ) ?? [],
        ]);
    }

    /**
     * POST /finance/movements/{id}/attachments — the movements page's
     * receipt dialog can upload a brand new receipt directly (rather
     * than only associating an already-uploaded pending one), which is
     * then immediately associated with this movement in the same
     * request — one round trip instead of "upload on the receipts page,
     * come back here, associate". Mirrors Controller\ReceiptController::
     * uploadOne() (same size/MIME validation via Service\
     * ReceiptService::upload(), same AI extraction scheduling) but
     * returns JSON instead of a redirect, and associates immediately
     * instead of leaving the receipt pending.
     *
     * @param array<string, string> $params
     */
    public function uploadAttachment(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrfJson($request)) !== null) {
            return $guard;
        }

        $id = (int) ($params['id'] ?? 0);
        $transaction = $this->transactionRepository->findById($id);
        if ($transaction === null) {
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->getAccount($transaction->accountId);
        if (!$this->financeService->isAccountVisibleTo($account, $role)) {
            // Same answer as "no such movement" — see update() above.
            return $this->json(['success' => false, 'error' => 'Mouvement introuvable.'], 404);
        }

        $files = $request->getFiles('receipt');
        if ($files === []) {
            return $this->json(
                ['success' => false, 'error' => 'Aucun fichier fourni ou erreur lors du téléversement.'],
                400
            );
        }
        $file = $files[0];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return $this->json(['success' => false, 'error' => 'Erreur lors du téléversement.'], 400);
        }
        if ($file['size'] > self::MAX_ATTACHMENT_SIZE_BYTES) {
            return $this->json(['success' => false, 'error' => 'Le fichier dépasse la taille maximale autorisée (15 '
                . 'Mo).'], 400);
        }

        $content = file_get_contents($file['tmp_name']);
        if ($content === false) {
            return $this->json(['success' => false, 'error' => 'Impossible de lire le fichier envoyé.'], 400);
        }

        // Detection is the sole source of truth — no client-declared fallback
        // (audit M9); a failure yields a sentinel the allowlist rejects.
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->buffer($content);
        $mimeType = $detected !== false ? $detected : 'application/octet-stream';

        try {
            $attachment = $this->receiptService->upload(
                $content,
                $mimeType,
                $file['name'],
                $account->id,
                null,
                null,
                AuthSession::getUserAccountId()
            );
            $this->receiptService->associate($attachment->id, [$id]);
        } catch (FinanceException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 400);
        }

        // Queued by Service\ReceiptService::store() itself — see there.
        $this->journalService->log(
            'finance',
            'receipt_uploaded',
            'info',
            'Reçu ajouté et associé depuis la page des mouvements',
            ['attachment_id' => $attachment->id, 'transaction_id' => $id],
            AuthSession::getUserAccountId()
        );

        return $this->json(['success' => true, 'attachment_id' => $attachment->id]);
    }

    /**
     * GET /finance/movements/search?q=... — small result set for the
     * receipts page's "Associer à un mouvement" picker. Only ever offers
     * expenses (negative amount) — a receipt is proof of an expense,
     * never a candidate for an income movement. With no search text and
     * a $near_date (the receipt's own suggested date), returns the 10
     * movements closest to that date instead of an arbitrary/empty list
     * — the "most credible" candidates for that receipt. findFiltered()
     * already orders by transaction_date DESC, so a real search
     * (non-empty $q) keeps showing the most recent matches first.
     *
     * @param array<string, string> $params
     */
    public function search(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $visibleAccounts = $this->financeService->getAccountsForUser($role);
        $visibleAccountIds = array_map(fn($account) => $account->id, $visibleAccounts);

        $requestedAccountId = $request->getQuery('account_id');
        $accountIdsFilter = $visibleAccountIds;
        if ($requestedAccountId !== null) {
            $requestedAccountId = (int) $requestedAccountId;
            if (in_array($requestedAccountId, $visibleAccountIds, true)) {
                $accountIdsFilter = [$requestedAccountId];
            }
        }

        $query = trim((string) $request->getQuery('q', ''));
        $nearDate = $this->parseDateOrNull($request->getQuery('near_date'));
        $matches = array_values(array_filter(
            // A receipt is proof of an expense — income never needs one,
            // so it's never worth offering as an association candidate.
            $this->transactionRepository->findFiltered($accountIdsFilter, null, null, $query !== '' ? $query : null),
            fn(Transaction $transaction) => $transaction->amount < 0
        ));

        if ($query === '' && $nearDate !== null) {
            usort(
                $matches,
                fn(Transaction $a, Transaction $b) =>
                    DateInput::requireFromStorage($a->transactionDate, 'transactions.transaction_date')
                        ->diff($nearDate)->days
                    <=> DateInput::requireFromStorage($b->transactionDate, 'transactions.transaction_date')
                        ->diff($nearDate)->days
            );
            $matches = array_slice($matches, 0, 10);
        } else {
            $matches = array_slice($matches, 0, 20);
        }

        $accountNamesById = [];
        foreach ($visibleAccounts as $visibleAccount) {
            $accountNamesById[$visibleAccount->id] = $visibleAccount->label();
        }
        $presented = $this->descriptions->present($matches, $accountNamesById);

        return $this->json([
            'success' => true,
            'movements' => array_map(
                fn(Transaction $transaction) => [
                    'id' => $transaction->id,
                    'date' => $transaction->transactionDate,
                    'label' => $transaction->label,
                    'amount' => $transaction->amount,
                    'counterparty' => $presented[$transaction->id]['counterparty'],
                    'description' => $presented[$transaction->id]['description'],
                ],
                $matches
            ),
        ]);
    }

    /**
     * $value is a query-string parameter, so this is the untrusted end of
     * the class: the old reading caught the malformed case but answered
     * *the current moment* for `near_date=now`, silently sorting the
     * suggestions around today instead of refusing.
     */
    private function parseDateOrNull(?string $value): ?\DateTimeImmutable
    {
        return DateInput::fromStorage($value);
    }

    /**
     * @param Attachment[] $pendingReceipts
     */
    private function findSuggestedReceipt(Transaction $transaction, array $pendingReceipts): ?Attachment
    {
        $amount = abs($transaction->amount);
        $transactionDate = DateInput::requireFromStorage(
            $transaction->transactionDate,
            'transactions.transaction_date'
        );

        foreach ($pendingReceipts as $receipt) {
            if ($receipt->suggestedAmount === null || $receipt->suggestedDate === null) {
                continue;
            }

            $tolerance = $amount * self::SUGGESTION_AMOUNT_TOLERANCE_RATIO;
            if (abs($receipt->suggestedAmount - $amount) > $tolerance) {
                continue;
            }

            // Read from an uploaded receipt rather than typed, so an
            // unreadable one simply is not a candidate.
            $receiptDate = DateInput::fromStorage($receipt->suggestedDate);
            if ($receiptDate === null) {
                continue;
            }

            $daysDiff = (int) $transactionDate->diff($receiptDate)->format('%a');
            if ($daysDiff > self::SUGGESTION_DATE_TOLERANCE_DAYS) {
                continue;
            }

            return $receipt;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|Response
     */
    private function decodeAndAuthorize(Request $request): array|Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $csrf = (string) ($data['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrf)) !== null) {
            return $guard;
        }

        return $data;
    }
}
