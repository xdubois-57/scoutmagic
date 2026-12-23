<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Booking;

use Core\Security\SessionStore;

/**
 * What « Demande envoyée » shows, held between the POST that created the
 * request and the GET that confirms it (issue #2024) — the shape
 * `RegistrationSubmissionReceipt` gave the registration form.
 *
 * **It never holds the tracking token, nor the booking's id.** The address
 * of a request is typed, not proven: the link leaves by e-mail only, so
 * that whoever opens it reads that mailbox. A token kept here would put it
 * back within reach of the browser that typed somebody else's address.
 *
 * Not consumed on read — a reload must confirm again — but short-lived, so
 * a tab reopened tomorrow does not thank anybody for last week's request.
 */
final class RequestReceipt
{
    private const SESSION_KEY = '_rental_request_receipt';

    private const LIFETIME_SECONDS = 1800;

    /**
     * @param bool $acknowledged whether the e-mail carrying the link left
     */
    public static function remember(RentalBooking $booking, bool $acknowledged, ?int $now = null): void
    {
        SessionStore::set(self::SESSION_KEY, [
            'asset_id' => $booking->assetId,
            'reference' => $booking->reference,
            'email' => $booking->renterEmail,
            'acknowledged' => $acknowledged,
            'at' => $now ?? time(),
        ]);
    }

    /**
     * The last request this browser sent for that asset, or null.
     *
     * @return array{reference: string, email: string, acknowledged: bool}|null
     */
    public static function read(int $assetId, ?int $now = null): ?array
    {
        $stored = SessionStore::get(self::SESSION_KEY);
        if (!is_array($stored) || ($stored['asset_id'] ?? null) !== $assetId) {
            return null;
        }
        if (($now ?? time()) - (int) ($stored['at'] ?? 0) > self::LIFETIME_SECONDS) {
            SessionStore::remove(self::SESSION_KEY);

            return null;
        }

        return [
            'reference' => (string) ($stored['reference'] ?? ''),
            'email' => (string) ($stored['email'] ?? ''),
            'acknowledged' => ($stored['acknowledged'] ?? false) === true,
        ];
    }
}
