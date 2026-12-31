<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Http\SafeRedirect;

/**
 * « Connectez-vous d'un geste » is due on this session (issue #2261,
 * decision D15): the sign-in that has just happened was by link or by
 * password, the mandatory steps are done, and this browser has not said
 * no. Armed by AuthController right after the session opens, spent by the
 * page that shows it (PasskeyOfferController), so it shows once.
 *
 * Whether the device can create a key is the browser's question, asked by
 * the page itself (passkey-offer.js): a device that cannot goes straight
 * on to the page it asked for.
 */
final class PasskeyOffer
{
    public const PATH = '/connexion/cle-numerique';

    private const SESSION_KEY = '_passkey_offer';
    private const CONTINUE_KEY = '_passkey_offer_continue';

    public static function arm(): void
    {
        SessionStore::set(self::SESSION_KEY, true);
    }

    public static function isArmed(): bool
    {
        return SessionStore::get(self::SESSION_KEY) === true;
    }

    /**
     * Spend the offer and keep where the sign-in was going, for the page's
     * « Plus tard », « Ne plus me demander » and « Continuer vers le site ».
     */
    public static function take(string $continueTo): void
    {
        SessionStore::remove(self::SESSION_KEY);
        SessionStore::set(self::CONTINUE_KEY, self::isThisPage($continueTo) ? '/' : $continueTo);
    }

    /**
     * Whether a target is this page itself, query string or not: a sign-in
     * started at `/login?return=/connexion/cle-numerique` would otherwise
     * go on to the page it is on, forever, on a device that cannot create a key.
     */
    public static function isThisPage(string $path): bool
    {
        $bare = strtok($path, '?#');

        return rtrim($bare === false ? $path : $bare, '/') === self::PATH;
    }

    /** Where the page goes on: the sign-in's own target, kept by take(). */
    public static function continueTo(): string
    {
        return self::keptTarget() ?? '/';
    }

    /**
     * The target take() kept, or null before it ran. A second tab of the
     * same sign-in (the magic link's page and the window that polled for
     * it) arrives once the offer is spent, and goes on there too.
     */
    public static function keptTarget(): ?string
    {
        $path = SessionStore::get(self::CONTINUE_KEY);

        return is_string($path) && !self::isThisPage($path) ? SafeRedirect::loginReturnPath($path) : null;
    }

    public static function forget(): void
    {
        SessionStore::remove(self::SESSION_KEY, self::CONTINUE_KEY);
    }
}
