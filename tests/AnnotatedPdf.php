<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests;

/**
 * One-page PDFs whose page says one thing while an annotation or a form
 * field shows another (#1532) — what a renter's copy signed with a « fill
 * and sign » tool looks like, and the audit's « 50 under 500 ». Written
 * object by object, so the fixture does not depend on the tool that reads
 * it, and the strings stay plain ASCII for every text extractor.
 *
 * Also renders a page to pixels through Ghostscript, for a test that must
 * compare what two PDFs SHOW rather than what text they carry.
 */
final class AnnotatedPdf
{
    private const FONT = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

    /**
     * The audit's file: the page says « 50,00 EUR », a FreeText annotation
     * paints a white box over it that says « 500,00 EUR ».
     */
    public static function priceUnderABox(): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            self::page('/Annots [6 0 R]'),
            self::stream('', 'BT /F1 18 Tf 72 700 Td (Prix total : 50,00 EUR) Tj ET'),
            self::FONT,
            '<< /Type /Annot /Subtype /FreeText /Rect [70 692 370 722] /F 4'
                . ' /Contents (Prix total : 500,00 EUR) /DA (/Helv 18 Tf 0 g) /AP << /N 7 0 R >> >>',
            self::stream(
                '/Type /XObject /Subtype /Form /BBox [0 0 300 30] /Resources << /Font << /F1 5 0 R >> >>',
                '1 1 1 rg 0 0 300 30 re f 0 0 0 rg BT /F1 18 Tf 2 8 Td (Prix total : 500,00 EUR) Tj ET'
            ),
        ]);
    }

    /**
     * A contract signed on screen: the signature is an annotation, not
     * flagged for printing (/F 0) — a browser shows it, a printer would not.
     */
    public static function signatureAsAnnotation(string $signature): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            self::page('/Annots [6 0 R]'),
            self::stream('', 'BT /F1 12 Tf 72 740 Td (Signature du locataire :) Tj ET'),
            self::FONT,
            '<< /Type /Annot /Subtype /FreeText /Rect [70 692 470 722] /F 0 /AP << /N 7 0 R >> >>',
            self::stream(
                '/Type /XObject /Subtype /Form /BBox [0 0 400 30] /Resources << /Font << /F1 5 0 R >> >>',
                '0 0 0.6 rg BT /F1 16 Tf 2 8 Td (' . $signature . ') Tj ET'
            ),
        ]);
    }

    /**
     * What a flattening makes of signatureAsAnnotation() (#1947): the same
     * page with the signature drawn into its content, no annotation left —
     * the shape of the PDF a manager's browser sends back, for the server
     * tests that cannot run MuPDF.js (tests/js/pdf-flatten-worker.test.js
     * runs the real one).
     */
    public static function signatureFlattened(string $signature): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            self::page(''),
            self::stream('', "BT /F1 12 Tf 72 740 Td (Signature du locataire :) Tj ET\n"
                . '0 0 0.6 rg BT /F1 16 Tf 72 700 Td (' . $signature . ') Tj ET'),
            self::FONT,
        ]);
    }

    /**
     * A filled form field with no appearance of its own: a reader draws
     * its value from the field (NeedAppearances).
     */
    public static function filledFormField(string $value): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [6 0 R] /NeedAppearances true'
                . ' /DA (/Helv 0 Tf 0 g) /DR << /Font << /Helv 5 0 R >> >> >> >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            self::page('/Annots [6 0 R]'),
            self::stream('', 'BT /F1 12 Tf 72 740 Td (Nom du locataire :) Tj ET'),
            self::FONT,
            '<< /Type /Annot /Subtype /Widget /FT /Tx /T (renter) /V (' . $value . ')'
                . ' /Rect [72 700 372 730] /F 4 /DA (/Helv 14 Tf 0 g) /P 3 0 R >>',
        ]);
    }

    /** An annotation flagged « never on screen » (NoView): no reader shows it. */
    public static function hiddenAnnotation(string $text): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            self::page('/Annots [6 0 R]'),
            self::stream('', 'BT /F1 12 Tf 72 740 Td (Page visible) Tj ET'),
            self::FONT,
            '<< /Type /Annot /Subtype /Stamp /Rect [70 600 370 630] /F 32 /AP << /N 7 0 R >> >>',
            self::stream(
                '/Type /XObject /Subtype /Form /BBox [0 0 300 30] /Resources << /Font << /F1 5 0 R >> >>',
                'BT /F1 16 Tf 2 8 Td (' . $text . ') Tj ET'
            ),
        ]);
    }

    /**
     * Optional content: one layer the default view hides, one it shows.
     * A screen follows the default view.
     */
    public static function layers(string $hidden, string $shown): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R /OCProperties << /OCGs [6 0 R 7 0 R] /D << /OFF [6 0 R] >> >> >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            self::page('', '/Properties << /oc1 6 0 R /oc2 7 0 R >>'),
            self::stream(
                '',
                "BT /F1 12 Tf 72 740 Td (Page visible) Tj ET\n"
                    . '/OC /oc1 BDC BT /F1 12 Tf 72 700 Td (' . $hidden . ") Tj ET EMC\n"
                    . '/OC /oc2 BDC BT /F1 12 Tf 72 660 Td (' . $shown . ') Tj ET EMC'
            ),
            self::FONT,
            '<< /Type /OCG /Name (cache) >>',
            '<< /Type /OCG /Name (affiche) >>',
        ]);
    }

    /**
     * What page $page of a PDF shows, as an md5 of its pixels — rendered by
     * Ghostscript at a low resolution, as a screen would show it. Null when
     * Ghostscript is not there or could not render it.
     */
    public static function pixelsOf(string $pdfPath, int $page = 1): ?string
    {
        $png = tempnam(sys_get_temp_dir(), 'annotated-pdf-');
        if ($png === false) {
            return null;
        }
        try {
            exec(sprintf(
                'gs -dSAFER -dBATCH -dNOPAUSE -dQUIET -sDEVICE=png16m -r36 -dPrinted=false'
                    . ' -dFirstPage=%d -dLastPage=%d -sOutputFile=%s %s 2>/dev/null',
                $page,
                $page,
                escapeshellarg($png),
                escapeshellarg($pdfPath)
            ), $output, $exit);
            $image = $exit === 0 ? @imagecreatefrompng($png) : false;
            if ($image === false) {
                return null;
            }
            $pixels = '';
            for ($y = 0, $height = imagesy($image); $y < $height; $y++) {
                for ($x = 0, $width = imagesx($image); $x < $width; $x++) {
                    $pixels .= pack('N', imagecolorat($image, $x, $y));
                }
            }

            return imagesx($image) . 'x' . imagesy($image) . ':' . md5($pixels);
        } finally {
            @unlink($png);
        }
    }

    private static function page(string $extra, string $resources = ''): string
    {
        return '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R'
            . ' /Resources << /Font << /F1 5 0 R >> ' . $resources . ' >> ' . $extra . ' >>';
    }

    private static function stream(string $dictionary, string $data): string
    {
        return '<< ' . $dictionary . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    }

    /** @param list<string> $objects numbered from 1, in order */
    private static function pdf(array $objects): string
    {
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
