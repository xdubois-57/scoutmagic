<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

/**
 * Where a booking is in its life (module spec §6.15).
 *
 * **"In progress" is deliberately not one of these.** A stay that is
 * currently happening is derived from the dates, never stored — a stored
 * flag would need a scheduled task to flip it and would spend part of every
 * day disagreeing with the calendar.
 *
 * The spec presents the lifecycle to a manager as a **checklist of
 * milestones**, not as a status badge. This enum is the compact internal
 * machine the checklist is derived from, which is exactly the split the spec
 * allows for.
 */
enum BookingStatus: string
{
    /** A public request has arrived and nobody has looked at it yet. */
    case RECEIVED = 'received';
    // `reviewing` (« En cours d'examen ») is gone (#708, IT-11): an internal
    // label that sent the renter nothing and silenced the « sans réponse »
    // reminder. A row still carrying it reads back as RECEIVED — the
    // repository falls back to it for any value this enum does not know.
    /**
     * « Informations demandées » — no longer reached (#1966, D2): a
     * question goes through the booking's messages.
     * `Service\InfoRequestedMigration` moved every booking back to
     * RECEIVED; the case stays so that migration, and an old row, can
     * still be read.
     */
    case INFO_REQUESTED = 'info_requested';
    case PROPOSED = 'proposed';
    /**
     * The contract has gone out and the renter has it in hand (#708,
     * IT-13): the unit's answer to the request as it stands. Set by
     * sending it, never chosen as a decision; it waits on the renter, not
     * on the unit.
     */
    case CONTRACT_SENT = 'contract_sent';
    case CONFIRMED = 'confirmed';
    case REFUSED = 'refused';
    case CANCELLED = 'cancelled';
    /** A manager's option lapsed without confirmation (specifications.md §22.5). */
    case EXPIRED = 'expired';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::RECEIVED => 'Demande reçue',
            self::INFO_REQUESTED => 'Informations demandées',
            self::PROPOSED => 'Proposition envoyée',
            self::CONTRACT_SENT => 'Contrat envoyé',
            self::CONFIRMED => 'Confirmée',
            self::REFUSED => 'Refusée',
            self::CANCELLED => 'Annulée',
            self::EXPIRED => 'Expirée',
            self::CLOSED => 'Clôturée',
        };
    }

    /**
     * Whether this booking still holds its dates against everyone else.
     *
     * A refused, cancelled or expired booking releases the period
     * immediately — leaving it held would quietly make an asset look busy
     * for stays that will never happen. A closed one is in the past and
     * still counts, so the calendar shows history rather than gaps.
     */
    public function occupiesTheAsset(): bool
    {
        return match ($this) {
            self::REFUSED, self::CANCELLED, self::EXPIRED => false,
            default => true,
        };
    }

    /**
     * Whether the **status alone** makes this booking a commitment —
     * confirmed or closed.
     *
     * Only half of a firm hold (#927, chantier §2.1): a signed copy of the
     * contract not refused holds the dates as firmly, and that is read off
     * the booking's documents, not its status —
     * `RentalBooking::holdsFirmly()` asks both. No caller decides
     * availability from this alone.
     */
    public function firmlyOccupiesTheAsset(): bool
    {
        return $this === self::CONFIRMED || $this === self::CLOSED;
    }

    /**
     * Whether this is a final state, and therefore starts the retention
     * clock. Never `received_at` — a request that sat open for a year must
     * not be purged the moment it closes.
     */
    public function isFinal(): bool
    {
        return match ($this) {
            self::REFUSED, self::CANCELLED, self::EXPIRED, self::CLOSED => true,
            default => false,
        };
    }

    /**
     * Whether the request died before it was ever confirmed.
     *
     * **Final is not the same question**, and conflating the two is how
     * « L'action suivante » came to ask for a contract on a refused
     * booking. A CLOSED rental is final and still has work in it — a
     * balance outstanding, a security deposit to give back, which is
     * exactly what two of §6.29's reminders chase. A refused, cancelled or
     * expired one has none: nothing downstream of the decision will ever
     * happen, so every later milestone is « sans objet » rather than
     * outstanding (§6.15).
     */
    public function isAbandoned(): bool
    {
        return match ($this) {
            self::REFUSED, self::CANCELLED, self::EXPIRED => true,
            default => false,
        };
    }

    /**
     * Whether a manager still has something to do about it — what "demandes
     * à traiter" counts on the "Gérer mes locations" page.
     */
    public function needsAttention(): bool
    {
        return match ($this) {
            self::RECEIVED => true,
            default => false,
        };
    }
}
