<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * One address, or a CIDR block, IPv4 or IPv6 — what the « never held back »
 * list is made of (#2108, D6), and how an address is looked up in it.
 *
 * Compared on the packed bytes, never on the text: `2001:DB8::1` and
 * `2001:db8:0:0::1` are one address.
 */
final class AddressRange
{
    private const IPV4_IN_IPV6 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    private function __construct(
        private readonly string $network,
        public readonly int $prefix
    ) {
    }

    /**
     * Null for anything that is not an address or a block. Host bits are
     * dropped, not refused. `::ffff:192.0.2.0/120` is `192.0.2.0/24`; a block
     * that reaches past the IPv4 addresses written that way is refused.
     */
    public static function parse(string $text): ?self
    {
        $parts = explode('/', trim($text));
        if (count($parts) > 2) {
            return null;
        }
        $packed = self::pack($parts[0]);
        if ($packed === null) {
            return null;
        }
        $bits = strlen($packed) * 8;
        $prefix = $bits;
        if (isset($parts[1])) {
            // Written for the 128 bits of the IPv6 form it was typed in.
            $offset = $bits === 32 && str_contains($parts[0], ':') ? 96 : 0;
            $prefix = (int) $parts[1] - $offset;
            if (preg_match('/^\d{1,3}$/D', $parts[1]) !== 1 || $prefix < 0 || $prefix > $bits) {
                return null;
            }
        }

        return new self(self::mask($packed, $prefix), $prefix);
    }

    public function contains(string $address): bool
    {
        $packed = self::pack($address);

        return $packed !== null
            && strlen($packed) === strlen($this->network)
            && self::mask($packed, $this->prefix) === $this->network;
    }

    /**
     * An address of the one source this range lies within — an IPv4 address,
     * or a part of an IPv6 /64 (Core\Security\RateLimitAddress) — null when
     * it spans several.
     */
    public function singleSourceAddress(): ?string
    {
        return $this->prefix >= ($this->isIpv6() ? 64 : 32) ? (string) inet_ntop($this->network) : null;
    }

    /** @return array{string, string} the first and the last address, on 16 bytes, an IPv4 one in its IPv6 form */
    public function bounds(): array
    {
        $last = '';
        foreach (str_split($this->network) as $index => $byte) {
            $kept = max(0, min(8, $this->prefix - $index * 8));
            $last .= chr(ord($byte) | (0xff >> $kept));
        }
        $front = $this->isIpv6() ? '' : self::IPV4_IN_IPV6;

        return [$front . $this->network, $front . $last];
    }

    public function isIpv6(): bool
    {
        return strlen($this->network) === 16;
    }

    public function toString(): string
    {
        $address = (string) inet_ntop($this->network);

        return $this->prefix === strlen($this->network) * 8 ? $address : $address . '/' . $this->prefix;
    }

    /** An IPv4 address written inside an IPv6 one is that IPv4 address (Core\Security\RateLimitAddress). */
    private static function pack(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($address);
        if ($packed === false) {
            return null;
        }

        return strlen($packed) === 16 && str_starts_with($packed, self::IPV4_IN_IPV6)
            ? substr($packed, 12)
            : $packed;
    }

    private static function mask(string $packed, int $prefix): string
    {
        $masked = '';
        foreach (str_split($packed) as $index => $byte) {
            $kept = max(0, min(8, $prefix - $index * 8));
            $masked .= chr(ord($byte) & ((0xff << (8 - $kept)) & 0xff));
        }

        return $masked;
    }
}
