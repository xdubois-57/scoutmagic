<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Service;

use Core\Config\AppClock;
use Core\Journal\JournalService;
use Core\Security\SsrfUrlValidator;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmResponse;
use Modules\LlmConnector\Api\LlmTier;
use Modules\LlmConnector\Provider\AnthropicProvider;
use Modules\LlmConnector\Provider\LlmProviderInterface;
use Modules\LlmConnector\Provider\MistralProvider;
use Modules\LlmConnector\Provider\ScalewayProvider;
use Modules\LlmConnector\Provider\ModelProbeCache;
use Modules\LlmConnector\Provider\ModelProbeStatus;
use Modules\LlmConnector\Repository\ProviderModelRepository;
use Modules\LlmConnector\Repository\ProviderRepository;

/**
 * Facade implementing the public LlmConnectorInterface.
 * Resolves tier → provider → model, calls the provider, wraps the response.
 * Never logs prompt/response content (potential user data). Only metadata.
 */
class LlmConnectorService implements LlmConnectorInterface
{
    // Always sent to the provider (LlmRequest::$maxTokens overrides it) —
    // some drivers (Scaleway, Mistral) previously sent no output-length cap
    // at all, silently falling back to the provider's own server-side
    // default, which could be far too small for a long-form request and
    // produce an accepted-but-truncated response with no way to detect it.
    private const DEFAULT_MAX_TOKENS = 4096;

    public function __construct(
        private ProviderRepository $providerRepo,
        private ProviderModelRepository $modelRepo,
        private JournalService $journalService,
        /**
         * Where the last call's outcome is kept (#718 § C point 9). Null
         * records nothing — a caller that only renders a page, or a narrow
         * test. Only a call that reached a driver counts: the two refusals
         * before it are a configuration gap, which LlmAttentionProvider
         * reads from isAvailable() instead.
         */
        private ?LastFailureStore $lastFailure = null,
        /**
         * Whether the stored provider address may still be called (#1269).
         * Null is the real check, {@see SsrfUrlValidator::isStoredHttpsTargetStillSafe()};
         * injectable only so a test can point a driver at its local stub
         * server, which is plain http on 127.0.0.1 by construction.
         *
         * @var (\Closure(string): bool)|null
         */
        private ?\Closure $endpointIsStillSafe = null,
        /**
         * The daily call budget (#1835), handed to every driver this
         * service builds: it is spent inside Provider\HttpTransport, once
         * per request actually sent, so this façade never counts itself.
         * Null only for a narrow test with no database.
         */
        private ?DailyCallBudget $budget = null
    ) {
    }

    public function isAvailable(): bool
    {
        $provider = $this->activeProvider();
        if ($provider === null) {
            return false;
        }

        foreach (LlmTier::cases() as $tier) {
            if ($this->resolveModel($provider, $tier) !== null) {
                return true;
            }
        }

        return false;
    }

