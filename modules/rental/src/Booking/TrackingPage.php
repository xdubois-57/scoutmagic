<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

/**
 * The pages the renter's tracking page is spread over (issue #2003), in
 * the order their navigation shows them — the renter's counterpart of
 * `BookingPage`. Each one is reached with the same capability token, in
 * its address, and checked the same way.
 */
enum TrackingPage: string
{
    /** Where the booking stands, its contract, its payment. */
    case DASHBOARD = 'dashboard';
    /** « Vos échanges avec nous ». */
    case MESSAGES = 'messages';
    /** The stay, its price, the calendar link, the incidents. */
    case INFORMATION = 'information';
    /** The billing details, who is responsible on site, the unit's contacts. */
    case COORDINATES = 'coordinates';

    public function label(): string
    {
        return match ($this) {
            self::DASHBOARD => 'Tableau de bord',
            self::MESSAGES => 'Messages',
            self::INFORMATION => 'Informations',
            self::COORDINATES => 'Coordonnées',
        };
    }

    /**
     * What follows the tracking address. The dashboard IS that address, so
     * the link of every e-mail already sent still opens it.
     */
    public function pathSuffix(): string
    {
        return match ($this) {
            self::DASHBOARD => '',
            self::MESSAGES => '/messages',
            self::INFORMATION => '/informations',
            self::COORDINATES => '/coordonnees',
        };
    }

    public function url(string $trackingUrl): string
    {
        return $trackingUrl . $this->pathSuffix();
    }
}
