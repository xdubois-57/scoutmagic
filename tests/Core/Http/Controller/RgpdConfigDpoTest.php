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
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\Security\RbacGuard;
use Core\Security\Role;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Configuration > RGPD after the short notice (chantier RGPD, IT-05): the
 * data protection officer's details, optional and empty by default, and
 * the warning a stored « Personnalisé » or « Généré par IA » text gets now
 * that the default notice was redesigned under it.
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
     * @return array<string, array{string, string, bool}>
     */
    public static function storedTexts(): array
    {
        return [
            'the default mode' => ['default', '', false],
            'the default mode, with a text left over' => ['default', '<p>Ancien texte</p>', false],
            'a custom text' => ['custom', '<p>Notre texte</p>', true],
            'a generated text' => ['ai', '<p>Texte généré</p>', true],
            'the custom mode, nothing stored' => ['custom', '', false],
        ];
    }

    /**
     * A stored « Personnalisé » or « Généré par IA » text is left untouched
     * by the update, and the page says the default notice changed under it.
     */
    #[DataProvider('storedTexts')]
    public function testThePageSignalsTheRedesignOnlyOverAStoredText(string $mode, string $stored, bool $signalled): void
    {
        $body = $this->controller($mode, $stored)
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString($signalled ? 'REFONTE' : 'PAS_DE_REFONTE', $body);
    }

    public function testThePageShowsTheSavedDelegate(): void
    {
        $body = $this->controller('default', '', 'Jeanne Dupont')
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString('DPO=Jeanne Dupont', $body);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function controller(string $mode = 'default', string $stored = '', string $dpo = ''): RgpdConfigController
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key) => match ($key) {
                'rgpd_generation_mode' => $mode,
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
        $editable->method('get')->willReturn($stored);

        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');

        $twig = new Environment(new ArrayLoader([
            'config/rgpd.html.twig' => '{{ stored_text_kept ? "REFONTE" : "PAS_DE_REFONTE" }} DPO={{ dpo_contact }}',
        ]));

        return new RgpdConfigController(
            $twig,
            $editable,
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
            )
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