    public function isTierAvailable(LlmTier $tier): bool
    {
        $provider = $this->activeProvider();
        if ($provider === null) {
            return false;
        }

        return $this->resolveModel($provider, $tier) !== null;
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $provider = $this->activeProvider();
        if ($provider === null) {
            throw $this->journalRefusal(LlmException::noProvider(), $request->tier, null, null);
        }

        $model = $this->resolveModel($provider, $request->tier);
        if ($model === null) {
            throw $this->journalRefusal(
                LlmException::noModel($request->tier),
                $request->tier,
                (string) $provider['name'],
                null
            );
        }

        // **Checked again here, not only when it was saved** (#1269,
        // SECURITY.md §17). The API key travels to this address on every
        // call, and a host that resolved public when the superadmin saved
        // it can resolve inside the hosting network now (rebinding, a
        // lapsed domain), or the row can have arrived since the form — a
        // restore, a hand-edited column. Refused before the driver exists,
        // so before a single header leaves the server.
        if (!$this->mayCall($provider['api_endpoint'])) {
            throw $this->journalRefusal(
                LlmException::unsafeEndpoint(),
                $request->tier,
                (string) $provider['name'],
                $model['model_id']
            );
        }

        $driverInstance = $this->createDriver(
            $provider['driver'],
            $provider['api_endpoint'],
            $provider['api_key'],
            ($model['supports_images'] ?? false) ? [$model['model_id']] : []
        );

        $options = [
            'system_prompt' => $request->systemPrompt,
            'attachments' => $request->attachments,
            'response_schema' => $request->responseSchema,
            'max_tokens' => $request->maxTokens ?? self::DEFAULT_MAX_TOKENS,
            // Statistics only; the tier is the one technical category a
            // request reliably carries.
            'budget_category' => $request->tier->value,
        ];

        if ($request->timeoutSeconds !== null) {
            $options['timeout'] = $request->timeoutSeconds;
        }

        try {
            $providerResponse = $driverInstance->complete($model['model_id'], $request->prompt, $options);
        } catch (LlmException $e) {
            if ($e->isLocalBudgetRefusal()) {
                // Refused on this side before any request: not a provider
                // failure, so no « dernier appel en échec », no
                // `llm_request_failed` per refusal (DailyCallBudget journals
                // the day's cap once). A counter that could not be used is
                // the one case worth a line each time — it is a fault.
                if ($e->getCode() === LlmException::BUDGET_UNAVAILABLE) {
                    $this->journalRefusal($e, $request->tier, (string) $provider['name'], $model['model_id']);
                }
                throw $e;
            }
            if ($driverInstance instanceof ScalewayProvider && ScalewayProvider::isUnsupportedRoute($e)) {
                $this->recordUnsupportedModel($provider['id'], $driverInstance->probeScope(), $model['model_id']);
            }
            // `warning` for what the next call may not meet — a timeout, a
            // rate limit, a 5xx — and `error` for a refused key, which every
            // later call meets too until somebody changes it (#1450).
            $this->journalService->log(
                'llm_connector',
                'llm_request_failed',
                $e->isCredentialRefusal() ? 'error' : 'warning',
                'Requête IA échouée',
                [
                    'provider' => $provider['name'],
                    'tier' => $request->tier->value,
                    'model' => $model['model_id'],
                    'error_code' => $e->getCode(),
                    // The provider's own words, which Api\LlmException keeps
                    // out of its message on purpose. The journal is where
                    // they belong — this is the entry an admin reads when
                    // the page only said "erreur HTTP 401".
                    'error_detail' => $e->detail,
                ],
                null
            );
            // A request that could not even be built never reached the
            // provider: recording it would raise « le dernier appel a
            // échoué » against a provider that answered nothing.
            if (!in_array($e->getCode(), [LlmException::INVALID_REQUEST, LlmException::NO_MODEL], true)) {
                $this->lastFailure?->recordFailure($e->getCode(), AppClock::now());
            }
            throw $e;
        }

        $this->lastFailure?->clear();

        // `truncated` and `content_length` are here because "completed"
        // alone is a lie by omission on a reasoning model: it spends the
        // max_tokens cap thinking, returns an EMPTY answer with
        // finish_reason "length", and the journal said the request had
        // completed — which it had, having produced nothing. The caller
        // then reports "the model said nothing" and nobody can tell that
        // from "the budget was too small". Two integers make the entry
        // answer that on its own; neither is content, so the rule that
        // this journal never carries prompt or response text still holds.
        $this->journalService->log(
            'llm_connector',
            'llm_request_completed',
            'info',
            'Requête IA terminée',
            [
                'provider' => $provider['name'],
                'tier' => $request->tier->value,
                'model' => $model['model_id'],
                'input_tokens' => $providerResponse->inputTokens,
                'output_tokens' => $providerResponse->outputTokens,
                'max_tokens' => (int) $options['max_tokens'],
                'truncated' => $providerResponse->truncated,
                'content_length' => mb_strlen($providerResponse->content),
            ],
            null
        );

        // If a response schema was provided, attempt to parse the response as JSON
        $parsed = null;
        if ($request->responseSchema !== null) {
            $decoded = json_decode($this->extractJson($providerResponse->content), true);
            if (is_array($decoded)) {
                $parsed = $decoded;
            }
        }

        return new LlmResponse(
            content: $providerResponse->content,
            parsed: $parsed,
            inputTokens: $providerResponse->inputTokens,
            outputTokens: $providerResponse->outputTokens,
            truncated: $providerResponse->truncated
        );
    }

