<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Documents\Service;

/**
 * Replaces a stored file's bytes without ever leaving a half-written one.
 *
 * Written beside the file, then renamed over it: a write that fails part way
 * (a full disk, a quota) loses the temporary file and nothing else — the
 * file that was there is untouched, which `file_put_contents()` straight over
 * it cannot say (it truncates first, and a larger replacement that does not
 * fit leaves a damaged file; issue #1243). Shared by the upload's
 * compression and by the task that compresses later, and by the undoing of
 * either.
 */
final class AtomicFileReplacer
{
    /** @return bool whether the file now holds exactly $content */
    public static function replace(string $path, string $content): bool
    {
        $temporary = @tempnam(dirname($path), '.compress_');
        if ($temporary === false) {
            return false;
        }
        if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }
}
