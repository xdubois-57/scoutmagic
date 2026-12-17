<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Calendar\Service\GettingStartedCalendarStep;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/**
 * « Abonner mon calendrier » on the home page's getting-started card
 * (#1812): every signed-in visitor has a personal feed, nobody else does,
 * and the line points at the page that explains it — never at the feed,
 * whose URL is a secret.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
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

    // ---- a subscription presumed from the feed's fetches (#1867) ----

    /** @return array{0: CalendarPersonalTokenRepository, 1: int} */
    private function accountWithALink(): array
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($pdo);
        $pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('enc', 'idx')");
        $accountId = (int) $pdo->lastInsertId();
        $tokens = new CalendarPersonalTokenRepository(
            $pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $tokens->setToken($accountId, 'tok-1');

        return [$tokens, $accountId];
    }

    public function testALinkFetchedOnlyOnceIsStillOffered(): void
    {
        [$tokens, $accountId] = $this->accountWithALink();
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 08:00:00'));
        AuthSession::login($accountId, 'parent@test.be', 'identified');

        $this->assertSame(
            GettingStartedCalendarStep::SUBSCRIPTION_PAGE,
            (new GettingStartedCalendarStep($tokens))->subscriptionPageUrl()
        );
    }

    public function testALinkAnAgendaFetchesIsNoLongerOffered(): void
    {
        [$tokens, $accountId] = $this->accountWithALink();
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 14:00:00'));
        AuthSession::login($accountId, 'parent@test.be', 'identified');

        $this->assertNull((new GettingStartedCalendarStep($tokens))->subscriptionPageUrl());
    }

    public function testAnotherAccountsSubscriptionDoesNotCountForThisOne(): void
    {
        [$tokens, $accountId] = $this->accountWithALink();
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 14:00:00'));
        AuthSession::login($accountId + 1, 'other@test.be', 'identified');

        $this->assertSame(
            GettingStartedCalendarStep::SUBSCRIPTION_PAGE,
            (new GettingStartedCalendarStep($tokens))->subscriptionPageUrl()
        );
    }

    public function testARegeneratedLinkIsOfferedAgain(): void
    {
        [$tokens, $accountId] = $this->accountWithALink();
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $tokens->recordFeedFetch($accountId, 'tok-1', new \DateTimeImmutable('2026-12-01 14:00:00'));
        $tokens->setToken($accountId, 'tok-2');
        AuthSession::login($accountId, 'parent@test.be', 'identified');

        $this->assertSame(
            GettingStartedCalendarStep::SUBSCRIPTION_PAGE,
            (new GettingStartedCalendarStep($tokens))->subscriptionPageUrl()
        );
    }

    public function testADatabaseThatCannotAnswerLeavesTheLineOffered(): void
    {
        $tokens = $this->createStub(CalendarPersonalTokenRepository::class);
        $tokens->method('isSubscriptionPresumed')->willThrowException(new \PDOException('gone'));
        AuthSession::login(1, 'parent@test.be', 'identified');

        $this->assertSame(
            GettingStartedCalendarStep::SUBSCRIPTION_PAGE,
            (new GettingStartedCalendarStep($tokens))->subscriptionPageUrl()
        );
    }
}
