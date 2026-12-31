<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Security\Role;
use Core\Exception\UserFacingMessage;
use Core\Service\DateInput;
use Modules\Rental\Support;

use Core\Journal\JournalService;
use Modules\Finance\Api\ExpectedReceivableInterface;
use Modules\Finance\Api\FinanceAccountInterface;
use Modules\Finance\Api\PaymentCandidate;
use Modules\Finance\Api\ReceivableMovement;
use Modules\Finance\Api\RefundCandidate;
use Modules\Finance\Api\SepaQrCodeInterface;
use Modules\Finance\Api\StatementImportStatusInterface;
use Modules\Finance\Api\StructuredCommunicationInterface;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\HandTickedPayments;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Payment\SecurityDepositStatus;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Repository\RentalPaymentRepository;
use Modules\Rental\Stay\Settlement;

/**
 * The **only** place `rental` touches money (§6.19, §6.20).
 *
 * Everything here goes through Finance's five public interfaces
 * (ARCHITECTURE.md §7.5) and never near its tables. All five are
 * **nullable**: with Finance disabled — or simply not installed — every
 * method degrades to "no receivable, no QR, nothing raised", and the rest of
 * the module carries on unchanged. A unit that settles its rentals by hand
 * is a perfectly normal unit, and it must not meet a single error page.
 *
 * **One receivable for the whole booking** (§6.19, issue #927): the rental
 * price plus the security deposit, under one structured communication used
 * for the deposit, the balance, the security deposit and any complement.
 * The deposit is a *threshold* on it — "deposit received" means
 * `amount_received >= deposit_amount` — and so is the rest: the receipts
 * are compared, cumulatively, to the deposit and then to the total, and
 * never split between the rental and the security deposit on screen. Two
 * receivables meant two communications, and a renter paying with the wrong
 * one settled the wrong debt.
 *
 * **Raised before the first contract is generated**, so the contract prints
 * the real communication (`communicationForContract()`), and reused for
 * every regeneration, version or modification after it. Its amount then
 * follows the booking: the direct changes made before the first send, the
 * countersigned modification after it (`updateRentalAmount()`), **0** when
 * the booking is refused, cancelled or expires (`abandonAmount()`) and the
 * kept amount once the final settlement is validated (`settleAmount()`).
 * It is never deleted outside the retention purge (`forgetBooking()`):
 * whatever came in for a booking that ended shows as an overpayment, which
 * is what it is.
 *
 * Journal entries carry the reference and the ids, never the renter
 * (SECURITY.md §5).
 */
class RentalPaymentService
{
    /** What Finance records as the origin of these receivables. */
    public const SOURCE_MODULE = 'rental';

    public function __construct(
        private RentalPaymentRepository $paymentRepository,
        private BookingAudit $bookingAudit,
        private JournalService $journal,
        private ?ExpectedReceivableInterface $receivables = null,
        private ?StructuredCommunicationInterface $communications = null,
        private ?SepaQrCodeInterface $sepaQr = null,
        private ?FinanceAccountInterface $accounts = null,
        /**
         * How far the account's money is known (#980, chantier §2.6):
         * « Rapprocher un virement » says when no statement came in since
         * the search starts. Null says nothing about it.
         */
        private ?StatementImportStatusInterface $statementStatus = null,
        /**
         * Finance's receivables, for ERASING a purged booking's only
         * (#1806): given whether or not Finance is enabled, because a
         * disabled module keeps its tables. Never used to create, change
         * or read a receivable — that stays `$receivables`, which a
         * disabled Finance refuses.
         */
        private ?ExpectedReceivableInterface $receivablesForErasure = null
    ) {
    }

    /**
     * Whether Finance is available at all — what the configuration screen
     * asks before offering an account picker, and what every screen asks
     * before showing a payment section.
     */
    public function isAvailable(): bool
    {
        return $this->receivables !== null && $this->communications !== null;
    }

    /**
     * Finance's accounts, for the asset's account picker. Empty when
     * Finance is off, which the template renders as an explanation rather
     * than an empty select.
     *
     * @return array<
     *     int,
     *     array{id: int, name: string, label: string, iban: ?string, holder_name: ?string, section_id: ?int}
     * >
     */
    public function availableAccounts(): array
    {
        return $this->accounts?->getConfiguredAccounts() ?? [];
    }

    public function settingsFor(int $assetId): PaymentSettings
    {
        return $this->paymentRepository->loadSettings($assetId);
    }

    /**
     * @throws RentalException
     */
    public function saveSettings(int $assetId, PaymentSettings $settings): void
    {
        if ($settings->enabled && ($settings->financeAccountId === null || $settings->financeCategoryId === null)) {
            // Half-configured is worse than off: an asset that says
            // "payments on" but can raise nothing looks like it is working.
            //
            // The message names the page and the person, because whoever
            // reads it usually cannot fix it themselves: the account is
            // pinned by unit staff, while this switch belongs to the asset's
            // managers (Controller\RentalConfigController::saveFinanceAccount()).
            throw new RentalException(
                'Aucun compte ou aucune catégorie Finances n\'est encore associé à ce bien : demandez à un '
                . 'chef d\'unité de les choisir depuis « Espace chefs d\'U > Locations ».'
            );
        }

        if ($settings->depositPercentage !== null
            && ($settings->depositPercentage < 0 || $settings->depositPercentage > 100)) {
            throw new RentalException('Un acompte en pourcentage doit être compris entre 0 et 100.');
        }

        foreach ([$settings->depositAmountCents, $settings->securityDepositAmountCents] as $amount) {
            if ($amount !== null && $amount < 0) {
                throw new RentalException('Un montant ne peut pas être négatif.');
            }
        }

        $this->paymentRepository->saveSettings($assetId, $settings);

        $this->journal->log(
            'rental',
            'rental_payment_settings_saved',
            'info',
            'Configuration des paiements enregistrée',
            ['asset_id' => $assetId, 'payments_enabled' => $settings->enabled]
        );
    }

    /**
     * Pin the Finance account this asset's money is expected on, **without
     * touching anything else** — the unit-staff half of the split described
     * in Controller\RentalConfigController::saveFinanceAccount().
     *
     * Reads the stored settings back and replaces one field, rather than
     * taking a whole PaymentSettings: the two screens that write this row
     * own disjoint field sets and neither may blank the other's work. That
     * is the same "every section saves independently" rule the
     * configuration page has always followed, applied across two pages
     * instead of within one.
     *
     * @throws RentalException
     */
    public function saveFinanceAccount(int $assetId, ?int $financeAccountId, ?int $financeCategoryId = null): void
    {
        // Every receivable names its category (issue #838), so an account
        // without one could raise nothing — refused here, where unit staff
        // can still fix it, rather than when a renter is confirmed.
        if ($financeAccountId !== null && $financeCategoryId === null) {
            throw new RentalException(
                'Choisissez aussi la catégorie Finances dans laquelle classer les paiements de ce bien.'
            );
        }

        $this->rewriteSettings(
            $assetId,
            static fn (PaymentSettings $current): PaymentSettings
                => $current->withFinanceAccount($financeAccountId, $financeCategoryId)
        );
    }

    /**
     * Finance's active categories, for the picker beside the account one.
     *
     * @return list<array{id: int, name: string}>
     */
    public function availableCategories(): array
    {
        return $this->accounts?->getCategories() ?? [];
    }

    /**
     * Save everything about the money **except** which account it lands on —
     * the manager half of the same split. The stored account is read back
     * and carried across untouched, so a manager who never sees the picker
     * can never clear it either.
     *
     * @throws RentalException
     */
    public function saveManagedSettings(int $assetId, PaymentSettings $settings): void
    {
        $this->rewriteSettings(
            $assetId,
            static fn (PaymentSettings $current): PaymentSettings
                => $settings->withFinanceAccount($current->financeAccountId, $current->financeCategoryId)
        );
    }

    /**
     * Switches payment tracking on or off for this asset, and nothing else
     * (issue #1355, D11) — the deposit, the deadlines, the security
     * deposit, the account and the category stay as stored. Switching it on
     * is refused while no account or category is pinned; the refusal says
     * where they are pinned.
     *
     * Returns the configuration now stored, so the screen can show the
     * state actually saved.
     *
     * @throws RentalException
     */
    public function saveTracking(int $assetId, bool $enabled): PaymentSettings
    {
        if ($enabled && !$this->isAvailable()) {
            throw new RentalException(
                'Le suivi des paiements par le site n\'est pas disponible sur cette installation.'
            );
        }

        $check = static function (PaymentSettings $current) use ($enabled): PaymentSettings {
            // Read under the lock: an account unpinned a moment ago must
            // not be switched on against.
            if ($enabled && ($current->financeAccountId === null || $current->financeCategoryId === null)) {
                throw new RentalException(
                    'Le site doit savoir sur quel compte les virements arrivent : associez d\'abord un compte et '
                    . 'une catégorie dans « Biens à louer › Compte des paiements ».'
                );
            }

            return $current->withTracking($enabled);
        };

        return $this->rewriteSettings($assetId, $check);
    }

    /**
     * Saves the deposit and the two deadlines, and nothing else (issue
     * #1355, D11). Works with Finance off too (D12): the contract states
     * them whatever tracks the money.
     *
     * @throws RentalException
     */
    public function saveDepositTerms(
        int $assetId,
        DepositMode $depositMode,
        ?int $depositAmountCents,
        ?int $depositPercentage,
        ?int $depositDueDays,
        ?int $balanceDueDays
    ): void {
        $this->rewriteSettings(
            $assetId,
            static fn (PaymentSettings $current): PaymentSettings => $current->withDepositTerms(
                $depositMode,
                $depositAmountCents,
                $depositPercentage,
                $depositDueDays,
                $balanceDueDays
            )
        );
    }

