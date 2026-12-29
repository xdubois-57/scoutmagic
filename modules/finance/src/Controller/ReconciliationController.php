<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Controller;

use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\MemberService;
use Core\Money\TypedAmount;
use Core\Security\AuthSession;
use Core\Security\Role;
use Modules\Finance\Api\SepaQrCodeInterface;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\FinanceService;
use Modules\Finance\Service\IbanNormalizer;
use Modules\Finance\Service\ReceivableAllocationService;
use Modules\Finance\Service\ReceivableSearchService;
use Modules\Finance\Service\ReconciliationService;
use Twig\Environment;

/**
 * « Paiements à traiter » (`/finance/reconciliation`) — what the automatic
 * matching could not settle on its own, and the gestures that settle it.
 *
 * Every write here goes through Service\ReceivableAllocationService,
 * which is where the account partition and the never-across-two-accounts
 * invariant are enforced. The controller resolves the caller's role and
 * passes it on; it decides nothing itself.
 *
 * Each gesture is journaled here, once it has returned (`allocation_changed`,
 * issue #1455): the service commits under its own locks, a refusal throws
 * before anything is written, and a refused gesture therefore leaves no
 * line. Here rather than in Service\ReceivableAllocationService, whose
 * methods also run inside other callers' transactions (another module's,
 * through the `Api\`): there, returning is not yet committing, while this
 * controller opens no transaction around them.
 */
