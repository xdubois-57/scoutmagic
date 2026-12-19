<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Support;

/**
 * The identifier groups.js gives one attempt at publishing a post or a
 * reply (issue #1896), so the server can tell a retry from a second
 * message.
 *
 * The browser draws it (crypto.randomUUID()) when the composer is ready,
 * sends it with every attempt and draws a new one only once the server
 * has confirmed the publication. A request whose answer was lost — the
 * message saved, the connection dropped before the browser heard so —
 * and then sent again therefore carries the same token, and the server
 * answers with the message it already has instead of writing a second
 * one or notifying anybody twice.
 *
 * Optional, and never an authority: a form without JavaScript sends
 * none and publishes exactly as it always has, a malformed value is
 * treated as absent, and a token only ever finds a message written by
 * the same login (the UNIQUE (author_user_account_id, request_token)
 * indexes in schema.sql).
 */
final class RequestToken
{
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private function __construct()
    {
    }

    /** The token, lower-cased, or null when absent or not a UUID. */
    public static function from(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $token = strtolower(trim($value));

        return preg_match(self::PATTERN, $token) === 1 ? $token : null;
    }
}
