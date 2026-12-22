<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Support;

use Base64Url\Base64Url;

/**
 * The keys of a push subscription a test can register: since issue #1918 the
 * public key must be a real P-256 point, so no filler bytes will do.
 */
final class PushKeys
{
    /** The base point of P-256 (SEC 2, section 2.4.2), uncompressed: on the curve by definition. */
    private const BASE_POINT = '046b17d1f2e12c4247f8bce6e563a440f277037d812deb33a0f4a13945d898c296'
        . '4fe342e2fe1a7f9b8ee7eb4a7c0f9e162bce33576b315ececbb6406837bf51f5';

    public static function p256dhBytes(): string
    {
        return (string) hex2bin(self::BASE_POINT);
    }

    public static function p256dh(): string
    {
        return Base64Url::encode(self::p256dhBytes());
    }
}
