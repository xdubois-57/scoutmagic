<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Api;

use Core\Exception\UserFacingException;

/**
 * Exception thrown by the LLM connector when a request cannot be fulfilled.
 *
 * Every message this class carries is written for the person looking at the
 * screen, which is what {@see UserFacingException} claims — so the provider's
 * own words never go in it. `apiError()` used to build `'Erreur API : ' .
 * "HTTP 401 — {\"type\":\"error\",\"error\":{\"message\":\"invalid x-api-key\"}}"`
 * from Provider\HttpTransport and that string was rendered verbatim in a
 * flash message and a JSON body.
 *
 * The detail is not lost: it travels in {@see self::$detail}, which
 * Service\LlmConnectorService journals and which a caller may log, and the
 * HTTP status — short, stable, and genuinely useful to whoever configured
 * the provider — stays in the sentence itself.
 */
class LlmException extends \RuntimeException implements UserFacingException
{
    public const NO_PROVIDER = 1;
    public const NO_MODEL = 2;
    public const RATE_LIMITED = 3;
    public const TIMEOUT = 4;
    public const API_ERROR = 5;
    /**
     * The request could not be built on this side of the wire: the provider
     * was never contacted, so this is never a provider failure (#718 § C
     * point 9). Since 1.4.0 — it was reported as API_ERROR before.
     */
    public const INVALID_REQUEST = 6;
    /**
     * The provider could not be reached at all and nothing timed out: the
     * connection was refused, the name did not resolve, the certificate was
     * rejected. Since 1.5.0 — it was reported as TIMEOUT before, with a
     * sentence about a delay that never elapsed (#1512).
     */
    public const UNREACHABLE = 7;
    /**
     * The installation's daily call budget is spent (#1835): refused HERE,
     * before any request left the server. Distinct from RATE_LIMITED, which
     * is the provider saying « too many requests » — this one is ours, it
     * lifts at midnight or when the superadmin raises the cap, and it must
     * never be recorded as a provider failure.
     */
    public const DAILY_BUDGET_REACHED = 8;
    /**
     * The call counter could not be read or reserved safely (#1835): no
     * request is sent rather than one that could not be counted. Like
     * DAILY_BUDGET_REACHED, a local refusal and never a provider failure.
     */
    public const BUDGET_UNAVAILABLE = 9;

    /**
     * The provider's own words — an HTTP response body, a driver name, a
     * JSON error object. For the journal and the log, never for the page:
     * it is English, it is written by a third party, and it is exactly what
     * getMessage() must not contain.
     */
    public readonly ?string $detail;

    /**
     * The HTTP status the provider answered with, when it answered one —
     * for telling a refused credential (401/403), which stays refused until
     * somebody changes the key, from a failure the next call may not meet
     * (issue #1450). Null for anything that was not an HTTP refusal.
     */
    public readonly ?int $httpStatus;

