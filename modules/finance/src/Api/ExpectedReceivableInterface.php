<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * Public contract for consuming modules (ARCHITECTURE.md §7.5).
 * Registers and tracks generic "money we expect to receive" entries,
 * keyed by (source_module, source_reference_id) — the consuming module
 * never touches Finance's internal tables directly.
 */
interface ExpectedReceivableInterface
{
    /**
     * Registers an expected payment. $amountCents and $communication are
     * caller-computed (see StructuredCommunicationInterface::generate()).
     * Returns the new receivable's id.
     *
     * **Every receivable carries a valid Belgian structured
     * communication** — twelve digits whose last two are the mod-97 check
     * of the first ten, in any of the spellings
     * StructuredCommunicationInterface::generate() and the banks use
     * (issue #837). Settlement is detected by finding exactly those twelve
     * digits on an incoming transaction, and « Paiements à traiter »
     * treats a credit carrying a valid one that matches no receivable as a
     * decision the treasurer owes; neither means anything if a receivable
     * could be raised under looser text. Anything else is rejected with a
     * Modules\Finance\Api\FinanceException, and what is stored is the
     * canonical `+++NNN/NNNN/NNNNN+++` spelling.
     *
     * **Every receivable names a category** — an active
     * `finance_categories.id` — under which its payments are booked
     * (issue #838): a movement allocated to it takes that category, before
     * any categorisation rule or the AI is asked. A consuming module asks
     * its user for it next to the account (FinanceAccountInterface::
     * getCategories()); an unknown or archived one is rejected with a
     * FinanceException.
     *
     * $memberId names the debtor when the debtor is a member of the unit
     * — `members.id`, the persistent identity, so the link survives the
     * scout year. It is **optional on purpose**: a module invoicing
     * somebody who is not a member (an outside renter) has nobody to
     * name, and making it mandatory would shut that case out.
     */
    public function createReceivable(
        string $sourceModule,
        int $sourceReferenceId,
        int $accountId,
        int $amountCents,
        string $communication,
        ?string $label,
        int $categoryId,
        ?int $memberId = null
    ): int;

    /**
     * Changes what an existing receivable expects, keeping its
     * communication — and therefore every payment already matched against
     * it.
     *
     * A receivable's amount is not fixed for life: a negotiated price
     * changes, a final settlement replaces an estimate, an order is
     * amended. Deleting and recreating would mint a new communication and
     * orphan the transfers the payer already made against the old one, so
     * the amount moves in place instead.
     *
     * **Lowering it below what has already come in is refused** unless the
     * caller says, in so many words, that it means to create an
     * overpayment. Silently producing one is how a refund nobody knows
     * about happens: the receivable reads "paid", the surplus sits on the
     * account, and nothing anywhere says somebody is owed money. With
     * $allowBelowReceived the caller has stated it knows, and owes the
     * payer the difference.
     *
     * Deliberately generic: nothing in this signature names a module, and
     * the same call serves a rental's renegotiated price, an event's
     * amended order, or anything later.
     *
     * @throws \Modules\Finance\Api\FinanceException when the receivable
     *         does not exist, when $amountCents is negative, or when it is
     *         below the amount already received and $allowBelowReceived is
     *         false.
     */
    public function updateReceivableAmount(
        int $receivableId,
        int $amountCents,
        bool $allowBelowReceived = false
    ): void;

    /**
     * @return array{amount_due: int, amount_received: int, status: 'paid'|'partial'|'unpaid'}
     */
    public function getReceivableStatus(int $receivableId): array;

    /**
     * Removes every receivable registered for this source instance — a
     * consuming module calls this when the source itself is deleted (e.g.
     * the news module deleting an article's form and all its responses).
     *
     * @return int How many receivables were removed — what the caller's
     *             journal line says disappeared with its own object.
     */
    public function deleteReceivablesForSource(string $sourceModule, int $sourceReferenceId): int;

    // ── the refund side (chantier #927, §2.6) ───────────────────────────

    /**
     * Where one receivable stands, refunds included: due, received,
     * refunded, still owed back (trop-perçu), still expected.
     *
     * **Every method from here on names its source module**, and finance
     * answers only for a receivable that module raised: an id that is
     * unknown, or that belongs to another module, is answered exactly as
     * absent — null here, an empty list from the two readings, a refusal
     * from reconcileRefund(). A consuming module reads what it raised and
     * nothing else, whatever id reaches it.
     *
     * Brings the automatic matching up to date before answering, like
     * getReceivableStatus(): a payment or a refund imported a minute ago
     * is counted.
     */
    public function getReceivableStanding(string $sourceModule, int $receivableId): ?ReceivableStanding;