    /**
     * Saves the security deposit, and nothing else (issue #1355, D11).
     * Works with Finance off too (D12).
     *
     * @throws RentalException
     */
    public function saveSecurityDeposit(int $assetId, bool $enabled, ?int $amountCents): void
    {
        if ($enabled && ($amountCents === null || $amountCents <= 0)) {
            throw new RentalException('Indiquez le montant de la caution demandée.');
        }

        $this->rewriteSettings(
            $assetId,
            static fn (PaymentSettings $current): PaymentSettings
                => $current->withSecurityDeposit($enabled, $amountCents)
        );
    }

    /**
     * Reads the stored settings, applies `$change`, saves the result — all
     * under the asset lock (#1429 review).
     *
     * **Every writer of this row goes through here.** Each one owns a part
     * of the row and carries the rest across from what it read, so two of
     * them interleaving without the lock — a tracking switch and a security
     * deposit saved in the same second, both reading « tracking off » —
     * would let the second write back the first one's stale half, and both
     * would report success. Under the lock the second reads what the first
     * wrote. The lock is re-entrant, so a caller already holding it joins.
     *
     * @param callable(PaymentSettings): PaymentSettings $change
     * @throws RentalException from `$change` or the save, nothing written
     */
    private function rewriteSettings(int $assetId, callable $change): PaymentSettings
    {
        $rewrite = function () use ($assetId, $change): PaymentSettings {
            $updated = $change($this->paymentRepository->loadSettings($assetId));
            $this->saveSettings($assetId, $updated);

            return $updated;
        };

        return $this->paymentRepository->withAssetLocked($assetId, $rewrite);
    }

    // ── The booking's receivable ────────────────────────────────────────

    /**
     * Raises the booking's single receivable — rental price plus security
     * deposit — or returns the one already raised.
     *
     * **Idempotent, and reuse never moves anything**: called again on a
     * booking that already has a receivable, it returns that one untouched.
     * A second communication would orphan every transfer the renter already
     * made, and the amount is kept in step by the gestures that change it
     * (`updateRentalAmount()`, `abandonAmount()`, `settleAmount()`), not by
     * whoever happens to ask for the receivable next.
     *
     * Returns null, raising nothing, when Finance is unavailable or the
     * asset has payments off. That is the nullable dependency working, not
     * a failure.
     *
     * @throws RentalException when payments are on but nothing could be
     *   raised: no price yet, or Finance refused.
     */
    public function ensureReceivable(
        RentalBooking $booking,
        PaymentSettings $settings,
        ?int $actorMemberId = null
    ): ?int {
        if (!$this->isAvailable() || !$settings->canRaiseReceivables()) {
            return null;
        }

        // Under the asset's lock, re-reading the link inside it: two
        // managers generating the first contract together would otherwise
        // both read « none yet », both raise one, and the link would keep
        // only the last — one contract printing the communication of a
        // receivable the booking no longer points at. Re-entrant, so a
        // caller already holding the lock (confirmation) simply runs.
        return $this->paymentRepository->withAssetLocked(
            $booking->assetId,
            fn(): ?int => $this->raiseOrReuse($booking, $settings)
        );
    }

    /**
     * `ensureReceivable()`'s body, run under the asset's lock.
     *
     * @throws RentalException
     */
    private function raiseOrReuse(RentalBooking $booking, PaymentSettings $settings): ?int
    {
        $existing = $this->paymentRepository->loadBookingPayment($booking->id) ?? [];
        $receivableId = $existing['rental_receivable_id'] ?? null;
        if (is_int($receivableId)) {
            return $receivableId;
        }

        $rentalCents = $booking->effectiveTotalCents();
        if ($rentalCents === null) {
            throw new RentalException(
                "Cette réservation n'a pas encore de prix : impossible de demander un paiement."
            );
        }

        $securityCents = $settings->securityDepositAmount();
        $totalCents = $rentalCents + ($securityCents ?? 0);

        if ($this->communications === null) {
            return null;
        }

        try {
            [$communication, $receivableId] = $this->communications->issue(
                fn (string $new): ?int => $this->receivables?->createReceivable(
                    self::SOURCE_MODULE,
                    $booking->id,
                    (int) $settings->financeAccountId,
                    $totalCents,
                    $new,
                    // The label may identify the payer, and Finance encrypts it
                    // for exactly that reason — so the reference alone would be
                    // needlessly opaque to whoever reconciles the account.
                    $booking->reference . ' — ' . $booking->renterName,
                    (int) $settings->financeCategoryId
                )
            );
        } catch (\Throwable $e) {
            // Finance's own refusals are written for the person in front of
            // this booking and must survive; anything else is about its
            // internals and has nothing to say here. UserFacingMessage
            // decides which from the class alone, without catching
            // Finance\Api\FinanceException by name (ARCHITECTURE.md §7.5).
            throw new RentalException(
                UserFacingMessage::from(
                    $e,
                    "La créance de cette location n'a pas pu être créée dans les Finances — "
                    . 'vérifiez le compte financier configuré pour les locations, puis réessayez.'
                ),
                0,
                $e
            );
        }

        if ($receivableId === null) {
            return null;
        }

        $this->paymentRepository->linkReceivable(
            $booking->id,
            $receivableId,
            $communication,
            $settings->depositFor($rentalCents),
            $securityCents
        );

        $this->journal->log(
            'rental',
            'rental_receivable_created',
            'info',
            'Créance de location créée pour ' . $booking->reference,
            ['booking_id' => $booking->id, 'amount_cents' => $totalCents]
        );

        return $receivableId;
    }

    /**
     * The structured communication a contract about to be generated prints
     * — raising the receivable first if it does not exist yet (issue #927).
     *
     * Null only in the explicit degraded mode: Finance not available, or
     * payments off on this asset. Then the contract prints « — » and the
     * Finances page says the payments are followed outside the site.
     *
     * **Payments on and no communication is never an outcome**: the
     * generation is refused with the reason instead, because a contract
     * that went out without a communication cannot be corrected afterwards
     * — the renter pays against what they were sent.
     *
     * @throws RentalException
     */
    public function communicationForContract(
        RentalBooking $booking,
        PaymentSettings $settings,
        ?int $actorMemberId = null
    ): ?string {
        if (!$this->isAvailable() || !$settings->enabled) {
            return null;
        }

        // A communication already linked is the one every later version
        // prints, whatever has happened to the asset's account or category
        // since: the renter may already have paid against it.
        $linked = $this->paymentRepository->loadBookingPayment($booking->id);
        if (($linked['rental_receivable_id'] ?? null) !== null
            && is_string($linked['rental_communication'] ?? null)
            && $linked['rental_communication'] !== ''
        ) {
            return $linked['rental_communication'];
        }

        $refusal = 'Le contrat n\'a pas été généré : un contrat ne part jamais sans la communication '
            . 'structurée des paiements, et la créance de cette location n\'a pas pu être créée. ';

        if (!$settings->canRaiseReceivables()) {
            throw new RentalException(
                $refusal . 'Aucun compte ou aucune catégorie Finances n\'est associé à ce bien : demandez à '
                . 'un chef d\'unité de les choisir depuis « Espace chefs d\'U > Locations ».'
            );
        }

        try {
            $receivableId = $this->ensureReceivable($booking, $settings, $actorMemberId);
        } catch (RentalException $e) {
            throw new RentalException($refusal . $e->getMessage(), 0, $e);
        }

        $communication = $receivableId !== null
            ? ($this->paymentRepository->loadBookingPayment($booking->id)['rental_communication'] ?? null)
            : null;
        if ($communication === null || $communication === '') {
            throw new RentalException(
                $refusal . 'Vérifiez le compte financier configuré pour les locations, puis réessayez.'
            );
        }

        return $communication;
    }