    /**
     * When a DAILY_BUDGET_REACHED refusal lifts on its own — the next
     * midnight of the unit's clock (#1835). A consumer that must not lose
     * what it was working on (a stored mail waiting to be read) asks to be
     * called again then instead of giving up; null for every other failure.
     */
    public readonly ?\DateTimeImmutable $availableAgainAt;

    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        ?string $detail = null,
        ?int $httpStatus = null,
        ?\DateTimeImmutable $availableAgainAt = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->detail = $detail;
        $this->httpStatus = $httpStatus;
        $this->availableAgainAt = $availableAgainAt;
    }

    /**
     * The provider refused the credential itself (HTTP 401 or 403): no retry
     * succeeds until the key or the account is changed, so somebody has to
     * act.
     */
    public function isCredentialRefusal(): bool
    {
        return $this->httpStatus === 401 || $this->httpStatus === 403;
    }

    /**
     * A refusal made on this side, before any request: the provider was
     * never contacted, so nothing about it can be inferred (#718 § C
     * point 9, #1835).
     */
    public function isLocalBudgetRefusal(): bool
    {
        return $this->getCode() === self::DAILY_BUDGET_REACHED || $this->getCode() === self::BUDGET_UNAVAILABLE;
    }

    public static function dailyBudgetReached(?\DateTimeImmutable $availableAgainAt = null): self
    {
        return new self(
            'Le plafond journalier d\'appels à l\'intelligence artificielle est atteint — cette fonction '
                . 'est indisponible jusqu\'à demain, ou jusqu\'à ce qu\'un administrateur relève le plafond.',
            self::DAILY_BUDGET_REACHED,
            null,
            null,
            null,
            $availableAgainAt
        );
    }

    public static function budgetUnavailable(): self
    {
        return new self(
            'Le compteur d\'appels à l\'intelligence artificielle est indisponible — aucune requête n\'a été '
                . 'envoyée, réessayez plus tard.',
            self::BUDGET_UNAVAILABLE
        );
    }

    public static function noProvider(): self
    {
        return new self('Aucun fournisseur IA actif configuré.', self::NO_PROVIDER);
    }

    public static function noModel(LlmTier $tier): self
    {
        return new self("Aucun modèle assigné au tier « {$tier->value} ».", self::NO_MODEL);
    }

    /**
     * @param string $detail the provider's own rate-limit response, kept out
     *                       of the message and carried for the journal
     */
    public static function rateLimited(string $detail = ''): self
    {
        return new self(
            'Le fournisseur IA a reçu trop de requêtes coup sur coup — réessayez dans quelques minutes.',
            self::RATE_LIMITED,
            null,
            $detail !== '' ? $detail : null
        );
    }

    public static function timeout(): self
    {
        return new self('Le fournisseur IA n\'a pas répondu à temps.', self::TIMEOUT);
    }

    /**
     * @param string $detail what the stream layer said (refused, unresolved
     *                       name, certificate) — journalled, never displayed
     */
    public static function unreachable(string $detail = ''): self
    {
        return new self(
            'Le fournisseur IA est injoignable — vérifiez son adresse et que le serveur peut y accéder, '
                . 'puis réessayez.',
            self::UNREACHABLE,
            null,
            $detail !== '' ? $detail : null
        );
    }

    /**
     * @param string   $detail     the provider's own error text — journalled,
     *                             never displayed
     * @param int|null $httpStatus kept in the sentence on purpose: it is
     *                             short, it is not the provider's prose, and
     *                             it is the one thing that tells an admin
     *                             whether to check the key (401/403) or just
     *                             retry (5xx)
     */
    public static function apiError(string $detail, ?int $httpStatus = null): self
    {
        $message = $httpStatus !== null
            ? "Le fournisseur IA a refusé la requête (erreur HTTP {$httpStatus}) — vérifiez la clé et l'adresse du "
                . "fournisseur, puis réessayez."
            : 'Le fournisseur IA a renvoyé une réponse inattendue — réessayez dans quelques instants.';

        return new self($message, self::API_ERROR, null, $detail !== '' ? $detail : null, $httpStatus);
    }

    /**
     * The provider answered with a redirect, which is not followed (#1269).
     *
     * **The target is not in the sentence, nor in the detail.** It is
     * whatever the response pointed at — the one address the API key must
     * not travel to, and not one an administrator should be invited to
     * copy into the configuration. The status is kept: it is short and it
     * is ours to show.
     */
    public static function redirected(int $httpStatus): self
    {
        return new self(
            "Le fournisseur IA a répondu par une redirection (HTTP {$httpStatus}), qui n'est pas suivie — "
                . "vérifiez l'adresse configurée pour ce fournisseur.",
            self::API_ERROR,
            null,
            "Redirect not followed (HTTP {$httpStatus})."
        );
    }

    /** The response went past the ceiling the transport reads up to (#1269). */
    public static function responseTooLarge(int $maxBytes): self
    {
        return new self(
            'Le fournisseur IA a renvoyé une réponse trop volumineuse — elle n\'a pas été lue.',
            self::API_ERROR,
            null,
            "Response larger than {$maxBytes} bytes."
        );
    }

    /**
     * The stored provider address no longer leads to a public https host
     * (#1269, SECURITY.md §17) — refused before the API key leaves the
     * server. Which check failed is not said: the sentence is read by
     * whoever triggered the call, and the address is the superadmin's to
     * look at.
     */
    public static function unsafeEndpoint(): self
    {
        return new self(
            'L\'adresse enregistrée pour le fournisseur IA ne mène plus à une adresse publique en https — '
                . 'vérifiez-la dans la configuration du connecteur IA.',
            self::API_ERROR
        );
    }

    /**
     * The request could not even be built — our side of the wire, not the
     * provider's (an unencodable prompt, see Provider\HttpTransport).
     */
    public static function invalidRequest(string $detail): self
    {
        return new self(
            'La requête n\'a pas pu être préparée pour le fournisseur IA — le contenu à envoyer contient des '
                . 'caractères illisibles.',
            self::INVALID_REQUEST,
            null,
            $detail !== '' ? $detail : null
        );
    }

    /**
     * A provider row naming a driver this build has no implementation for —
     * a configuration problem, not a call that failed.
     */
    public static function unknownDriver(string $driver): self
    {
        return new self(
            'Ce type de fournisseur IA n\'est pas pris en charge — choisissez un fournisseur dans la liste proposée.',
            self::API_ERROR,
            null,
            "Unknown driver: {$driver}"
        );
    }
}
