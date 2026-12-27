<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Service;

use Modules\Attestations\Service\PdfPageFingerprints;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Attestations\AttestationsPdfBuilder as Pdf;

/**
 * What makes two pages « the same page » (issue #2126): all that is drawn,
 * nothing of the way the file is put together — and no answer when in doubt.
 */
class PdfPageFingerprintsTest extends TestCase
{
    private const HELVETICA = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

    /**
     * The fingerprints of every page of a file.
     *
     * @param list<string>       $pages
     * @param array<int, string> $objects
     *
     * @return list<string|null>
     */
    private function fingerprints(array $pages, array $objects): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'attestations_fingerprint_');
        file_put_contents($path, Pdf::buildRaw($pages, $objects));

        try {
            $reader = PdfPageFingerprints::open($path);
            $this->assertNotNull($reader);

            return array_map(static fn(int $page): ?string => $reader->of($page), range(1, count($pages)));
        } finally {
            @unlink($path);
        }
    }

    /**
     * The limits of a page say nothing of a file with thousands of them: once
     * its time is up, the pages left give no answer.
     */
    public function testAFileGetsNoMoreThanItsTime(): void
    {
        $page = '/Contents 1000 0 R';
        $path = (string) tempnam(sys_get_temp_dir(), 'attestations_fingerprint_');
        file_put_contents($path, Pdf::buildRaw([$page, $page], [1000 => Pdf::stream('0 0 m 9 9 l S')]));

        try {
            $inTime = PdfPageFingerprints::open($path);
            $late = PdfPageFingerprints::open($path, 0.0);

            $this->assertNotNull($inTime?->of(2));
            $this->assertNotNull($late);
            $this->assertNull($late->of(1));
            $this->assertNull($late->of(2));
        } finally {
            @unlink($path);
        }
    }

    /** One image of four grey points. */
    private static function image(string $points, string $entries = ''): string
    {
        return Pdf::stream($points, '/Type /XObject /Subtype /Image /Width 2 /Height 2 /BitsPerComponent 8 '
            . '/ColorSpace /DeviceGray ' . $entries);
    }

    /**
     * The font of one merged document: its own subset, numbered its own way,
     * its own drawing of the letters.
     *
     * @param array<string, string> $letters code => letter, in hexadecimal
     */
    private static function subsetTable(array $letters): string
    {
        $lines = '';
        foreach ($letters as $code => $letter) {
            $lines .= '<' . $code . '> <' . $letter . ">\n";
        }

        return Pdf::stream("1 begincodespacerange\n<00> <FF>\nendcodespacerange\n"
            . count($letters) . " beginbfchar\n" . $lines . "endbfchar\n");
    }

    public function testTheSamePageBuiltAnotherWayIsTheSamePage(): void
    {
        $commands = 'BT /%s 11 Tf 60 800 Td (Organisme de garde) Tj ET q 9 0 0 9 0 0 cm /%s Do Q';
        $prints = $this->fingerprints(
            [
                '/Resources << /Font << /F1 1000 0 R >> /XObject << /Im1 1001 0 R >> >> /Contents 1002 0 R '
                    . '/StructParents 4',
                // Other names, another object for each thing, a compressed
                // stream cut in two, a resource nobody draws, a later date.
                '/Resources << /Font << /TT7 1010 0 R /Unused 1013 0 R >> /XObject << /X9 1011 0 R >> >> '
                    . '/Contents [1012 0 R 1014 0 R] /StructParents 9 /LastModified (D:20260101)',
            ],
            [
                1000 => self::HELVETICA,
                1001 => self::image('abcd'),
                1002 => Pdf::stream(sprintf($commands, 'F1', 'Im1')),
                1010 => '<< /BaseFont /Helvetica /Subtype /Type1 /Type /Font /Name /TT7 >>',
                1011 => self::image('abcd'),
                1012 => Pdf::stream(
                    (string) gzcompress('BT  /TT7 11.0 Tf 60 800 Td <4F7267616E69736D65206465206761726465> Tj'),
                    '/Filter /FlateDecode'
                ),
                1013 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
                1014 => Pdf::stream('ET q 9 0 0 9 0 0 cm /X9 Do Q'),
            ]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
    }

    /** @return array<string, array{0: string, 1: array<int, string>}> the second page, and its objects */
    public static function differentPages(): array
    {
        $page = '/Resources << /Font << /F1 1000 0 R >> /XObject << /Im1 1001 0 R >> >> /Contents 1002 0 R';
        $drawn = 'BT /F1 11 Tf 60 800 Td (Organisme) Tj ET /Im1 Do';

        return [
            'another image under the same words' => [str_replace('1001', '1011', $page), [1011 => self::image('abcX')]],
            'an image seen through another mask' => [
                str_replace('1001', '1011', $page),
                [1011 => self::image('abcd', '/SMask 1012 0 R'), 1012 => self::image('dcba')],
            ],
            'another letter' => [
                str_replace('1002', '1012', $page),
                [1012 => Pdf::stream(str_replace('Organisme', 'Organisma', $drawn))],
            ],
            'the same words elsewhere on the page' => [
                str_replace('1002', '1012', $page),
                [1012 => Pdf::stream(str_replace('60 800', '60 780', $drawn))],
            ],
            'one more line drawn' => [
                str_replace('1002', '1012', $page),
                [1012 => Pdf::stream($drawn . ' 0 0 m 9 9 l S')],
            ],
            'another font' => [
                str_replace('1000', '1010', $page),
                [1010 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>'],
            ],
            'another size of paper' => [$page . ' /MediaBox [0 0 842 595]', []],
            'other colours under the same names' => [
                str_replace('/Font', '/ColorSpace << /DefaultGray [/CalGray << /Gamma 2 >>] >> /Font', $page),
                [],
            ],
            'a page turned round' => [$page . ' /Rotate 90', []],
            'a value filled in over the page' => [
                $page . ' /Annots [<< /Subtype /Widget /Rect [0 0 9 9] /V (39,00) >>]',
                [],
            ],
        ];
    }

    /**
     * What is shown through another object: the value of a field, kept by the
     * field and not by its place on the page, and the layers one depends on.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function valuesKeptElsewhere(): array
    {
        return [
            'a field with its value in its parent' => [
                '/Contents 1000 0 R /Annots [<< /Subtype /Widget /Rect [0 0 9 9] /Parent %s >>]',
                '<< /FT /Tx /T (montant) /V (39,00) >>',
                '<< /FT /Tx /T (montant) /V (41,00) >>',
            ],
            'a drawing shown under another condition' => [
                '/Contents 1000 0 R /Annots [<< /Subtype /Stamp /Rect [0 0 9 9] /OC << /Type /OCMD /P %s >> >>]',
                '/AllOn',
                '/AllOff',
            ],
        ];
    }

    #[DataProvider('valuesKeptElsewhere')]
    public function testAValueKeptElsewhereMakesAnotherPage(string $page, string $one, string $other): void
    {
        $prints = $this->fingerprints(
            [sprintf($page, '1001 0 R'), sprintf($page, '1002 0 R'), sprintf($page, '1003 0 R')],
            [1000 => Pdf::stream('0 0 m 9 9 l S'), 1001 => $one, 1002 => $one, 1003 => $other]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
        $this->assertNotSame($prints[0], $prints[2]);
    }

    /** A font that draws its letters is known by the drawings, even under the name of a subset. */
    public function testLettersDrawnOtherwiseMakeAnotherPage(): void
    {
        $page = '/Resources << /Font << /F1 %d 0 R >> >> /Contents 1000 0 R';
        $font = '<< /Type /Font /Subtype /Type3 /BaseFont /ABCDEF+Logo /ToUnicode 1001 0 R '
            . '/FirstChar 1 /Widths [500] /CharProcs << /a %d 0 R >> >>';
        $prints = $this->fingerprints(
            [sprintf($page, 1002), sprintf($page, 1003), sprintf($page, 1004)],
            [
                1000 => Pdf::stream('BT /F1 9 Tf <01> Tj ET'),
                1001 => Pdf::stream("begincodespacerange <00> <FF> endcodespacerange\n"
                    . 'beginbfchar <01> <0041> endbfchar'),
                1002 => sprintf($font, 1005),
                1003 => sprintf($font, 1006),
                1004 => sprintf($font, 1007),
                1005 => Pdf::stream('0 0 m 9 9 l S'),
                1006 => Pdf::stream('0 0 m 9 9 l S'),
                1007 => Pdf::stream('0 9 m 9 0 l S'),
            ]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
        $this->assertNotSame($prints[0], $prints[2]);
    }

    /** The page an annotation says it is on is not something it shows. */
    public function testThePageOfAnAnnotationDoesNotMakeAnotherPage(): void
    {
        $page = '/Contents 1000 0 R /Annots [<< /Subtype /Stamp /Rect [0 0 9 9] /P %d 0 R >>]';
        $prints = $this->fingerprints(
            [sprintf($page, 3), sprintf($page, 4)],
            [1000 => Pdf::stream('0 0 m 9 9 l S')]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
    }

    /**
     * Patterns that lead to one another through their commands alone, each
     * met once: values and drawings are counted together, or this would go
     * as deep as the file has objects.
     */
    public function testDrawingsThatLeadToOneAnotherAreFollowedOnlySoFar(): void
    {
        $chain = function (int $length): ?string {
            $objects = [1000 => Pdf::stream('<< /X 1001 0 R >> n')];
            for ($number = 1001; $number < 1000 + $length; $number++) {
                $objects[$number] = Pdf::stream('<< /X ' . ($number + 1) . ' 0 R >> n', '/PatternType 1');
            }
            $objects[1000 + $length] = Pdf::stream('n', '/PatternType 1');

            return $this->fingerprints(['/Contents 1000 0 R'], $objects)[0];
        };

        $this->assertNotNull($chain(5));
        $this->assertNull($chain(200));
    }

    public function testReferencesToReferencesAreFollowedOnlySoFar(): void
    {
        $objects = [];
        for ($number = 1000; $number < 1200; $number++) {
            $objects[$number] = ($number + 1) . ' 0 R';
        }
        $objects[1200] = Pdf::stream('0 0 m 9 9 l S');

        $prints = $this->fingerprints(['/Contents 1000 0 R', '/Contents 1195 0 R'], $objects);

        $this->assertNull($prints[0]);
        $this->assertNotNull($prints[1]);
    }

    /** @param array<int, string> $objects */
    #[DataProvider('differentPages')]
    public function testAPageThatShowsAnythingElseIsAnotherPage(string $second, array $objects): void
    {
        $prints = $this->fingerprints(
            [
                '/Resources << /Font << /F1 1000 0 R >> /XObject << /Im1 1001 0 R >> >> /Contents 1002 0 R',
                $second,
            ],
            $objects + [
                1000 => self::HELVETICA,
                1001 => self::image('abcd'),
                1002 => Pdf::stream('BT /F1 11 Tf 60 800 Td (Organisme) Tj ET /Im1 Do'),
            ]
        );

        $this->assertNotNull($prints[0]);
        $this->assertNotNull($prints[1]);
        $this->assertNotSame($prints[0], $prints[1]);
    }

    /** A link draws nothing and the cut leaves it out; it may even point at a page. */
    public function testALinkDoesNotMakeAnotherPage(): void
    {
        $page = '/Resources << /Font << /F1 1000 0 R >> >> /Contents 1002 0 R';
        $prints = $this->fingerprints(
            [$page, $page . ' /Annots [<< /Subtype /Link /Rect [0 0 9 9] /Dest [3 0 R /Fit] >>]'],
            [1000 => self::HELVETICA, 1002 => Pdf::stream('BT /F1 11 Tf (Organisme) Tj ET')]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
    }

    /** What a form draws counts, through its own names, at any depth. */
    public function testAFormIsReadForWhatItDraws(): void
    {
        $page = static fn(int $form): string => '/Resources << /XObject << /Fm0 ' . $form . ' 0 R >> >> '
            . '/Contents 1002 0 R';
        $form = static fn(string $name, int $image): string => Pdf::stream(
            '/' . $name . ' Do',
            '/Type /XObject /Subtype /Form /BBox [0 0 9 9] /Resources << /XObject << /' . $name . ' ' . $image
                . ' 0 R >> >>'
        );
        $prints = $this->fingerprints(
            [$page(1010), $page(1020), $page(1030)],
            [
                1000 => self::image('abcd'),
                1001 => self::image('abcX'),
                1002 => Pdf::stream('/Fm0 Do'),
                1010 => $form('Im0', 1000),
                1020 => $form('Logo', 1000),
                1030 => $form('Im0', 1001),
            ]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
        $this->assertNotSame($prints[0], $prints[2]);
    }

    /**
     * Forms without resources of their own, each drawing the next one twice
     * under two names: thirty levels would be a thousand million drawings if
     * a name were followed each time it is met.
     */
    public function testFormsDrawingOneAnotherTwiceAreReadOnce(): void
    {
        $names = '';
        $objects = [1500 => Pdf::stream('/A0 Do /B0 Do')];
        for ($level = 0; $level < 30; $level++) {
            $names .= sprintf('/A%1$d %2$d 0 R /B%1$d %2$d 0 R ', $level, 1000 + $level);
            $next = $level === 29 ? '0 0 m 9 9 l S' : sprintf('/A%1$d Do /B%1$d Do', $level + 1);
            $objects[1000 + $level] = Pdf::stream($next, '/Type /XObject /Subtype /Form /BBox [0 0 9 9]');
        }
        $start = microtime(true);

        $prints = $this->fingerprints(['/Resources << /XObject << ' . $names . '>> >> /Contents 1500 0 R'], $objects);

        $this->assertNotNull($prints[0]);
        $this->assertLessThan(10.0, microtime(true) - $start);
    }

    /**
     * What a mail merge does: each document embeds the letters it uses,
     * numbered in the order it met them. « AB » is written 01 02 in one and
     * 05 04 in the other.
     */
    public function testTheSubsetOfAnEmbeddedFontIsReadLetterByLetter(): void
    {
        $page = static fn(int $font, int $contents): string => '/Resources << /Font << /F1 ' . $font
            . ' 0 R >> >> /Contents ' . $contents . ' 0 R';
        $font = static fn(string $name, int $table, string $widths): string => '<< /Type /Font /Subtype /TrueType '
            . '/BaseFont /' . $name . ' /ToUnicode ' . $table . ' 0 R /FirstChar 1 /Widths [' . $widths . '] >>';
        $prints = $this->fingerprints(
            [$page(1000, 1002), $page(1010, 1012), $page(1010, 1022), $page(1020, 1012), $page(1030, 1012)],
            [
                1000 => $font('ABCDEF+Arial', 1001, '500 600'),
                1001 => self::subsetTable(['01' => '0041', '02' => '0042']),
                1002 => Pdf::stream('BT /F1 11 Tf [<01> -5 <02>] TJ ET'),
                1010 => $font('GHIJKL+Arial', 1011, '0 0 0 600 500'),
                1011 => self::subsetTable(['05' => '0041', '04' => '0042']),
                1012 => Pdf::stream('BT /F1 11 Tf [<05> -5 <04>] TJ ET'),
                // « AA » in the second document's numbering.
                1022 => Pdf::stream('BT /F1 11 Tf [<05> -5 <05>] TJ ET'),
                // The same letters in bold.
                1020 => $font('GHIJKL+Arial-Bold', 1011, '0 0 0 600 500'),
                // The same letters, one of them wider.
                1030 => $font('GHIJKL+Arial', 1011, '0 0 0 700 500'),
            ]
        );

        $this->assertNotContains(null, $prints);
        $this->assertSame($prints[0], $prints[1]);
        $this->assertNotSame($prints[0], $prints[2]);
        $this->assertNotSame($prints[0], $prints[3]);
        $this->assertNotSame($prints[0], $prints[4]);
    }

    /**
     * Many fonts on one page, each naming every code in a single range, as
     * dompdf writes them: read as ranges, whatever they cover.
     */
    public function testManyFontsNamingEveryCodeTakeLittleMemory(): void
    {
        $names = '';
        $commands = '';
        $objects = [];
        for ($font = 0; $font < 60; $font++) {
            $names .= '/F' . $font . ' ' . (1000 + $font) . ' 0 R ';
            $commands .= '/F' . $font . ' 9 Tf <0041> Tj ';
            $objects[1000 + $font] = '<< /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+Arial' . $font
                . ' /Encoding /Identity-H /DescendantFonts [<< /DW 1000 /W [0 65535 500] >>] /ToUnicode '
                . (1100 + $font) . ' 0 R >>';
            $objects[1100 + $font] = Pdf::stream("begincodespacerange <0000> <FFFF> endcodespacerange\n"
                . 'beginbfrange <0000> <FFFF> <0000> endbfrange');
        }
        $objects[1500] = Pdf::stream('BT ' . $commands . 'ET');
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $prints = $this->fingerprints(['/Resources << /Font << ' . $names . '>> >> /Contents 1500 0 R'], $objects);

        $this->assertNotNull($prints[0]);
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** Two-byte codes and ranges, the usual shape of an embedded font. */
    public function testRangesOfTwoByteCodesAreRead(): void
    {
        $table = static fn(string $ranges): string => Pdf::stream(
            "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n1 beginbfrange\n" . $ranges . "\nendbfrange"
        );
        $page = static fn(int $font, int $contents): string => '/Resources << /Font << /F1 ' . $font
            . ' 0 R >> >> /Contents ' . $contents . ' 0 R';
        $font = static fn(string $subset, int $table, string $widths): string => '<< /Type /Font /Subtype /Type0 '
            . '/BaseFont /' . $subset . '+Arial /Encoding /Identity-H /ToUnicode ' . $table . ' 0 R '
            . '/DescendantFonts [<< /Type /Font /Subtype /CIDFontType2 /DW 1000 /W [' . $widths . '] >>] >>';
        $prints = $this->fingerprints(
            [$page(1000, 1002), $page(1010, 1012), $page(1020, 1012)],
            [
                1000 => $font('ABCDEF', 1001, '1 [500 600 500]'),
                1001 => $table('<0001> <0003> <0041>'),
                1002 => Pdf::stream('BT /F1 11 Tf <000100020003> Tj ET'),
                1010 => $font('GHIJKL', 1011, '7 7 500 8 [600 500]'),
                1020 => $font('GHIJKL', 1011, '7 9 500'),
                1011 => $table('<0007> <0009> [<0043> <0042> <0041>]'),
                1012 => Pdf::stream('BT /F1 11 Tf <000900080007> Tj ET'),
            ]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
        // One letter of another width.
        $this->assertNotNull($prints[2]);
        $this->assertNotSame($prints[0], $prints[2]);
    }

    /**
     * Images that all claim the same bytes: the length each declares runs to
     * the end of the last one. Reading stops at the size of the file, however
     * many there are; without that, a file of a few megabytes is hashed
     * thousands of times over.
     */
    public function testStreamsLaidOverOneAnotherAreNotReadForEver(): void
    {
        $count = 40;
        $filler = str_repeat('x', 100_000);
        $tail = "\nendstream\nendobj\n";
        $heads = [];
        $following = strlen($filler);
        for ($image = $count - 1; $image >= 0; $image--) {
            $head = sprintf("<< /Type /XObject /Subtype /Image /Length %08d >>\nstream\n", $following);
            $heads[$image] = $head;
            $following += strlen((1000 + $image) . " 0 obj\n" . $head);
        }

        $names = '';
        $commands = '';
        for ($image = 0; $image < $count; $image++) {
            $names .= '/I' . $image . ' ' . (1000 + $image) . ' 0 R ';
            $commands .= '/I' . $image . " Do\n";
        }
        $pdf = Pdf::buildRaw(
            ['/Resources << /XObject << ' . $names . '>> >> /Contents 900 0 R', '/Contents 901 0 R'],
            [900 => Pdf::stream($commands), 901 => Pdf::stream('0 0 m 9 9 l S')]
        );

        // The overlapping objects, and a table that points inside them.
        $table = '';
        $body = '';
        $start = strlen($pdf);
        for ($image = 0; $image < $count; $image++) {
            $table .= (1000 + $image) . " 1\n" . sprintf("%010d 00000 n \n", $start + strlen($body));
            $body .= (1000 + $image) . " 0 obj\n" . $heads[$image];
        }
        $body .= $filler . $tail;
        preg_match('/startxref\n(\d+)/', $pdf, $previous);
        $pdf .= $body . "xref\n" . $table . "trailer\n<< /Size 1100 /Root 1 0 R /Prev " . $previous[1]
            . " >>\nstartxref\n" . ($start + strlen($body)) . "\n%%EOF\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'attestations_fingerprint_');
        file_put_contents($path, $pdf);
        try {
            $reader = PdfPageFingerprints::open($path);
            $this->assertNotNull($reader);
            $this->assertNull($reader->of(1));
            // A page that draws no image is still read.
            $this->assertNotNull($reader->of(2));
        } finally {
            @unlink($path);
        }
    }

    /** The bytes of an image written among the commands are part of the page. */
    public function testAnImageWrittenAmongTheCommandsCounts(): void
    {
        $page = static fn(int $contents): string => '/Resources << >> /Contents ' . $contents . ' 0 R';
        $image = static fn(string $points): string => Pdf::stream(
            "q BI /W 2 /H 2 /BPC 8 /CS /G ID " . $points . "\nEI Q"
        );
        $prints = $this->fingerprints(
            [$page(1000), $page(1001), $page(1002)],
            [1000 => $image('ab(d'), 1001 => $image('ab(d'), 1002 => $image('ab(X')]
        );

        $this->assertNotNull($prints[0]);
        $this->assertSame($prints[0], $prints[1]);
        $this->assertNotSame($prints[0], $prints[2]);
    }

    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function unreadablePages(): array
    {
        $text = Pdf::stream('BT /F1 11 Tf <01> Tj ET');
        $font = '/Resources << /Font << /F1 1000 0 R >> >> /Contents 1002 0 R';
        $subset = '<< /Type /Font /Subtype /TrueType /BaseFont /ABCDEF+Arial /ToUnicode 1001 0 R >>';

        return [
            'no contents' => ['/Resources << >>', []],
            'contents that are not in the file' => ['/Contents 1999 0 R', []],
            'a filter this class does not read' => [
                '/Contents 1000 0 R',
                [1000 => Pdf::stream('30 20 6D>', '/Filter /ASCIIHexDecode')],
            ],
            'commands that inflate without end' => [
                '/Contents 1000 0 R',
                [1000 => Pdf::stream((string) gzcompress(str_repeat("0 0 m\n", 1_000_000)), '/Filter /FlateDecode')],
            ],
            'a few commands before megabytes of nothing' => [
                '/Contents 1000 0 R',
                [1000 => Pdf::stream(gzcompress('0 0 m') . str_repeat('x', 3_000_000), '/Filter /FlateDecode')],
            ],
            // Each within bounds, not together.
            'commands spread over many streams' => [
                '/Contents [1000 0 R 1000 0 R 1000 0 R 1000 0 R]',
                [1000 => Pdf::stream((string) gzcompress(str_repeat("0 0 m\n", 100_000)), '/Filter /FlateDecode')],
            ],
            'a code with two letters' => [
                $font,
                [
                    1000 => $subset,
                    1001 => Pdf::stream(
                        (string) gzcompress("begincodespacerange <0000> <FFFF> endcodespacerange\nbeginbfrange\n"
                            . "<0000> <FFFF> <0041>\n<0001> <0001> <0042>\n" . 'endbfrange'),
                        '/Filter /FlateDecode'
                    ),
                    1002 => $text,
                ],
            ],
            'a font table larger than any font' => [
                $font,
                [
                    1000 => $subset,
                    1001 => Pdf::stream((string) gzcompress("begincodespacerange <00> <FF> endcodespacerange\n"
                        . "beginbfchar <01> <0041> endbfchar\n" . str_repeat('%', 300_000)), '/Filter /FlateDecode'),
                    1002 => $text,
                ],
            ],
            'commands broken half way' => [
                '/Contents 1000 0 R',
                [1000 => Pdf::stream('0 0 m 9 9 l S [1 2 0 0 m 5 5 l S')],
            ],
            'an image stuck to the command before it' => [
                '/Contents 1000 0 R',
                [1000 => Pdf::stream("[]BI /W 1 /H 1 /BPC 8 /CS /G ID x\nEI")],
            ],
            'operands without end' => [
                '/Contents 1000 0 R',
                [1000 => Pdf::stream(str_repeat('0 ', 2_000) . 'm')],
            ],
            'a text without end' => [
                $font,
                [1000 => self::HELVETICA, 1002 => Pdf::stream('BT /F1 9 Tf (' . str_repeat('a', 70_000) . ') Tj ET')],
            ],
            'a letter the font does not name' => [
                $font,
                [1000 => $subset, 1001 => self::subsetTable(['02' => '0042']), 1002 => $text],
            ],
            'a font numbered through another table' => [
                $font,
                [
                    1000 => str_replace('/Subtype', '/DescendantFonts [<< >>] /Encoding /H /Subtype', $subset),
                    1001 => self::subsetTable(['01' => '0041']),
                    1002 => $text,
                ],
            ],
            'a letter with two widths' => [
                $font,
                [
                    1000 => str_replace(
                        '/Subtype',
                        '/DescendantFonts [<< /W [0 9 500 1 [600]] >>] /Encoding /Identity-H /Subtype',
                        $subset
                    ),
                    1001 => self::subsetTable(['01' => '0041']),
                    1002 => $text,
                ],
            ],
            'a letter the font calls unknown' => [
                $font,
                [1000 => $subset, 1001 => self::subsetTable(['01' => 'FFFD']), 1002 => $text],
            ],
            // The page has an image of that name: a viewer may well draw it.
            'a form that uses a name it does not declare' => [
                '/Resources << /XObject << /Fm0 1000 0 R /Im1 1001 0 R >> >> /Contents 1002 0 R',
                [
                    1000 => Pdf::stream(
                        '/Im1 Do',
                        '/Type /XObject /Subtype /Form /BBox [0 0 9 9] /Resources << /ProcSet [/PDF] >>'
                    ),
                    1001 => self::image('abcd'),
                    1002 => Pdf::stream('/Fm0 Do'),
                ],
            ],
            'a form with an image among its commands' => [
                '/Resources << /XObject << /Fm0 1000 0 R /Im1 1001 0 R >> >> /Contents 1002 0 R',
                [
                    1000 => Pdf::stream(
                        "BI /W 1 /H 1 /BPC 8 /CS /G ID x\nEI /Im1 Do",
                        '/Type /XObject /Subtype /Form /BBox [0 0 9 9] /Resources << /ProcSet [/PDF] >>'
                    ),
                    1001 => self::image('abcd'),
                    1002 => Pdf::stream('/Fm0 Do'),
                ],
            ],
            'a pattern that uses a name it does not declare' => [
                '/Resources << /Pattern << /P1 1000 0 R >> /XObject << /Im1 1001 0 R >> >> /Contents 1002 0 R',
                [
                    1000 => Pdf::stream('/Im1 Do', '/PatternType 1 /PaintType 1 /BBox [0 0 9 9] /XStep 9 /YStep 9'),
                    1001 => self::image('abcd'),
                    1002 => Pdf::stream('/Pattern cs /P1 scn 0 0 9 9 re f'),
                ],
            ],
            'a drawn letter that uses a name its font does not declare' => [
                $font,
                [
                    1000 => '<< /Type /Font /Subtype /Type3 /CharProcs << /a 1001 0 R >> >>',
                    1001 => Pdf::stream('/Im1 Do'),
                    1002 => $text,
                ],
            ],
            // As a viewer reads it, a form all the same.
            'a form that writes its kind in code' => [
                '/Resources << /XObject << /Fm0 1000 0 R /Im1 1001 0 R >> >> /Contents 1002 0 R',
                [
                    1000 => Pdf::stream(
                        '/Im1 Do',
                        '/Type /XObject /Subtype /F#6Frm /BBox [0 0 9 9] /Resources << /ProcSet [/PDF] >>'
                    ),
                    1001 => self::image('abcd'),
                    1002 => Pdf::stream('/Fm0 Do'),
                ],
            ],
            'a drawing of no known kind' => [
                '/Resources << /XObject << /Fm0 1000 0 R >> >> /Contents 1002 0 R',
                [1000 => Pdf::stream('n', '/BBox [0 0 9 9]'), 1002 => Pdf::stream('/Fm0 Do')],
            ],
            'a font the page does not declare' => ['/Contents 1000 0 R', [1000 => $text]],
            'text before any font' => ['/Contents 1000 0 R', [1000 => Pdf::stream('BT (Organisme) Tj ET')]],
            'a form that draws itself' => [
                '/Resources << /XObject << /Fm0 1000 0 R >> >> /Contents 1002 0 R',
                [
                    1000 => Pdf::stream(
                        '/Fm0 Do',
                        '/Type /XObject /Subtype /Form /BBox [0 0 9 9] /Resources << /XObject << /Fm0 1000 0 R >> >>'
                    ),
                    1002 => Pdf::stream('/Fm0 Do'),
                ],
            ],
            'a note that opens a page' => [
                '/Contents 1000 0 R /Annots [<< /Subtype /Text /Rect [0 0 9 9] /Dest 3 0 R >>]',
                [1000 => Pdf::stream('0 0 m 9 9 l S')],
            ],
        ];
    }

    /**
     * No answer, and the pages after it are still read.
     *
     * @param array<int, string> $objects
     */
    #[DataProvider('unreadablePages')]
    public function testAPageItCannotFollowHasNoFingerprint(string $page, array $objects): void
    {
        $prints = $this->fingerprints(
            [$page, '/Contents 1500 0 R'],
            $objects + [1500 => Pdf::stream('0 0 m 9 9 l S')]
        );

        $this->assertNull($prints[0]);
        $this->assertNotNull($prints[1]);
    }

    public function testAFileThatIsNoPdfGivesNoFingerprint(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'attestations_fingerprint_');
        file_put_contents($path, 'Ceci n\'est pas un PDF.');

        try {
            $this->assertNull(PdfPageFingerprints::open($path)?->of(1));
            $this->assertNull(PdfPageFingerprints::open($path . '.absent'));
        } finally {
            @unlink($path);
        }
    }
}