class ReconciliationController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private ReconciliationService $reconciliation,
        private ReceivableAllocationService $allocations,
        private ExpectedReceivableRepository $receivables,
        private FinanceService $financeService,
        private MemberService $members,
        private ScoutYearResolver $scoutYears,
        private ?SepaQrCodeInterface $sepaQrCode = null,
        /**
         * « Quelle créance ? » answered by typing a name — see
         * searchReceivables(). Null simply leaves the picker with nothing
         * to offer, and the field still accepts an id typed by hand.
         */
        private ?ReceivableSearchService $receivableSearch = null,
        private FinanceJournal $journal = new FinanceJournal()
    ) {
    }

    /**
     * `GET /finance/reconciliation/creances` — the receivables of one
     * account, filtered by what the treasurer typed. JSON, no page.
     *
     * The « Non imputés » form used to ask for a receivable's **id**,
     * with the help text « L'identifiant de la créance, repris dans
     * l'export de la campagne »: leave the page, open a spreadsheet, find
     * the line, come back and type an integer. The page next to it has
     * always answered « quel mouvement ? » by searching, and there is no
     * reason the other half of an imputation should be harder.
     *
     * @param array<string, string> $params
     */
    public function searchReceivables(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->resolveSelectedAccount($role, $request->getQuery('account_id'));

        if ($account === null || $this->receivableSearch === null) {
            return $this->json(['success' => true, 'receivables' => []]);
        }

        $amount = $request->getQuery('near_amount_cents');

        return $this->json([
            'success' => true,
            'receivables' => $this->receivableSearch->search(
                $account->id,
                $role,
                (string) $request->getQuery('q', ''),
                is_numeric($amount) ? (int) $amount : null
            ),
        ]);
    }

    /**
     * GET /finance/reconciliation
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $account = $this->financeService->resolveSelectedAccount($role, $request->getQuery('account_id'));
        $accounts = $this->financeService->getAccountsForUser($role);

        if ($account === null) {
            return $this->render('@finance/reconciliation.html.twig', [
                'accounts' => $accounts,
                'selected_account' => null,
                'view' => null,
                'requested' => null,
                'tab' => 'split',
            ]);
        }

        // The year this session is actually looking at, not the
        // date-computed public one — the same resolution the family view
        // of this very module already uses
        // (Service\FamilyPaymentService), so the two halves of Finances
        // cannot disagree about which year they are counting during a
        // preview or across the 1st of September.
        $scoutYearId = $this->effectiveScoutYearId($role);

        $requestedId = (int) $request->getQuery('transaction_id', 0);
        try {
            $view = $this->reconciliation->build($account->id, $scoutYearId, $role);
            // « Rattacher à une créance → » from a movement's details: the
            // credit is shown on « Non imputés » even when this screen
            // leaves it out on its own (issue #837).
            $requested = $requestedId > 0
                ? $this->reconciliation->attachableCredit($account->id, $requestedId, $role)
                : null;
        } catch (FinanceException) {
            // @catch-unreachable build() and attachableCredit() throw only on an account the viewer may not
            // see, and resolveSelectedAccount() returned this one as visible a few lines up, through the same
            // AccountVisibility and its per-request treasurer scope; only a concurrent edit of the account
            // row between the two reads lands here (reconcileAccount() throws no FinanceException).
            return $this->notFound();
        }

        return $this->render('@finance/reconciliation.html.twig', [
            'accounts' => $accounts,
            'selected_account' => $account,
            'view' => $view,
            'requested' => $requested,
            'tab' => $requested !== null ? 'orphans' : $this->normalizeTab($request->getQuery('tab')),
        ]);
    }

    /**
     * POST /finance/reconciliation/split/{transactionId}
     *
     * The household paid in one go. The site proposed the split; the
     * treasurer confirms it, possibly after correcting an amount.
     *
     * @param array<string, string> $params
     */
    public function applySplit(Request $request, array $params): Response
    {
        $redirect = $this->redirectTarget($request, 'split');
        if (($guard = $this->guardCsrf($request, $redirect)) !== null) {
            return $guard;
        }

        $submitted = $request->getBody('amount', []);
        $transactionId = (int) ($params['transactionId'] ?? 0);
        $actor = AuthSession::getUserAccountId();

        try {
            $amounts = [];
            foreach (is_array($submitted) ? $submitted : [] as $receivableId => $amount) {
                $cents = self::typedCents($amount);
                if ($cents !== 0) {
                    $amounts[(int) $receivableId] = $cents;
                }
            }

            $this->allocations->split($transactionId, $amounts, Role::fromString(AuthSession::getRole()), $actor);
            // One line per share, so every line keeps the shape of a
            // single allocation: one movement, one receivable, one amount.
            foreach ($amounts as $receivableId => $cents) {
                $this->journal->allocationChanged(
                    FinanceJournal::ACTION_SPLIT,
                    $transactionId,
                    $receivableId,
                    $cents,
                    $actor
                );
            }
            FlashMessage::set('success', 'Le virement a été réparti.');
        } catch (FinanceException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($redirect);
    }

    /**
     * POST /finance/reconciliation/attach/{transactionId}
     *
     * A credit nobody's communication matched, attached by hand.
     *
     * @param array<string, string> $params
     */
    public function attach(Request $request, array $params): Response
    {
        $redirect = $this->redirectTarget($request, 'orphans');
        if (($guard = $this->guardCsrf($request, $redirect)) !== null) {
            return $guard;
        }

        $transactionId = (int) ($params['transactionId'] ?? 0);
        $receivableId = (int) $request->getBody('receivable_id', 0);
        $actor = AuthSession::getUserAccountId();

        try {
            $amount = self::typedCents($request->getBody('amount', ''));
            $this->allocations->allocate(
                $transactionId,
                $receivableId,
                $amount,
                Role::fromString(AuthSession::getRole()),
                $actor
            );
            $this->journal->allocationChanged(
                FinanceJournal::ACTION_ALLOCATE,
                $transactionId,
                $receivableId,
                $amount,
                $actor
            );
            FlashMessage::set('success', 'Le paiement a été rattaché.');
        } catch (FinanceException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($redirect);
    }

    /**
     * POST /finance/reconciliation/not-a-receivable/{transactionId}
     *
     * The other way out of « Non imputés »: this credit is no payment for
     * any receivable. Kept, so the next import does not bring it back.
     *
     * @param array<string, string> $params
     */
    public function declareNotAReceivable(Request $request, array $params): Response
    {
        $redirect = $this->redirectTarget($request, 'orphans');
        if (($guard = $this->guardCsrf($request, $redirect)) !== null) {
            return $guard;
        }

        $transactionId = (int) ($params['transactionId'] ?? 0);
        $actor = AuthSession::getUserAccountId();

        try {
            $this->reconciliation->declareNotAReceivable(
                $transactionId,
                Role::fromString(AuthSession::getRole()),
                $actor
            );
            $this->journal->allocationChanged(
                FinanceJournal::ACTION_NOT_A_RECEIVABLE,
                $transactionId,
                null,
                null,
                $actor
            );
            FlashMessage::set('success', 'Ce paiement ne sera plus proposé : il reste visible dans les mouvements.');
        } catch (FinanceException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($redirect);
    }

    /**
     * POST /finance/reconciliation/overpaid/{receivableId}
     *
     * The three answers to a surplus: declare it owed back, put it on
     * another receivable of the household, or leave it alone — which is
     * simply not submitting this form.
     *
     * @param array<string, string> $params
     */
    public function resolveOverpayment(Request $request, array $params): Response
    {
        $redirect = $this->redirectTarget($request, 'overpaid');
        if (($guard = $this->guardCsrf($request, $redirect)) !== null) {
            return $guard;
        }

        $role = Role::fromString(AuthSession::getRole());
        $actor = AuthSession::getUserAccountId();
        $receivableId = (int) ($params['receivableId'] ?? 0);

        try {
            if ((string) $request->getBody('action', '') === 'transfer') {
                $targetId = (int) $request->getBody('target_receivable_id', 0);
                $amount = self::typedCents($request->getBody('amount', ''));
                $this->allocations->transferOverpayment($receivableId, $targetId, $amount, $role, $actor);
                // The surplus is drawn from whichever movements named the
                // first receivable, oldest first: no single movement to name.
                $this->journal->allocationChanged(
                    FinanceJournal::ACTION_TRANSFER,
                    null,
                    $receivableId,
                    $amount,
                    $actor,
                    ['target_receivable_id' => $targetId]
                );
                FlashMessage::set('success', 'Le trop-perçu a été imputé sur une autre créance du foyer.');
            } else {
                $this->allocations->requestRefund($receivableId, $role, $actor);
                $this->journal->allocationChanged(FinanceJournal::ACTION_REFUND, null, $receivableId, null, $actor);
                FlashMessage::set('success', 'Le trop-perçu est marqué à rembourser.');
            }
        } catch (FinanceException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($redirect);
    }

    /**
     * GET /finance/receivables/{id}/qr
     *
     * Full screen, on purpose: the gesture is handing a phone to a parent
     * met after the meeting so they can scan it. Maximum contrast, and
     * the member's own name in view the whole time — a treasurer going
     * through three parents in a row can very easily show the neighbour's
     * receivable.
     *
     * **The QR encodes what is still due, never the original amount.** On
     * a receivable of 45 € with 20 € already in, it asks for 25 €. Asking
     * for 45 € again would manufacture a 20 € surplus — exactly the
     * problem the rest of this screen exists to clear up.
     *
     * @param array<string, string> $params
     */
    public function qr(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $receivable = $this->receivables->findById((int) ($params['id'] ?? 0));
        if ($receivable === null) {
            return $this->notFound();
        }

        $account = $this->financeService->getAccount($receivable->accountId);
        if (!$this->financeService->isAccountVisibleTo($account, $role)) {
            return $this->notFound();
        }
        \assert($account !== null);

        // Refreshed rather than read: the amount on a QR somebody is
        // about to scan is the one thing that must never be stale.
        $settlement = $this->allocations->refreshAndSettle([$receivable])[$receivable->id];
        $remaining = $settlement->amountRemainingCents();

        $png = null;
        if ($this->sepaQrCode !== null && $account->iban !== null && $account->iban !== '' && $remaining > 0) {
            $png = $this->sepaQrCode->generatePng(
                $account->holderName ?? $account->name,
                IbanNormalizer::normalize($account->iban),
                null,
                $remaining,
                $receivable->communication
            );
        }

        $name = null;
        if ($receivable->memberId !== null) {
            $scoutYearId = $this->effectiveScoutYearId(Role::fromString(AuthSession::getRole()));
            $entry = $this->members->findDirectoryEntriesForMembers(
                [$receivable->memberId],
                $scoutYearId
            )[$receivable->memberId] ?? null;
            if ($entry !== null) {
                $name = trim($entry->firstName . ' ' . $entry->lastName);
            }
        }

        return $this->render('@finance/receivable_qr.html.twig', [
            'receivable' => $receivable,
            'settlement' => $settlement,
            'remaining_cents' => $remaining,
            'member_name' => $name,
            'account' => $account,
            // Grouped for READING only — IbanNormalizer::format() must
            // never travel further (ARCHITECTURE.md §8.72).
            'iban_display' => $account->iban !== null
                ? IbanNormalizer::format(IbanNormalizer::normalize($account->iban))
                : null,
            'qr_data_uri' => $png !== null ? 'data:image/png;base64,' . base64_encode($png) : null,
            // The breadcrumb is the site's only back affordance
            // (design.md §7.3), so the way back is a trail entry and
            // never a « Retour » button.
            'breadcrumb_trail' => [$this->originTrail($request)],
        ]);
    }

    /**
     * Where this QR was opened from — a campaign's lines, or the
     * reconciliation screen.
     *
     * @return array{label: string, url: string}
     */
    private function originTrail(Request $request): array
    {
        $campaignId = (int) $request->getQuery('campaign_id', 0);
        if ($campaignId > 0) {
            return ['label' => 'Campagne', 'url' => '/finance/campaigns/' . $campaignId];
        }

        return [
            'label' => 'Paiements à traiter',
            'url' => '/finance/reconciliation?account_id=' . (int) $request->getQuery('account_id', 0),
        ];
    }

    private function redirectTarget(Request $request, string $tab): string
    {
        $accountId = (int) $request->getBody('account_id', 0);

        return '/finance/reconciliation?account_id=' . $accountId . '&tab=' . $tab;
    }

    private function normalizeTab(mixed $tab): string
    {
        return in_array($tab, ['split', 'orphans', 'overpaid', 'cross_account'], true) ? (string) $tab : 'split';
    }

    /**
     * A field left empty is zero. One that cannot be read refuses the whole
     * gesture: counted as zero, it left the page announcing a payment that
     * had not been allocated (#2152).
     *
     * @throws FinanceException
     */
    private static function typedCents(mixed $raw): int
    {
        $raw = is_scalar($raw) ? trim((string) $raw) : '';
        if ($raw === '') {
            return 0;
        }

        return TypedAmount::cents($raw) ?? throw new FinanceException(TypedAmount::refusal($raw));
    }

    /**
     * The year this session is actually looking at — its preview, its
     * staff year, or the public one (Core\ScoutYear\ScoutYearResolver).
     */
    private function effectiveScoutYearId(Role $role): int
    {
        return $this->scoutYears->getEffectiveYear(ScoutYearSession::getPreviewId(), $role)->id;
    }
}
