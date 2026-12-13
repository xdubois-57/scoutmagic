<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use Core\Notification\WelcomeOffers;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * base.html.twig's welcome dialog, « Bienvenue dans votre application ! »
 * (ARCHITECTURE.md §8.111, #1810) — the render-time half, tested through
 * the real layout for the same reason as HelpDiscoveryDialogTest: a Twig
 * global wired to the wrong key renders a perfectly fine page with no
 * dialog in it, and nothing else would say so.
 *
 * The script order is asserted here rather than in a Vitest spec because
 * it is a property of the LAYOUT and of nothing else: welcome-dialog.js
 * decides synchronously whether it is opening and help-discovery.js reads
 * that decision on its first statement, so swapping the two lines gives a
 * phone both modals at once — with both files unchanged and every unit
 * test still green.
 */
final class WelcomeDialogTest extends TestCase
{
    /**
     * @param array<string, mixed> $globals
     */
    private function render(array $globals = []): string
    {
        $twig = TestTwig::create();
        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'parent@test.be');
        $twig->addGlobal('current_user_role', 'identified');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('csp_nonce', 'nonce123');
        $twig->addGlobal('vapid_public_key', 'BFakeVapidPublicKey');

        foreach ($globals as $key => $value) {
            $twig->addGlobal($key, $value);
        }

        return $twig->render('base.html.twig');
    }

    private function both(): string
    {
        return $this->render(['welcome_dialog' => new WelcomeOffers(push: true, passkey: true)]);
    }

    public function testNoDialogIsRenderedAtAllWhenTheGlobalIsAbsent(): void
    {
        $html = $this->render();

        $this->assertStringNotContainsString('welcome-modal', $html);
        $this->assertStringNotContainsString('Bienvenue dans votre application', $html);
    }

    public function testTheDialogRendersBothProposalsAndThePublicKeyTheBrowserNeeds(): void
    {
        $html = $this->both();

        $this->assertStringContainsString('id="welcome-modal"', $html);
        $this->assertStringContainsString('Bienvenue dans votre application !', $html);
        $this->assertStringContainsString('data-welcome-proposal="passkey"', $html);
        $this->assertStringContainsString('Configurer une clé numérique', $html);
        $this->assertStringContainsString('data-welcome-proposal="push"', $html);
        $this->assertStringContainsString('Activer les notifications', $html);
        $this->assertStringContainsString('data-vapid-public-key="BFakeVapidPublicKey"', $html);
        $this->assertStringContainsString('data-welcome-later', $html);
        $this->assertStringContainsString('data-welcome-done', $html);
    }

    /**
     * Only the proposals the server shipped are in the page (#1810): a
     * proposal absent from the markup is one nothing can show.
     */
    public function testAProposalTheServerDidNotShipIsAbsent(): void
    {
        $keyOnly = $this->render(['welcome_dialog' => new WelcomeOffers(push: false, passkey: true)]);
        $this->assertStringContainsString('data-welcome-proposal="passkey"', $keyOnly);
        $this->assertStringNotContainsString('data-welcome-proposal="push"', $keyOnly);

        $pushOnly = $this->render(['welcome_dialog' => new WelcomeOffers(push: true, passkey: false)]);
        $this->assertStringNotContainsString('data-welcome-proposal="passkey"', $pushOnly);
        $this->assertStringContainsString('data-welcome-proposal="push"', $pushOnly);
    }

    /**
     * Naming the key stays possible, as on « Mon compte ».
     */
    public function testTheKeyCanBeNamed(): void
    {
        $this->assertMatchesRegularExpression(
            '/<label[^>]+for="welcome-passkey-label"[^>]*>Nom de cette clé/u',
            $this->both()
        );
    }

    /**
     * « Plus tard » is permanent for the account, so the dialog owes the
     * reader the way back in and the scope of the choice. Asserted on the
     * sentences rather than on a class: what would break it is somebody
     * shortening the label to « Plus tard », which reads as a
     * postponement and is not one.
     */
    public function testPlusTardSaysWhereToGoAfterwardsAndWhatItCovers(): void
    {
        $html = $this->both();

        $this->assertMatchesRegularExpression('/Plus tard[^<]*Mon compte/u', $html);
        $this->assertMatchesRegularExpression('/vaut pour votre compte[^<]*sur aucun appareil/u', $html);
    }

    /**
     * The welcome script runs BEFORE the tips dialog's, and that order is
     * the only thing keeping a phone from getting two modals at once.
     */
    public function testTheWelcomeScriptIsLoadedBeforeTheTipsScript(): void
    {
        $html = $this->both();

        $welcome = strpos($html, '/assets/js/welcome-dialog.js');
        $tips = strpos($html, '/assets/js/help-discovery.js');

        $this->assertIsInt($welcome);
        $this->assertIsInt($tips);
        $this->assertLessThan($tips, $welcome);
    }

    /**
     * And the two toolboxes it calls into are loaded before it — a
     * defer'd script runs in document order, so this IS the dependency
     * declaration.
     */
    public function testTheSharedToolboxesAreLoadedBeforeTheirCaller(): void
    {
        $html = $this->both();

        $welcome = strpos($html, '/assets/js/welcome-dialog.js');
        $this->assertIsInt($welcome);
        foreach (['/assets/js/push-subscribe.js', '/assets/js/passkey-register.js'] as $toolbox) {
            $at = strpos($html, $toolbox);
            $this->assertIsInt($at, $toolbox);
            $this->assertLessThan($welcome, $at, $toolbox);
        }
    }
}
