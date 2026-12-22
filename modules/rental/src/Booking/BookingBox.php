<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

/**
 * The boxes a booking's file is filed into (§6.15).
 *
 * Payments, documents, messages, the stay, the internal comments and the
 * history used to be cards on one page. They are
 * spread over the booking's four pages now (`BookingPage`, issue #462), each
 * box on the page that answers the question it would be opened for, and
 * each still carrying the figure that says whether it wants opening —
 * « 317,50 € dus » on a line nobody has to open answers the question the box
 * was going to be opened for.
 *
 * **The type exists for the link, not for the list.** The journey points at
 * the box where the next thing is done, and each box's own body is written
 * out by hand because no two are alike. What must not drift is the pairing
 * of a box's name with the page and anchor a journey line aims at — so all
 * three come from here. Which step is settled in which box is said by the
 * step itself (`MilestoneAction`), built in `BookingMilestones`.
 */
enum BookingBox: string
{
    case PAYMENT = 'payment';
    case DOCUMENTS = 'documents';
    /** The thread with the renter (#1966, D8: « Courrier » until then). */
    case MESSAGES = 'messages';
    /** The inventories, their meters and the incidents (#708, IT-17). */
    case INVENTORY = 'inventory';
    /** The billing details, the final settlement and the invoice (#708, IT-18). */
    case INVOICE = 'invoice';
    case COMMENTS = 'comments';
    case HISTORY = 'history';

    public function label(): string
    {
        return match ($this) {
            self::PAYMENT => 'Paiements',
            self::DOCUMENTS => 'Documents',
            self::MESSAGES => 'Messages',
            self::INVENTORY => 'État des lieux',
            self::INVOICE => 'Facture',
            self::COMMENTS => 'Commentaires internes',
            self::HISTORY => 'Historique',
        };
    }

    /**
     * The id of the box's card, which is what a journey line links to.
     *
     * `public/assets/js/collapse-anchor.js` opens the folded panel a
     * fragment points at — either the panel itself or the card holding it —
     * so a link to this id both unfolds the box and scrolls to it, and a
     * link that arrives from outside the page works the same way.
     */
    public function anchor(): string
    {
        return 'dossier-' . $this->value;
    }

    /**
     * The booking page this box is rendered on. Every box has one since
     * the stay's own page went (#708, IT-18): its inventories moved to
     * « État des lieux », its settlement to « Facture ».
     */
    public function page(): BookingPage
    {
        return match ($this) {
            // The price is set on a modification's own page now (#927,
            // chantier §2.3), never a box of the file.
            self::PAYMENT => BookingPage::FINANCES,
            self::DOCUMENTS => BookingPage::DOCUMENTS,
            self::MESSAGES => BookingPage::MESSAGES,
            self::INVENTORY => BookingPage::INVENTORY,
            self::INVOICE => BookingPage::INVOICE,
            self::COMMENTS, self::HISTORY => BookingPage::DASHBOARD,
        };
    }

    /**
     * Where a link into this box goes, from anywhere on the booking.
     *
     * The page's URL and the box's anchor together: the box may sit on
     * another page than the link, and `public/assets/js/collapse-anchor.js`
     * opens the box the fragment names once that page has loaded.
     */
    public function href(string $bookingUrl): string
    {
        return $this->page()->url($bookingUrl) . '#' . $this->anchor();
    }

    /**
     * The id of the folded panel inside that card.
     *
     * `<card>-body` is not a shape invented here: it is the convention
     * `core/View/templates/config/maintenance/` writes for every
     * one of its boxes, and the one `tests/e2e/support/collapsible-card.js`
     * already knows — so a scenario unfolds a box of this page with the
     * helper the rest of the suite uses, and learns nothing new.
     */
    public function bodyAnchor(): string
    {
        return $this->anchor() . '-body';
    }
}
