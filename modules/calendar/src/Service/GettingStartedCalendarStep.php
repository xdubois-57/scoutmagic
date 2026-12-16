<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Module\GettingStartedCalendarProvider;
use Core\Security\AuthSession;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;

/**
 * « Abonner mon calendrier », the calendar's line on the home page's « Bien
 * démarrer dans votre unité » card (Core\GettingStarted, ARCHITECTURE.md
 * §8.131, #1812).
 *
 * Every signed-in visitor has a personal feed — CalendarPublicController
 * mints the token the first time the page is opened — so the line applies
 * to every account, and to nobody else. It points at the block that
 * explains the subscription, never at the feed: the feed URL is a secret.
 *
 * **The line goes once an agenda is presumed subscribed** (#1867): two
 * fetches of the account's current link far enough apart
 * (CalendarPersonalTokenRepository::isSubscriptionPresumed()). Derived on
 * every read, never written as a settled step: « Revoir les astuces » does
 * not bring it back while it holds, and a regenerated link does — the new
 * link has been fetched by nobody yet. « C'est fait » / « Pas utile »
 * remain for whoever does not want to wait for their agenda's refresh.
 */
final class GettingStartedCalendarStep implements GettingStartedCalendarProvider
{
    public const SUBSCRIPTION_PAGE = '/calendar#calendar-subscribe';

    public function __construct(
        private readonly ?CalendarPersonalTokenRepository $tokens = null
    ) {
    }

    public function subscriptionPageUrl(): ?string
    {
        $accountId = AuthSession::getUserAccountId();
        if (!AuthSession::isAuthenticated() || $accountId === null) {
            return null;
        }

        return $this->isSubscriptionPresumed($accountId) ? null : self::SUBSCRIPTION_PAGE;
    }

    /**
     * A database that cannot answer leaves the line offered, as it was
     * before anything was observed: the home page must not fail for it.
     */
    private function isSubscriptionPresumed(int $accountId): bool
    {
        try {
            return $this->tokens?->isSubscriptionPresumed($accountId) ?? false;
        } catch (\PDOException) {
            return false;
        }
    }
}
