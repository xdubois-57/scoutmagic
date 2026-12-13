<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Security\AuthSession;
use Modules\Calendar\Service\GettingStartedCalendarStep;
use PHPUnit\Framework\TestCase;

/**
 * « Abonner mon calendrier » on the home page's getting-started card
 * (#1812): every signed-in visitor has a personal feed, nobody else does,
 * and the line points at the page that explains it — never at the feed,
 * whose URL is a secret.
 */
final class GettingStartedCalendarStepTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testASignedInVisitorIsSentToTheSubscriptionBlock(): void
    {
        AuthSession::login(1, 'parent@test.be', 'identified');

        $this->assertSame('/calendar#calendar-subscribe', (new GettingStartedCalendarStep())->subscriptionPageUrl());
    }

    public function testAnAnonymousVisitorHasNoSubscriptionToMake(): void
    {
        $this->assertNull((new GettingStartedCalendarStep())->subscriptionPageUrl());
    }

    public function testTheAnchorExistsOnTheCalendarPage(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/modules/calendar/views/public.html.twig');

        $this->assertStringContainsString('id="calendar-subscribe"', $template);
    }
}
