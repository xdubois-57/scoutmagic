<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Controller;

use Core\Exception\UserFacingMessage;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Security\StoredCredentialDestination;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Modules\LlmConnector\Api\LlmTier;
use Modules\LlmConnector\Provider\AnthropicProvider;
use Modules\LlmConnector\Provider\MistralProvider;
use Modules\LlmConnector\Provider\ModelProbeCache;
use Modules\LlmConnector\Provider\ScalewayProvider;
use Modules\LlmConnector\Repository\ProviderModelRepository;
use Modules\LlmConnector\Repository\ProviderRepository;
use Modules\LlmConnector\Service\DailyCallBudget;
use Modules\LlmConnector\Service\LastFailureStore;
use Modules\LlmConnector\Service\OcrModelSelector;
use Modules\LlmConnector\Service\ProviderCatalogRefresher;
use Modules\LlmConnector\Service\TierModelResolver;
use Core\Scheduler\SchedulerService;
use Modules\LlmConnector\Task\RefreshModelsHandler;
use Twig\Environment;

class ConfigController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private ProviderRepository $providerRepo,
        private ProviderModelRepository $modelRepo,
        private OcrModelSelector $ocrModelSelector,
        private SchedulerService $schedulerService,
        private JournalService $journalService,
        /** Cleared by a passing test of the provider the site uses. */
        private ?LastFailureStore $lastFailure = null,
        /** The daily call budget (#1835): shown on the page, spent by the connection test. */
        private ?DailyCallBudget $budget = null
    ) {
    }

    /**
     * GET /config/llm — configuration page.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        RefreshModelsHandler::bootstrap($this->schedulerService);

        $providers = $this->providerRepo->findAll();

        // Group providers and models by driver. On the rare install that
        // already carries two rows for one driver (nothing enforced
        // uniqueness before), keep the lowest id — that is the row
        // ProviderRepository::findFirstActive() and findByDriver() both pick,
        // so the page shows the provider actually in use rather than a
        // shadowed duplicate.
        $providersByDriver = [];
        $modelsByDriver = [];
        foreach ($providers as $provider) {
            $driver = $provider['driver'];
            if (isset($providersByDriver[$driver]) && $providersByDriver[$driver]['id'] <= $provider['id']) {
                continue;
            }
            $providersByDriver[$driver] = $provider;
            $modelsByDriver[$driver] = $this->modelRepo->findByProvider($provider['id']);
        }

        $activeProvider = null;
        $cheapModel = null;
        $capableModel = null;
        $ocrModel = null;

        foreach ($providers as $provider) {
            if ($provider['is_active']) {
                $activeProvider = $provider;
                $resolver = new TierModelResolver($this->modelRepo);
                $scope = $this->probeScope($provider['id']);
                $cheapModel = $resolver->resolve($provider['id'], $provider['driver'], LlmTier::CHEAP, $scope);
                $capableModel = $resolver->resolve($provider['id'], $provider['driver'], LlmTier::CAPABLE, $scope);
                $ocrModel = $resolver->resolve($provider['id'], $provider['driver'], LlmTier::OCR, $scope);
                break;
            }
        }

        return $this->render('@llm_connector/config/index.html.twig', [
            'providers_by_driver' => $providersByDriver,
            'models_by_driver' => $modelsByDriver,
            'active_provider' => $activeProvider,
            'cheap_model' => $cheapModel,
            'capable_model' => $capableModel,
            'ocr_model' => $ocrModel,
            'available_drivers' => $this->getAvailableDrivers(),
            'budget' => $this->budgetView(),
        ]);
    }

    /**
     * GET /config/llm/budget — today's figures, for the card to refresh
     * itself. Read-only; never calls the provider.
     *
     * @param array<string, string> $params
     */
    public function budget(Request $request, array $params): Response
    {
        return $this->json(['success' => true, 'budget' => $this->budgetView()]);
    }

    /**
     * POST /config/llm/budget — saves the daily cap. The card saves on
     * change, so this answers with the refreshed figures: what was consumed
     * today is untouched, only the ceiling moves, and a raised cap takes
     * effect on the very next call.
     *
     * @param array<string, string> $params
     */
    public function saveBudget(Request $request, array $params): Response
    {
        $json = json_decode($request->getRawBody(), true);
        if (!is_array($json)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.']);
        }
        if (($guard = $this->guardCsrfJson($request, (string) ($json['_csrf_token'] ?? ''))) !== null) {
            return $guard;
        }
        if ($this->budget === null) {
            return $this->json(['success' => false, 'error' => 'Le plafond n\'a pas pu être enregistré.']);
        }

        $rawCap = $json['cap'] ?? '';
        $previous = $this->budget->cap();
        $error = is_string($rawCap) || is_int($rawCap) ? $this->budget->saveCap((string) $rawCap) : 'Valeur invalide.';
        if ($error !== null) {
            return $this->json(['success' => false, 'error' => $error]);
        }

        // The cap is stored: that is the answer, whatever the audit line
        // does. A journal that cannot be written must not make the page
        // claim the cap was refused — the card would then show a value the
        // database no longer holds.
        try {
            $this->journalService->log(
                'llm_connector',
                'llm_daily_cap_changed',
                'info',
                'Plafond journalier d\'appels IA modifié',
                ['old_cap' => $previous, 'new_cap' => $this->budget->cap()],
                AuthSession::getUserAccountId()
            );
        } catch (\Throwable) {
            error_log('ScoutMagic: the daily AI call cap was saved but its journal entry could not be written.');
        }

        return $this->json(['success' => true, 'budget' => $this->budgetView()]);
    }

    /**
     * What the « Budget IA » card draws — plain figures and sentences, the
     * same shape on first render and on every refresh.
     *
     * @return array<string, mixed>|null null when this controller has no budget (a narrow test)
     */
    private function budgetView(): ?array
    {
        if ($this->budget === null) {
            return null;
        }

        $snapshot = $this->budget->snapshot();

        return [
            'available' => $snapshot['available'],
            'used' => $snapshot['used'],
            'cap' => $snapshot['cap'],
            'remaining' => $snapshot['remaining'],
            'exhausted' => $snapshot['exhausted'],
            'percent' => $snapshot['cap'] > 0 ? min(100, (int) floor($snapshot['used'] * 100 / $snapshot['cap'])) : 0,
            'resets_at' => 'minuit',
            'categories' => $snapshot['categories'],
        ];
    }

    /**
     * POST /config/llm/providers — save or create a provider.
     *
     * @param array<string, string> $params
     */
    public function saveProvider(Request $request, array $params): Response
    {
        $json = json_decode($request->getRawBody(), true);
        if (!is_array($json)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.']);
        }

        $csrfToken = (string) ($json['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $name = trim((string) ($json['name'] ?? ''));
        $driver = trim((string) ($json['driver'] ?? ''));
        $apiEndpoint = trim((string) ($json['api_endpoint'] ?? ''));
        $apiKey = (string) ($json['api_key'] ?? '');
        $providerId = isset($json['id']) ? (int) $json['id'] : null;

        if ($name === '' || $driver === '' || $apiEndpoint === '') {
            return $this->json(['success' => false, 'error' => 'Tous les champs obligatoires doivent être remplis.']);
        }

        $validDrivers = array_column($this->getAvailableDrivers(), 'id');
        if (!in_array($driver, $validDrivers, true)) {
            return $this->json(['success' => false, 'error' => 'Driver invalide.']);
        }

        if (!$this->isValidEndpoint($apiEndpoint)) {
            return $this->json(['success' => false, 'error' => "L'adresse de l'API doit être une URL https valide."]);
        }

        // The page is one-provider-per-driver, but the client only sends an
        // id when its dropdown already knew about a saved provider. Without
        // this, a save that lost the id created a second row for the same
        // driver — invisible in the UI (which keys by driver) yet still
        // reachable by findFirstActive()'s id ASC ordering.
        if (($providerId === null || $providerId <= 0)) {
            $existing = $this->providerRepo->findByDriver($driver);
            if ($existing !== null) {
                $providerId = $existing['id'];
            }
        }

        // Every validation happens BEFORE the deactivate-then-activate block
        // below. Deactivating first meant a rejected save (missing API key,
        // unknown id) still turned every provider off: the administrator saw
        // an error, assumed nothing had changed, and every AI feature on the
        // site went quiet until the next successful save.
        $storedDriver = null;
        $storedEndpoint = null;
        if ($providerId !== null && $providerId > 0) {
            $stored = $this->providerRepo->findById($providerId);
            if ($stored === null) {
                return $this->json(['success' => false, 'error' => 'Fournisseur introuvable.']);
            }
            // The stored key is only ever sent where it was typed for (#1542).
            if (
                $apiKey === ''
                && ($stored['driver'] !== $driver
                    || !StoredCredentialDestination::sameOrigin((string) $stored['api_endpoint'], $apiEndpoint))
            ) {
                return $this->json(['success' => false, 'error' => 'La clé API enregistrée n\'est envoyée qu\'au '
                    . 'service pour lequel elle a été saisie. L\'adresse ou le fournisseur a changé : saisissez de '
                    . 'nouveau la clé.']);
            }
            $storedDriver = $stored['driver'];
            $storedEndpoint = (string) $stored['api_endpoint'];
        } elseif ($apiKey === '') {
            return $this->json(['success' => false, 'error' => 'La clé API est obligatoire pour un nouveau '
                . 'fournisseur.']);
        }

        // "Exactly one active provider" is maintained by a deactivate-then-
        // activate pair, so the two writes belong in one transaction — a
        // failure between them would otherwise leave no provider active.
        $stale = false;
        $write = function () use (
            &$providerId,
            &$stale,
            $storedDriver,
            $storedEndpoint,
            $name,
            $driver,
            $apiEndpoint,
            $apiKey
        ): void {
            $this->providerRepo->deactivateAll();

            if ($providerId === null || $providerId <= 0) {
                $providerId = $this->providerRepo->create($name, $driver, $apiEndpoint, $apiKey, true);

                return;
            }
            // Update existing — apiKey null means "keep existing"
            $kept = $this->providerRepo->update(
                $providerId,
                $name,
                $driver,
                $apiEndpoint,
                $apiKey !== '' ? $apiKey : null,
                true,
                $storedDriver,
                $storedEndpoint
            );
            if (!$kept) {
                $stale = true;
                // Rolls the deactivation back with the refused write.
                throw new \RuntimeException('provider changed during the save');
            }
        };
        try {
            $this->providerRepo->transactional($write);
        } catch (\RuntimeException $e) {
            if (!$stale) {
                throw $e;
            }

            return $this->json(['success' => false, 'error' => 'Ce fournisseur vient d\'être modifié par ailleurs. '
                . 'Rechargez la page avant d\'enregistrer.']);
        }

        $this->journalService->log(
            'llm_connector',
            'provider_saved',
            'info',
            "Fournisseur IA « {$name} » enregistré",
            ['provider_id' => $providerId, 'driver' => $driver, 'host' => parse_url($apiEndpoint, PHP_URL_HOST)],
            AuthSession::getUserAccountId()
        );

        return $this->json(['success' => true, 'provider_id' => $providerId]);
    }

    /**
     * POST /config/llm/providers/{id}/test — test connection to a provider.
     *
     * @param array<string, string> $params
     */
    public function testConnection(Request $request, array $params): Response
    {
        $json = json_decode($request->getRawBody(), true);
        if (!is_array($json)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.']);
        }

        $csrfToken = (string) ($json['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $providerId = isset($params['id']) ? (int) $params['id'] : 0;
        $provider = $this->providerRepo->findById($providerId);

        if ($provider === null) {
            return $this->json(['success' => false, 'error' => 'Fournisseur introuvable.']);
        }

        // Re-validate at use time, not only at save time: a host that
        // resolved to a public address when saved could resolve to an
        // internal one now (DNS rebinding) — audit M5.
        if (!\Core\Security\SsrfUrlValidator::isPublicHttpsUrl((string) $provider['api_endpoint'])) {
            return $this->json(['success' => false, 'error' => 'Point de terminaison invalide.']);
        }

        $startedAt = \Core\Config\AppClock::now();
        try {
            $driver = $this->createDriver($provider['driver'], $provider['api_endpoint'], $provider['api_key']);
            $this->ocrModelSelector->setJournalService($this->journalService, AuthSession::getUserAccountId());
            $refresher = new ProviderCatalogRefresher(
                $this->modelRepo,
                $this->ocrModelSelector,
                $this->journalService,
                AuthSession::getUserAccountId()
            );
            $catalog = $refresher->refresh($provider['id'], $driver, $provider['configuration_token']);
            if ($provider['is_active'] && $refresher->needsRetry()) {
                RefreshModelsHandler::scheduleRetry($this->schedulerService, $provider['id'], $startedAt, 0);
            }
            $modelCount = count($catalog->chatModelIds());

            if ($modelCount === 0) {
                return $this->json([
                    'success' => false,
                    'error' => 'Le fournisseur répond, mais aucun modèle de conversation compatible n’a pu être '
                        . 'vérifié. Les fonctions IA sont indisponibles. Consultez le journal pour les exclusions.',
                ]);
            }

            $this->journalService->log(
                'llm_connector',
                'models_refreshed',
                'info',
                "Connexion testée et modèles compatibles rafraîchis ({$provider['name']}, {$modelCount} modèle(s))",
                ['provider_id' => $provider['id'], 'model_count' => $modelCount],
                AuthSession::getUserAccountId()
            );
            $this->lastFailure?->clearAfterPassingTest((int) $provider['id'], $this->providerRepo);

            // Fetch assigned tier models
            $resolver = new TierModelResolver($this->modelRepo);
            $scope = ModelProbeCache::scopeFor($provider['driver'], $provider['api_endpoint'], $provider['api_key']);
            $cheapModel = $resolver->resolve($provider['id'], $provider['driver'], LlmTier::CHEAP, $scope);
            $capableModel = $resolver->resolve($provider['id'], $provider['driver'], LlmTier::CAPABLE, $scope);
            $ocrModel = $resolver->resolve($provider['id'], $provider['driver'], LlmTier::OCR, $scope);

            return $this->json([
                'success' => true,
                'message' => "Connexion réussie — {$modelCount} modèle(s) de conversation compatible(s)."
                    . ($ocrModel === null ? ' La lecture des photos et des documents scannés est indisponible.' : ''),
                'provider_name' => $provider['name'],
                'cheap_model' => $cheapModel ? $cheapModel['display_name'] : null,
                'capable_model' => $capableModel ? $capableModel['display_name'] : null,
                'ocr_model' => $ocrModel ? $ocrModel['display_name'] : null,
                'ocr_fallback' => false,
            ]);
        } catch (\Throwable $e) {
            // A bare \Throwable here caught anything the driver stack threw
            // — including Api\LlmException, whose message IS written for the
            // admin, and a PDOException, whose message is not. Log only error
            // metadata here; remote payloads can echo submitted content.
            $this->journalService->log(
                'llm_connector',
                'test_connection_failed',
                'error',
                'Échec du test de connexion au fournisseur IA',
                [
                    'provider_id' => $provider['id'],
                    'error_type' => $e::class,
                    'error_code' => $e->getCode(),
                ],
                AuthSession::getUserAccountId()
            );

            if ($provider['is_active']) {
                RefreshModelsHandler::scheduleRetry($this->schedulerService, $provider['id'], $startedAt, 0);
            }

            return $this->json([
                'success' => false,
                'error' => UserFacingMessage::from(
                    $e,
                    "La connexion au fournisseur IA a échoué — vérifiez la clé d'API et l'adresse du service, puis "
                        . "réessayez."
                ),
            ]);
        }
    }

    /**
     * @return array<int, array{id: string, label: string, default_endpoint: string}>
     */
    private function getAvailableDrivers(): array
    {
        return [
            ['id' => 'anthropic', 'label' => 'Anthropic (Claude)', 'default_endpoint' => 'https://api.anthropic.com'],
            ['id' => 'mistral', 'label' => 'Mistral AI', 'default_endpoint' => 'https://api.mistral.ai'],
            ['id' => 'scaleway', 'label' => 'Scaleway', 'default_endpoint' => 'https://api.scaleway.ai'],
        ];
    }

    private function probeScope(int $providerId): ?string
    {
        try {
            $provider = $this->providerRepo->findById($providerId);
            return $provider === null ? null
                : ModelProbeCache::scopeFor($provider['driver'], $provider['api_endpoint'], $provider['api_key']);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The endpoint is concatenated into a URL and handed to the HTTP layer,
     * so it must be a real https URL with a host — not merely non-empty. The
     * dropdown only supplies a default client-side; the posted value is
     * whatever the client chose to send.
     */
    private function isValidEndpoint(string $apiEndpoint): bool
    {
        if (filter_var($apiEndpoint, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        // The endpoint is fetched server-side (the stored API key is sent to
        // it), so it must be a genuine public https host — never an internal
        // address a crafted endpoint could turn into an SSRF read primitive
        // (audit M5). Reuses the shared private-range guard.
        return \Core\Security\SsrfUrlValidator::isPublicHttpsUrl($apiEndpoint);
    }

    protected function createDriver(
        string $driver,
        string $apiEndpoint,
        string $apiKey
    ): \Modules\LlmConnector\Provider\LlmProviderInterface
    {
        return match ($driver) {
            'anthropic' => new AnthropicProvider($apiEndpoint, $apiKey, $this->budget),
            'mistral' => new MistralProvider($apiEndpoint, $apiKey, $this->budget),
            'scaleway' => new ScalewayProvider($apiEndpoint, $apiKey, [], $this->budget),
            default => throw new \RuntimeException("Unknown driver: {$driver}"),
        };
    }
}
