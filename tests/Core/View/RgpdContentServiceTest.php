<?php

declare(strict_types=1);

namespace Tests\Core\View;

use Core\Config\SettingService;
use Core\Module\ModuleManager;
use Core\View\RgpdContentService;
use Core\View\RgpdGenerationException;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmResponse;
use PHPUnit\Framework\TestCase;
use Tests\Support\Privacy\BuildsPrivacyOrchestrator;

class RgpdContentServiceTest extends TestCase
{
    use BuildsPrivacyOrchestrator;

    private ModuleManager $moduleManager;
    private SettingService $settingService;

    protected function setUp(): void
    {
        $this->moduleManager = $this->createStub(ModuleManager::class);
        $this->moduleManager->method('getEnabledModuleIds')->willReturn([]);

        $this->settingService = $this->createStub(SettingService::class);
        $this->settingService->method('get')->willReturn('');
    }

    public function testGenerateWithAiRequestsAHighMaxTokensForTheLongFormDocument(): void
    {
        $llmConnector = $this->createMock(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('isTierAvailable')->willReturn(true);
        $llmConnector->expects($this->once())->method('complete')
            ->with($this->callback(fn(LlmRequest $request) => $request->maxTokens === 8192))
            ->willReturn(new LlmResponse(content: '<h2>Titre</h2><p>Contenu. Unité scoute est responsable du traitement.</p>', parsed: null, inputTokens: 10, outputTokens: 20, truncated: false));

        $service = new RgpdContentService($this->moduleManager, $this->settingService, self::privacyOrchestrator($this->settingService, []), $llmConnector);

        $result = $service->generateWithAi('Instructions');

        $this->assertStringContainsString('Contenu', $result);
    }

    public function testGenerateWithAiContinuesGenerationWhenTheFirstResponseIsTruncated(): void
    {
        $llmConnector = $this->createMock(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('isTierAvailable')->willReturn(true);
        $llmConnector->expects($this->exactly(2))->method('complete')
            ->willReturnOnConsecutiveCalls(
                new LlmResponse(content: '<h2>Titre</h2><p>Début du contenu', parsed: null, inputTokens: 10, outputTokens: 8192, truncated: true),
                new LlmResponse(content: ' et fin du contenu. Unité scoute est responsable du traitement.</p>', parsed: null, inputTokens: 10, outputTokens: 50, truncated: false)
            );

        $service = new RgpdContentService($this->moduleManager, $this->settingService, self::privacyOrchestrator($this->settingService, []), $llmConnector);

        $result = $service->generateWithAi('Instructions');

        $this->assertStringContainsString('Début du contenu et fin du contenu.', $result);
    }

    public function testContinuationRequestAsksToResumeFromThePartialContent(): void
    {
        $llmConnector = $this->createMock(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('isTierAvailable')->willReturn(true);

        $capturedContinuationRequest = null;
        $llmConnector->expects($this->exactly(2))->method('complete')
            ->willReturnCallback(function (LlmRequest $request) use (&$capturedContinuationRequest) {
                if ($capturedContinuationRequest === null && str_contains($request->prompt, 'Génère le contenu RGPD complet')) {
                    return new LlmResponse(content: '<h2>Titre</h2><p>Début du contenu', parsed: null, inputTokens: 10, outputTokens: 8192, truncated: true);
                }
                $capturedContinuationRequest = $request;
                return new LlmResponse(content: ' et fin. Unité scoute est responsable du traitement.</p>', parsed: null, inputTokens: 10, outputTokens: 50, truncated: false);
            });

        $service = new RgpdContentService($this->moduleManager, $this->settingService, self::privacyOrchestrator($this->settingService, []), $llmConnector);
        $service->generateWithAi('Instructions');

        $this->assertNotNull($capturedContinuationRequest);
        $this->assertStringContainsString('Début du contenu', $capturedContinuationRequest->prompt);
        $this->assertStringContainsString('Continue directement', $capturedContinuationRequest->prompt);
    }

    public function testGenerateWithAiThrowsAfterExhaustingAllContinuations(): void
    {
        $llmConnector = $this->createMock(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('isTierAvailable')->willReturn(true);
        // MAX_CONTINUATIONS = 2 → 1 initial call + 2 continuations = 3 total.
        $llmConnector->expects($this->exactly(3))->method('complete')->willReturn(
            new LlmResponse(content: '<h2>Titre</h2><p>Contenu incompl', parsed: null, inputTokens: 10, outputTokens: 8192, truncated: true)
        );

        $service = new RgpdContentService($this->moduleManager, $this->settingService, self::privacyOrchestrator($this->settingService, []), $llmConnector);

        // RgpdGenerationException, not a plain \RuntimeException: this
        // sentence is meant to reach the admin (see that class, and
        // Tests\Core\Http\Controller\RgpdConfigControllerErrorMessagesTest).
        $this->expectException(RgpdGenerationException::class);
        $this->expectExceptionMessageMatches('/tronquée/');
        $service->generateWithAi('Instructions');
    }

    public function testGenerateWithAiThrowsWhenNoConnectorIsConfigured(): void
    {
        $service = new RgpdContentService($this->moduleManager, $this->settingService, self::privacyOrchestrator($this->settingService, []), null);

        $this->expectException(RgpdGenerationException::class);
        $service->generateWithAi('Instructions');
    }

    public function testGenerateWithAiThrowsAndDoesNotReturnContentWhenNoControllerIsDesignated(): void
    {
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturnCallback(
            fn(string $key) => $key === 'site_name' ? 'Unité Test' : ''
        );

        $llmConnector = $this->createStub(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('isTierAvailable')->willReturn(true);
        $llmConnector->method('complete')->willReturn(
            new LlmResponse(content: '<h2>Titre</h2><p>Le site traite vos données.</p>', parsed: null, inputTokens: 10, outputTokens: 20, truncated: false)
        );

        $service = new RgpdContentService($this->moduleManager, $settingService, self::privacyOrchestrator($settingService, []), $llmConnector);

        $this->expectException(RgpdGenerationException::class);
        $this->expectExceptionMessageMatches('/responsable du traitement/');
        $service->generateWithAi('Instructions');
    }

    /**
     * An answer the sanitizer's own expressions cannot get through — a
     * `<head>` block running past PCRE's backtrack limit — is refused with
     * the sanitizer's sentence, never published half-cleaned, and the start
     * of the raw answer is logged for whoever has to diagnose it.
     */
    public function testAnAnswerTheSanitizerCannotCleanIsRefusedAndItsStartIsLogged(): void
    {
        $answer = '<head>' . str_repeat('a', 1_000_001) . '</head><p>Unité scoute est responsable du traitement.</p>';
        $llmConnector = $this->createStub(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('isTierAvailable')->willReturn(true);
        $llmConnector->method('complete')->willReturn(
            new LlmResponse(content: $answer, parsed: null, inputTokens: 10, outputTokens: 20, truncated: false)
        );
        $service = new RgpdContentService($this->moduleManager, $this->settingService, self::privacyOrchestrator($this->settingService, []), $llmConnector);
        $log = (string) tempnam(sys_get_temp_dir(), 'rgpd-log');
        $previousLog = ini_set('error_log', $log);

        try {
            $service->generateWithAi('Instructions');
            $this->fail('An answer that cannot be cleaned must not be returned.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Erreur regex lors du nettoyage du HTML généré (head)', $e->getMessage());
        } finally {
            ini_set('error_log', (string) $previousLog);
            $logged = (string) file_get_contents($log);
            unlink($log);
        }

        $this->assertStringContainsString(
            'RGPD AI Generation Error: Erreur regex lors du nettoyage du HTML généré (head)',
            $logged
        );
        $this->assertStringContainsString(
            'Raw LLM Response (first 1000 chars): <head>' . str_repeat('a', 994),
            $logged
        );
    }

    /**
     * Moved with the page it read (chantier RGPD, IT-05): the core's
     * privacy documentation keeps disclosing what the usage report and the
     * diagnostic archive carry.
     */
    public function testTheCorePrivacyDocumentDisclosesTheUsageStatisticsAndDiagnosticPackage(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/privacy/core.md');

        $this->assertStringContainsString('Statistiques d\'utilisation', $content);
        $this->assertStringContainsString('n\'est pas anonyme', $content);
        $this->assertStringContainsString('aucune donnée de membre', $content);
        $this->assertStringContainsString('Archive de diagnostic', $content);
        $this->assertStringContainsString('jamais transmise automatiquement', $content);
        $this->assertStringContainsString('adresses IP', $content);
    }

    /**
     * The default content is the short notice (chantier RGPD, IT-05),
     * filled in by the site — no longer a static page covering every
     * module there is.
     */
    public function testTheDefaultContentIsTheNoticeFilledInBySite(): void
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key) => ['site_name' => 'Unité Test', 'contact_email' => 'rgpd@unite.be'][$key] ?? ''
        );

        $content = (new RgpdContentService($this->moduleManager, $settings, self::privacyOrchestrator($settings, [])))
            ->getDefaultContent();

        $this->assertStringContainsString('L\'unité scoute Unité Test', $content);
        $this->assertStringContainsString('responsable du traitement', $content);
        $this->assertStringContainsString('rgpd@unite.be', $content);
        $this->assertStringContainsString('<span id="rgpd-last-updated">Date de publication</span>', $content);
    }

    public function testTheDelegateSettingReachesTheNotice(): void
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key) => $key === RgpdContentService::DPO_SETTING ? 'Jeanne Dupont, dpo@unite.be' : ''
        );
        $service = new RgpdContentService($this->moduleManager, $settings, self::privacyOrchestrator($settings, []));

        $this->assertStringContainsString(
            'Délégué à la protection des données : Jeanne Dupont, dpo@unite.be',
            $service->getDefaultContent()
        );
        $this->assertStringNotContainsString(
            'Délégué à la protection',
            (new RgpdContentService(
                $this->moduleManager,
                $this->settingService,
                self::privacyOrchestrator($this->settingService, [])
            ))->getDefaultContent()
        );
    }

