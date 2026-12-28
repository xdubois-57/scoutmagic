<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

/**
 * An IMAP folder name as a person reads it. The server's own spelling is
 * modified UTF-7 (RFC 3501 §5.1.3) — « &AMk-t&AOk- » for « Été » — and stays
 * the one the site stores and sends back; this is for the screen only.
 */
final class ImapFolderName
{
    public static function display(string $path): string
    {
        if (!str_contains($path, '&')) {
            return $path;
        }

        $decoded = (string) mb_convert_encoding($path, 'UTF-8', 'UTF7-IMAP');

        // A name that does not survive the round trip was not modified UTF-7.
        return mb_convert_encoding($decoded, 'UTF7-IMAP', 'UTF-8') === $path ? $decoded : $path;
    }
}
