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
     * Issue #1838: the comparison with the living notice is gone altogether
     * — whether or not the unit published its own text — and the text in
     * force stays the unit's. The notice is still generated (default
     * policy, reset, AI), just no longer shown beside the unit's text.
     */
    public function testThePageNeverShowsAComparisonWithTheLivingNotice(): void
    {
        $withUnitText = $this->controller('<p>Notre texte</p>', twig: TestTwig::create())
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();
        $withNotice = $this->controller('', twig: TestTwig::create())
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertMatchesRegularExpression(
            '#id="rgpd-current-text"[^>]*>\s*<p>Notre texte</p>\s*</div>#',
            $withUnitText,
            'The text in force is the unit\'s.'
        );
        foreach ([$withUnitText, $withNotice] as $body) {
            $this->assertStringNotContainsString('rgpd-notice-preview', $body);
            $this->assertStringNotContainsString('Comparer avec la notice', $body);
        }
        $this->assertStringNotContainsString('NOTICE_VIVANTE', $withUnitText, 'The living notice is not shown under the unit\'s text.');
        $this->assertSame(1, substr_count($withNotice, '<h2>Notice</h2>'));
    }

    /**
     * Issue #1838: « Politique publiée » and « Personnaliser avec l'IA » are
     * two independent native <details>, folded by default — no `open`.
     */
    public function testThePolicyStateAndTheAiCardAreIndependentFoldedDetails(): void
    {
        $body = $this->controller('<p>Notre texte</p>', twig: TestTwig::create())
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        foreach (['rgpd-policy-state', 'ai-prompt-card'] as $id) {
            $this->assertMatchesRegularExpression('#<details[^>]*\sid="' . $id . '"#', $body);
            $this->assertDoesNotMatchRegularExpression('#<details[^>]*\sid="' . $id . '"[^>]*\sopen[\s>=]#', $body);
        }
        $this->assertMatchesRegularExpression('#<details[^>]*id="rgpd-policy-state".*?id="reset-btn".*?</details>#s', $body, '« Réinitialiser » stays in the folded card.');
        $this->assertStringContainsString('id="ai-prompt-busy"', $body);
    }

    /**
     * Issue #1838: both review alerts (facts changed, facts not recorded)
     * no longer point to the removed comparison, still ask to verify the
     * published text and still offer « Confirmer la relecture ».
     *
     * @return iterable<string, array{string}>
     */
    public static function reviewReasons(): iterable
    {
        yield 'facts changed' => ['previous-facts'];
        yield 'facts not recorded' => [''];
    }

    #[DataProvider('reviewReasons')]
    public function testTheReviewAlertDoesNotPointToTheRemovedComparison(string $reviewedFacts): void
    {
        $body = $this->controller('<p>Notre texte</p>', twig: TestTwig::create(), facts: 'current-facts', reviewedFacts: $reviewedFacts)
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString('id="rgpd-review"', $body, 'The alert is shown.');
        $this->assertStringContainsString('relisez-le, corrigez-le avec « Modifier » puis « Publier »', $body);
        $this->assertStringContainsString('Confirmer la relecture', $body);
        $this->assertStringNotContainsString('Comparer avec', $body);
        $this->assertStringNotContainsString('plus haut', $body);
    }

    public function testThePageShowsTheSavedDelegate(): void
    {
        $body = $this->controller('', 'Jeanne Dupont')
            ->index(new Request('GET', '/config/rgpd', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString('DPO=Jeanne Dupont', $body);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function controller(string $stored = '', string $dpo = '', ?Environment $twig = null, ?string $facts = null, string $reviewedFacts = ''): RgpdConfigController
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key) => match ($key) {
                RgpdContentService::DPO_SETTING => $dpo,
                PrivacyPolicyService::REVIEWED_FACTS_SETTING => $reviewedFacts,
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
        $content->method('factsFingerprint')->willReturn($facts);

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