    /**
     * The active provider, or null when there is none — including when its
     * stored API key cannot be decrypted.
     *
     * ProviderRepository decrypts the key eagerly, so a wrong/rotated
     * encryption key makes findFirstActive() throw DecryptionException. That
     * used to escape isAvailable(), which several callers invoke while
     * rendering a page: it turned an unusable API key into a 500 on the
     * PUBLIC retrospective board (Modules\Retro\Controller\
     * RetroBoardController::show()), the news editor and the gallery config
     * page. An unreadable key means "no AI", never "the site is down".
     *
     * @return array{id: int, name: string, driver: string, api_endpoint: string, api_key: string}|null
     */
    private function activeProvider(): ?array
    {
        try {
            return $this->providerRepo->findFirstActive();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The stored-value check rather than the save-time one: a host the
     * resolver cannot answer for right now is not a refusal, because the
     * call about to be made cannot reach anything either — an address
     * that resolves somewhere it must not be reached is.
     */
    private function mayCall(string $endpoint): bool
    {
        $check = $this->endpointIsStillSafe
            ?? static fn (string $url): bool => SsrfUrlValidator::isStoredHttpsTargetStillSafe($url);

        return $check($endpoint);
    }

    /**
     * A request refused before it ever reached a provider, in the journal.
     *
     * These two refusals — no active provider, no model on the requested
     * tier — used to be the only failures this service left no trace of:
     * a driver error journals `llm_request_failed`, but a configuration
     * gap threw straight back to the caller. An administrator looking for
     * why a feature did nothing found an empty journal and concluded the
     * feature had never run, which was true and told them nothing.
     *
     * Same action key as a driver failure on purpose: "the request did not
     * happen" is one thing to filter on, and `error_code` says which kind.
     * The level is where the two part company (issue #1450): every refusal
     * here — no provider, no model, an address that no longer leads to a
     * public https host — is a configuration gap that fails every call
     * until somebody fills it, so it is `error`. A driver failure in
     * complete() is `error` only when the provider refused the credential
     * (HTTP 401/403, LlmException::isCredentialRefusal()), which persists
     * the same way, and `warning` otherwise — a timeout, a rate limit, a
     * 5xx the next call may not meet.
     */
    private function journalRefusal(
        LlmException $exception,
        LlmTier $tier,
        ?string $providerName,
        ?string $model
    ): LlmException {
        $this->journalService->log(
            'llm_connector',
            'llm_request_failed',
            'error',
            'Requête IA échouée',
            [
                'provider' => $providerName ?? '(aucun)',
                'tier' => $tier->value,
                'model' => $model ?? '(aucun)',
                'error_code' => $exception->getCode(),
                'error_detail' => $exception->getMessage(),
            ],
            null
        );

        return $exception;
    }

    /**
     * Availability and calls share the same capability guard. In particular,
     * a CHEAP text assignment never establishes that OCR can accept images.
     *
     * @param array{id: int, driver: string, api_endpoint: string, api_key: string} $provider
     * @return array{id: int, provider_id: int, model_id: string, display_name: string, supports_images?: bool}|null
     */
    private function resolveModel(array $provider, LlmTier $tier): ?array
    {
        $scope = ModelProbeCache::scopeFor($provider['driver'], $provider['api_endpoint'], $provider['api_key']);
        return (new TierModelResolver($this->modelRepo))->resolve($provider['id'], $provider['driver'], $tier, $scope);
    }

    private function recordUnsupportedModel(int $providerId, string $scope, string $modelId): void
    {
        try {
            $cache = new ModelProbeCache($this->modelRepo->modelProbeCache($providerId), $scope);
            $cache->record($modelId, ModelProbeStatus::CHAT_UNSUPPORTED);
            $this->modelRepo->storeModelProbeCache($providerId, $cache->toArray());
        } catch (\Throwable) {
            // A cache write must never hide the original provider error.
        }
    }

    /**
     * Structured output here is prompt-instructed, not enforced by the
     * provider API, so a model sometimes wraps its JSON in a markdown
     * code fence (or adds stray text around it) despite being told not
     * to. Strips that wrapping so json_decode() sees the object itself —
     * mirrors Service\OcrModelSelector::extractJson() (tier-selection
     * has the same prompt-instructed-JSON fragility).
     */
    private function extractJson(string $content): string
    {
        if (preg_match('/```(?:json)?\s*\n?(\{.*?\})\n?\s*```/s', $content, $matches)) {
            return $matches[1];
        }

        if (preg_match('/(\{.*\})/s', $content, $matches)) {
            return $matches[1];
        }

        return $content;
    }

    /**
     * Instantiate the appropriate provider driver.
     *
     * @param list<string> $verifiedImageModels
     */
    private function createDriver(
        string $driver,
        string $apiEndpoint,
        string $apiKey,
        array $verifiedImageModels = []
    ): LlmProviderInterface {
        return match ($driver) {
            'anthropic' => new AnthropicProvider($apiEndpoint, $apiKey, $this->budget),
            'mistral' => new MistralProvider($apiEndpoint, $apiKey, $this->budget),
            'scaleway' => new ScalewayProvider($apiEndpoint, $apiKey, $verifiedImageModels, $this->budget),
            default => throw LlmException::unknownDriver($driver),
        };
    }
}
