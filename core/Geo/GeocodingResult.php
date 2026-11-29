<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Geo;

/**
 * What Core\Geo\GeocodingService answers for one address — three outcomes,
 * and the third is not a softer version of the second (issue #1491).
 *
 * - FOUND: `$point` is set.
 * - UNKNOWN: the service answered, validly, and knows nothing about this
 *   address — or the address was too thin to be sent at all. This is a
 *   fact about the ADDRESS: asking again tomorrow gives the same answer.
 * - UNAVAILABLE: no valid answer arrived — no response at all (DNS,
 *   refused connection, timeout), a refusal (429 too many requests, 403
 *   blocked), a server error, or a 200 whose body is not the JSON list the
 *   service promises. This is a fact about the NETWORK or the SERVICE, and
 *   says nothing whatsoever about the address. `$status` says which: the
 *   HTTP code as a string (« 429 », « 503 »), or `network` when no
 *   response arrived.
 *
 * A nullable array collapsed the last two into null, so a ten-minute outage
 * marked every place the camps task reached during it as « adresse non
 * reconnue », for good, and the carpool form said « introuvable » and kept
 * saying it for six hours. Same shape as Core\Net\WhoisLookup, which exists
 * for the same reason.
 */
final class GeocodingResult
{
    public const FOUND = 'found';
    public const UNKNOWN = 'unknown';
    public const UNAVAILABLE = 'unavailable';

    /** `$status` when no HTTP response arrived at all. */
    public const STATUS_NETWORK = 'network';

    private function __construct(
        public readonly string $outcome,
        public readonly ?GeoPoint $point,
        public readonly ?string $status
    ) {
    }

    public static function found(GeoPoint $point): self
    {
        return new self(self::FOUND, $point, '200');
    }

    /** The service answered, and has no result for this address. */
    public static function unknown(): self
    {
        return new self(self::UNKNOWN, null, null);
    }

    /**
     * No valid answer. About the service, never about the address.
     *
     * @param string $status the HTTP code, or {@see STATUS_NETWORK}
     */
    public static function unavailable(string $status): self
    {
        return new self(self::UNAVAILABLE, null, $status);
    }

    public function isFound(): bool
    {
        return $this->outcome === self::FOUND;
    }

    public function isUnknown(): bool
    {
        return $this->outcome === self::UNKNOWN;
    }

    public function isUnavailable(): bool
    {
        return $this->outcome === self::UNAVAILABLE;
    }
}
