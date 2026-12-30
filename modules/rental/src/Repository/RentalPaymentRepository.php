<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Core\Database\AdvisoryLock;
use Core\Security\EncryptionService;
use Modules\Rental\Payment\DepositMode;
use Modules\Rental\Payment\HandTickedPayments;
use Modules\Rental\Payment\PaymentSettings;
use Modules\Rental\Payment\SecurityDepositStatus;

/**
 * The payment columns of `rental_assets` and `rental_bookings` (§6.19,
 * §6.20).
 *
 * Its own repository rather than more methods on the asset and booking ones:
 * the payment configuration is a coherent block that is read together, saved
 * together, and — this is the point — read by code that must keep working
 * when Finance is disabled. Keeping it separate makes "does this path touch
 * Finance?" answerable by looking at one class.
 *
 * **No foreign key ever points at a Finance table.** The receivable ids
 * stored here are reached only through Finance's public API
 * (ARCHITECTURE.md §7.5); a constraint would make `rental` unusable without
 * `finance`, which is precisely what the nullable dependency exists to
 * avoid.
 *
 * Every timestamp is computed in PHP, never MySQL's `NOW()`, so this runs
 * unmodified against the SQLite test database.
 */
class RentalPaymentRepository
{
    private const CTX_NOTE = 'rental_bookings.security_deposit_note';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    // ── The transfer budget's lock (#1930) ──────────────────────────────

    /**
     * Takes the lock that serialises one account's transfer searches and
     * attachments, so that « count what the journal holds, then write the
     * next entry » is one step: without it, a burst of parallel requests
     * all read the same count and all get through. Never a wait
     * (Core\Database\AdvisoryLock): a request that cannot have the lock is,
     * by construction, one of a burst from that account, and is told to
     * retry. SQLite, the fast tests' engine, has no such lock and answers
     * true, as AdvisoryLock documents.
     */
    public function lockTransferBudget(int $userAccountId): bool
    {
        return AdvisoryLock::acquire($this->pdo, self::transferBudgetLockName($userAccountId));
    }

    public function unlockTransferBudget(int $userAccountId): void
    {
        AdvisoryLock::release($this->pdo, self::transferBudgetLockName($userAccountId));
    }

    private static function transferBudgetLockName(int $userAccountId): string
    {
        return 'rental_transfer_budget:' . $userAccountId;
    }

    // ── Asset configuration ─────────────────────────────────────────────

