<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/*
 * The child process of Core\Image\PhotoNormalizer (issue #2102): reads one
 * photo on standard input, behind the size and quality asked for, and writes
 * the JPEG on standard output — or the sentence the photo is refused with.
 *
 * It exists to die in the parent's place: an HEIC decoder allocates what the
 * file tells it to, out of PHP's own memory limit, which bounds nothing
 * there. The address space of this process is bounded instead.
 *
 * Command line only: under a web server it answers nothing.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Without the bound, HEIC is not read: PHP's own images still are, which
// `memory_limit` holds.
$isBounded = function_exists('posix_setrlimit') && posix_setrlimit(
    POSIX_RLIMIT_AS,
    \Core\Image\PhotoNormalizer::CHILD_ADDRESS_SPACE,
    \Core\Image\PhotoNormalizer::CHILD_ADDRESS_SPACE
);

$input = stream_get_contents(STDIN);
$asked = is_string($input) && strlen($input) > 8 ? unpack('Nside/Nquality', $input) : false;
if (!is_string($input) || $asked === false) {
    exit(0);
}

try {
    $jpeg = \Core\Image\PhotoNormalizer::inThisProcess($isBounded)
        ->normalize(substr($input, 8), $asked['side'], $asked['quality']);
    fwrite(STDOUT, \Core\Image\PhotoNormalizer::ANSWER_JPEG . $jpeg);
} catch (\Core\Image\PhotoNormalizationException $e) {
    fwrite(STDOUT, \Core\Image\PhotoNormalizer::ANSWER_REFUSED . $e->getMessage());
}

exit(0);
