<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingService;
use Core\Http\Controller\RgpdConfigController;
use Core\Http\Request;
use Core\Journal\JournalService;
use Core\Module\ModuleManager;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyDraftService;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\Security\RbacGuard;
use Core\Security\Role;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Configuration > RGPD after the short notice (chantier RGPD, IT-05): the
 * data protection officer's details, optional and empty by default — and,
 * since IT-07, the state of the one document in force.
 */
final class RgpdConfigDpoTest extends TestCase
{
    /** @var array<string, string> what setInternal() wrote */
    private array $written = [];

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    // ── The route ───────────────────────────────────────────────────────

    public function testTheRouteIsRegisteredAtSuperadminOnItsAction(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');

        $this->assertMatchesRegularExpression(
            "~addRoute\\('POST', '/config/rgpd/dpo', RgpdConfigController::class, 'saveDpo', 'superadmin'\\);~",
            $contents
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function roles(): array
    {
        return [
            'a superadmin' => ['superadmin', true],
            'a « chef d\'unité »' => ['admin', false],
            'a chief' => ['chief', false],
        ];
    }

    #[DataProvider('roles')]
    public function testOnlyASuperadminReachesIt(string $role, bool $allowed): void
    {
        AuthSession::login(1, 'someone@test.be', $role);

        $response = (new RbacGuard())->enforce(Role::fromString('superadmin'));

        if ($allowed) {
            $this->assertNull($response);
        } else {
            $this->assertNotNull($response);
            $this->assertSame(403, $response->getStatusCode());
        }
    }

    // ── Saving ──────────────────────────────────────────────────────────

    public function testTheDetailsAreSavedTrimmedAndThePageReloaded(): void
    {
        AuthSession::login(1, 'super@test.be', 'superadmin');

        $response = $this->controller()->saveDpo(
            $this->post(['dpo_contact' => "  Jeanne Dupont, dpo@unite.be  ", '_csrf_token' => $this->csrfToken()]),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([RgpdContentService::DPO_SETTING => 'Jeanne Dupont, dpo@unite.be'], $this->written);
    }

    public function testAnEmptyFieldRemovesTheDelegateFromTheNotice(): void
    {
        AuthSession::login(1, 'super@test.be', 'superadmin');

        $this->controller()->saveDpo($this->post(['dpo_contact' => '   ', '_csrf_token' => $this->csrfToken()]), []);

        $this->assertSame([RgpdContentService::DPO_SETTING => ''], $this->written);
    }

    public function testATooLongValueIsRefusedAndNothingIsWritten(): void
    {
        AuthSession::login(1, 'super@test.be', 'superadmin');

        $response = $this->controller()->saveDpo($this->post([
            'dpo_contact' => str_repeat('a', RgpdConfigController::DPO_MAX_LENGTH + 1),
            '_csrf_token' => $this->csrfToken(),
        ]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->written);
    }

    public function testWithoutAValidTokenNothingIsWritten(): void
    {
        AuthSession::login(1, 'super@test.be', 'superadmin');
        $this->csrfToken();

        $response = $this->controller()->saveDpo(
            $this->post(['dpo_contact' => 'Jeanne', '_csrf_token' => 'not-the-token']),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->written);
    }

    // ── The page ────────────────────────────────────────────────────────

    /**
     * @return array<string, array{string, bool}>
     */
    public static function storedTexts(): array
    {
        return [
            'nothing stored' => ['', false],
            'an emptied text, after « Réinitialiser »' => ['', false],
            'blank' => ['   ', false],
            'the unit\'s text' => ['<p>Notre texte</p>', true],
        ];
    }

    /**
     * No modes any more (chantier RGPD, IT-07): the page says which of the
     * two documents is in force, read in the same single read as its text.
     */
    #[DataProvider('storedTexts')]
    public function testThePageSaysWhetherTheUnitsTextOrTheLivingNoticeIsInForce(string $stored, bool $unitText): void
    {
        $body = $this->controller($stored)
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString($unitText ? 'TEXTE_UNITE' : 'NOTICE_VIVANTE', $body);
    }

    /**
     * Under a unit's text the page shows the living notice read-only, for
     * the review that asks to compare the two — and the text in force stays
     * the unit's (review of #1715). Under the notice there is nothing to
     * compare.
     */
    public function testUnderTheUnitsTextThePageShowsTheLivingNoticeReadOnly(): void
    {
        $body = $this->controller('<p>Notre texte</p>', twig: TestTwig::create())
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertMatchesRegularExpression(
            '#id="rgpd-current-text"[^>]*>\s*<p>Notre texte</p>\s*</div>#',
            $body,
            'The text in force is the unit\'s.'
        );
        $this->assertMatchesRegularExpression(
            '#<details[^>]*id="rgpd-notice-preview"[^>]*>\s*<summary>Comparer avec la notice remplie par le site \(non publiée\)</summary>'
                . '.*?<h2>Notice</h2>\s*</div>\s*</details>#s',
            $body
        );
    }

    public function testUnderTheLivingNoticeThereIsNoSecondCopyOfIt(): void
    {
        $body = $this->controller('', twig: TestTwig::create())
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringNotContainsString('rgpd-notice-preview', $body);
        $this->assertSame(1, substr_count($body, '<h2>Notice</h2>'));
    }

    public function testThePageShowsTheSavedDelegate(): void
    {
        $body = $this->controller('', 'Jeanne Dupont')
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString('DPO=Jeanne Dupont', $body);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function controller(string $stored = '', string $dpo = '', ?Environment $twig = null): RgpdConfigController
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key) => match ($key) {
                RgpdContentService::DPO_SETTING => $dpo,
                default => '',
            }
        );
        $settings->method('setInternal')->willReturnCallback(
            function (string $key, string $value): void {
                $this->written[$key] = $value;
            }
        );

        $editable = $this->createStub(EditableContentService::class);
        $editable->method('getWithAuthor')->willReturn(['value' => $stored, 'modifiedBy' => 1]);

        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');

        $twig ??= new Environment(new ArrayLoader([
            'config/rgpd.html.twig' => '{{ unit_text ? "TEXTE_UNITE" : "NOTICE_VIVANTE" }} DPO={{ dpo_contact }}',
        ]));

        return new RgpdConfigController(
            $twig,
            $content,
            $settings,
            $this->createStub(ModuleManager::class),
            $this->createStub(JournalService::class),
            new PrivacyPolicyService(
                $settings,
                $editable,
                $content,
                $this->createStub(PrivacyPolicyVersionRepository::class),
                $this->createStub(PolicyAcknowledgementRepository::class)
            ),
            $this->createStub(PrivacyPolicyDraftService::class)
        );
    }

    /**
     * @param array<string, string> $body
     */
    private function post(array $body): Request
    {
        return new Request('POST', '/config/rgpd/dpo', [], $body, [], []);
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $token;
    }
}
