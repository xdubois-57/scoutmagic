<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Provider\Ovh;

use Core\Exception\UserFacingException;

/**
 * Low-level OVH REST API failure (network error or an HTTP 4xx/5xx from
 * OVH) — caught and re-thrown as Api\ProviderException by
 * OvhTelephonyProvider, which is the only class other module code should
 * depend on.
 *
 * Marked {@see UserFacingException}: every message here is a French
 * sentence written for the admin configuring the telephony provider. What
 * is NOT in the message is OVH's or cURL's own words — this class used to
 * be built as `"Erreur réseau lors de l'appel à l'API OVH : {$curlError}"`
 * and from the API's `message` field, both of which reached the
 * configuration page verbatim. They now travel in {@see self::$detail},
 * for the journal and the log; the HTTP status stays in the sentence,
 * because it is short, safe and the one thing that distinguishes "vos
 * droits sont insuffisants" from "OVH est en panne".
 */
class OvhApiException extends \RuntimeException implements UserFacingException
{
    /**
     * cURL's error text, or the body OVH answered with — English, written
     * by a third party, and never part of getMessage().
     */
    public readonly ?string $detail;

    /** OVH's HTTP status; null when no answer came back. */
    public readonly ?int $httpStatus;

    /**
     * OVH's machine code for the refusal (`INVALID_CREDENTIAL`,
     * `Client::BadRequest`…), null when it gave none or something else than
     * a code. Unlike {@see self::$detail}, it is safe to journal.
     */
    public readonly ?string $errorCode;

    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        ?string $detail = null,
        ?int $httpStatus = null,
        ?string $errorCode = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->detail = $detail;
        $this->httpStatus = $httpStatus;
        $this->errorCode = self::codeOrNull($errorCode);
    }

    /**
     * No response at all: DNS, TLS, connection refused, timeout.
     */
    public static function networkFailure(string $detail): self
    {
        return new self(
            'Le service de téléphonie OVH est injoignable — vérifiez la connexion réseau du serveur, puis réessayez.',
            0,
            null,
            $detail !== '' ? $detail : null
        );
    }

    /**
     * OVH answered, and said no.
     */
    public static function httpError(int $status, string $detail, ?string $errorCode = null): self
    {
        return new self(
            "L'API OVH a refusé la requête (erreur HTTP {$status}) — vérifiez les clés d'API et les droits "
                . "accordés, puis réessayez.",
            0,
            null,
            $detail !== '' ? $detail : null,
            $status,
            $errorCode
        );
    }

    /**
     * The same refusal, told for « Générer une Consumer Key » (issue #2120):
     * that call carries the Application Key alone, so there is no secret
     * and no granted right to blame yet.
     */
    public static function consumerKeyRefused(self $refusal): self
    {
        $status = $refusal->httpStatus;
        $sentence = match (true) {
            $status === 400 => "OVH a jugé la demande d'autorisation invalide (erreur HTTP 400). Vos clés ne sont "
                . 'pas forcément en cause : vérifiez que le site est à jour, puis réessayez. Le détail technique '
                . 'est inscrit au journal.',
            $status === 401, $status === 403 => "OVH n'a pas accepté l'Application Key (erreur HTTP {$status}) — "
                . "vérifiez les clés de l'étape 1, créées sur la console API d'OVH Europe, puis réessayez.",
            $status === 429 => 'OVH limite temporairement les demandes (erreur HTTP 429) — patientez quelques '
                . 'minutes, puis réessayez.',
            $status !== null && $status >= 500 => "Le service d'OVH rencontre une panne (erreur HTTP {$status}) — "
                . 'réessayez plus tard.',
            default => $refusal->getMessage(),
        };

        return new self($sentence, 0, $refusal, $refusal->detail, $status, $refusal->errorCode);
    }

    /**
     * OVH said yes and left out the key or the validation link.
     */
    public static function incompleteConsumerKey(int $status): self
    {
        return new self(
            "La réponse d'OVH est incomplète — aucune Consumer Key n'a été enregistrée. Réessayez plus tard.",
            0,
            null,
            null,
            $status
        );
    }

    /**
     * Letters and underscores, `::` between namespaces: the shape of OVH's
     * codes, and one no key, address, number or URL can take.
     */
    private static function codeOrNull(?string $code): ?string
    {
        return $code !== null && strlen($code) <= 64
            && preg_match('/\A[A-Za-z_]+(?:::[A-Za-z_]+)*\z/', $code) === 1
            ? $code
            : null;
    }
}