    /**
     * The absolute address of this receivable's payment QR, for the
     * `<img src>` of an e-mail (issue #1630) — the same one finance's own
     * campaign reminders use (`/finance/qr/{id}/{token}`, ARCHITECTURE.md
     * §8.84), or null when the receivable is unknown or another module's.
     *
     * The image behind it is drawn when it is opened, for what is still
     * owed then, and answers 404 once nothing is: a reminder read after
     * the payment never asks for it again. The token is derived, never
     * stored, and names one receivable only. Absolute because the reader
     * is a mail client: $baseUrl is the site's public address.
     */
    public function paymentQrUrl(string $sourceModule, int $receivableId, string $baseUrl): ?string;

    /**
     * The absolute address of this receivable's payment PAGE (issue
     * #1765, `/finance/paiement/{id}/{token}`): what is still owed when it
     * is opened, the QR, a copy button for the IBAN and the communication,
     * and « Paiement reçu — merci » once settled. What a payment e-mail
     * links to — « Voir le QR code et l'état du paiement » — under the
     * transfer details written in text: no payment QR travels inside an
     * e-mail. Null when the receivable is unknown or another module's.
     */
    public function paymentPageUrl(string $sourceModule, int $receivableId, string $baseUrl): ?string;

    /**
     * The movements reconciled with one receivable — the payments it
     * absorbed and the refunds of its surplus — oldest first. Read-only:
     * nothing is matched or written by asking, so a caller wanting the
     * latest import reflected asks getReceivableStanding() first.
     *
     * **Only this receivable's share of each movement**, and only the
     * movements that pay or refund it: a transfer shared with another
     * receivable shows this one's part, and nothing of any other
     * receivable or of the rest of the account is ever handed out
     * (ReceivableMovement).
     *
     * What movements since purged had paid and refunded comes first, as
     * one entry each flagged `purged` (issue #1442), so the shares still
     * add up to what getReceivableStanding() says arrived.
     *
     * @return list<ReceivableMovement>
     */
    public function getReceivableMovements(string $sourceModule, int $receivableId): array;

    /**
     * Debits that could be the refund of this receivable's surplus, for
     * the person who made the transfer without its communication to point
     * at it: debits on the receivable's own account, reconciled with
     * nothing, booked on or after $since, and of at most the surplus
     * still owed back — oldest first. Empty when nothing is owed back.
     *
     * A debit carrying the communication needs none of this: the import
     * reconciles it on its own, up to the surplus.
     *
     * Each candidate says when and how much, and nothing else
     * (RefundCandidate): these are movements of the unit's account that
     * belong to nobody yet. **The counterparty's name is given only when it
     * concords with $recipientName** — the name of the person the refund is
     * for, which the caller knows — and is null otherwise, as it always is
     * without one (issue #1930, ReceivableAllocationService::
     * counterpartyConcords()). The surplus the list is bounded by leaves
     * out what a person attached beyond what was due.
     *
     * $treasurerRole is the signed-in person's role, as for
     * findPaymentCandidates(). Without a treasurer's rights on the account,
     * the surplus also leaves out what rests on attachments made by hand
     * without them (issue #2018); treasurerOnlyRefundCents() says how much.
     *
     * @return list<RefundCandidate>
     */
    public function findRefundCandidates(
        string $sourceModule,
        int $receivableId,
        \DateTimeImmutable $since,
        ?string $recipientName = null,
        ?\Core\Security\Role $treasurerRole = null
    ): array;

    /**
     * The part of this receivable's surplus that only a treasurer may give
     * back; 0 for a treasurer, and for a receivable that is not this module's.
     */
    public function treasurerOnlyRefundCents(
        string $sourceModule,
        int $receivableId,
        ?\Core\Security\Role $treasurerRole = null
    ): int;

    /**
     * What rests on attachments made by hand without a treasurer's rights
     * (issue #2018), for a module that works out a surplus of its own; 0 for
     * a receivable that is not this module's.
     */
    public function unvouchedCents(string $sourceModule, int $receivableId): int;

    /**
     * Records one candidate debit as the refund of this receivable's
     * surplus — its whole amount, as a person's decision that the
     * automatic matching never undoes.
     *
     * **Everything findRefundCandidates() filters on is checked again**,
     * under a lock on the receivable and on the movement: a list shown a
     * minute ago is not a promise. The debit must still be on the
     * receivable's account, booked on or after $since, reconciled with
     * nothing, and no larger than what is still owed back; two people
     * pointing at two debits at once cannot together refund more than the
     * surplus, and one debit cannot become the refund of two receivables.
     *
     * $actorUserAccountId is who decided (`user_accounts.id`), kept on the
     * allocation like any manual one.
     *
     * @throws \Modules\Finance\Api\FinanceException with a French sentence
     *         when the receivable is not this module's, or when the debit
     *         is no longer a candidate.
     */
    public function reconcileRefund(
        string $sourceModule,
        int $receivableId,
        int $transactionId,
        \DateTimeImmutable $since,
        ?int $actorUserAccountId,
        ?\Core\Security\Role $treasurerRole = null
    ): void;

    // ── the incoming side (chantier #980, §2.6) ─────────────────────────

