<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\PdfTextExtractor;
use PHPUnit\Framework\TestCase;

class PdfTextExtractorTest extends TestCase
{
    private PdfTextExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new PdfTextExtractor();
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/fixtures/pdf/' . $name);
        \assert($content !== false);
        return $content;
    }

    public function testExtractsTextFromAPdfWithATextLayer(): void
    {
        $text = $this->extractor->extractText($this->fixture('text_receipt.pdf'));

        $this->assertNotNull($text);
        $this->assertStringContainsString('Delhaize', $text);
        $this->assertStringContainsString('42.50', $text);
    }

    public function testReturnsNullForMalformedContent(): void
    {
        $this->assertNull($this->extractor->extractText('not a pdf at all'));
    }

    public function testReturnsNullForEmptyContent(): void
    {
        $this->assertNull($this->extractor->extractText(''));
    }

    public function testReturnsNullWhenTextIsBelowTheMeaningfulThreshold(): void
    {
        // A structurally valid PDF whose only content is whitespace —
        // parses fine, but has nothing worth sending to the LLM.
        $pdf = "%PDF-1.4\n"
            . "1 0 obj<< /Type /Catalog /Pages 2 0 R >>endobj\n"
            . "2 0 obj<< /Type /Pages /Kids [3 0 R] /Count 1 >>endobj\n"
            . "3 0 obj<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] >>endobj\n"
            . "trailer<< /Size 4 /Root 1 0 R >>\n%%EOF";

        $this->assertNull($this->extractor->extractText($pdf));
    }

    // ── A PDF that kills the parser (issue #1528) ───────────────────────

    /**
     * **The decompression bomb.** A stream of a few hundred kilobytes that
     * inflates past the child's `memory_limit`: the child dies of it, the
     * answer is null, and the journal names the refusal with the caller's
     * identifiers — never the content.
     */
    public function testAStreamThatInflatesPastTheLimitIsRefusedAndJournalled(): void
    {
        $journal = $this->createMock(\Core\Journal\JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'pdf_text_refused',
            'warning',
            $this->anything(),
            $this->callback(static fn(array $context): bool => $context['reason'] === 'child_died'
                && $context['message_id'] === 7
                && $context['attachment_id'] === 9
                && !array_key_exists('content', $context))
        );
        $extractor = new PdfTextExtractor($journal);
        $this->assertTrue($extractor->isolates(), 'the tests run under the PHP command line');

        $this->assertNull($extractor->extractText(self::bomb(), ['message_id' => 7, 'attachment_id' => 9]));
    }

    /**
     * **The XObject that draws itself.** Up to smalot/pdfparser 2.14 the
     * recursion ended the child (a segfault under PHP 8.4) and the answer
     * was null. Since 2.15 the parser stops a form it is already drawing:
     * the page's own text is read, and nothing dies.
     *
     * Still only ever handed to a child: should a later version lose that
     * guard, this fails here instead of ending PHPUnit (PR #1645 review).
     */
    public function testAFormThatDrawsItselfNoLongerEndsTheReading(): void
    {
        if (!$this->extractor->isolates()) {
            $this->markTestSkipped('No child process can be started here: a recursion would end the suite.');
        }

        $this->assertSame(
            'Bonjour le monde des scouts',
            $this->extractor->extractText(self::selfDrawingForm())
        );
    }

    /** What the child reads, a receipt's text layer, is what was read before. */
    public function testAnOrdinaryPdfReadsTheSameInAChildAndInProcess(): void
    {
        $inChild = $this->extractor->extractText($this->fixture('text_receipt.pdf'));
        $inProcess = (new PdfTextExtractor(null, ''))->extractText($this->fixture('text_receipt.pdf'));

        $this->assertNotNull($inChild);
        $this->assertSame($inChild, $inProcess);
    }

    /**
     * Without a child — `proc_open` disabled, or no PHP command line — the
     * reading is in-process with decompression bounded, the maintainer's
     * choice: the bomb no longer exhausts memory there (it stops at
     * {@see PdfTextExtractor::DECODE_MEMORY_LIMIT}); the recursion is not
     * contained, which Santé de l'hébergement says.
     */
    public function testWithoutAChildTheReadingIsBoundedInProcess(): void
    {
        $extractor = new PdfTextExtractor(null, '');
        $this->assertFalse($extractor->isolates());

        // The peak of this extraction alone, not of an earlier test.
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $extractor->extractText(self::bomb());

        $this->assertLessThan(160 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * PR #1645 review: a PHP that starts but cannot run the worker — the
     * CLI found beside PHP-FPM being another SAPI, a version Composer
     * refuses, an `open_basedir` in the way — is no child at all. Without
     * the trial run every PDF would read as a refused, trapped file; with
     * it the reading is in-process and bounded, and nothing is journalled.
     */
    public function testAPhpThatCannotRunTheWorkerIsNoChildAndRefusesNothing(): void
    {
        $fake = (string) tempnam(sys_get_temp_dir(), 'not_a_php_');
        file_put_contents($fake, "#!/bin/sh\nexit 1\n");
        chmod($fake, 0755);
        $journal = $this->createMock(\Core\Journal\JournalService::class);
        $journal->expects($this->never())->method('log');

        try {
            $extractor = new PdfTextExtractor($journal, $fake);
            $this->assertFalse($extractor->isolates());
            $this->assertStringContainsString(
                'Delhaize',
                (string) $extractor->extractText($this->fixture('text_receipt.pdf'))
            );
        } finally {
            @unlink($fake);
        }
    }

    /**
     * PR #1645 review: a child that stalls without reading its input. The
     * PDF used to be written to a pipe before the clock started, so a file
     * larger than the pipe's buffer blocked the parent for good. It is now
     * handed over as a file, and the one deadline kills the child.
     */
    public function testAChildThatStallsWithoutReadingIsKilledOnTime(): void
    {
        $fake = (string) tempnam(sys_get_temp_dir(), 'stalling_php_');
        // Passes the trial (empty input: exit 0, nothing written), then
        // stalls on any real PDF without reading it.
        file_put_contents($fake, "#!/bin/sh\nif [ ! -s /dev/stdin ]; then exit 0; fi\nsleep 30\n");
        chmod($fake, 0755);
        $journal = $this->createMock(\Core\Journal\JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'pdf_text_refused',
            'warning',
            $this->anything(),
            $this->callback(static fn(array $context): bool => $context['reason'] === 'timeout')
        );

        try {
            $extractor = new PdfTextExtractor($journal, $fake, 2);
            $this->assertTrue($extractor->isolates());
            $started = microtime(true);

            $this->assertNull($extractor->extractText(str_repeat('%PDF-1.4 ', 200_000)));
            $this->assertLessThan(10, microtime(true) - $started, 'the parent is held to the deadline');
        } finally {
            @unlink($fake);
        }
    }

    /** A large image stream past the bound does not cost the page its text. */
    public function testAnImageStreamPastTheBoundDoesNotCostTheText(): void
    {
        $image = gzcompress(random_bytes(3 * 1024 * 1024), 1);
        $pdf = self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /XObject << /Im1 5 0 R >> >> >>',
            self::stream(
                '/Filter /FlateDecode',
                (string) gzcompress('BT (Facture 4512, total 45 euros TVA comprise) Tj ET')
            ),
            self::stream(
                '/Type /XObject /Subtype /Image /Width 1024 /Height 1024 /ColorSpace /DeviceRGB '
                    . '/BitsPerComponent 8 /Filter /FlateDecode',
                (string) $image
            ),
        ]);

        $this->assertStringContainsString('Facture 4512', (string) $this->extractor->extractText($pdf));
    }

    /**
     * A one-page PDF whose content stream inflates to some 300 MB, built
     * by streaming deflate so this test never holds it inflated.
     */
    public static function bomb(): string
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        \assert($deflate !== false);
        $chunk = str_repeat("BT /F1 12 Tf (A) Tj ET\n", 1024 * 64);
        $compressed = '';
        for ($i = 0; $i < 200; $i++) {
            $compressed .= deflate_add($deflate, $chunk, ZLIB_NO_FLUSH);
        }
        $compressed .= deflate_add($deflate, '', ZLIB_FINISH);

        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << >> >>',
            self::stream('/Filter /FlateDecode', $compressed),
        ]);
    }

    /** A page that draws a form XObject which draws itself. */
    public static function selfDrawingForm(): string
    {
        return self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /XObject << /X1 5 0 R >> >> >>',
            self::stream('', 'BT (Bonjour le monde des scouts) Tj ET /X1 Do'),
            self::stream(
                '/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Resources << /XObject << /X1 5 0 R >> >>',
                '/X1 Do'
            ),
        ]);
    }

    /** @param list<string> $objects */
    private static function pdf(array $objects): string
    {
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $size = count($objects) + 1;
        $out .= "xref\n0 {$size}\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out . "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private static function stream(string $dictionary, string $data): string
    {
        return '<< ' . $dictionary . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    }
}