    /**
     * The notice carries no date of its own (chantier RGPD, IT-06): the date
     * the page shows is the archived version's (Core\Privacy\Policy\
     * PrivacyPolicyVersion::renderedHtml()). The service hands back the
     * placeholder, so the text it renders twice hashes the same.
     */
    public function testTheNoticeCarriesThePlaceholderAndNoDateOfItsOwn(): void
    {
        $service = new RgpdContentService(
            $this->moduleManager,
            $this->settingService,
            self::privacyOrchestrator($this->settingService, [])
        );

        $this->assertStringContainsString(
            \Core\Privacy\Notice\PrivacyNotice::LAST_UPDATED_PLACEHOLDER,
            $service->getDefaultContent()
        );
        $this->assertSame($service->getDefaultContent(), $service->getDefaultContent());
    }

    public function testTheDocumentationLinkTargetsTheInstalledVersion(): void
    {
        $service = new RgpdContentService(
            $this->moduleManager,
            $this->settingService,
            self::privacyOrchestrator($this->settingService, []),
            null,
            '1.2.0'
        );

        $this->assertStringContainsString('/blob/v1.2.0/docs/privacy/README.md', $service->getDefaultContent());
    }

    /**
     * The telephony provider of the SOS line is named while `sos_staff` is
     * enabled, in Europe.
     */
    public function testTheSosLineNamesItsTelephonyProviderWhileEnabled(): void
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn(['sos_staff']);
        $privacy = self::privacyOrchestrator($this->settingService, ['sos_staff']);