    public function loadSettings(int $assetId): PaymentSettings
    {
        $stmt = $this->pdo->prepare(
            'SELECT payments_enabled, finance_account_id, deposit_mode, deposit_amount_cents,
                    deposit_percentage, deposit_due_days, balance_due_days,
                    security_deposit_mode, security_deposit_amount_cents, finance_category_id
             FROM rental_assets WHERE id = ?'
        );
        $stmt->execute([$assetId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return new PaymentSettings();
        }

        return new PaymentSettings(
            enabled: (bool) $row['payments_enabled'],
            financeAccountId: $row['finance_account_id'] !== null ? (int) $row['finance_account_id'] : null,
            depositMode: DepositMode::tryFrom((string) $row['deposit_mode']) ?? DepositMode::NONE,
            depositAmountCents: $row['deposit_amount_cents'] !== null ? (int) $row['deposit_amount_cents'] : null,
            depositPercentage: $row['deposit_percentage'] !== null ? (int) $row['deposit_percentage'] : null,
            depositDueDays: $row['deposit_due_days'] !== null ? (int) $row['deposit_due_days'] : null,
            balanceDueDays: $row['balance_due_days'] !== null ? (int) $row['balance_due_days'] : null,
            securityDepositEnabled: (string) $row['security_deposit_mode'] === 'fixed',
            securityDepositAmountCents: $row['security_deposit_amount_cents'] !== null
                ? (int) $row['security_deposit_amount_cents']
                : null,
            financeCategoryId: $row['finance_category_id'] !== null ? (int) $row['finance_category_id'] : null
        );
    }

    public function saveSettings(int $assetId, PaymentSettings $settings): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_assets SET
                payments_enabled = ?, finance_account_id = ?, deposit_mode = ?,
                deposit_amount_cents = ?, deposit_percentage = ?, deposit_due_days = ?,
                balance_due_days = ?, security_deposit_mode = ?,
                security_deposit_amount_cents = ?, finance_category_id = ?,
                updated_at = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $settings->enabled ? 1 : 0,
            $settings->financeAccountId,
            $settings->depositMode->value,
            $settings->depositAmountCents,
            $settings->depositPercentage,
            $settings->depositDueDays,
            $settings->balanceDueDays,
            $settings->securityDepositEnabled ? 'fixed' : 'none',
            $settings->securityDepositAmountCents,
            $settings->financeCategoryId,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $assetId,
        ]);
    }

    /**
     * Runs $work holding `$assetId`'s row — the asset lock every writer of
     * a booking takes (`AssetLock`) — so two requests raising a booking's
     * receivable at once cannot both read « none yet ».
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withAssetLocked(int $assetId, callable $work): mixed
    {
        return AssetLock::run($this->pdo, $assetId, $work);
    }

    // ── The booking's single receivable ─────────────────────────────────

    /**
     * Records the receivable just raised for a booking: its id, its
     * communication, and the two figures snapshotted with it — the deposit
     * threshold and the security deposit it includes — so neither moves
     * under a renter who was told them when the asset's settings change.
     */
    public function linkReceivable(
        int $bookingId,
        int $receivableId,
        string $communication,
        ?int $depositAmountCents,
        ?int $securityDepositAmountCents
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET
                rental_receivable_id = ?, rental_communication = ?, deposit_amount_cents = ?,
                security_deposit_amount_cents = ?, security_deposit_status = ?, updated_at = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $receivableId,
            $communication,
            $depositAmountCents,
            $securityDepositAmountCents,
            $securityDepositAmountCents !== null && $securityDepositAmountCents > 0
                ? SecurityDepositStatus::TO_RECEIVE->value
                : SecurityDepositStatus::NONE->value,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);
    }

    /** The deposit threshold, moved with the rental price it is a share of. */
    public function updateDepositAmount(int $bookingId, ?int $depositAmountCents): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET deposit_amount_cents = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([
            $depositAmountCents,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);
    }

    /**
     * Sets the deposit's deadline **unless one is already set** — so the
     * first contract sent fixes it, and no later send moves it. Returns
     * whether this call set it.
     */
    public function setDepositDueDateIfUnset(int $bookingId, string $dueDate): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET deposit_due_date = ?, updated_at = ?
             WHERE id = ? AND deposit_due_date IS NULL'
        );
        $stmt->execute([
            $dueDate,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * The deposit's deadline a countersigned replacement contract stated
     * (#2216): it replaces the one the first send set.
     */
    public function setDepositDueDate(int $bookingId, string $dueDate): void
    {
        $this->pdo->prepare('UPDATE rental_bookings SET deposit_due_date = ?, updated_at = ? WHERE id = ?')
            ->execute([$dueDate, (new \DateTimeImmutable())->format('Y-m-d H:i:s'), $bookingId]);
    }

    // ── The security deposit's manual half ──────────────────────────────

    public function setSecurityDepositStatus(int $bookingId, SecurityDepositStatus $status): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET security_deposit_status = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([
            $status->value,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);
    }

    /**
     * What a validated final settlement keeps of the security deposit, on
     * a booking whose receivable Finances follows (chantier #927, §2.6) —
     * the status is left alone: the deposit's end is derived from the
     * account once nothing is owed back (RentalPaymentService::statusFor()).
     */
    public function recordSettledWithholding(int $bookingId, int $withheldCents): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET security_deposit_withheld_cents = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([
            $withheldCents,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);
    }

    /**
     * The receivable did not reach $cents in Finance (#1966, D12 a): kept
     * until it does, so « À traiter » and the booking's page can say so.
     * The first failure's date stays on a repeated one.
     */
    public function recordPendingReceivable(int $bookingId, int $cents, \DateTimeImmutable $at): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings
                SET receivable_pending_cents = ?,
                    receivable_pending_since = COALESCE(receivable_pending_since, ?),
                    updated_at = ?
              WHERE id = ?'
        );
        $stmt->execute([$cents, $at->format('Y-m-d H:i:s'), $at->format('Y-m-d H:i:s'), $bookingId]);
    }

    /** Finance read the amount back: nothing is pending any more. */
    public function clearPendingReceivable(int $bookingId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET receivable_pending_cents = NULL, receivable_pending_since = NULL,
                    updated_at = ?
              WHERE id = ? AND receivable_pending_cents IS NOT NULL'
        );
        $stmt->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $bookingId]);
    }

    /**
     * The amount Finance has not confirmed for this booking, and since
     * when, or null when nothing is pending.
     *
     * @return array{cents: int, since: string}|null
     */
    public function pendingReceivable(int $bookingId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT receivable_pending_cents, receivable_pending_since FROM rental_bookings WHERE id = ?'
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || $row['receivable_pending_cents'] === null) {
            return null;
        }

        return [
            'cents' => (int) $row['receivable_pending_cents'],
            'since' => (string) $row['receivable_pending_since'],
        ];
    }

    /**
     * The same, for many bookings in one query — what « À traiter » reads.
     *
     * @param list<int> $bookingIds
     * @return array<int, int> pending amount by booking id, only those pending
     */
    public function pendingReceivables(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, receivable_pending_cents FROM rental_bookings
              WHERE receivable_pending_cents IS NOT NULL
                AND id IN (' . implode(',', array_fill(0, count($bookingIds), '?')) . ')'
        );
        $stmt->execute($bookingIds);

        $pending = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $pending[(int) $row['id']] = (int) $row['receivable_pending_cents'];
        }

        return $pending;
    }

    /**
     * Records a return, by hand — Finance reconciles incoming transfers,
     * not outgoing ones, so nothing can detect this from a bank statement
     * (§6.20).
     */
    public function recordSecurityDepositReturn(
        int $bookingId,
        SecurityDepositStatus $status,
        int $returnedCents,
        int $withheldCents,
        string $returnedAt,
        ?string $note
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET
                security_deposit_status = ?, security_deposit_returned_cents = ?,
                security_deposit_withheld_cents = ?, security_deposit_returned_at = ?,
                security_deposit_note_encrypted = ?, updated_at = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $status->value,
            $returnedCents,
            $withheldCents,
            $returnedAt,
            $note !== null && trim($note) !== ''
                ? $this->encryption->encrypt(trim($note), self::CTX_NOTE)
                : null,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);
    }

    /**
     * The payment steps ticked by hand on a booking, with the amount stored
     * with each tick — null for a tick from before issue #2216, which then
     * counts the step's amount as it reads today
     * (HandTickedPayments::counted()). Read here, beside the booking's
     * payment columns, so that every reader of statusFor() counts them.
     *
     * @return array<string, ?int> milestone key => amount stored
     */
    public function handTickedPayments(int $bookingId): array
    {
        $keys = HandTickedPayments::KEYS;
        $stmt = $this->pdo->prepare(
            'SELECT milestone_key, amount_cents FROM rental_booking_milestone_marks
             WHERE booking_id = ? AND milestone_key IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')'
        );
        $stmt->execute([$bookingId, ...$keys]);

        $ticks = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $ticks[(string) $row['milestone_key']] = $row['amount_cents'] !== null ? (int) $row['amount_cents'] : null;
        }

        return $ticks;
    }

    /**
     * Everything payment-related about one booking.
     *
     * Returned as a plain array rather than folded into `RentalBooking`:
     * these columns are read only by the payment screens, and hydrating
     * them on every booking load — including on the availability path,
     * which reads bookings by the hundred — would cost the whole module for
     * one screen's benefit.
     *
     * @return array{
     *   rental_receivable_id: ?int, rental_communication: ?string,
     *   deposit_amount_cents: ?int, deposit_due_date: ?string,
     *   security_deposit_amount_cents: ?int,
     *   security_deposit_status: SecurityDepositStatus,
     *   security_deposit_returned_cents: ?int, security_deposit_withheld_cents: ?int,
     *   security_deposit_returned_at: ?string, security_deposit_note: ?string
     * }|null
     */
    public function loadBookingPayment(int $bookingId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT rental_receivable_id, rental_communication, deposit_amount_cents,
                    deposit_due_date, security_deposit_amount_cents, security_deposit_status,
                    security_deposit_returned_cents,
                    security_deposit_withheld_cents, security_deposit_returned_at,
                    security_deposit_note_encrypted
             FROM rental_bookings WHERE id = ?'
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'rental_receivable_id' => $row['rental_receivable_id'] !== null ? (int) $row['rental_receivable_id'] : null,
            'rental_communication' => $row['rental_communication'] !== null
                ? (string) $row['rental_communication']
                : null,
            'deposit_amount_cents' => $row['deposit_amount_cents'] !== null ? (int) $row['deposit_amount_cents'] : null,
            'deposit_due_date' => $row['deposit_due_date'] !== null ? (string) $row['deposit_due_date'] : null,
            'security_deposit_amount_cents' => $row['security_deposit_amount_cents'] !== null
                ? (int) $row['security_deposit_amount_cents']
                : null,
            'security_deposit_status' => SecurityDepositStatus::tryFrom((string) $row['security_deposit_status'])
                ?? SecurityDepositStatus::NONE,
            'security_deposit_returned_cents' => $row['security_deposit_returned_cents'] !== null
                ? (int) $row['security_deposit_returned_cents']
                : null,
            'security_deposit_withheld_cents' => $row['security_deposit_withheld_cents'] !== null
                ? (int) $row['security_deposit_withheld_cents']
                : null,
            'security_deposit_returned_at' => $row['security_deposit_returned_at'] !== null
                ? (string) $row['security_deposit_returned_at']
                : null,
            'security_deposit_note' => $row['security_deposit_note_encrypted'] !== null
                && (string) $row['security_deposit_note_encrypted'] !== ''
                ? $this->encryption->decrypt((string) $row['security_deposit_note_encrypted'], self::CTX_NOTE)
                : null,
        ];
    }

    /**
     * The debt written off when the booking was closed with « Clôturer avec
     * un solde non recouvré » (#980): what that closing settlement kept —
     * what had come in — and the amount it gave up. Null unless the latest
     * validated settlement is that closure.
     *
     * @return array{kept_cents: int, unrecovered_cents: int}|null
     */
    public function abandonedDebt(int $bookingId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT total_cents, unrecovered_cents FROM rental_settlements
             WHERE booking_id = ? AND is_validated = 1 AND validated_at IS NOT NULL
             ORDER BY version DESC LIMIT 1'
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || $row['unrecovered_cents'] === null || (int) $row['unrecovered_cents'] <= 0) {
            return null;
        }

        return ['kept_cents' => (int) $row['total_cents'], 'unrecovered_cents' => (int) $row['unrecovered_cents']];
    }

    /**
     * The bookings closed with a debt written off and followed in Finance —
     * what the daily pass walks to bring a debt paid late into the
     * receivable (RentalPaymentService::collectAbandonedDebtsPaidLate()).
     *
     * @return list<int>
     */
    public function bookingsWithAbandonedDebt(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT b.id FROM rental_bookings b
             JOIN rental_settlements s ON s.booking_id = b.id
             WHERE b.status = 'closed' AND b.rental_receivable_id IS NOT NULL
               AND s.is_validated = 1 AND s.unrecovered_cents > 0
             ORDER BY b.id"
        );
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * When the booking's latest validated settlement — the highest version
     * validated — was validated (`Y-m-d H:i:s`), or null while none is.
     * What the balance falls due from once the stay is settled (#980,
     * chantier §2.5, Q13): a later version validated moves it.
     */
    public function latestSettlementValidatedAt(int $bookingId): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT validated_at FROM rental_settlements
             WHERE booking_id = ? AND is_validated = 1 AND validated_at IS NOT NULL
             ORDER BY version DESC LIMIT 1'
        );
        $stmt->execute([$bookingId]);
        $validatedAt = $stmt->fetchColumn();

        return is_string($validatedAt) && $validatedAt !== '' ? $validatedAt : null;
    }

    /**
     * When a contract of this booking first went out to the renter
     * (`Y-m-d H:i:s`), a replaced one included — null while none was
     * sent. Since when a transfer can be this booking's payment
     * (#980, chantier §2.6, Q10): nobody pays a rental before being
     * asked to.
     */
    public function firstContractSentAt(int $bookingId): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT MIN(sent_at) FROM rental_documents
             WHERE booking_id = ? AND document_type = 'contract' AND sent_at IS NOT NULL"
        );
        $stmt->execute([$bookingId]);
        $sentAt = $stmt->fetchColumn();

        return is_string($sentAt) && $sentAt !== '' ? $sentAt : null;
    }

    /**
     * The last document that told the renter what they owe — a contract, an
     * invoice or a supplementary invoice, the most recently sent, whenever it
     * was generated — with what it printed; null while none was sent (issue
     * #2037). One replaced since still counts: it is what the renter holds
     * until another is sent. A replacement contract counts once its
     * modification is applied, never while it waits or once it is cancelled:
     * the contract in force is then still the one before.
     *
     * @return array{settlement_id: ?int, billed_kept_cents: ?int, snapshot: array<mixed>}|null
     */
    public function lastSentBillingDocument(int $bookingId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT d.settlement_id, d.billed_kept_cents, d.generated_snapshot
               FROM rental_documents d
               LEFT JOIN rental_booking_modifications m ON m.id = d.modification_id
              WHERE d.booking_id = ? AND d.sent_at IS NOT NULL
                AND d.document_type IN ('contract', 'invoice', 'supplementary_invoice')
                AND (d.modification_id IS NULL OR m.status = 'applied')
              ORDER BY d.sent_at DESC, d.id DESC LIMIT 1"
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $snapshot = json_decode((string) ($row['generated_snapshot'] ?? ''), true);

        return [
            'settlement_id' => $row['settlement_id'] !== null ? (int) $row['settlement_id'] : null,
            'billed_kept_cents' => $row['billed_kept_cents'] !== null ? (int) $row['billed_kept_cents'] : null,
            'snapshot' => is_array($snapshot) ? $snapshot : [],
        ];
    }
}
