<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Http\Request;
use Core\Security\SessionlessRequest;

/**
 * What the firewall never looks at (#2108, D6). The signed-in person is the
 * caller's to tell (Firewall::intercept()); this is everything else.
 */
final class FirewallExemptions
{
    /**
     * The routes a program calls, on top of SessionlessRequest::PATTERNS:
     * they authenticate their caller themselves, and a check page would be an
     * error to it. Tests\Architecture\MachineRoutesAreExemptFromTheFirewallTest
     * reads every declared public route and refuses one nobody classified.
     */
    private const MACHINE_PATTERNS = [
        // One-click unsubscribe (RFC 8058): called by the mail provider.
        '#^/mass-mail/unsubscribe/[^/]+$#',
        // Images fetched by a mail client's proxy, from inside an e-mail.
        '#^/finance/qr/[^/]+/[^/]+$#',
        '#^/news/qr/[^/]+/[^/]+$#',
        // Images fetched by Meta and by link previews.
        '#^/partage/carte/[^/]+$#',
        '#^/partage/[^/]+/carte\.jpg$#',
    ];

    /**
     * Addresses that are never a visitor's own: a loopback, private or
     * link-local REMOTE_ADDR is the host's own proxy, or the machine itself.
     * Holding it back would hold everybody back.
     */
    private const LOCAL_RANGES = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '100.64.0.0/10',
        '::1/128', 'fc00::/7', 'fe80::/10',
    ];

    public function __construct(private FirewallSettings $settings)
    {
    }

    public function covers(Request $request): bool
    {
        return self::isMachinePath($request->getPath())
            || $this->coversAddress(
                (string) $request->getServer('REMOTE_ADDR', ''),
                (string) $request->getServer('SERVER_ADDR', '')
            );
    }

    public static function isMachinePath(string $path): bool
    {
        foreach ([...SessionlessRequest::PATTERNS, ...self::MACHINE_PATTERNS] as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /** An address nobody told us, or that is not one, is not a source to hold back either. */
    public function coversAddress(string $address, string $serverAddress): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        // The server's exact address, never its /64: on shared hosting the
        // rest of the block is other people's machines.
        if (AddressRange::parse($serverAddress)?->contains($address) === true) {
            return true;
        }
        foreach (self::LOCAL_RANGES as $range) {
            if (AddressRange::parse($range)?->contains($address) === true) {
                return true;
            }
        }
        foreach ($this->settings->allowlist() as $entry) {
            if ($entry['range']->contains($address)) {
                return true;
            }
        }

        return false;
    }
}