        $enabled = (new RgpdContentService($moduleManager, $this->settingService, $privacy))->getDefaultContent();
        $disabled = (new RgpdContentService(
            $this->moduleManager,
            $this->settingService,
            self::privacyOrchestrator($this->settingService, [])
        ))->getDefaultContent();

        $this->assertStringContainsString('OVH Télécom (France, UE)', $enabled);
        $this->assertStringContainsString('dans l\'Espace économique européen', $enabled);
        $this->assertStringNotContainsString('OVH Télécom', $disabled);
    }

    // ── The prompt (chantier RGPD, IT-05: ten rules, from the notice) ───

    /**
     * The prompt starts from the notice and the declared facts — the
     * 135 KB reference page and its forty rules are gone with it.
     */
    public function testThePromptStartsFromTheNoticeAndKeepsTenRules(): void
    {
        $prompt = $this->capturePrompt([]);
        $notice = (new RgpdContentService(
            $this->moduleManager,
            $this->settingService,
            self::privacyOrchestrator($this->settingService, [])
        ))->getDefaultContent();

        $this->assertStringContainsString("Notice de référence :\n" . $notice, $prompt);
        $this->assertStringContainsString("\n10. ", $prompt);
        $this->assertStringNotContainsString("\n11. ", $prompt);
        $this->assertStringContainsString('responsable du traitement', $prompt);
        $this->assertStringContainsString('Ne change aucune durée', $prompt);
        $this->assertStringContainsString('Suis les instructions de l\'administrateur', $prompt);
        $this->assertStringContainsString('Ne demande jamais d\'accepter la notice', $prompt);
        $this->assertLessThan(20000, strlen($prompt), 'The prompt no longer carries a reference page.');
    }

    // ── The SubProcessorProvider hook (§7.4) ────────────────────────────

    /**
     * @param string[] $enabledModuleIds
     */
    private function capturePrompt(array $enabledModuleIds, \Core\Module\SubProcessorProvider ...$providers): string
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn($enabledModuleIds);

        $captured = null;
        $connector = $this->createStub(LlmConnectorInterface::class);
        $connector->method('isTierAvailable')->willReturn(true);
        $connector->method('complete')->willReturnCallback(
            function (LlmRequest $request) use (&$captured): LlmResponse {
                $captured = $request->systemPrompt;
                return new LlmResponse(content: '<h2>Contenu</h2><p>Unité scoute est responsable du traitement.</p>', parsed: null, inputTokens: 10, outputTokens: 10, truncated: false);
            }
        );

        $service = new RgpdContentService(
            $moduleManager,
            $this->settingService,
            self::privacyOrchestrator($this->settingService, $enabledModuleIds),
            $connector
        );
        foreach ($providers as $provider) {
            $service->addSubProcessorProvider($provider);
        }
        $service->generateWithAi('Instructions.');

        $this->assertIsString($captured);

        return $captured;
    }

    /**
     * Issue #355: the federation's data protection policy is cited from the
     * register of external sources, and the default content names the same
     * address — one URL, watched weekly and at every release.
     */
    public function testTheFederationPolicyComesFromTheRegister(): void
    {
        $prompt = $this->capturePrompt([]);

        $this->assertStringContainsString(\Core\ExternalSource\ExternalSources::DATA_PROTECTION_PAGE, $prompt);
        $this->assertStringContainsString(
            \Core\ExternalSource\ExternalSources::DATA_PROTECTION_PAGE,
            (new RgpdContentService(
                $this->moduleManager,
                $this->settingService,
                self::privacyOrchestrator($this->settingService, [])
            ))->getDefaultContent()
        );
    }

    public function testThePromptCarriesEverySubProcessorTheModulesDeclare(): void
    {
        $prompt = $this->capturePrompt(
            ['llm_connector', 'gallery'],
            new class implements \Core\Module\SubProcessorProvider {
                public function getSubProcessors(): array
                {
                    return [new \Core\Module\SubProcessorView(
                        \Core\Module\SubProcessorView::CATEGORY_AI,
                        'Anthropic (États-Unis, hors UE)',
                        'Traitement par intelligence artificielle',
                        'Claude Haiku (économique, OCR)'
                    )];
                }
            },
            new class implements \Core\Module\SubProcessorProvider {
                public function getSubProcessors(): array
                {
                    return [new \Core\Module\SubProcessorView(
                        \Core\Module\SubProcessorView::CATEGORY_MEDIA_STORAGE,
                        'Hetzner Object Storage (Allemagne/Finlande, UE)',
                        'Hébergement des photos et vidéos de la galerie',
                        null,
                        false
                    )];
                }
            }
        );

        // In the declared facts, with what the notice cannot carry (the
        // models), and in the notice itself, with the transfer it implies.
        $this->assertStringContainsString(
            '- Anthropic (États-Unis, hors UE) — Traitement par intelligence artificielle (Claude Haiku (économique, '
                . 'OCR)) — transfert hors EEE possible',
            $prompt
        );
        $this->assertStringContainsString(
            '- Hetzner Object Storage (Allemagne/Finlande, UE) — Hébergement des photos et vidéos de la galerie — '
                . 'dans l\'EEE',
            $prompt
        );
        $this->assertStringContainsString(
            'hors de l\'Espace économique européen par : Anthropic (États-Unis, hors UE).',
            $prompt
        );
    }

    public function testThePromptNamesNoSubProcessorWhenTheProvidingModulesAreDisabledOrUnconfigured(): void
    {
        // No provider registered at all — the disabled-module case (the
        // composition root only ever registers an enabled module's hook).
        $prompt = $this->capturePrompt([]);

        $this->assertStringContainsString("- Prestataires engagés :\n\nRègles :", $prompt);
        $this->assertStringNotContainsString('Anthropic', $prompt);
    }

    public function testAnEnabledButUnconfiguredModuleDeclaresNothingAndThePromptSaysSo(): void
    {
        // The hook is DYNAMIC: an enabled module whose configuration
        // engages nobody answers an empty list — a potential
        // sub-processor is not a sub-processor.
        $emptyProvider = new class implements \Core\Module\SubProcessorProvider {
            public function getSubProcessors(): array
            {
                return [];
            }
        };
        $prompt = $this->capturePrompt(['llm_connector', 'gallery'], $emptyProvider, $emptyProvider);

        $this->assertStringContainsString("- Prestataires engagés :\n\nRègles :", $prompt);
        $this->assertStringContainsString('Nos prestataires traitent vos données dans l\'Espace économique européen.', $prompt);
    }

    // ── IT-07: the prompt does not grow, the instructions prime ─────────

    /**
     * « Piège » of IT-07: personalising with the AI must not bring back the
     * prompt IT-05 cut down — the rules, the facts and their framing are
     * counted here without the two parts that are the unit's own (the
     * notice, the instructions). It is the number of words today, exactly:
     * a rule that needs more has to make room for itself, and whoever
     * raises this number says why in the same change.
     */
    public function testThePromptAroundTheNoticeAndTheInstructionsDoesNotGrow(): void
    {
        $prompt = $this->capturePrompt([]);
        $notice = (new RgpdContentService(
            $this->moduleManager,
            $this->settingService,
            self::privacyOrchestrator($this->settingService, [])
        ))->getDefaultContent();

        $frame = str_replace(["Notice de référence :\n" . $notice, "Instructions de l'administrateur :\nInstructions."], '', $prompt);
        $this->assertNotSame($prompt, $frame);
        $words = count(preg_split('/\s+/u', trim($frame)) ?: []);

        $this->assertLessThanOrEqual(self::PROMPT_FRAME_WORDS, $words, 'The prompt grew: make room rather than add.');
    }

    /** Measured when IT-07 shipped, lowered by issue #1942; see the test above. */
    private const PROMPT_FRAME_WORDS = 375;

    /**
     * « Piège » of IT-07: the administrator's instructions override the
     * starting text — but not the mandatory mentions, nor the durations,
     * the controller and the sub-processors (rules 1 to 4). Said once, in
     * the rule that gives them precedence; and the instructions come after
     * the rules, so the model reads them as what the rules govern.
     */
    public function testTheInstructionsPrimeOverTheNoticeButNotOverTheMandatoryRules(): void
    {
        $prompt = $this->capturePrompt([]);

        $this->assertStringContainsString(
            '6. Suis les instructions de l\'administrateur : elles priment sur la notice de référence, sauf sur les règles 1 à 4.',
            $prompt
        );
        $this->assertStringContainsString('2. Garde chaque mention obligatoire de la notice de référence', $prompt);
        $this->assertGreaterThan(strpos($prompt, "\n10. "), strpos($prompt, "Instructions de l'administrateur :\nInstructions."));
        $this->assertStringContainsString('pas plus long que la notice de référence', $prompt, 'A draft aims at the notice\'s size.');
    }

    public function testWordsAreCountedAsAReaderSeesThem(): void
    {
        $this->assertSame(0, RgpdContentService::wordCount('<p> </p>'));
        $this->assertSame(4, RgpdContentService::wordCount('<h2>Vos</h2><p>droits&nbsp;et <strong>recours</strong></p>'));
    }

    /**
     * Inline markup inside a word leaves one word; a block boundary, or a
     * line break, separates two (review of #1715).
     */
    public function testInlineMarkupSplitsNoWordAndBlocksDo(): void
    {
        $this->assertSame(
            [1, 2, 3, 2, 2],
            [
                RgpdContentService::wordCount('<p>Con<strong>fi</strong>dentialité</p>'),
                RgpdContentService::wordCount('<p>Vos <a href="/rgpd">dr<em>oi</em>ts</a></p>'),
                RgpdContentService::wordCount('<h2>Titre</h2><p>un</p><ul><li>deux</li></ul>'),
                RgpdContentService::wordCount('ligne<br>suivante'),
                RgpdContentService::wordCount('<td>a</td><td>b</td>'),
            ]
        );
    }

    // ── IT-07: the facts a unit's text is reviewed against ──────────────

    public function testTheFactsFingerprintIsStableAndFollowsTheModulesTheSubProcessorsAndTheDelegate(): void
    {
        $none = $this->fingerprint([]);
        $this->assertNotNull($none);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $none);
        $this->assertSame($none, $this->fingerprint([]), 'The same facts, the same fingerprint.');

        $this->assertNotSame($none, $this->fingerprint(['gallery']), 'A module enabled is a change.');
        $this->assertNotSame($none, $this->fingerprint([], new class implements \Core\Module\SubProcessorProvider {
            public function getSubProcessors(): array
            {
                return [new \Core\Module\SubProcessorView(\Core\Module\SubProcessorView::CATEGORY_AI, 'Anthropic', 'IA')];
            }
        }), 'A sub-processor engaged is a change.');
        $this->assertNotSame($none, $this->fingerprint([], dpo: 'dpo@example.org'), 'A delegate designated is a change.');
        $this->assertNotSame(
            $this->fingerprint([], dpo: 'dpo@example.org'),
            $this->fingerprint([], dpo: 'autre-dpo@example.org'),
            'A delegate replaced by another is a change.'
        );
        $this->assertSame(
            $this->fingerprint([], dpo: 'dpo@example.org'),
            $this->fingerprint([], dpo: "  dpo@example.org\n"),
            'Surrounding whitespace is no change of delegate.'
        );
    }

    /**
     * @param string[] $enabledModuleIds
     */
    private function fingerprint(array $enabledModuleIds, ?\Core\Module\SubProcessorProvider $provider = null, string $dpo = ''): ?string
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('getEnabledModuleIds')->willReturn($enabledModuleIds);
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key): string => $key === RgpdContentService::DPO_SETTING ? $dpo : ''
        );
        $service = new RgpdContentService($moduleManager, $settings, self::privacyOrchestrator($settings, $enabledModuleIds));
        if ($provider !== null) {
            $service->addSubProcessorProvider($provider);
        }

        return $service->factsFingerprint();
    }
}
