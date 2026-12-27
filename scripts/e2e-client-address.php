<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/**
 * Lets an end-to-end scenario come from somewhere else than this machine.
 *
 * Loaded as `auto_prepend_file` on the `php -S` process that scripts/e2e.sh
 * and scripts/dast.sh start, both replaying the same scenarios, and nowhere
 * else: production has no such seam. The browser of a
 * run always calls from 127.0.0.1, an address the application firewall
 * never examines (#2108). A scenario that needs an outside visitor sends
 * `X-E2E-Client-Address`, and only an address of the documentation ranges
 * (RFC 5737, RFC 3849) is believed. Every other request keeps its own.
 *
 * Hands over to the coverage collector, since PHP loads a single prepend
 * file: it does nothing when coverage was not asked for.
 *
 * @see tests/e2e/specs/firewall.spec.js
 */

(static function (): void {
    $address = $_SERVER['HTTP_X_E2E_CLIENT_ADDRESS'] ?? '';
    if (
        is_string($address)
        && filter_var($address, FILTER_VALIDATE_IP) !== false
        && preg_match('/^(192\.0\.2\.|198\.51\.100\.|203\.0\.113\.|2001:db8:)/', $address) === 1
    ) {
        $_SERVER['REMOTE_ADDR'] = $address;
    }
    unset($_SERVER['HTTP_X_E2E_CLIENT_ADDRESS']);
})();

require __DIR__ . '/e2e-coverage-prepend.php';
