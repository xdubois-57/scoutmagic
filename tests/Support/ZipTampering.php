<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Support;

/** Alters an archive the way a damaged disk or a hostile hand would, leaving its directory intact. */
final class ZipTampering
{
    /**
     * Flips one bit of the last byte of the FIRST member's data: part of the
     * authentication code of an AES member, of the content of a stored one.
     */
    public static function flipLastByteOfFirstMember(string $zipPath): void
    {
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::RDONLY);
        $stat = $zip->statIndex(0);
        $zip->close();
        $bytes = (string) file_get_contents($zipPath);
        // The local header is 30 bytes, then the name and the extra field,
        // whose two lengths sit at offset 26.
        $lengths = unpack('vname/vextra', substr($bytes, 26, 4));
        if ($stat === false || $lengths === false) {
            throw new \RuntimeException('Unreadable archive: ' . $zipPath);
        }
        $last = 30 + $lengths['name'] + $lengths['extra'] + $stat['comp_size'] - 1;
        $bytes[$last] = chr(ord($bytes[$last]) ^ 0x01);
        file_put_contents($zipPath, $bytes);
    }
}
