<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Module\GettingStartedCalendarProvider;
use Core\Security\AuthSession;

/**
 * « Abonner mon calendrier », the calendar's line on the home page's « Bien
 * démarrer dans votre unité » card (Core\GettingStarted, ARCHITECTURE.md
 * §8.131, #1812).
 *
 * Every signed-in visitor has a personal feed — CalendarPublicController
 * mints the token the first time the page is opened — so the line applies
 * to every account, and to nobody else. It points at the block that
 * explains the subscription, never at the feed: the feed URL is a secret.
 */
final class GettingStartedCalendarStep implements GettingStartedCalendarProvider
{
    public const SUBSCRIPTION_PAGE = '/calendar#calendar-subscribe';

    public function subscriptionPageUrl(): ?string
    {
        return AuthSession::isAuthenticated() ? self::SUBSCRIPTION_PAGE : null;
    }
}
