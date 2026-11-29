<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use GuzzleHttp\Client;
use Minishlink\WebPush\WebPush;

/**
 * The one place the library's Web Push client is built (issue #1490).
 *
 * **Bounded, because the cron is the path that sends.** WebPush takes its
 * timeouts on the PSR-18 client instance, not in its options, so a client
 * built without one waits as long as the push service lets it. In a web
 * request that holds a worker; in the cron it is worse — the CLI has no
 * maximum execution time, so a push service that accepts the connection and
 * then goes silent would hold the pass, its lock and every task already
 * claimed, and no other pass could run behind it. `public/index.php` bounded
 * its client (audit M4) while `public/cron.php` did not, under a comment
 * saying it was the same construction. Both entry points now come here, so
 * they cannot disagree about it again —
 * Tests\Architecture\WebPushIsBuiltByItsFactoryTest refuses any other
 * `new WebPush(`.
 */
final class WebPushFactory
{
    /** Seconds to wait for the connection to the push service to open. */
    public const CONNECT_TIMEOUT_SECONDS = 5;

    /** Seconds to wait, in all, for the push service to answer. */
    public const TIMEOUT_SECONDS = 10;

    /**
     * The HTTP client handed to the library, with the delays above.
     */
    public static function httpClient(): Client
    {
        return new Client([
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'timeout' => self::TIMEOUT_SECONDS,
        ]);
    }

    /**
     * The same, from the secrets the entry points hold, so that each of them
     * is one line — they are the part of this no test executes.
     *
     * @param string $subject a `mailto:` or an https URL, never empty
     * @param array<string, mixed> $secrets the decrypted secrets, from which
     *   `vapid_public_key` and `vapid_private_key` are read; a missing one is
     *   an empty string, which the library refuses
     * @throws \Throwable as create() does
     */
    public static function fromSecrets(string $subject, array $secrets): WebPush
    {
        return self::create(
            $subject,
            (string) ($secrets['vapid_public_key'] ?? ''),
            (string) ($secrets['vapid_private_key'] ?? '')
        );
    }

    /**
     * @param string $subject a `mailto:` or an https URL, never empty
     * @throws \Throwable whatever the library throws for keys it refuses —
     *   it validates VAPID eagerly. Callers catch it and carry on without
     *   push (a pass that cannot push must still run every task it was
     *   started for), so it is not swallowed here.
     */
    public static function create(string $subject, string $publicKey, string $privateKey): WebPush
    {
        return new WebPush(
            ['VAPID' => [
                'subject' => $subject,
                'publicKey' => $publicKey,
                'privateKey' => $privateKey,
            ]],
            [],
            self::httpClient()
        );
    }
}