    /**
     * Moves the receivable to a new rental price, the security deposit
     * snapshotted with it added on top — **same receivable, same
     * communication, every match kept**.
     *
     * The method a changed price calls: a direct change before the first
     * contract was sent, and the countersignature of a modification after
     * it (issue #927). A modification still being prepared changes nothing
     * here — only its countersignature does. The deposit threshold follows
     * the new price when it is a percentage of it.
     *
     * Refuses to drop below what has already come in unless the caller says
     * it means to create an overpayment — the guard lives in Finance, and
     * this only translates its refusal into the module's own exception.
     * Does nothing when no receivable was ever raised.
     *
     * @throws RentalException
     */
    public function updateRentalAmount(
        RentalBooking $booking,
        PaymentSettings $settings,
        int $rentalTotalCents,
        bool $allowOverpayment = false,
        ?int $actorMemberId = null
    ): void {
        $payment = $this->paymentRepository->loadBookingPayment($booking->id);
        if ($payment === null || $payment['rental_receivable_id'] === null || $this->receivables === null) {
            return;
        }

        $totalCents = $rentalTotalCents + ($payment['security_deposit_amount_cents'] ?? 0);
        // A countersigned modification has changed the booking for good:
        // its amount is pending until Finance has it, so a failure — or an
        // interrupted request — is offered again rather than lost (#1966,
        // N7). A direct change, which may not drop below what came in, is
        // a refusal to show, not something to retry.
        if ($allowOverpayment) {
            $this->paymentRepository->recordPendingReceivable($booking->id, $totalCents, new \DateTimeImmutable());
        }
        $this->moveAmount($payment['rental_receivable_id'], $totalCents, $allowOverpayment);
        if ($allowOverpayment && $this->confirmedAmount($payment['rental_receivable_id']) === $totalCents) {
            $this->paymentRepository->clearPendingReceivable($booking->id);
        }

        $this->paymentRepository->updateDepositAmount($booking->id, $settings->depositFor($rentalTotalCents));

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PRICE_CHANGED,
            null,
            Support::euros($totalCents),
            'Créance mise à jour',
            $actorMemberId
        );
    }

    /**
     * Brings the receivable to **0** for a booking refused, cancelled or
     * expired (issue #927) — with `allowBelowReceived`, because anything
     * already received is now owed back and must show as an overpayment.
     * The receivable and its communication stay: a transfer still arriving
     * later must find the booking it was meant for.
     *
     * Never throws. The status change it follows has committed and is
     * true; a Finance failure is journaled, written into the booking's
     * history, and kept pending (`pendingReceivable()`, #1966 D12 a): the
     * booking goes on « À traiter » and its page offers « Réessayer ».
     *
     * Returns whether Finance now reads 0 — or there was nothing to move.
     * Only that answer may say « ramenée à 0 € ».
     */
    public function abandonAmount(RentalBooking $booking, ?int $actorMemberId = null): bool
    {
        return $this->bringTo($booking, 0, 'Créance ramenée à 0 : la réservation est abandonnée', $actorMemberId);
    }

    /**
     * Marks the receivable as due to reach $cents BEFORE anything moves
     * it — called inside the transaction of the decision that makes it so
     * (an abandon), so a request interrupted between that commit and the
     * call to Finance still leaves the booking on « À traiter » (#1966,
     * N8). Does nothing without a receivable.
     */
    public function expectReceivableAt(int $bookingId, int $cents): void
    {
        $payment = $this->paymentRepository->loadBookingPayment($bookingId);
        if ($payment === null || $payment['rental_receivable_id'] === null || $this->receivables === null) {
            return;
        }

        $this->paymentRepository->recordPendingReceivable($bookingId, $cents, new \DateTimeImmutable());
    }

    /**
     * The amount Finance has not confirmed for this booking, and since
     * when — null when nothing is pending (#1966, D12 a).
     *
     * @return array{cents: int, since: string}|null
     */
    public function pendingReceivable(RentalBooking $booking): ?array
    {
        return $this->paymentRepository->pendingReceivable($booking->id);
    }

    /**
     * The same for a list of bookings, in one query — « À traiter ».
     *
     * @param list<int> $bookingIds
     * @return array<int, int>
     */
    public function pendingReceivables(array $bookingIds): array
    {
        return $this->paymentRepository->pendingReceivables($bookingIds);
    }

    /**
     * « Réessayer » (#1966, D12 a): asks Finance again for the pending
     * amount. Idempotent — nothing pending, nothing done, true; the same
     * amount asked twice is the same receivable. Returns whether Finance
     * now reads it.
     */
    public function retryPendingReceivable(RentalBooking $booking, ?int $actorMemberId = null): bool
    {
        $pending = $this->paymentRepository->pendingReceivable($booking->id);
        if ($pending === null) {
            return true;
        }

        return $this->bringTo(
            $booking,
            $pending['cents'],
            'Créance mise à jour dans les Finances après un nouvel essai',
            $actorMemberId
        );
    }

    /**
     * Brings the receivable to the amount the final settlement keeps —
     * agreed rental, consumptions and charged damage, less any goodwill
     * gesture — once that settlement is validated (issue #927). What was
     * received beyond it, the security deposit to give back first, then
     * shows as an overpayment; a damage dearer than the deposit leaves a
     * balance still due on the same communication (#980). The booking's
     * agreed price is not touched: the settlement sits beside it.
     *
     * $withheldCents is what that settlement keeps of the security deposit,
     * derived from the money at validation (`SettlementCalculator::
     * securityDepositAtSettlement()`, #980). Stored on the booking, it is
     * how statusFor() knows the settlement was validated and what the
     * deposit's end is once nothing is owed back: kept whole, kept in part,
     * or given back (chantier #927, §2.6). Null — a caller that does not
     * say — stores nothing.
     *
     * Never throws, for the reason `abandonAmount()` gives, and answers
     * the same way: whether Finance now reads the kept amount.
     */
    public function settleAmount(
        RentalBooking $booking,
        int $keptCents,
        ?int $actorMemberId = null,
        ?int $withheldCents = null
    ): bool {
        if ($withheldCents !== null && $this->receivableIdOf($booking) !== null) {
            $this->paymentRepository->recordSettledWithholding($booking->id, max(0, $withheldCents));
        }

        return $this->bringTo(
            $booking,
            max(0, $keptCents),
            'Créance ramenée au montant conservé par le décompte final',
            $actorMemberId
        );
    }

    /**
     * The first contract went out at $sentAt: the deposit's deadline is
     * set from it (`depositDueDays` after), **once** — a later send never
     * moves it (issue #927). A replacement contract that raises the deposit
     * beyond what came in states a new one, applied at its countersignature
     * (replacementDepositDueDate(), issue #2216).
     *
     * Stored whether or not a receivable exists yet, so a booking whose
     * payments are switched on later still knows when its deposit was due.
     */
    public function contractSent(RentalBooking $booking, PaymentSettings $settings, \DateTimeImmutable $sentAt): void
    {
        // Only when none is set: a later send of a contract does not move
        // the deadline. A replacement contract that raises the deposit
        // carries its own (replacementDepositDueDate(), #2216).
        $due = $settings->depositDueDate($sentAt);
        if ($due === null) {
            return;
        }

        $this->paymentRepository->setDepositDueDateIfUnset($booking->id, $due);
    }

    /**
     * The deposit's new deadline for a replacement contract sent at
     * $sentAt (issue #2216) — or null, which leaves the first one standing.
     *
     * Only when the contract RAISES the deposit and what was counted —
     * Finance's receipts and the steps ticked by hand — does not cover the
     * new one: $sentAt plus the asset's `depositDueDays`, brought back to
     * the balance's date when it would fall after it; when that date has
     * already passed at the send, the send plus the delay stands, never
     * past the arrival. Null for an asset with no deposit delay: it never
     * had a deadline.
     */
    public function replacementDepositDueDate(
        RentalBooking $booking,
        PaymentSettings $settings,
        RentalBooking $terms,
        \DateTimeImmutable $sentAt
    ): ?string {
        $newTotal = $terms->effectiveTotalCents();
        $newDeposit = $newTotal !== null ? $settings->depositFor($newTotal) : null;
        $due = $settings->depositDueDate($sentAt);
        if ($newDeposit === null || $due === null) {
            return null;
        }

        $status = HandTickedPayments::forRenter($this->statusFor($booking, $settings));
        // Without a receivable (payments or Finance off) the deposit of the
        // booking's current total is the baseline: an unchanged deposit
        // keeps its first deadline.
        $oldTotal = $booking->effectiveTotalCents();
        $oldDeposit = $status['deposit_cents'] ?? ($oldTotal !== null ? $settings->depositFor($oldTotal) : null);
        $covered = (int) $status['rental_counted_cents'] >= $newDeposit;
        if ((is_int($oldDeposit) && $newDeposit <= $oldDeposit) || $covered) {
            return null;
        }

        $balanceDue = $settings->balanceDueDate($terms->arrivalDate);
        if ($balanceDue !== null && $due > $balanceDue) {
            return $balanceDue >= $sentAt->format('Y-m-d') ? $balanceDue : min($due, $terms->arrivalDate);
        }

        return $due;
    }

    /**
     * A countersigned replacement contract's deadline for the deposit
     * (issue #2216) becomes the booking's.
     */
    public function applyDepositDueDate(RentalBooking $booking, string $dueDate): void
    {
        $this->paymentRepository->setDepositDueDate($booking->id, $dueDate);
    }

    /**
     * What a contract states about paying (issue #977, annex 8.1 of the
     * Walloon tourism code, point 8): the number of the account the renter
     * pays on, its holder, and the deposit's deadline once the first send
     * has set it.
     *
     * The account pinned on the asset, through Finance's `Api\` interface
     * and nothing else; `iban` and `holder` are null without Finance or
     * without a pinned account, and `iban` alone when the account has none
     * — the contract then says so rather than print a blank.
     * `deposit_due_date` is null until a contract has been sent.
     *
     * @return array{iban: ?string, holder: ?string, deposit_due_date: ?string}
     */
    public function contractTerms(RentalBooking $booking, PaymentSettings $settings): array
    {
        $account = $this->accountById($settings->financeAccountId);
        $iban = null;
        $holder = null;
        if ($account !== null) {
            $named = trim((string) ($account['holder_name'] ?? ''));
            $holder = $named !== '' ? $named : $account['name'];
            $rawIban = (string) preg_replace('/\s+/', '', strtoupper((string) ($account['iban'] ?? '')));
            $iban = $rawIban !== '' ? trim(chunk_split($rawIban, 4, ' ')) : null;
        }

        $due = $this->paymentRepository->loadBookingPayment($booking->id)['deposit_due_date'] ?? null;

        return [
            'iban' => $iban,
            'holder' => $holder,
            'deposit_due_date' => is_string($due) && $due !== '' ? $due : null,
        ];
    }

    /** The IBAN of the account pinned on an asset, or null. */
    public function accountIbanFor(int $assetId): ?string
    {
        return $this->accountById($this->settingsFor($assetId)->financeAccountId)['iban'] ?? null;
    }

    // ── Reading where the money is ──────────────────────────────────────

    /**
     * What is owed, what has arrived, and which stage that puts the booking
     * at (§6.19).
     *
     * Every stage is a **threshold on the cumulative receipts**, compared
     * live — the deposit first, then the total, the security deposit
     * included — rather than a stored flag: it can never disagree with the
     * bank statement, and no scheduled task has to keep it in step. Nothing
     * is split between the rental and the security deposit: one
     * communication, one running total.
     *
     * `total_cents` is what the receivable expects — rental plus security
     * deposit, 0 once the booking was abandoned, the kept amount after a
     * validated settlement — and `overpaid_cents` what came in beyond it
     * and has not gone back yet: the refunds Finance reconciled are
     * deducted (`refunded_cents`), so a deposit given back reads 0 there.
     *
     * @return array{
     *   available: bool, enabled: bool,
     *   total_cents: ?int, rental_cents: ?int, received_cents: int, remaining_cents: int, overpaid_cents: int,
     *   refunded_cents: int, tracked: bool,
     *   deposit_cents: ?int, deposit_received: bool, fully_paid: bool,
     *   communication: ?string, deposit_due_date: ?string, balance_due_date: ?string,
     *   hand_ticked: array<string, int>, hand_ticked_cents: int, settled: bool,
     *   abandoned_debt_cents: int, abandoned_debt_paid_cents: int,
     *   security_deposit: array{
     *     status: SecurityDepositStatus, amount_cents: ?int, received_cents: int, due_date: ?string,
     *     returned_cents: ?int, withheld_cents: ?int, returned_at: ?string, note: ?string
     *   }
     * }
     */
    public function statusFor(RentalBooking $booking, PaymentSettings $settings): array
    {
        $payment = $this->paymentRepository->loadBookingPayment($booking->id) ?? [];
        $depositStatus = $payment['security_deposit_status'] ?? SecurityDepositStatus::NONE;
        $receivableId = $payment['rental_receivable_id'] ?? null;

        $rentalCents = $booking->effectiveTotalCents();
        // The snapshot once a receivable exists, the asset's setting until
        // then: a deposit changed on the asset afterwards does not rewrite
        // what a renter was asked.
        $securityAmountCents = $receivableId !== null
            ? ($payment['security_deposit_amount_cents'] ?? null)
            : $settings->securityDepositAmount();

        $refundedCents = 0;
        $standing = null;
        if ($receivableId !== null) {
            // The refund side too (chantier #927, §2.6): what went back is
            // no longer owed back, and what is still owed back is what the
            // Finances page offers to refund.
            $standing = $this->receivables?->getReceivableStanding(self::SOURCE_MODULE, $receivableId);
            if ($standing !== null) {
                $totalCents = $standing->amountDueCents;
                $receivedCents = $standing->amountReceivedCents;
                $refundedCents = $standing->amountRefundedCents;
            } else {
                $amounts = $this->receivableAmounts($receivableId);
                $totalCents = $amounts['amount_due'];
                $receivedCents = $amounts['amount_received'];
            }
        } else {
            $totalCents = $rentalCents !== null ? $rentalCents + ($securityAmountCents ?? 0) : null;
            $receivedCents = 0;
        }

        $depositCents = $payment['deposit_amount_cents'] ?? null;
        $fullyPaid = $totalCents !== null && $totalCents > 0 && $receivedCents >= $totalCents;

        // "Reçue" is DERIVED from the account, like `deposit_received`: the
        // security deposit is in hand once the AGREED total — rental plus
        // deposit — has come in, since it is due with the balance and
        // nothing splits the receipts. Against the agreed total, never the
        // receivable's live amount: an abandoned booking's receivable is at
        // 0 and a settled one's at the kept amount, and neither gives the
        // renter's deposit back. Only the outstanding state is derived —
        // once it was recorded held (abandonAmount(), settleAmount()) or a
        // manager moved it on, what was recorded stands.
        // A debt written off at the closure (#2216, part B): a payment that
        // arrives afterwards pays it first, up to the amount given up, and
        // only what goes beyond is owed back. Read here, from the closing
        // settlement, so that the renter's page is right before the daily
        // pass raises the receivable (collectAbandonedDebtsPaidLate()).
        $abandonedDebt = $standing !== null ? $this->paymentRepository->abandonedDebt($booking->id) : null;
        $abandonedDebtPaidCents = $abandonedDebt !== null
            ? self::abandonedDebtPaid($abandonedDebt, $receivedCents - $refundedCents)
            : 0;

        // Once the booking was closed on a written-off debt, the security
        // deposit's fate was decided by that closure: money paid later pays
        // the debt, and never makes a deposit that was not paid « reçue ».
        if ($depositStatus === SecurityDepositStatus::TO_RECEIVE && $abandonedDebt === null
            && self::agreedTotalReached($rentalCents, $securityAmountCents, $receivedCents)
        ) {
            $depositStatus = SecurityDepositStatus::RECEIVED;
        }
        $overpaidCents = $standing !== null
            ? $standing->amountOverpaidCents
            : ($totalCents !== null ? max(0, $receivedCents - $totalCents) : 0);
        if ($abandonedDebt !== null) {
            // What the receivable does not count yet of the debt paid.
            $notYetRaised = max(0, $abandonedDebt['kept_cents'] + $abandonedDebtPaidCents - (int) $totalCents);
            $overpaidCents = max(0, $overpaidCents - $notYetRaised);
        }

        // The deposit's end is DERIVED from the account as well (§2.6),
        // once it was held and nothing is owed back any more. After a
        // validated settlement — whose withholding settleAmount() stored —
        // it is what that settlement kept: the whole deposit (no refund is
        // due at all), part of it with the rest refunded, or none with all
        // of it refunded. Without a settlement — an abandoned booking — a
        // refund on a receivable that no longer asks for the deposit gives
        // it back. Never before either: a renter who paid ten euros too
        // much and got them back has not been given their deposit back.
        $derivedReturnedCents = null;
        $settledWithheld = $payment['security_deposit_withheld_cents'] ?? null;
        if ($standing !== null && $depositStatus->isHeld() && $overpaidCents === 0
            && $securityAmountCents !== null && $securityAmountCents > 0
        ) {
            if (is_int($settledWithheld)) {
                $withheld = min($settledWithheld, $securityAmountCents);
                if ($withheld >= $securityAmountCents || $refundedCents > 0) {
                    $derivedReturnedCents = $securityAmountCents - $withheld;
                    $depositStatus = SecurityDepositStatus::afterReturn($securityAmountCents, $derivedReturnedCents);
                }
            } elseif ($refundedCents > 0 && $rentalCents !== null
                && $standing->amountDueCents < $rentalCents + $securityAmountCents
            ) {
                $derivedReturnedCents = $securityAmountCents;
                $depositStatus = SecurityDepositStatus::RETURNED;
            }
        }
        $depositHeld = $depositStatus->isHeld() || $depositStatus->isSettled();

        // Once a settlement is validated the stay is over, and the balance
        // date the settings count before the arrival is in the past: what
        // is still due falls due thirty days after the latest validation
        // (#980, chantier §2.5, Q13). Every reader follows from here — the
        // renter's next step, the milestones, the reminders, the payment
        // instructions — and the security deposit's date with it.
        $settledAt = DateInput::fromStorage($this->paymentRepository->latestSettlementValidatedAt($booking->id));
        $balanceDueDate = $settledAt !== null
            ? Settlement::balanceDueAfter($settledAt)->format('Y-m-d')
            : $settings->balanceDueDate($booking->arrivalDate);

        // The payment steps ticked by hand (#2216): beside Finance's
        // figures, never in them — HandTickedPayments::forRenter() is what
        // deducts them from what the renter is asked.
        $handTicked = HandTickedPayments::counted(
            $this->paymentRepository->handTickedPayments($booking->id),
            $receivedCents,
            $depositCents,
            $totalCents,
            // Settled, the total is what the unit keeps: no security
            // deposit on top of it any more.
            $settledAt !== null ? null : $securityAmountCents
        );

        return [
            'available' => $this->isAvailable(),
            'enabled' => $settings->enabled,
            'total_cents' => $totalCents,
            'rental_cents' => $rentalCents,
            'received_cents' => $receivedCents,
            'remaining_cents' => $standing !== null
                ? $standing->amountRemainingCents
                : max(0, ($totalCents ?? 0) - $receivedCents),
            'overpaid_cents' => $overpaidCents,
            // What has already gone back to the renter: debits carrying the
            // communication, or reconciled from the booking (§2.6).
            'refunded_cents' => $refundedCents,
            // Whether Finances follows this booking's money: a receivable
            // exists and Finance answers for it. The security deposit's
            // return is then a bank transfer the account shows, and the
            // manual form is not offered.
            'tracked' => $receivableId !== null && $this->receivables !== null,
            'deposit_cents' => $depositCents,
            // The threshold, compared live. Never a stored "deposit paid"
            // flag: that would spend part of its life disagreeing with the
            // account.
            'deposit_received' => $depositCents !== null && $receivedCents >= $depositCents,
            'fully_paid' => $fullyPaid,
            'communication' => $payment['rental_communication'] ?? null,
            'deposit_due_date' => $payment['deposit_due_date'] ?? null,
            'balance_due_date' => $balanceDueDate,
            'hand_ticked' => $handTicked,
            'hand_ticked_cents' => array_sum($handTicked),
            // A settlement is validated: the total is what the unit keeps.
            'settled' => $settledAt !== null,
            // The debt written off at the closure, and what of it was paid
            // since (#2216): never « à rembourser ».
            'abandoned_debt_cents' => $abandonedDebt['unrecovered_cents'] ?? 0,
            'abandoned_debt_paid_cents' => $abandonedDebtPaidCents,
            'security_deposit' => [
                'status' => $depositStatus,
                'amount_cents' => $securityAmountCents,
                // All or nothing, from the same threshold as the balance:
                // never an allocation of the receipts between two debts.
                'received_cents' => $depositHeld ? (int) ($securityAmountCents ?? 0) : 0,
                'due_date' => $securityAmountCents !== null ? $balanceDueDate : null,
                'returned_cents' => $derivedReturnedCents ?? ($payment['security_deposit_returned_cents'] ?? null),
                'withheld_cents' => $payment['security_deposit_withheld_cents'] ?? null,
                'returned_at' => $payment['security_deposit_returned_at'] ?? null,
                'note' => $payment['security_deposit_note'] ?? null,
            ],
        ];
    }

    /**
     * What of a debt written off at the closure has been paid since: what
     * came in beyond what the closing settlement kept, up to the amount
     * given up.
     *
     * @param array{kept_cents: int, unrecovered_cents: int} $abandonedDebt
     */
    private static function abandonedDebtPaid(array $abandonedDebt, int $netReceivedCents): int
    {
        return min($abandonedDebt['unrecovered_cents'], max(0, $netReceivedCents - $abandonedDebt['kept_cents']));
    }

    /**
     * The daily pass of part B of #2216: a debt written off at the closure
     * and paid since raises the booking's receivable by what was paid of
     * it — the same receivable, the same communication — so that Finance
     * no longer offers it as a surplus to refund. Idempotent: a receivable
     * already at the amount is left alone. The booking stays closed, its
     * closing settlement and reason as they are; its history notes the
     * late payment. Each booking is its own failure boundary: one that
     * cannot be read is journaled and the pass goes on. Returns how many
     * receivables moved.
     */
    public function collectAbandonedDebtsPaidLate(): int
    {
        if ($this->receivables === null) {
            return 0;
        }

        $moved = 0;
        foreach ($this->paymentRepository->bookingsWithAbandonedDebt() as $bookingId) {
            try {
                $moved += $this->collectAbandonedDebt($bookingId) ? 1 : 0;
            } catch (\Throwable $e) {
                // Retried by the next pass; the renter's page is right
                // meanwhile, statusFor() counting the debt paid itself.
                $this->journal->log(
                    'rental',
                    'rental_abandoned_debt_not_collected',
                    'warning',
                    'Dette abandonnée payée après la clôture non reportée dans les Finances',
                    ['booking_id' => $bookingId, 'error' => $e::class]
                );
            }
        }

        return $moved;
    }

    /**
     * Brings one closed booking's receivable to what its closing settlement
     * kept plus what has been paid since of the debt written off — up when
     * a payment came in, back down when one was detached. A receivable
     * that is not within that range was not moved by this pass, and is
     * left alone. Returns whether it moved.
     *
     * @throws RentalException when Finance refuses the amount
     */
    private function collectAbandonedDebt(int $bookingId): bool
    {
        $receivableId = $this->paymentRepository->loadBookingPayment($bookingId)['rental_receivable_id'] ?? null;
        $abandonedDebt = $this->paymentRepository->abandonedDebt($bookingId);
        if ($this->receivables === null || !is_int($receivableId) || $abandonedDebt === null) {
            return false;
        }
        $standing = $this->receivables->getReceivableStanding(self::SOURCE_MODULE, $receivableId);
        if ($standing === null) {
            return false;
        }

        $paid = self::abandonedDebtPaid(
            $abandonedDebt,
            $standing->amountReceivedCents - $standing->amountRefundedCents
        );
        $target = $abandonedDebt['kept_cents'] + $paid;
        $due = $standing->amountDueCents;
        if ($target === $due || $due < $abandonedDebt['kept_cents']
            || $due > $abandonedDebt['kept_cents'] + $abandonedDebt['unrecovered_cents']
        ) {
            return false;
        }

        $this->moveAmount($receivableId, $target, true);
        $this->bookingAudit->record(
            $bookingId,
            BookingAudit::PAYMENT_RECORDED,
            Support::euros($due),
            Support::euros($target),
            $target > $due
                ? 'Dette abandonnée payée après la clôture : ' . Support::euros($paid)
                : 'Versement retiré : dette abandonnée payée après la clôture ramenée à ' . Support::euros($paid),
            null
        );

        return true;
    }

    /**
     * Before a refund is offered or reconciled on a closed booking, the
     * debt paid late is brought into its receivable, so that Finance's
     * surplus is the one the page shows (#2216) rather than the one the
     * next daily pass would leave.
     *
     * @throws RentalException when it could not be
     */
    private function collectBeforeRefund(RentalBooking $booking): void
    {
        if ($this->paymentRepository->abandonedDebt($booking->id) === null) {
            return;
        }
        try {
            $this->collectAbandonedDebt($booking->id);
        } catch (\Throwable $e) {
            throw new RentalException(
                "Le montant à percevoir n'a pas pu être mis à jour dans les Finances — rechargez la page et réessayez.",
                0,
                $e
            );
        }
    }

    /**
     * A SEPA QR for the amount that is actually due **at this stage**: the
     * deposit while it is outstanding, the remaining balance — security
     * deposit included — afterwards (§6.19).
     *
     * Null whenever anything needed is missing — Finance off, no account,
     * no IBAN, nothing left to pay. The caller renders nothing rather than
     * a broken image.
     */
    public function sepaQrPng(RentalBooking $booking, PaymentSettings $settings): ?string
    {
        $instructions = $this->instructionsFrom($booking, $settings, $this->statusFor($booking, $settings));

        return $instructions['qr_png'] ?? null;
    }

    /**
     * How to pay, as the renter and the manager read it (chantier #927,
     * §2.4): beneficiary, IBAN, the one communication, the amount due at
     * this stage with its deadline, and the SEPA QR of that transfer.
     *
     * Null until there is something to pay against — Finance unavailable,
     * payments off, or no receivable raised yet (it is raised with the
     * first contract). Present otherwise even with nothing due: the page
     * then says so, and still shows the communication a later complement
     * would carry. `iban` and `qr_data_uri` are null when the account has
     * no IBAN, `qr_data_uri` too when nothing is due now.
     *
     * The account is the one pinned on the asset; nothing else of Finance's
     * account list is handed to a template.
     *
     * @param array<string, mixed>|null $status statusFor()'s answer, when
     *   the caller already has it
     * @return array{
     *   communication: string, beneficiary: ?string, iban: ?string,
     *   amount_cents: int, stage: ?string, due_date: ?string, qr_data_uri: ?string, overpaid_cents: int,
     *   announced_overpaid_cents: int, includes_security_deposit: bool
     * }|null
     */
    public function paymentInstructions(
        RentalBooking $booking,
        PaymentSettings $settings,
        ?array $status = null
    ): ?array {
        $instructions = $this->instructionsFrom($booking, $settings, $status ?? $this->statusFor($booking, $settings));
        if ($instructions === null) {
            return null;
        }

        $png = $instructions['qr_png'];
        unset($instructions['qr_png']);
        $instructions['qr_data_uri'] = $png !== null ? 'data:image/png;base64,' . base64_encode($png) : null;

        return $instructions;
    }

    /**
     * The movements reconciled with this booking's receivable — the
     * renter's payments and the refunds of their surplus — oldest first.
     * Only this booking's share of each movement, never anything else of
     * the account (Finance\Api\ReceivableMovement). Empty without a
     * receivable or without Finance.
     *
     * @return list<ReceivableMovement>
     */
    public function movementsFor(RentalBooking $booking): array
    {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null) {
            return [];
        }

        return $this->movementsOfReceivable($receivableId);
    }

    /**
     * The same movements, for a receivable id already known — what the
     * nightly sweep of payment facts has in hand (#1828).
     *
     * @return list<ReceivableMovement>
     */
    public function movementsOfReceivable(int $receivableId): array
    {
        return $this->receivables?->getReceivableMovements(self::SOURCE_MODULE, $receivableId) ?? [];
    }

    /**
     * Since when a debit can be the refund of this booking's surplus: the
     * day the surplus arose — the validated settlement that brought the
     * receivable to the kept amount, or the day the booking ended — and,
     * for a surplus that arose while the booking was still running, the
     * day the request came in. A refund never predates its reason; a later
     * date only narrows the debits a manager has to read through.
     */
    public static function refundSince(
        RentalBooking $booking,
        ?\DateTimeImmutable $settlementValidatedAt
    ): \DateTimeImmutable {
        $since = $settlementValidatedAt ?? $booking->finalAt ?? $booking->receivedAt;

        return $since->setTime(0, 0);
    }

    /**
     * The debits of the receivable's own account that could be the refund
     * a manager made without the communication: reconciled with nothing,
     * booked on or after $since, of at most what is still owed back — when
     * and how much, and to whom only when the payee's name concords with the
     * renter's, nothing else (Finance\Api\RefundCandidate). The surplus a
     * manager attached by hand is not counted (issue #1930).
     *
     * @return list<RefundCandidate>
     */
    public function refundCandidates(
        RentalBooking $booking,
        \DateTimeImmutable $since,
        ?Role $actorRole = null
    ): array {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            return [];
        }
        try {
            $this->collectBeforeRefund($booking);
        } catch (RentalException) {
            // Never Finance's larger surplus: no debit is offered.
            return [];
        }

        // The payee's name is shown only when it concords with the renter's
        // (issue #1930): the other debits of the account stay anonymous.
        return $this->receivables->findRefundCandidates(
            self::SOURCE_MODULE,
            $receivableId,
            $since,
            $booking->renterName,
            $actorRole
        );
    }

    /** The part of the surplus this person must leave to a treasurer (issue #2018). */
    public function treasurerOnlyRefundCents(RentalBooking $booking, ?Role $actorRole = null): int
    {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            return 0;
        }

        return $this->receivables->treasurerOnlyRefundCents(self::SOURCE_MODULE, $receivableId, $actorRole);
    }

    /** What of this booking's money rests on a manual attachment nobody has checked (issue #2018). */
    private function unvouchedCents(RentalBooking $booking): int
    {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            return 0;
        }

        return $this->receivables->unvouchedCents(self::SOURCE_MODULE, $receivableId);
    }

    /**
     * « Rapprocher le remboursement »: records one candidate debit as the
     * refund of this booking's surplus. Finance checks everything again
     * under its locks — a list shown a minute ago is not a promise — and
     * its refusal, written for the person in front of the booking, is
     * passed on as it is.
     *
     * No e-mail: the money left from the bank, and the renter sees it
     * there.
     *
     * @throws RentalException
     */
    public function reconcileRefund(
        RentalBooking $booking,
        int $transactionId,
        \DateTimeImmutable $since,
        ?int $actorUserAccountId,
        ?int $actorMemberId = null,
        ?Role $actorRole = null
    ): void {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            throw new RentalException("Les paiements de cette réservation ne sont pas suivis dans les Finances.");
        }
        $this->collectBeforeRefund($booking);

        try {
            $this->receivables->reconcileRefund(
                self::SOURCE_MODULE,
                $receivableId,
                $transactionId,
                $since,
                $actorUserAccountId,
                $actorRole
            );
        } catch (\Throwable $e) {
            throw new RentalException(
                UserFacingMessage::from(
                    $e,
                    "Ce débit n'a pas pu être rapproché comme remboursement — rechargez la page et réessayez."
                ),
                0,
                $e
            );
        }

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PAYMENT_RECORDED,
            null,
            null,
            'Remboursement rapproché dans les Finances',
            $actorMemberId
        );

        // Ids only (SECURITY.md §5): the debit's amount and counterparty
        // stay in Finance.
        $this->journal->log(
            'rental',
            'rental_refund_reconciled',
            'info',
            'Remboursement rapproché pour ' . $booking->reference,
            ['booking_id' => $booking->id, 'transaction_id' => $transactionId]
        );
    }

    // ── « Rapprocher un virement » (#980, chantier §2.6) ────────────────

    /** The longest payer name a search takes — a name, never a sentence. */
    public const PAYER_NAME_MAX_LENGTH = 100;

    /**
     * How many searches one account may make in an hour (issue #1930). Each
     * answers « is there a transfer of exactly this amount on the account? »,
     * so a loop over amounts reads the account: a person looking for one
     * renter's transfer needs a handful, never this many.
     */
    public const SEARCHES_PER_HOUR = 50;

    /** The journal entry a search writes, and what refuseWhenSearchedTooOften() counts. */
    public const SEARCH_JOURNAL_TYPE = 'rental_transfer_searched';

    /**
     * How many attachments Finance may refuse an account in an hour before
     * Rental stops asking: its own budget, apart from the searches', so that
     * a manager who searched as often as allowed can still attach what the
     * last search found.
     */
    public const REFUSED_ATTEMPTS_PER_HOUR = 50;

    /** The journal entry a refused attachment writes, and what refuseWhenAttemptedTooOften() counts. */
    public const REFUSED_JOURNAL_TYPE = 'rental_transfer_refused';

    /**
     * Since when a credit can be this booking's payment (Q10): the day a
     * contract first went out — nobody pays a rental before being asked
     * to — and, before any, the day the request came in. Worked out from
     * the booking on every page and every POST, never taken from a form.
     */
    public function transferSince(RentalBooking $booking): \DateTimeImmutable
    {
        $sentAt = DateInput::fromStorage($this->paymentRepository->firstContractSentAt($booking->id));

        return ($sentAt ?? $booking->receivedAt)->setTime(0, 0);
    }

    /**
     * What the renter was last told they owe, in the last contract, invoice
     * or supplementary invoice sent to them, the security deposit and the
     * damage charged included — null while none was sent (issue #2037). It is
     * what bounds a manager's « Rapprocher un virement »: the booking's own
     * price is theirs to change, a document that reached the renter is not.
     *
     * Read from what the document printed when it was generated, in its frame
     * and not only in the text a manager edits
     * (`RentalDocumentService::amountLines()`): the amount its settlement
     * keeps when it bills one, else its price and its security deposit. A
     * document whose price cannot be read announces nothing.
     */
    public function announcedCents(RentalBooking $booking): ?int
    {
        $document = $this->paymentRepository->lastSentBillingDocument($booking->id);
        if ($document === null) {
            return null;
        }
        if ($document['settlement_id'] !== null && $document['billed_kept_cents'] !== null) {
            return max(0, $document['billed_kept_cents']);
        }

        $price = self::printedCents($document['snapshot']['prix_total'] ?? null);

        return $price === null
            ? null
            : $price + (self::printedCents($document['snapshot']['caution'] ?? null) ?? 0);
    }

    /** An amount as `Support::euros()` printed it, back in cents; null when it is none. */
    private static function printedCents(mixed $printed): ?int
    {
        if (!is_string($printed)) {
            return null;
        }

        try {
            return RentalPricingService::parseAmountToCents($printed);
        } catch (RentalException) {
            return null;
        }
    }

    /**
     * When the asset's account last had a statement imported, or null —
     * none ever, Finance off, no account pinned, or nothing wired to say.
     * The account is the asset's, which is the one its receivables are
     * raised on.
     */
    public function lastStatementImportedAt(PaymentSettings $settings): ?\DateTimeImmutable
    {
        if ($this->statementStatus === null || $settings->financeAccountId === null) {
            return null;
        }

        return DateInput::fromStorage($this->statementStatus->lastStatementImportedAt($settings->financeAccountId));
    }

    /**
     * The credits of the receivable's own account that could be a payment
     * made without the communication — a renter's insurer settling a
     * damage: reconciled with nothing, booked on or after $since, of
     * exactly $amountCents. Each says when and how much, and from whom only
     * when the payer's name concords with $payerName (Finance compares it
     * without case or accents, whole words of three letters or more); the
     * bank's free text is never given (Finance\Api\PaymentCandidate, issue
     * #1930). Never the account's list: the amount is mandatory, and a
     * booking that expects no more money is refused the search, as is, but for
     * a treasurer, an amount beyond announcedCents() — and an
     * account that has searched SEARCHES_PER_HOUR times in the last hour.
     *
     * The journal records that a search happened, with the ids, the amount
     * searched (issue #2018, so a treasurer can see guessing) and the number
     * of credits found — never the name typed (Q9).
     *
     * @return list<PaymentCandidate>
     * @throws RentalException
     */
    public function paymentCandidates(
        RentalBooking $booking,
        int $amountCents,
        ?string $payerName,
        \DateTimeImmutable $since,
        ?int $actorUserAccountId = null,
        ?Role $actorRole = null
    ): array {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            throw new RentalException("Les paiements de cette réservation ne sont pas suivis dans les Finances.");
        }
        if ($amountCents <= 0) {
            throw new RentalException('Indiquez le montant reçu.');
        }
        $payerName = $payerName !== null && trim($payerName) !== '' ? trim($payerName) : null;
        if ($payerName !== null && mb_strlen($payerName) > self::PAYER_NAME_MAX_LENGTH) {
            throw new RentalException(
                'Le nom du payeur ne peut pas dépasser ' . self::PAYER_NAME_MAX_LENGTH . ' caractères.'
            );
        }

        // Counting the searches and writing this one is a single step under
        // the account's lock: parallel requests cannot all read the same count.
        return $this->underTransferBudgetLock($actorUserAccountId, function () use (
            $booking,
            $receivableId,
            $amountCents,
            $payerName,
            $since,
            $actorUserAccountId,
            $actorRole
        ): array {
            $this->refuseWhenSearchedTooOften($actorUserAccountId);

            try {
                $candidates = $this->receivables->findPaymentCandidates(
                    self::SOURCE_MODULE,
                    $receivableId,
                    $amountCents,
                    $payerName,
                    $since,
                    $actorRole,
                    $this->announcedCents($booking)
                );
            } catch (\Throwable $e) {
                throw new RentalException(
                    UserFacingMessage::from($e, "La recherche n'a pas abouti — rechargez la page et réessayez."),
                    0,
                    $e
                );
            }

            $this->journal->log(
                'rental',
                self::SEARCH_JOURNAL_TYPE,
                'info',
                'Recherche d\'un virement pour ' . $booking->reference,
                [
                    'booking_id' => $booking->id,
                    'amount_cents' => $amountCents,
                    'candidates' => count($candidates),
                ],
                $actorUserAccountId
            );

            return $candidates;
        });
    }

    /**
     * Runs $work holding the lock of this account's transfer budget
     * (RentalPaymentRepository::lockTransferBudget()), so that counting what
     * the journal holds and writing the next entry cannot interleave with
     * another request of the same account. A request that cannot have the
     * lock is told so — it is one of a burst, and retrying costs nothing.
     * Nobody to attribute to takes no lock: the budget refuses it anyway.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws RentalException
     */
    private function underTransferBudgetLock(?int $actorUserAccountId, callable $work): mixed
    {
        if ($actorUserAccountId === null) {
            return $work();
        }
        if (!$this->paymentRepository->lockTransferBudget($actorUserAccountId)) {
            throw new RentalException(
                'Une autre recherche ou un autre rapprochement de votre compte est en cours : réessayez dans un '
                . 'instant.'
            );
        }

        try {
            return $work();
        } finally {
            $this->paymentRepository->unlockTransferBudget($actorUserAccountId);
        }
    }

    /**
     * Counts the searches the journal already holds for this account — the
     * journal is the counter, as for Core\Mail\Template\EmailTestSendThrottler:
     * a second store would be a second truth. Nobody to attribute the search
     * to is refused, as that throttler does: an unattributable search is the
     * one the limit exists for.
     *
     * @throws RentalException
     */
    private function refuseWhenSearchedTooOften(?int $actorUserAccountId): void
    {
        $searches = $actorUserAccountId === null
            ? self::SEARCHES_PER_HOUR
            : $this->journal->countForAccountSince(
                'rental',
                self::SEARCH_JOURNAL_TYPE,
                $actorUserAccountId,
                (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')
            );
        if ($searches >= self::SEARCHES_PER_HOUR) {
            throw new RentalException(
                'Trop de recherches de virement pour le moment : patientez une heure, ou adressez-vous à un '
                . 'trésorier.'
            );
        }
    }

    /**
     * The budget of refused attachments, counted from the journal like the
     * searches' (refuseWhenSearchedTooOften()). Nobody to attribute the
     * attempt to is refused.
     *
     * @throws RentalException
     */
    private function refuseWhenAttemptedTooOften(?int $actorUserAccountId): void
    {
        $refused = $actorUserAccountId === null
            ? self::REFUSED_ATTEMPTS_PER_HOUR
            : $this->journal->countForAccountSince(
                'rental',
                self::REFUSED_JOURNAL_TYPE,
                $actorUserAccountId,
                (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')
            );
        if ($refused >= self::REFUSED_ATTEMPTS_PER_HOUR) {
            throw new RentalException(
                'Trop de rapprochements refusés pour le moment : patientez une heure, ou adressez-vous à un '
                . 'trésorier.'
            );
        }
    }

    /**
     * « Rapprocher un virement »: records one candidate credit as a
     * payment of this booking — **what it still expects**, and for a
     * treasurer or an administrator the whole transfer, even beyond what is
     * still due (Q1): the excess reads as an overpayment until a validated
     * final settlement charges the damage it paid. Finance
     * checks everything again under its locks (account, direction,
     * amount, date, reconciled with nothing, no communication), and its
     * refusal, written for the person in front of the booking, is passed
     * on as it is.
     *
     * No e-mail: the renter is not necessarily the one who paid, and the
     * booking's page says the rest.
     *
     * Attempts Finance refuses count against an hourly budget of their own
     * (REFUSED_ATTEMPTS_PER_HOUR) — guessing credit ids to read what Finance
     * refuses is the trial and error the searches' budget exists for, and
     * the attachment of what a search found is never held back by it.
     *
     * @throws RentalException
     */
    public function reconcilePayment(
        RentalBooking $booking,
        int $transactionId,
        int $amountCents,
        \DateTimeImmutable $since,
        ?int $actorUserAccountId,
        ?int $actorMemberId = null,
        ?Role $actorRole = null
    ): void {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            throw new RentalException("Les paiements de cette réservation ne sont pas suivis dans les Finances.");
        }

        // Counting the refused attempts and writing the next one is a single
        // step under the account's lock, as for the search.
        $this->underTransferBudgetLock($actorUserAccountId, function () use (
            $booking,
            $receivableId,
            $transactionId,
            $amountCents,
            $since,
            $actorUserAccountId,
            $actorRole
        ): void {
            $this->refuseWhenAttemptedTooOften($actorUserAccountId);

            try {
                $this->receivables->reconcilePayment(
                    self::SOURCE_MODULE,
                    $receivableId,
                    $transactionId,
                    $amountCents,
                    $since,
                    $actorUserAccountId,
                    $actorRole,
                    $this->announcedCents($booking)
                );
            } catch (\Throwable $e) {
                // A refused attempt counts against an hourly budget of its own:
                // Finance's refusals tell a credit that is reconciled, of the
                // wrong direction or gone apart, and guessing ids must not be
                // free. Ids only (SECURITY.md §5).
                $this->journal->log(
                    'rental',
                    self::REFUSED_JOURNAL_TYPE,
                    'info',
                    'Rapprochement refusé pour ' . $booking->reference,
                    ['booking_id' => $booking->id, 'refused' => true],
                    $actorUserAccountId
                );

                throw new RentalException(
                    UserFacingMessage::from(
                        $e,
                        "Ce virement n'a pas pu être rapproché — rechargez la page et réessayez."
                    ),
                    0,
                    $e
                );
            }
        });

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PAYMENT_RECORDED,
            null,
            null,
            'Virement rapproché dans les Finances',
            $actorMemberId
        );

        // Ids only (SECURITY.md §5): the credit's amount and payer stay in
        // Finance.
        $this->journal->log(
            'rental',
            'rental_transfer_reconciled',
            'info',
            'Virement rapproché pour ' . $booking->reference,
            ['booking_id' => $booking->id, 'transaction_id' => $transactionId]
        );
    }

    /**
     * Whether « Détacher » may take this movement off the booking again:
     * a credit a person attached that carries no communication (what
     * Finance says of it), and that no validated settlement has counted
     * since (Q11) — a settlement validated after the reconciliation was
     * worked out with that money in, and undoing it would leave the
     * validated version saying something the account no longer does.
     *
     * $lastValidatedAt is the most recent validation of any of the
     * booking's settlements, or null when none is validated.
     */
    public static function canDetach(ReceivableMovement $movement, ?\DateTimeImmutable $lastValidatedAt): bool
    {
        if (!$movement->detachable || $movement->amountCents <= 0 || $movement->transactionId === null) {
            return false;
        }
        if ($lastValidatedAt === null) {
            return true;
        }
        $reconciledAt = DateInput::fromStorage($movement->reconciledAt);

        // Strictly before: a validation within the same second as the
        // reconciliation may well have counted it, and the validated
        // version is the one never to contradict.
        return $reconciledAt !== null && $lastValidatedAt < $reconciledAt;
    }

    /**
     * « Détacher »: takes a credit attached by hand off the booking again,
     * for a transfer picked by mistake. Refused unless canDetach() allows
     * it, read again here from Finance's own list rather than from the
     * page; Finance then checks the pair under its locks, so detaching
     * twice detaches once. The credit becomes a candidate again.
     *
     * @throws RentalException
     */
    public function detachPayment(
        RentalBooking $booking,
        int $transactionId,
        ?\DateTimeImmutable $lastValidatedAt,
        ?int $actorMemberId = null,
        ?int $actorUserAccountId = null
    ): void {
        $receivableId = $this->receivableIdOf($booking);
        if ($receivableId === null || $this->receivables === null) {
            throw new RentalException("Les paiements de cette réservation ne sont pas suivis dans les Finances.");
        }

        $movement = null;
        foreach ($this->receivables->getReceivableMovements(self::SOURCE_MODULE, $receivableId) as $candidate) {
            if ($candidate->transactionId === $transactionId) {
                $movement = $candidate;
            }
        }
        if ($movement === null || !$movement->detachable || $movement->amountCents <= 0) {
            throw new RentalException("Ce virement n'est pas rapproché à la main de cette réservation.");
        }
        if (!self::canDetach($movement, $lastValidatedAt)) {
            throw new RentalException(
                'Le décompte validé le ' . $lastValidatedAt?->format('d/m/Y')
                . ' tient compte de ce virement : il ne peut plus être détaché.'
            );
        }

        try {
            $this->receivables->detachPayment(self::SOURCE_MODULE, $receivableId, $transactionId, $actorUserAccountId);
        } catch (\Throwable $e) {
            throw new RentalException(
                UserFacingMessage::from($e, "Ce virement n'a pas pu être détaché — rechargez la page et réessayez."),
                0,
                $e
            );
        }

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PAYMENT_RECORDED,
            null,
            null,
            'Virement détaché dans les Finances',
            $actorMemberId
        );

        $this->journal->log(
            'rental',
            'rental_transfer_detached',
            'info',
            'Virement détaché pour ' . $booking->reference,
            ['booking_id' => $booking->id, 'transaction_id' => $transactionId]
        );
    }

    // ── The security deposit's manual half (§6.20) ──────────────────────

    /**
     * Marks a held deposit as one to give back — typically once the
     * departure inventory is done.
     */
    public function markSecurityDepositToReturn(RentalBooking $booking, ?int $actorMemberId = null): void
    {
        $this->paymentRepository->setSecurityDepositStatus($booking->id, SecurityDepositStatus::TO_RETURN);
        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::STATUS_CHANGED,
            null,
            SecurityDepositStatus::TO_RETURN->label(),
            'Caution',
            $actorMemberId
        );
    }

    /**
     * Records what was actually given back — **only where Finances does not
     * follow the booking's money** (chantier #927, §2.6).
     *
     * With a receivable, the deposit goes back by bank transfer carrying the
     * booking's communication, the import reconciles it, and « Restituée »
     * is read from the account (statusFor()); a hand-typed return beside it
     * would be a second answer that could disagree with the bank. Without
     * Finances — the module off, or payments off on the asset — nothing can
     * see the money, and this is how the return is written down. The amount
     * is then the asset's own setting ($settings), there being no receivable
     * to have snapshotted it.
     *
     * The resulting status is derived from the amounts rather than picked
     * from a dropdown — a manager who typed them has already said what
     * happened, and asking them to also choose the label is how the two end
     * up disagreeing.
     *
     * @throws RentalException
     */
    public function recordSecurityDepositReturn(
        RentalBooking $booking,
        int $returnedCents,
        ?string $note,
        \DateTimeImmutable $returnedAt,
        ?int $actorMemberId = null,
        ?PaymentSettings $settings = null
    ): void {
        $payment = $this->paymentRepository->loadBookingPayment($booking->id);
        if (($payment['rental_receivable_id'] ?? null) !== null && $this->receivables !== null) {
            throw new RentalException(
                'Les paiements de cette réservation sont suivis dans les Finances : la caution se rend par '
                . 'virement avec la communication de la réservation, et se rapproche depuis la page Finances.'
            );
        }

        $amount = $payment['security_deposit_amount_cents'] ?? $settings?->securityDepositAmount();

        if ($amount === null || $amount <= 0) {
            throw new RentalException("Cette réservation n'a pas de caution à restituer.");
        }

        if ($returnedCents < 0 || $returnedCents > $amount) {
            throw new RentalException(
                'Le montant restitué doit être compris entre 0 et ' . Support::euros($amount) . '.'
            );
        }

        $withheld = $amount - $returnedCents;
        $status = SecurityDepositStatus::afterReturn($amount, $returnedCents);

        if ($withheld > 0 && ($note === null || trim($note) === '')) {
            // Withholding somebody's money without a written reason is not
            // something to allow quietly: the renter is entitled to know
            // why, and six months later nobody remembers.
            throw new RentalException('Indiquez pourquoi une partie de la caution est retenue.');
        }

        $this->paymentRepository->recordSecurityDepositReturn(
            $booking->id,
            $status,
            $returnedCents,
            $withheld,
            $returnedAt->format('Y-m-d'),
            $note
        );

        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::STATUS_CHANGED,
            null,
            $status->label(),
            'Caution : ' . Support::euros($returnedCents) . ' restitués',
            $actorMemberId
        );

        // Amounts and ids only — the note is encrypted precisely because it
        // is about a renter's group, and must not be copied into the
        // journal in clear (SECURITY.md §5).
        $this->journal->log(
            'rental',
            'rental_security_deposit_returned',
            'info',
            'Caution traitée pour ' . $booking->reference,
            [
                'booking_id' => $booking->id,
                'returned_cents' => $returnedCents,
                'withheld_cents' => $withheld,
            ]
        );
    }

    /**
     * Drops every receivable this booking raised — called when a booking is
     * deleted, so Finance is not left expecting money for a rental that no
     * longer exists.
     */
    public function forgetBooking(int $bookingId): void
    {
        ($this->receivablesForErasure ?? $this->receivables)
            ?->deleteReceivablesForSource(self::SOURCE_MODULE, $bookingId);
    }

    // ── Internals ───────────────────────────────────────────────────────

    /**
     * @throws RentalException
     */
    private function moveAmount(int $receivableId, int $totalCents, bool $allowOverpayment): void
    {
        try {
            $this->receivables?->updateReceivableAmount($receivableId, $totalCents, $allowOverpayment);
        } catch (\Throwable $e) {
            // Finance's own refusals are written for the person in front of
            // this booking — « Le nouveau montant (…) est inférieur à ce qui
            // a déjà été reçu (…). Cela créerait un trop-perçu à rembourser »
            // — and that sentence is the only thing that explains the
            // refusal, so it must survive. Anything else Finance throws is
            // about its internals and has nothing to say here.
            throw new RentalException(
                UserFacingMessage::from(
                    $e,
                    "Le montant à percevoir n'a pas pu être mis à jour dans les Finances — "
                    . 'vérifiez le compte financier configuré pour les locations, puis réessayez.'
                ),
                0,
                $e
            );
        }
    }

    /**
     * Sets the receivable to $amountCents, accepting an overpayment, and
     * swallows a failure into the journal and the booking's history — the
     * shared body of `abandonAmount()`, `settleAmount()` and
     * `retryPendingReceivable()`.
     *
     * The amount is pending from before the call to Finance until Finance
     * reads it back (#1966, D12 a): a refusal, an exception, an amount
     * that did not take, or a request that died half-way all leave it
     * pending. Returns whether it was confirmed; true with no receivable.
     */
    private function bringTo(RentalBooking $booking, int $amountCents, string $summary, ?int $actorMemberId): bool
    {
        $payment = $this->paymentRepository->loadBookingPayment($booking->id);
        $receivableId = $payment['rental_receivable_id'] ?? null;
        if ($payment === null || $receivableId === null || $this->receivables === null) {
            return true;
        }

        $this->paymentRepository->recordPendingReceivable($booking->id, $amountCents, new \DateTimeImmutable());

        // A deposit fully paid is recorded as held BEFORE the amount moves:
        // afterwards the receivable no longer says what was asked, and what
        // Finance reports as received for a receivable at 0 is not
        // something « Reçue » may depend on.
        if ($payment['security_deposit_status'] === SecurityDepositStatus::TO_RECEIVE
            && self::agreedTotalReached(
                $booking->effectiveTotalCents(),
                $payment['security_deposit_amount_cents'],
                $this->receivableAmounts($receivableId)['amount_received']
            )
        ) {
            $this->paymentRepository->setSecurityDepositStatus($booking->id, SecurityDepositStatus::RECEIVED);
        }

        try {
            $this->moveAmount($receivableId, $amountCents, true);
            $failure = $this->confirmedAmount($receivableId) === $amountCents
                ? null
                : 'les Finances ne lisent pas ce montant';
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        }

        if ($failure !== null) {
            // Ids and amounts only (SECURITY.md §5); the history entry is
            // what tells a manager on the booking itself, the pending
            // amount what puts it on « À traiter ».
            $this->journal->log(
                'rental',
                'rental_receivable_not_updated',
                'warning',
                'Créance non mise à jour pour ' . $booking->reference . ' : ' . $failure,
                ['booking_id' => $booking->id, 'to_cents' => $amountCents]
            );
            $this->bookingAudit->record(
                $booking->id,
                BookingAudit::PRICE_CHANGED,
                null,
                null,
                'Créance non mise à jour dans les Finances : « Réessayer » sur la réservation',
                $actorMemberId
            );

            return false;
        }

        $this->paymentRepository->clearPendingReceivable($booking->id);
        $this->bookingAudit->record(
            $booking->id,
            BookingAudit::PRICE_CHANGED,
            null,
            Support::euros($amountCents),
            $summary,
            $actorMemberId
        );

        return true;
    }

    /**
     * What Finance reads as this receivable's amount now, or null when it
     * cannot say — never taken for a confirmation.
     */
    private function confirmedAmount(int $receivableId): ?int
    {
        try {
            $status = $this->receivables?->getReceivableStatus($receivableId);
        } catch (\Throwable) {
            return null;
        }

        return $status === null ? null : $status['amount_due'];
    }

    /**
     * Whether the receipts reach what the booking agreed — the rental price
     * plus the security deposit snapshotted with the receivable. Only
     * meaningful with a deposit to hold.
     */
    private static function agreedTotalReached(?int $rentalCents, ?int $securityCents, int $receivedCents): bool
    {
        if ($rentalCents === null || $securityCents === null || $securityCents <= 0) {
            return false;
        }

        return $receivedCents >= $rentalCents + $securityCents;
    }

    /**
     * paymentInstructions()'s body, with the QR as raw PNG bytes.
     *
     * @param array<string, mixed> $status
     * @return array{
     *   communication: string, beneficiary: ?string, iban: ?string,
     *   amount_cents: int, stage: ?string, due_date: ?string, qr_png: ?string, overpaid_cents: int,
     *   announced_overpaid_cents: int, includes_security_deposit: bool
     * }|null
     */
    private function instructionsFrom(RentalBooking $booking, PaymentSettings $settings, array $status): ?array
    {
        $communication = $status['communication'] ?? null;
        if (!$this->isAvailable() || !$settings->enabled || ($status['tracked'] ?? false) !== true
            || !is_string($communication) || $communication === ''
        ) {
            return null;
        }

        // What the renter is asked deducts what a manager ticked by hand
        // (#2216), the same counted money the next step and the invoice read.
        $status = HandTickedPayments::forRenter($status);

        // The deposit while it is outstanding, the rest afterwards — the
        // same thresholds the journey ticks, so the amount asked for and
        // the step waiting for it never disagree.
        $receivedCents = (int) $status['received_cents'];
        $depositCents = $status['deposit_cents'] ?? null;
        $remainingCents = (int) $status['remaining_cents'];
        $overpaidCents = (int) ($status['overpaid_cents'] ?? 0);
        if ($booking->status->isAbandoned()) {
            // Nothing is owed on an abandoned booking, whatever Finance
            // still reads (#1966, D12 a): never an amount, never a QR, and
            // everything that came in by transfer and has not gone back is
            // owed back — never money ticked by hand (#2216).
            $amountCents = 0;
            $stage = null;
            $dueDate = null;
            $overpaidCents = max(
                $overpaidCents,
                (int) ($status['finance_received_cents'] ?? $receivedCents) - (int) ($status['refunded_cents'] ?? 0)
            );
        } elseif (is_int($depositCents) && !$status['deposit_received']
            && $depositCents - (int) $status['rental_counted_cents'] > 0
        ) {
            // The rental's money only: a security deposit ticked by hand
            // does not pay the deposit (#2216).
            $amountCents = min($depositCents - (int) $status['rental_counted_cents'], $remainingCents);
            $stage = 'deposit';
            $dueDate = $status['deposit_due_date'] ?? null;
        } else {
            $amountCents = $remainingCents;
            // The rental covered, only the security deposit left: the
            // amount is the security deposit's, and says so.
            $stage = $amountCents > 0
                ? (HandTickedPayments::onlySecurityDepositDue($status) ? 'security_deposit' : 'balance')
                : null;
            $dueDate = $amountCents > 0 ? ($status['balance_due_date'] ?? null) : null;
        }

        // The account pinned on the asset, and nothing else of Finance's
        // list: its holder is who the renter pays, its IBAN where.
        $account = $this->accountById($settings->financeAccountId);
        $beneficiary = null;
        $iban = null;
        $png = null;
        if ($account !== null) {
            $beneficiary = $account['holder_name'] ?? $account['name'];
            $rawIban = $account['iban'];
            if ($rawIban !== null && trim($rawIban) !== '') {
                $iban = (string) preg_replace('/\s+/', '', strtoupper($rawIban));
                if ($this->sepaQr !== null && $amountCents > 0) {
                    $png = $this->sepaQr->generatePng($beneficiary, $iban, null, $amountCents, $communication);
                }
            }
        }

        return [
            'communication' => $communication,
            'beneficiary' => $beneficiary,
            'iban' => $iban !== null ? trim(chunk_split($iban, 4, ' ')) : null,
            'amount_cents' => max(0, $amountCents),
            'stage' => $stage,
            'due_date' => is_string($dueDate) ? $dueDate : null,
            'qr_png' => $png,
            'overpaid_cents' => $overpaidCents,
            // What may be promised back to the renter: never the part
            // resting on a manual attachment a treasurer has not checked
            // (issue #2018). Taken off the surplus read here, which Finance
            // may not share while an abandonment has not reached it.
            'announced_overpaid_cents' => $overpaidCents > 0
                ? max(0, $overpaidCents - $this->unvouchedCents($booking))
                : 0,
            // Whether the amount asked for carries a security deposit, so
            // « caution comprise » is said only where it is true.
            'includes_security_deposit' => is_int($status['security_deposit']['amount_cents'] ?? null)
                && $status['security_deposit']['amount_cents'] > 0,
        ];
    }

    private function receivableIdOf(RentalBooking $booking): ?int
    {
        $receivableId = $this->paymentRepository->loadBookingPayment($booking->id)['rental_receivable_id'] ?? null;

        return is_int($receivableId) ? $receivableId : null;
    }

    /**
     * @return array{amount_due: int, amount_received: int}
     */
    private function receivableAmounts(int $receivableId): array
    {
        $status = $this->receivables?->getReceivableStatus($receivableId);

        return [
            'amount_due' => (int) ($status['amount_due'] ?? 0),
            'amount_received' => (int) ($status['amount_received'] ?? 0),
        ];
    }

    /**
     * @return array{
     *     id: int, name: string, label: string, iban: ?string, holder_name: ?string, section_id: ?int
     * }|null
     */
    private function accountById(?int $accountId): ?array
    {
        if ($accountId === null) {
            return null;
        }

        foreach ($this->availableAccounts() as $account) {
            if ($account['id'] === $accountId) {
                return $account;
            }
        }

        return null;
    }
}