    /**
     * Credits that could be a payment of this receivable, for the person
     * who knows a transfer arrived without its communication — a renter's
     * insurer settling a damage: credits on the receivable's own account,
     * of exactly $amountCents, booked on or after $since, reconciled with
     * nothing, oldest first.
     *
     * **Never the account's whole list.** The person asking is not a
     * treasurer, and every candidate is somebody's money: the exact amount
     * is mandatory, and a credit is left out when it carries the
     * communication of any receivable (that one is somebody's payment, and
     * the import matches it on its own), when a treasurer declared it no
     * payment for any receivable, or when a person already said it pays
     * nothing towards this one. Each candidate says when and how much, and
     * nothing else (PaymentCandidate) — **plus the payer's name, only when
     * it concords with $payerName**, the name typed (issue #1930,
     * ReceivableAllocationService::counterpartyConcords(): case, accents
     * and punctuation ignored, whole words of three letters or more). A
     * credit whose name does not concord stays in the list, without it.
     * The bank's free text is never given.
     *
     * **Refused when the receivable expects no more**, or less than the
     * amount by more than a euro (FinanceException with a French
     * sentence): a search on a booking already paid is only a way to read
     * the account.
     *
     * **$announcedCents is what the payer was last told they owe** (issue
     * #2037), everything included, in a document that reached them — null
     * when none did. The amount of the receivable is set by the module, so
     * by the very person who searches: somebody without a treasurer's rights
     * is refused beyond what is left of the announced amount, and refused
     * outright while it is null. A treasurer is not bound by it.
     *
     * An id that is unknown or another module's is answered with an empty
     * list, as for the refund side.
     *
     * @return list<PaymentCandidate>
     * @throws \Modules\Finance\Api\FinanceException when $amountCents is
     *         not positive.
     */
    public function findPaymentCandidates(
        string $sourceModule,
        int $receivableId,
        int $amountCents,
        ?string $payerName,
        \DateTimeImmutable $since,
        ?\Core\Security\Role $treasurerRole = null,
        ?int $announcedCents = null
    ): array;

    /**
     * Records one candidate credit as a payment of this receivable, as a
     * person's decision the automatic matching never revises. **What the
     * receivable still expects and no more** (issue #1930): a credit up to a
     * euro above it is accepted, but only the expected part is attached.
     * A transfer beyond that, or on a receivable that expects nothing more,
     * is refused — unless $treasurerRole is the role of a
     * treasurer or an administrator (an intendant at least, who sees the
     * receivable's account in the Finances), whose attachment is the credit's
     * **whole amount**, the one written exception to « a receivable never
     * absorbs more than it is owed » (ARCHITECTURE.md §8.81, rule 1): the
     * explicit gesture the
     * insurer's payment of a damage not charged yet needs. The role comes
     * from the session of the module that calls; a property manager's
     * never qualifies.
     *
     * **Everything findPaymentCandidates() filters on is checked again**,
     * under a lock on the receivable and then on the movement: the credit
     * must still be on the receivable's account, of exactly $amountCents,
     * booked on or after $since, carry no receivable's communication and
     * be reconciled with nothing. Two people pointing at the same credit
     * for two receivables at once cannot both have it. $announcedCents
     * bounds the attachment as it bounds the search.
     *
     * $actorUserAccountId is who decided (`user_accounts.id`), handed back
     * as ReceivableMovement::$reconciledBy.
     *
     * @throws \Modules\Finance\Api\FinanceException with a French sentence
     *         when the receivable is not this module's, or when the credit
     *         is no longer a candidate.
     */
    public function reconcilePayment(
        string $sourceModule,
        int $receivableId,
        int $transactionId,
        int $amountCents,
        \DateTimeImmutable $since,
        ?int $actorUserAccountId,
        ?\Core\Security\Role $treasurerRole = null,
        ?int $announcedCents = null
    ): void;

    /**
     * Takes a credit a person attached off this receivable again — the
     * undo of reconcilePayment(), for a credit attached by mistake. Only
     * a movement ReceivableMovement::$detachable says so of: a person's
     * attachment of a credit that carries no receivable's communication.
     * Nothing else of the receivable is touched, and the credit becomes a
     * candidate again, for this receivable or another.
     *
     * Checked under the same locks as reconcilePayment(), so detaching
     * twice, or while somebody else does, removes it once. What the
     * consuming module adds to the rule (a settlement that has since
     * counted the payment) is its own to check before calling.
     *
     * $actorUserAccountId is who detached it (`user_accounts.id`), for the
     * finance journal's `allocation_changed` line.
     *
     * @throws \Modules\Finance\Api\FinanceException with a French sentence
     *         when the receivable is not this module's, or when no such
     *         attachment exists on the pair.
     */
    public function detachPayment(
        string $sourceModule,
        int $receivableId,
        int $transactionId,
        ?int $actorUserAccountId = null
    ): void;
}
