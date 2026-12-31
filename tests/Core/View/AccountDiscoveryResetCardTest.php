<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;

/**
 * « Revoir les astuces » on « Mon compte » (#1829): one button for the tips
 * and the « Bien démarrer » card, offered as soon as either has something
 * to give back — and only then.
 */
final class AccountDiscoveryResetCardTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $this->twig = TestTwig::create([], ['param' => fn (string $key): string => 'Test Unité']);
    }

    private function page(int $tipsSeen, bool $cardResettable): string
    {
        return $this->twig->render('account/preferences.html.twig', [
            'is_authenticated' => true,
            'config_mode' => false,
            'cookie_consent_given' => true,
            'current_user_role' => 'identified',
            'account' => null,
            'has_password' => true,
            'passkeys' => [],
            'password_changed_at' => null,
            'has_account_photo' => false,
            'discovery_tips_seen' => $tipsSeen,
            'getting_started_resettable' => $cardResettable,
            'has_personal_signature' => null,
            'personal_signature_saved_at' => null,
        ]);
    }

    public function testWithNothingToGiveBackTheButtonIsNotOffered(): void
    {
        $this->assertStringNotContainsString('action="/account/discovery/reset"', $this->page(0, false));
    }

    public function testAHiddenCardIsReasonEnoughWithoutAnyTipSeen(): void
    {
        $page = $this->page(0, true);

        $this->assertStringContainsString('action="/account/discovery/reset"', $page);
        $this->assertStringNotContainsString('Vous en avez déjà vu', $page);
    }

    public function testTheTextAndTheConfirmationNameBothEffectsAndPromiseNoUndoing(): void
    {
        $page = $this->page(3, false);

        $this->assertMatchesRegularExpression('#Vous en avez déjà vu\s+3\.#u', $page);
        $this->assertMatchesRegularExpression(
            '#data-confirm="[^"]*astuces[^"]*« Bien démarrer »[^"]*Vos réglages restent inchangés[^"]*"#u',
            $page
        );
    }
}
