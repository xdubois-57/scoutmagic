<?php

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;

class LoginPageTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $this->twig = TestTwig::create();
        $this->twig->addGlobal('site_name', 'Test Scout');
        $this->twig->addGlobal('is_authenticated', false);
        $this->twig->addGlobal('current_path', '/login');
        $this->twig->addGlobal('menus', []);
        $this->twig->addGlobal('active_menu_id', '');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('current_user_display_name', '');
        $this->twig->addGlobal('current_user_role_label', '');
        $this->twig->addGlobal('current_user_member_count', 0);
        $this->twig->addGlobal('current_user_email', '');
    }

    public function testLoginPageHasThreeActiveTabs(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);

        // All three tabs should be present and active (no 'disabled' class)
        $this->assertStringContainsString('data-tab="magic-link"', $html);
        $this->assertStringContainsString('data-tab="password"', $html);
        $this->assertStringContainsString('data-tab="passkey"', $html);
        $this->assertStringNotContainsString('nav-link disabled', $html);
    }

    public function testMagicLinkTabIsSelectedByDefault(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);

        // Magic link tab button should have 'active' class
        $this->assertMatchesRegularExpression('/data-tab="magic-link"[^>]*>Lien magique/', $html);
        // Magic link tab content should NOT have d-none
        $this->assertStringContainsString('id="tab-magic-link" class=""', $html);
        // Password and passkey tab contents should have d-none
        $this->assertStringContainsString('id="tab-password" class="d-none"', $html);
        $this->assertStringContainsString('id="tab-passkey" class="d-none"', $html);
    }

    public function testPasswordTabHasEmailAndPasswordFields(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);

        $this->assertStringContainsString('id="password-email"', $html);
        $this->assertStringContainsString('id="password-input"', $html);
        $this->assertStringContainsString('id="password-login-btn"', $html);
    }

    public function testPasskeyTabHasFingerprintIconAndButton(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);

        $this->assertStringContainsString('bi-fingerprint', $html);
        $this->assertStringContainsString('id="passkey-login-btn"', $html);
        $this->assertStringContainsString('Utiliser ma clé', $html);
    }

    public function testCsrfTokenIsPresentInPage(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token_123',
            'default_login_method' => 'magic-link',
        ]);

        $this->assertStringContainsString('test_token_123', $html);
    }

    public function testRgpdConsentCheckboxIsPresentInEachLoginBoxAndLinksToRgpdPage(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);

        // Module addendum: one checkbox per tab, each placed inside its own
        // login box just above that tab's submit button — not a single
        // shared checkbox outside the boxes.
        $this->assertStringContainsString('id="policy-acknowledged-checkbox-magic-link"', $html);
        $this->assertStringContainsString('id="policy-acknowledged-checkbox-password"', $html);
        $this->assertStringContainsString('id="policy-acknowledged-checkbox-passkey"', $html);
        $this->assertStringContainsString('href="/rgpd"', $html);
    }

    /**
     * The box is an acknowledgement, not a consent (chantier RGPD, IT-06):
     * « J'ai pris connaissance de… », three times, each carrying the version
     * of the policy the page shows — what the session records. A page that
     * could not read the version still renders a box that counts.
     */
    public function testEachBoxSaysItWasReadAndCarriesTheVersionShown(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
            'policy_version' => 'abcdef012345',
        ]);

        $this->assertSame(3, substr_count($html, 'value="abcdef012345"'));
        $this->assertStringNotContainsString('J\'accepte', $html);
        // The link opens the version the box carries, not whatever /rgpd
        // shows by the time it is opened (review of #1708) — still in the
        // document reader of the installed app.
        $this->assertSame(3, substr_count(
            $html,
            'J\'ai pris connaissance de la <a href="/rgpd/abcdef012345" target="_blank" rel="noopener" '
                . 'data-document-reader="Protection des données">'
        ));

        $withoutVersion = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);
        $this->assertSame(3, preg_match_all('/id="policy-acknowledged-checkbox-[a-z-]+" value="1"/', $withoutVersion));
        $this->assertSame(3, substr_count($withoutVersion, 'J\'ai pris connaissance de la <a href="/rgpd" '));
    }

    public function testPasswordTabIsPreselectedWhenDefaultLoginMethodIsPassword(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'password',
        ]);

        $this->assertStringContainsString('id="tab-password" class=""', $html);
        $this->assertStringContainsString('id="tab-magic-link" class="d-none"', $html);
        $this->assertStringContainsString('id="tab-passkey" class="d-none"', $html);
    }

    public function testForgotPasswordLinkIsPresentOnPasswordTab(): void
    {
        $html = $this->twig->render('auth/login.html.twig', [
            'csrf_token' => 'test_token',
            'default_login_method' => 'magic-link',
        ]);

        $this->assertStringContainsString('id="forgot-password-link"', $html);
        $this->assertStringContainsString('id="forgot-password-form"', $html);
    }
}
