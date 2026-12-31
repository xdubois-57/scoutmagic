<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * RFC 4648 base32, without padding: the alphabet an authenticator app
 * reads a secret in, from an `otpauth://` URI or typed by hand (issue
 * #2261). Upper case, no `=`, the form Google's Key Uri Format asks for.
 */
final class Base32
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function encode(string $bytes): string
    {
        $bits = '';
        // str_split('') is [] since PHP 8.2, never [''].
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $encoded;
    }

    /** The key as the page shows it to be typed: groups of four characters. */
    public static function grouped(string $encoded): string
    {
        return implode(' ', str_split($encoded, 4));
    }
}
