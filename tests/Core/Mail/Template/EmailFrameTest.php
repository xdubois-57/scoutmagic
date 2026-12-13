<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Template;

use Core\Mail\Template\EmailFrame;
use Core\Mail\Template\EmailTemplateOverrideRepository;
use Core\Mail\Template\EmailTemplateRegistry;
use Core\Mail\Template\EmailTemplateRenderer;
use Core\View\TwigFactory;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Who sent it, where from, how to answer (issue #1765, F): the frame of
 * every e-mail names the site's address in text and a contact, in both
 * halves, shipped or customised — and a scheduled task that never passed
 * `site_name` still signs its messages.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class EmailFrameTest extends TestCase
{
    private EmailTemplateOverrideRepository $overrides;

    protected function setUp(): void
    {
        $this->overrides = new EmailTemplateOverrideRepository(DatabaseTestHelper::createTestDatabase());
    }

    private function renderer(?EmailFrame $frame): EmailTemplateRenderer
    {
        // No `site_name` global, as in a scheduled task: the frame is the
        // only place the unit's name can come from.
        return new EmailTemplateRenderer(
            TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates'),
            new EmailTemplateRegistry(),
            $this->overrides,
            frame: $frame
        );
    }

    private static function frame(): EmailFrame
    {
        return new EmailFrame('Unité Saint-Exemple', 'scouts.exemple.be', 'contact@exemple.be');
    }

    public function testTheShippedFooterNamesTheSiteItsAddressAndAContactInBothHalves(): void
    {
        $email = $this->renderer(self::frame())->render('super_admin_revoked');

        foreach (['html' => $email->bodyHtml, 'text' => $email->bodyText] as $half => $body) {
            $this->assertStringContainsString('Unité Saint-Exemple', $body, $half);
            $this->assertStringContainsString('scouts.exemple.be', $body, $half);
            $this->assertStringContainsString('contact@exemple.be', $body, $half);
        }
        // The address is text, never a link (a link is what phishing hands out).
        $this->assertStringNotContainsString('href="https://scouts.exemple.be', $email->bodyHtml);
    }

    public function testACustomisedEmailKeepsTheSameFooter(): void
    {
        $this->overrides->save('super_admin_revoked', 'Accès retiré', '<p>Texte de l\'unité.</p>', null);

        $email = $this->renderer(self::frame())->render('super_admin_revoked');

        $this->assertStringContainsString("Texte de l'unité.", $email->bodyText);
        foreach (['html' => $email->bodyHtml, 'text' => $email->bodyText] as $half => $body) {
            $this->assertStringContainsString('scouts.exemple.be', $body, $half);
            $this->assertStringContainsString('contact@exemple.be', $body, $half);
        }
    }

    /**
     * The multi-day event reminder used to sign « Bien à vous, » and
     * nothing else: rendered by a scheduled task that never passed the
     * unit's name.
     */
    public function testACallerThatForgotTheSiteNameStillSignsWithIt(): void
    {
        $email = $this->renderer(self::frame())->render('super_admin_revoked', []);

        $this->assertMatchesRegularExpression('/Bien à vous,\s*Unité Saint-Exemple/', $email->bodyText);
    }

    public function testACallersOwnValueWins(): void
    {
        $email = $this->renderer(self::frame())->render('super_admin_revoked', ['site_name' => 'Autre nom']);

        $this->assertStringContainsString('Autre nom', $email->bodyText);
    }

    public function testWithoutAContactTheFooterSaysNothingAboutOne(): void
    {
        $email = $this->renderer(new EmailFrame('Unité', 'exemple.be'))->render('super_admin_revoked');

        $this->assertStringNotContainsString('Pour nous écrire', $email->bodyText);
        $this->assertStringNotContainsString('Pour nous écrire', $email->bodyHtml);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function addresses(): array
    {
        return [
            'scheme and slash' => ['https://scouts.exemple.be/', 'scouts.exemple.be'],
            'subdirectory' => ['https://exemple.be/unite/', 'exemple.be/unite'],
            'no scheme' => ['exemple.be/', 'exemple.be'],
            'empty' => ['', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addresses')]
    public function testTheAddressIsWrittenTheWayAPersonTypesIt(string $baseUrl, string $expected): void
    {
        $this->assertSame($expected, EmailFrame::displayAddress($baseUrl));
    }
}
