<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Cookie\CookieHelper;
use Core\Cookie\CookieRegistry;
use Core\Security\PasskeyOfferCookie;
use PHPUnit\Framework\TestCase;

/**
 * What this browser answered to « Connectez-vous d'un geste » (issue
 * #2261, D15), and how long the answer holds.
 */
final class PasskeyOfferCookieTest extends TestCase
{
    private const NOW = 1_800_000_000;

    protected function tearDown(): void
    {
        CookieHelper::recordWith(null);
        unset($_COOKIE[PasskeyOfferCookie::NAME]);
        unset($_COOKIE[PasskeyOfferCookie::NAME]);
    }

    public function testNoAnswerYetAllowsTheOffer(): void
    {
        $this->assertTrue(PasskeyOfferCookie::allowsOffer(null, self::NOW));
        $this->assertTrue(PasskeyOfferCookie::allowsOffer('something else', self::NOW));
        $this->assertTrue(PasskeyOfferCookie::allowsOffer('later:soon', self::NOW), 'An unreadable date is no answer.');
    }

    public function testAKeyCreatedHereOrNeverStopsTheOfferForGood(): void
    {
        $this->assertFalse(PasskeyOfferCookie::allowsOffer('created', self::NOW));
        $this->assertFalse(PasskeyOfferCookie::allowsOffer('never', self::NOW));
        $this->assertFalse(PasskeyOfferCookie::allowsOffer('never', self::NOW + 10 * 365 * 86400));
    }

    public function testLaterAsksAgainAfterThirtyDays(): void
    {
        $answered = 'later:' . self::NOW;

        $this->assertFalse(PasskeyOfferCookie::allowsOffer($answered, self::NOW));
        $this->assertFalse(PasskeyOfferCookie::allowsOffer($answered, self::NOW + 30 * 86400 - 1));
        $this->assertTrue(PasskeyOfferCookie::allowsOffer($answered, self::NOW + 30 * 86400));
    }

    public function testOnlyAKeyCreatedHereLeavesTheAssistantsKeyStepOut(): void
    {
        $this->assertTrue(PasskeyOfferCookie::keyCreatedHere('created'));
        $this->assertFalse(PasskeyOfferCookie::keyCreatedHere('never'));
        $this->assertFalse(PasskeyOfferCookie::keyCreatedHere('later:' . self::NOW));
        $this->assertFalse(PasskeyOfferCookie::keyCreatedHere(null));
    }

    /**
     * Written without any consent (strictly necessary), HttpOnly, with the
     * thirteen months the preferences page announces.
     */
    public function testEachAnswerIsWrittenWithoutConsentForTheDeclaredLifetime(): void
    {
        /** @var list<array{string, array<string, mixed>}> $written */
        $written = [];
        CookieHelper::recordWith(
            static function (string $name, string $value, array $options) use (&$written): void {
                $written[] = [$name . '=' . $value, $options];
            }
        );

        $before = time();
        PasskeyOfferCookie::markKeyCreated();
        PasskeyOfferCookie::decline();
        PasskeyOfferCookie::postpone(self::NOW);
        $after = time();

        $this->assertSame(
            ['sm_passkey_offer=created', 'sm_passkey_offer=never', 'sm_passkey_offer=later:' . self::NOW],
            array_column($written, 0)
        );
        $days = CookieRegistry::THIRTEEN_MONTHS_DAYS;
        foreach (array_column($written, 1) as $options) {
            $this->assertTrue($options['httponly']);
            $this->assertSame('/', $options['path']);
            $this->assertGreaterThanOrEqual($before + $days * 86400, $options['expires']);
            $this->assertLessThanOrEqual($after + $days * 86400, $options['expires']);
        }
    }

    /** A key created in another tab meanwhile stays known: a late « Plus tard » or « Ne plus » writes nothing. */
    public function testAKeyCreatedHereIsNeverOverwrittenByAnOlderAnswer(): void
    {
        $written = [];
        CookieHelper::recordWith(static function (string $name, string $value) use (&$written): void {
            $written[] = $name . '=' . $value;
        });
        $_COOKIE[PasskeyOfferCookie::NAME] = 'created';

        PasskeyOfferCookie::decline();
        PasskeyOfferCookie::postpone(self::NOW);

        $this->assertSame([], $written);
    }

    public function testReadTakesTheBrowsersValue(): void
    {
        $this->assertNull(PasskeyOfferCookie::read());
        $_COOKIE[PasskeyOfferCookie::NAME] = 'never';
        $this->assertSame('never', PasskeyOfferCookie::read());
    }
}
