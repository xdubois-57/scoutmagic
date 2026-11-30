<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

/*
 * The child process of Core\File\PdfTextExtractor (issue #1528): reads one
 * PDF on standard input and writes its text layer on standard output,
 * prefixed with PdfTextExtractor::ANSWER_TEXT — or nothing when the parser
 * refuses the file.
 *
 * It exists to die in the parent's place. Whatever the PDF does to the
 * parser — memory exhausted by a stream that inflates without end, a form
 * XObject that draws itself until the stack overflows — ends this process,
 * and the parent reads that as a refusal.
 *
 * Command line only: under a web server it answers nothing.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$pdf = stream_get_contents(STDIN);
$text = is_string($pdf)
    ? \Core\File\PdfTextExtractor::readInProcess($pdf, \Core\File\PdfTextExtractor::CHILD_DECODE_MEMORY_LIMIT)
    : null;

if ($text !== null) {
    fwrite(STDOUT, \Core\File\PdfTextExtractor::ANSWER_TEXT . $text);
}

exit(0);
