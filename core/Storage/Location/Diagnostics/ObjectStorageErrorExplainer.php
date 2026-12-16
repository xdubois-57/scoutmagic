<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location\Diagnostics;

use Core\Storage\Location\StorageLocationException;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmTier;

/**
 * Optional dependency on the llm_connector module (ARCHITECTURE.md §7.5)
 * — the « Expliquer avec l'IA » button
 * (`Core\Http\Controller\StorageConfigController`)
 * is hidden whenever isAvailable() is false. Never sends the secret key
 * itself to the model, only its length, so a diagnosis can still reason
 * about credential-shaped mistakes (e.g. a truncated or swapped key)
 * without ever exposing the actual secret to a third-party API.
 *
 * The access key ID does not go either (issue #1586, SECURITY.md § 18):
 * alone it opens nothing, but it is half a credential and it names the
 * account at the storage provider. Its first {@see self::ACCESS_KEY_PREFIX}
 * characters and its length are enough to recognise a format or a key
 * pasted into the wrong field, and the full ID is masked wherever the
 * provider's own message repeats it. The form says all this next to the
 * button, before anything is sent.
 */
class ObjectStorageErrorExplainer
{
    /** How many leading characters of the access key ID the model sees. */
    public const ACCESS_KEY_PREFIX = 4;

    /**
     * Below this length no prefix is sent at all: four characters of a
     * six-character ID would be most of it.
     */
    private const ACCESS_KEY_MIN_LENGTH_FOR_PREFIX = 12;

    public function __construct(private ?LlmConnectorInterface $llmConnector = null)
    {
    }

    public function isAvailable(): bool
    {
        return $this->llmConnector !== null && $this->llmConnector->isAvailable();
    }

    /**
     * @throws StorageLocationException when unavailable or the AI call fails
     */
    public function explain(
        string $provider,
        string $endpoint,
        string $region,
        string $bucket,
        string $accessKey,
        int $secretKeyLength,
        string $errorMessage,
        ?string $technicalError = null
    ): string {
        if ($this->llmConnector === null || !$this->llmConnector->isAvailable()) {
            throw new StorageLocationException('Service IA non disponible.');
        }

        // The SDK's own line is the diagnostic material — « The request
        // signature we calculated does not match » and « The specified
        // bucket does not exist » are different mistakes that both reach
        // the admin as « vérifiez vos identifiants ». Asking the model to
        // explain the French summary alone was asking it to guess.
        $prompt = "Fournisseur : {$provider}\n"
            . "Endpoint : {$endpoint}\n"
            . "Région : {$region}\n"
            . "Bucket : {$bucket}\n"
            . 'Access key : ' . self::describeAccessKey($accessKey) . "\n"
            . "Secret key : (non transmise — longueur : {$secretKeyLength} caractères)\n"
            . "Diagnostic affiché à l'administrateur :\n" . self::maskAccessKey($errorMessage, $accessKey)
            . ($technicalError !== null && trim($technicalError) !== ''
                ? "\nMessage technique exact renvoyé par le fournisseur :\n"
                    . self::maskAccessKey($technicalError, $accessKey)
                : '');

        $request = new LlmRequest(
            tier: LlmTier::CHEAP,
            prompt: $prompt,
            systemPrompt: 'Tu es un assistant technique qui aide un administrateur bénévole, non expert, à configurer '
                . 'le stockage objet compatible S3 (Hetzner, Cloudflare R2, Scaleway, OVHcloud, ou un fournisseur '
                . 'personnalisé) '
                . 'd\'un site web associatif. On te donne la configuration saisie (sans la clé secrète, uniquement sa '
                . 'longueur ; l\'identifiant de clé d\'accès réduit à ses premiers caractères et à sa longueur) '
                . 'ainsi que le message d\'erreur technique reçu lors du test de connexion. '
                . 'Explique en français, en 3 à 5 phrases courtes et concrètes, la cause la plus probable pour CE '
                . 'fournisseur '
                . 'précis et l\'action exacte à réaliser pour la corriger (quel champ modifier, où le trouver dans la '
                . 'console '
                . 'du fournisseur). Ne donne pas de conseils génériques de sécurité, va droit à la cause probable.'
        );

        try {
            $response = $this->llmConnector->complete($request);
        } catch (LlmException $e) {
            if ($e->isLocalBudgetRefusal()) {
                // The daily AI budget (#1835): the connector's own sentence
                // is written for the reader and says it will not work today.
                throw new StorageLocationException($e->getMessage(), 0, $e);
            }
            // Appending the connector's message used to quote the AI
            // provider's own HTTP body onto the configuration page — one
            // third party's error text explaining another's.
            throw new StorageLocationException(
                "L'explication n'a pas pu être générée par l'IA — réessayez dans quelques instants.",
                0,
                $e
            );
        }

        return trim($response->content);
    }

    /**
     * « AKIA… (20 caractères) », or the length alone for an ID too short
     * to give a prefix away. Public so the form's notice and the prompt
     * cannot describe two different things.
     */
    public static function describeAccessKey(string $accessKey): string
    {
        $accessKey = trim($accessKey);
        $length = mb_strlen($accessKey);
        if ($length === 0) {
            return '(vide)';
        }
        if ($length < self::ACCESS_KEY_MIN_LENGTH_FOR_PREFIX) {
            return "(non transmis — longueur : {$length} caractères)";
        }

        return mb_substr($accessKey, 0, self::ACCESS_KEY_PREFIX) . "… ({$length} caractères)";
    }

    /**
     * The provider's text with every occurrence of the full ID replaced by
     * a marker. An ID of three characters or fewer is no real key, and
     * replacing it would garble the very message being explained.
     */
    private static function maskAccessKey(string $text, string $accessKey): string
    {
        $accessKey = trim($accessKey);
        if (mb_strlen($accessKey) < 4) {
            return $text;
        }

        return str_ireplace($accessKey, '[identifiant de clé masqué]', $text);
    }
}
