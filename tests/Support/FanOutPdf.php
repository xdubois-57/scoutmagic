<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The PDF of issue #1901, built in memory so that no binary file lives in
 * the repository: one page, no text, that draws a graphic object which
 * draws the next one twice, `$levels` deep. No cycle, a few kilobytes, and
 * a render time that doubles with every level — the file that kept
 * Ghostscript busy inside the scheduler pass.
 */
final class FanOutPdf
{
    /** A page that draws nothing but a filled square, `$levels` objects deep. */
    public static function build(int $levels, int $pageSize = 200): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $pageSize . ' ' . $pageSize . '] '
                . '/Resources << /XObject << /F0 5 0 R >> >> /Contents 4 0 R >>',
            4 => self::stream('', '/F0 Do'),
        ];

        for ($level = 0; $level <= $levels; $level++) {
            $id = 5 + $level;
            $last = $level === $levels;
            $objects[$id] = self::stream(
                '/Type /XObject /Subtype /Form /BBox [0 0 ' . $pageSize . ' ' . $pageSize . '] /Resources '
                    . ($last ? '<< >>' : '<< /XObject << /F ' . ($id + 1) . ' 0 R >> >>'),
                $last ? '0 0 0 rg 10 10 100 100 re f' : '/F Do /F Do'
            );
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n"
            . $xref . "\n%%EOF\n";
    }

    /** @param string $entries what goes in the stream's dictionary, besides its length */
    private static function stream(string $entries, string $content): string
    {
        return '<< ' . $entries . ' /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
    }
}
