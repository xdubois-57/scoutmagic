<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

/**
 * Why a booking is on « À traiter » (§22.5).
 *
 * The list used to be filtered on the STATUS alone, which meant a confirmed
 * booking with steps left appeared nowhere — and that is exactly a thing to
 * deal with. So the list answers a wider question now, and every row says
 * which of these put it there: a list that has grown without saying why
 * reads as a list that has broken.
 */
enum AttentionReason: string
{
    /** The booking's own status asks for a decision. */
    case STATUS = 'status';

    /**
     * The step the booking's page puts forward is the unit's (#708, IT-12)
     * — a confirmed booking still has a contract to send, an inventory, a
     * settlement. The line names the step.
     */
    case UNIT_STEP = 'unit_step';

    /**
     * The step put forward is the renter's, and they are late: the day
     * the matching reminder would go out has come (#708, IT-12).
     */
    case RENTER_LATE = 'renter_late';

    /**
     * Messages from the renter nobody of the unit has opened yet (#1966,
     * D7) — on a final booking too: a cancelled or closed stay can still
     * write. The line counts them.
     */
    case UNREAD_MESSAGES = 'unread_messages';

    /**
     * Finance has not confirmed the amount its receivable was to reach —
     * 0 after an abandon, the kept amount after a settlement (#1966, D12
     * a). On a final booking too: that is where it happens.
     */
    case RECEIVABLE_PENDING = 'receivable_pending';

    public function label(): string
    {
        return match ($this) {
            self::STATUS => 'Une décision est attendue de vous',
            self::UNIT_STEP => 'Une étape est à faire par vous',
            self::RENTER_LATE => 'Le locataire est en retard',
            self::UNREAD_MESSAGES => 'Nouveaux messages du locataire',
            self::RECEIVABLE_PENDING => 'La créance n\'est pas à jour dans les Finances',
        };
    }
}
