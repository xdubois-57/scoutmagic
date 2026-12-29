<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Net;

/**
 * {@see ReverseLookup} with a deadline on every question, for a request.
 *
 * {@see DnsReverseLookup} takes no timeout and is kept to scheduled tasks;
 * this one goes through {@see BoundedDnsClient}, so a zone that never answers
 * costs a few seconds and reads as « could not ask ».
 */
class BoundedReverseLookup implements ReverseLookup
{
    /** How long one question may take. */
    private const SECONDS_PER_QUESTION = 2.0;

    public function __construct(private BoundedDnsClient $client = new BoundedDnsClient())
    {
    }

    public function namesFor(string $address): ?array
    {
        $zone = DnsReverseLookup::reverseZone($address);

        return $zone === null ? [] : $this->values($zone, DNS_PTR, 'target');
    }

    public function addressesFor(string $host, bool $ipv6): ?array
    {
        return $ipv6
            ? $this->values($host, DNS_AAAA, 'ipv6')
            : $this->values($host, DNS_A, 'ip');
    }

    /** @return list<string>|null */
    private function values(string $name, int $type, string $field): ?array
    {
        $answer = $this->client->query($name, $type, microtime(true) + self::SECONDS_PER_QUESTION);
        if ($answer === false) {
            return null;
        }

        $values = [];
        foreach ($answer as $record) {
            $value = $record[$field] ?? null;
            if (is_string($value) && $value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }
}
