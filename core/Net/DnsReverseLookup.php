<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Net;

/**
 * {@see ReverseLookup} through the server's own resolver. It asks the DNS
 * and nobody else: the addressed server itself is never contacted.
 *
 * **No timeout of its own**, like {@see DnsMxLookup}: only called from a
 * scheduled task checking a wall clock between two lookups, never from a
 * request — whoever holds the address decides how slowly its zone answers.
 */
class DnsReverseLookup implements ReverseLookup
{
    public function namesFor(string $address): ?array
    {
        $zone = self::reverseZone($address);

        return $zone === null ? [] : $this->values($zone, DNS_PTR, 'target');
    }

    public function addressesFor(string $host, bool $ipv6): ?array
    {
        return $ipv6
            ? $this->values($host, DNS_AAAA, 'ipv6')
            : $this->values($host, DNS_A, 'ip');
    }

    /**
     * `7.100.51.198.in-addr.arpa`, or the nibble form under `ip6.arpa`;
     * null for anything that is not an address.
     */
    public static function reverseZone(string $address): ?string
    {
        $packed = @inet_pton(trim($address));
        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 4) {
            return implode('.', array_reverse(array_map(ord(...), str_split($packed)))) . '.in-addr.arpa';
        }

        return implode('.', array_reverse(str_split(bin2hex($packed)))) . '.ip6.arpa';
    }

    /** @return list<string>|null */
    private function values(string $name, int $type, string $field): ?array
    {
        // Silenced for `DnsMxLookup`'s reason: a resolver that did not
        // answer warns, and `false` already says so.
        $answer = @$this->query($name, $type);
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

    /**
     * The one call to the resolver, alone so a test can replace it.
     *
     * @return array<int, array<string, mixed>>|false
     */
    protected function query(string $name, int $type): array|false
    {
        return dns_get_record($name, $type);
    }
}
