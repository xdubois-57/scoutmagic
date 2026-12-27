<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Attestations;

/**
 * Assembles a minimal, deterministic PDF whose text layer is exactly one
 * line per string given — the same hand-rolled approach as
 * `tests/fixtures/pdf/generate-federation-invoice.php`, and for the same
 * two reasons: the fixture stays readable as a diff, and the bytes are
 * reproducible so `--check` can compare them.
 *
 * **Deliberately not rendered through dompdf.** dompdf stamps a
 * `/CreationDate` and a `/Producer` into every document, so two runs of the
 * same generator differ and a byte-for-byte check is impossible. The
 * producer matters for a second reason: `smalot/pdfparser` takes an
 * entirely different code path for a document whose Producer begins with
 * "FPDF" (`Page::isFpdf()`), which is what FPDI itself writes — so a
 * fixture built with FPDI would exercise a branch a real federation PDF
 * never goes through, and miss the one the reader actually uses.
 *
 * Lives under `tests/` rather than in the module: it builds documents for
 * tests to read, and nothing in production ever composes a PDF here.
 */
final class AttestationsPdfBuilder
{
    /**
     * @param list<list<string>|null> $pages one list of lines per page, in
     *                                       reading order — the reader's
     *                                       "text fields of a page"; null
     *                                       is a damaged page, whose
     *                                       content array names an object
     *                                       the file does not hold
     */
    public static function build(array $pages): string
    {
        $objects = [];
        $pageObjectIds = [];
        $contentIds = [];
        $nextId = 3;
        foreach ($pages as $ignored) {
            $pageObjectIds[] = $nextId;
            $contentIds[] = $nextId + 1;
            $nextId += 2;
        }
        $fontId = $nextId;

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = implode(' ', array_map(static fn(int $id): string => $id . ' 0 R', $pageObjectIds));
        $objects[2] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . count($pages) . ' >>';

        foreach ($pages as $i => $lines) {
            // One past the last object written: never in the file.
            $contents = $lines === null
                ? '[' . $contentIds[$i] . ' 0 R ' . ($fontId + 1) . ' 0 R]'
                : $contentIds[$i] . ' 0 R';
            $objects[$pageObjectIds[$i]] = '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 '
                . $fontId . ' 0 R >> >> /MediaBox [0 0 595 842] /Contents ' . $contents . ' >>';

            $stream = '';
            $y = 800;
            foreach ($lines ?? [] as $line) {
                $stream .= 'BT /F1 11 Tf 60 ' . $y . ' Td (' . self::pdfString($line) . ") Tj ET\n";
                $y -= 20;
            }
            $objects[$contentIds[$i]] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
        }

        $objects[$fontId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $max = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($id = 1; $id <= $max; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }

        return $pdf . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n"
            . $xrefOffset . "\n%%EOF\n";
    }

    /** WinAnsi (CP1252) — what the font declares — plus PDF string escaping. */
    private static function pdfString(string $utf8): string
    {
        $bytes = @iconv('UTF-8', 'CP1252//TRANSLIT', $utf8);
        if ($bytes === false) {
            $bytes = $utf8;
        }

        $out = '';
        for ($i = 0; $i < strlen($bytes); $i++) {
            $char = $bytes[$i];
            $code = ord($char);
            if ($char === '(' || $char === ')' || $char === '\\') {
                $out .= '\\' . $char;
            } elseif ($code < 32 || $code > 126) {
                $out .= sprintf('\\%03o', $code);
            } else {
                $out .= $char;
            }
        }

        return $out;
    }

    /**
     * A PDF whose objects are given as written: what `build()` cannot say —
     * images, forms, embedded fonts, annotations, compressed commands.
     *
     * Each page is a dictionary's inside, `/Contents` included; `$objects`
     * are the other objects, by number, from 1000 up so that they never meet
     * a page's.
     *
     * @param list<string>       $pages
     * @param array<int, string> $objects
     */
    public static function buildRaw(array $pages, array $objects): string
    {
        $all = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        foreach ($pages as $index => $page) {
            $kids[] = ($index + 3) . ' 0 R';
            $all[$index + 3] = '<< /Type /Page /Parent 2 0 R ' . $page . ' >>';
        }
        $all[2] = '<< /Type /Pages /MediaBox [0 0 595 842] /Kids [' . implode(' ', $kids) . '] /Count '
            . count($pages) . ' >>';
        $all += $objects;
        ksort($all);

        $pdf = "%PDF-1.4\n";
        $table = "xref\n0 1\n0000000000 65535 f \n";
        foreach ($all as $id => $body) {
            $table .= $id . " 1\n" . sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $start = strlen($pdf);

        return $pdf . $table . "trailer\n<< /Size " . (max(array_keys($all)) + 1)
            . " /Root 1 0 R >>\nstartxref\n" . $start . "\n%%EOF\n";
    }

    /** A stream object: its dictionary's inside, and its bytes. */
    public static function stream(string $bytes, string $entries = ''): string
    {
        return '<< ' . $entries . ' /Length ' . strlen($bytes) . " >>\nstream\n" . $bytes . "\nendstream";
    }
}
