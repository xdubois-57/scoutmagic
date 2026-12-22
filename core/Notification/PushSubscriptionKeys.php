<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Base64Url\Base64Url;

/**
 * Whether the two keys of a push subscription can be used to encrypt a
 * message (issue #1313).
 *
 * A browser hands out two keys when a device subscribes: `p256dh`, its
 * public key (an uncompressed P-256 point, 65 octets starting with `0x04`),
 * and `auth`, a 16-octet secret, both as unpadded base64url (RFC 8291). The
 * library decodes them only when it prepares a send, and prepares a whole
 * batch before sending any request of it — so a key that is not decodable
 * does not fail ITS device, it fails the batch, and the library's queue
 * with it. Checking the shape here, once when the device subscribes, keeps
 * such a key out of the table; the same check, at send time, names the
 * device that broke a batch (`NotificationService::pushToAccount()`).
 *
 * The decoding is the library's own (`Base64Url::decode()`), so a key this
 * accepts is one the library can decode.
 *
 * **The point must be on the curve** (issue #1918). 65 octets from `0x04`
 * say nothing about that, and a key that is not a P-256 point fails the
 * agreement of the whole batch, at send time, without naming its device.
 * OpenSSL answers the question: it refuses to load such a public key.
 */
final class PushSubscriptionKeys
{
    /** Octets of an `auth` secret, as RFC 8291 §3.2 fixes it. */
    public const AUTH_LENGTH = 16;

    /** Octets of an uncompressed P-256 point: the `0x04` marker, then X and Y of 32 each. */
    public const P256DH_LENGTH = 65;

    /**
     * The DER bytes that precede an uncompressed P-256 point in a
     * SubjectPublicKeyInfo (RFC 5480): the two object identifiers
     * (id-ecPublicKey, prime256v1) and the BIT STRING header.
     */
    private const P256_PUBLIC_KEY_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function areUsable(#[\SensitiveParameter] string $authKey, string $p256dhKey): bool
    {
        $auth = self::decode($authKey);
        $point = self::decode($p256dhKey);

        return $auth !== null
            && strlen($auth) === self::AUTH_LENGTH
            && $point !== null
            && strlen($point) === self::P256DH_LENGTH
            && $point[0] === "\x04"
            && self::isOnCurve($point);
    }

    private static function isOnCurve(string $point): bool
    {
        $der = (string) hex2bin(self::P256_PUBLIC_KEY_PREFIX) . $point;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        $loaded = openssl_pkey_get_public($pem) !== false;
        if (!$loaded) {
            // Leave no error behind for the next caller of openssl_error_string().
            while (openssl_error_string() !== false) {
                continue;
            }
        }

        return $loaded;
    }

    private static function decode(string $key): ?string
    {
        try {
            return Base64Url::decode($key);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
