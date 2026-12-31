<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use Core\GettingStarted\GettingStartedCard;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * partials/getting_started_card.html.twig — « Bien démarrer dans votre
 * unité » (ARCHITECTURE.md §8.131, #1812).
 *
 * What is pinned here is the half of the decision the server makes and the
 * markup the browser half relies on: a line the account does not need is
 * absent, a line that also depends on the device ships hidden, and only
 * the two steps the site cannot see the end of carry a mark.
 */
final class GettingStartedCardTest extends TestCase
{
    private const KEY = 'BFakeVapidPublicKey';

    private function render(GettingStartedCard $card): \DOMXPath
    {
        $html = TestTwig::create()->render('partials/getting_started_card.html.twig', ['card' => $card]);
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new \DOMXPath($document);
    }

    /** @param list<array{member_year_id: int, first_name: string}> $family */
    private function card(
        bool $passkey = true,
        bool $push = true,
        ?string $calendarUrl = '/calendar#calendar-subscribe',
        array $family = [['member_year_id' => 11, 'first_name' => 'Léa']]
    ): GettingStartedCard {
        return new GettingStartedCard($passkey, $push, self::KEY, $calendarUrl, $family);
    }

    private function line(\DOMXPath $xpath, string $step): ?\DOMElement
    {
        $node = $xpath->query('//*[@data-getting-started-step="' . $step . '"]')?->item(0);

        return $node instanceof \DOMElement ? $node : null;
    }

    private function cardElement(\DOMXPath $xpath): \DOMElement
    {
        $node = $xpath->query('//*[@data-getting-started]')?->item(0);
        $this->assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }

    public function testEveryLineTheAccountNeedsIsThere(): void
    {
        $xpath = $this->render($this->card());

        foreach (['install', 'passkey', 'push', 'calendar', 'family_email'] as $step) {
            $this->assertNotNull($this->line($xpath, $step), "line {$step}");
        }
        $this->assertStringContainsString('Bien démarrer dans votre unité', (string) $xpath->document->textContent);
    }

    public function testTheThreeDeviceLinesShipHiddenForTheBrowserToDecide(): void
    {
        $xpath = $this->render($this->card());

        foreach (['install', 'passkey', 'push'] as $step) {
            $this->assertTrue($this->line($xpath, $step)?->hasAttribute('hidden'), "line {$step}");
        }
        foreach (['calendar', 'family_email'] as $step) {
            $this->assertFalse($this->line($xpath, $step)?->hasAttribute('hidden'), "line {$step}");
        }
    }

    public function testTheNotificationsLineCarriesThePublicKeyTheBrowserChecks(): void
    {
        $this->assertSame(self::KEY, $this->line($this->render($this->card()), 'push')?->getAttribute('data-vapid-public-key'));
    }

    public function testALineTheAccountDoesNotNeedIsAbsentNotHidden(): void
    {
        $xpath = $this->render($this->card(passkey: false, push: false, calendarUrl: null, family: []));

        foreach (['passkey', 'push', 'calendar', 'family_email'] as $step) {
            $this->assertNull($this->line($xpath, $step), "line {$step}");
        }
        // Installing depends on the device alone, so it always ships.
        $this->assertNotNull($this->line($xpath, 'install'));
    }

    public function testWithOnlyDeviceLinesTheCardShipsHidden(): void
    {
        $xpath = $this->render($this->card(calendarUrl: null, family: []));

        $this->assertTrue($this->cardElement($xpath)->hasAttribute('hidden'));
    }

    public function testWithAnAccountLineTheCardShowsAtOnce(): void
    {
        $this->assertFalse($this->cardElement($this->render($this->card(family: [])))->hasAttribute('hidden'));
    }

    public function testEachLineLeadsToTheScreenThatAlreadyDoesIt(): void
    {
        $xpath = $this->render($this->card());

        $this->assertSame(1, $xpath->query('//*[@data-getting-started-step="passkey"]//a[@href="/account/security#account-passkeys"]')?->length);
        $this->assertSame(1, $xpath->query('//*[@data-getting-started-step="push"]//a[@href="/account/notifications#account-notifications"]')?->length);
        $this->assertSame(1, $xpath->query('//*[@data-getting-started-step="calendar"]//a[@href="/calendar#calendar-subscribe"]')?->length);
        $this->assertSame(1, $xpath->query('//*[@data-getting-started-step="family_email"]//a[@href="/members/11#member-emails"]')?->length);
        $this->assertSame(1, $xpath->query('//*[@data-getting-started-step="install"]//a[@href="/aide/installer-application"]')?->length);
    }

    /**
     * A link to an anchor nobody wrote lands at the top of the page: each
     * target the card names is checked where it lives.
     */
    public function testEveryAnchorTheCardNamesExistsOnItsPage(): void
    {
        $templates = dirname(__DIR__, 3) . '/core/View/templates/';
        $security = (string) file_get_contents($templates . 'account/security.html.twig');
        $notifications = (string) file_get_contents($templates . 'account/notifications.html.twig');
        $member = (string) file_get_contents($templates . 'members/show.html.twig');

        $this->assertStringContainsString('id="account-passkeys"', $security);
        $this->assertStringContainsString('id="account-notifications"', $notifications);
        $this->assertStringContainsString('id="member-emails"', $member);
    }

    public function testOnlyTheCalendarAndTheFamilyCarryAMark(): void
    {
        $xpath = $this->render($this->card());

        $forms = $xpath->query('//form[starts-with(@action, "/getting-started/steps/")]');
        $actions = [];
        foreach ($forms ?? [] as $form) {
            $this->assertInstanceOf(\DOMElement::class, $form);
            $actions[] = $form->getAttribute('action');
            $this->assertSame('post', $form->getAttribute('method'));
            $this->assertSame(1, $xpath->query('.//input[@name="_csrf_token"]', $form)?->length);
            $this->assertStringContainsString("C'est fait", $form->textContent);
            $this->assertStringContainsString('Pas utile', $form->textContent);
        }
        $this->assertSame(['/getting-started/steps/calendar', '/getting-started/steps/family_email'], $actions);
    }

    public function testNePlusAfficherIsAPostWithItsToken(): void
    {
        $xpath = $this->render($this->card());

        $form = $xpath->query('//form[@action="/getting-started/hide"]')?->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertSame(1, $xpath->query('.//input[@name="_csrf_token"]', $form)?->length);
        $this->assertStringContainsString('Ne plus afficher', $form->textContent);
    }

    public function testOneChildGetsOneLinkToTheirPage(): void
    {
        $xpath = $this->render($this->card());

        $links = $xpath->query('//*[@data-getting-started-step="family_email"]//a');
        $this->assertSame(1, $links?->length);
        $this->assertSame('Ouvrir la fiche', trim((string) $links?->item(0)?->textContent));
    }

    public function testSeveralChildrenGetOneLinkEachNamedAfterThem(): void
    {
        $xpath = $this->render($this->card(family: [
            ['member_year_id' => 11, 'first_name' => 'Léa'],
            ['member_year_id' => 12, 'first_name' => 'Tom'],
        ]));

        $labels = [];
        foreach ($xpath->query('//*[@data-getting-started-step="family_email"]//a') ?? [] as $link) {
            $this->assertInstanceOf(\DOMElement::class, $link);
            $labels[$link->getAttribute('href')] = trim($link->textContent);
        }
        $this->assertSame(['/members/11#member-emails' => 'Fiche de Léa', '/members/12#member-emails' => 'Fiche de Tom'], $labels);
    }

    public function testAFirstNameIsEscaped(): void
    {
        $html = TestTwig::create()->render('partials/getting_started_card.html.twig', [
            'card' => $this->card(family: [
                ['member_year_id' => 11, 'first_name' => '<b>Léa</b>'],
                ['member_year_id' => 12, 'first_name' => 'Tom'],
            ]),
        ]);

        $this->assertStringNotContainsString('<b>Léa</b>', $html);
    }

    public function testTheCardOpensNothingByItself(): void
    {
        $html = TestTwig::create()->render('partials/getting_started_card.html.twig', ['card' => $this->card()]);

        $this->assertStringNotContainsString('modal', $html);
        $this->assertStringNotContainsString('data-bs-toggle', $html);
    }
}
