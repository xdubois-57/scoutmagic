<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Cookie\CookieConsentService;
use Core\Cookie\CookieHelper;
use Core\Cookie\CookieRegistry;
use Core\Http\RequestScheme;

/**
 * What this browser answered to « Connectez-vous d'un geste » (issue #2261,
 * decision D15): a strictly necessary cookie — it only stops the site from
 * asking again, and holds nothing personal.
 *
 * - `created`: a digital key was created from this browser, on any of the
 *   surfaces that create one (« Mon compte », the assistant, the welcome
 *   dialog, the offer itself). Neither the offer nor the assistant's first
 *   step proposes one again here (D13, D15).
 * - `never`: « Ne plus me demander sur cet appareil ».
 * - `later:<unix time>`: « Plus tard »; asked again 30 days after.
 *
 * Anything else reads as no answer. Per browser, not per account: a key
 * belongs to the device that made it, whoever signs in on it next.
 */
final class PasskeyOfferCookie
{
    public const NAME = 'sm_passkey_offer';

    /** « Plus tard »: asked again after this long. */
    public const LATER_DAYS = 30;

    private const EXPIRY_DAYS = CookieRegistry::THIRTEEN_MONTHS_DAYS;

    private const CREATED = 'created';
    private const NEVER = 'never';
    private const LATER = 'later:';

    /** Whether the offer may be shown on this browser now. */
    public static function allowsOffer(?string $value, int $now): bool
    {
        if ($value === self::CREATED || $value === self::NEVER) {
            return false;
        }
        if (is_string($value) && str_starts_with($value, self::LATER)) {
            $since = substr($value, strlen(self::LATER));
            if (ctype_digit($since)) {
                return $now - (int) $since >= self::LATER_DAYS * 86400;
            }
        }

        return true;
    }

    /** Whether a key was created from this browser (D13: the assistant's first step is then left out). */
    public static function keyCreatedHere(?string $value): bool
    {
        return $value === self::CREATED;
    }

    public static function read(): ?string
    {
        $value = $_COOKIE[self::NAME] ?? null;

        return is_string($value) ? $value : null;
    }

    public static function markKeyCreated(): void
    {
        self::write(self::CREATED);
    }

    /** Never over `created`: a key made in another tab meanwhile stays known. */
    public static function decline(): void
    {
        if (!self::keyCreatedHere(self::read())) {
            self::write(self::NEVER);
        }
    }

    public static function postpone(int $now): void
    {
        if (!self::keyCreatedHere(self::read())) {
            self::write(self::LATER . $now);
        }
    }

    /**
     * Strictly necessary, so no consent is asked: the consent service is
     * only the helper's signature, and it is not consulted for this category.
     */
    private static function write(string $value): void
    {
        CookieHelper::set(
            self::NAME,
            $value,
            time() + self::EXPIRY_DAYS * 86400,
            'necessary',
            new CookieConsentService(),
            '/',
            true,
            RequestScheme::enforcesHttps($_SERVER)
        );
    }
}
