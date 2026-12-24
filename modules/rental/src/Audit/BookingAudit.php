<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Audit;

use Core\Audit\AuditService;
use Core\Audit\AuditSource;

/**
 * What happened to one booking (§6.15), recorded through `Core\Audit`
 * (§8.66) like every other per-entity history on the site.
 *
 * This module invented that history first, in its own `rental_booking_
 * events` table; core generalised it for Camps and the two then existed
 * side by side, with two storage rules, two timelines and two answers to
 * "is a value personal data". Core\Audit's answer — encrypt every value,
 * unconditionally, and accept that the table is not searchable on them —
 * is the safer of the two, because a history is precisely where a name
 * ends up in a field nobody thought to classify. So this table goes and
 * the module records where everything else does.
 *
 * **What stays on this side of the boundary** is the vocabulary: the field
 * keys below, their French labels, and the mapping from "which member did
 * this" to "which account did this". Core\Audit knows none of that, and
 * `record()` here keeps the exact shape the ~17 call sites already used,
 * so a service that records a status change did not have to learn a new
 * one.
 */
final class BookingAudit
{
    /** Registered in AuditAccessResolver from the composition root. */
    public const ENTITY_TYPE = 'rental_booking';

    public const STATUS_CHANGED = 'status_changed';
    public const HOLD_PLACED = 'hold_placed';
    public const HOLD_CLEARED = 'hold_cleared';
    /**
     * The dates held longer when the contract goes out (#708, IT-13). The
     * hold keeps its origin — an option stays an option, an automatic hold
     * stays automatic — so « Option posée » would record a manager decision
     * nobody took. And once the contract is out, no hold's lapse expires
     * the booking (RentalBooking::lapseEndsTheBooking()).
     */
    public const HOLD_EXTENDED = 'hold_extended';
    public const PRICE_CHANGED = 'price_changed';
    public const DATES_CHANGED = 'dates_changed';
    /**
     * A modification created, sent, applied or cancelled (#927, chantier
     * §2.3): the step in `to`, what it changes in the summary.
     */
    public const MODIFICATION = 'modification';
    public const COMMENT_ADDED = 'comment_added';
    public const STEP_MARKED = 'step_marked';
    /**
     * One of the « Autres adresses du locataire » added or removed by a
     * manager (#720, step 5): the address in `to` for an addition, in
     * `from` for a removal. An address a filing taught is not recorded
     * here — the message on the Messages page is its record.
     */
    public const OTHER_EMAIL_CHANGED = 'other_email_changed';
    /**
     * The renter's own address replaced by a manager (issue #2076): the new
     * one in `to`, the old one nowhere — it may be a stranger's, and the
     * booking keeps nothing of it but a blind index.
     */
    public const RENTER_EMAIL_REPLACED = 'renter_email_replaced';
    /**
     * Money moved on the booking's receivable by a person: a refund
     * reconciled from « Finances » (chantier #927, §2.6). Not « Prix »:
     * nothing about what the booking costs changed.
     */
    public const PAYMENT_RECORDED = 'payment_recorded';

    /**
     * What a reader sees instead of the raw key. A key with no entry falls
     * back to the key itself in the shared partial, which is a missing
     * translation rather than a missing change.
     *
     * @var array<string, string>
     */
    public const FIELD_LABELS = [
        self::STATUS_CHANGED => 'Statut',
        self::HOLD_PLACED => 'Option posée',
        self::HOLD_CLEARED => 'Option levée',
        self::HOLD_EXTENDED => 'Blocage prolongé',
        self::PRICE_CHANGED => 'Prix',
        self::DATES_CHANGED => 'Dates',
        self::MODIFICATION => 'Modification',
        self::COMMENT_ADDED => 'Commentaire',
        self::STEP_MARKED => 'Étape cochée à la main',
        self::OTHER_EMAIL_CHANGED => 'Autre adresse du locataire',
        self::RENTER_EMAIL_REPLACED => 'Adresse du locataire',
        self::PAYMENT_RECORDED => 'Paiement',
    ];

    public function __construct(
        private AuditService $audit,
        private ?ActorAccountResolver $actorAccounts = null,
        private ActingAccount $actingAccount = new ActingAccount()
    ) {
    }

    /**
     * From now on, in this request, a change recorded with neither a member
     * nor an account is this account's, made by a person — a superadmin
     * (issue #1355, D3), who acts as their account and whom no member
     * stands for. Set by the managed space for the request in which that
     * person acts; never set on a sweep, where a change with no member is
     * the site's own and stays recorded as such. Held in the request's
     * {@see ActingAccount}, which the repositories that record an author
     * read too (issue #1418).
     */
    public function attributeUnnamedChangesTo(?int $accountId): void
    {
        $this->actingAccount->actAs($accountId);
    }

    /**
     * Records one change against a booking.
     *
     * `$actorMemberId` is null for anything the application did on its own
     * — a hold lapsing on its cron sweep — and that distinction is the
     * reason `source` exists separately from the actor: a change with no
     * account behind it is automatic, and a reader needs to know it was
     * the site rather than a manager who moved the booking.
     *
     * A member the site cannot map to an account (no account yet, a
     * different address in Desk) still records as `Human`: the honest
     * reading is "a person did this and we can no longer say who", which
     * is exactly what a deleted account produces too.
     *
     * `$actorAccountId`, when the caller knows it from the session, is the
     * account recorded — in place of the member → address → account
     * resolution, which picks one account for an address several people
     * share, or none for a member whose address is not their login. A
     * countersignature passes it (issue #926): the account that signed is
     * the one the history must name.
     */
    public function record(
        int $bookingId,
        string $fieldKey,
        ?string $fromValue = null,
        ?string $toValue = null,
        ?string $summary = null,
        ?int $actorMemberId = null,
        ?int $actorAccountId = null
    ): void {
        if ($actorMemberId === null && $actorAccountId === null) {
            $actorAccountId = $this->actingAccount->accountId();
        }

        $this->audit->record(
            self::ENTITY_TYPE,
            $bookingId,
            $fieldKey,
            $fromValue,
            $toValue,
            $actorMemberId !== null || $actorAccountId !== null ? AuditSource::Human : AuditSource::System,
            $summary,
            null,
            $actorAccountId ?? $this->actorAccounts?->accountIdFor($actorMemberId)
        );
    }

    /**
     * Erases a purged booking's history. `entity_changes` carries no
     * foreign key — the referenced table varies by entity type and a
     * module's tables come and go with the module — so nothing cascades
     * here and the purge has to say so itself.
     */
    public function forget(int $bookingId): int
    {
        return $this->audit->forgetEntity(self::ENTITY_TYPE, $bookingId);
    }
}
