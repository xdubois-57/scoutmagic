<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\PdfRasterizer;
use Core\Journal\JournalService;
use Core\System\ShellExecutor;
use PHPUnit\Framework\TestCase;
use Tests\Support\FanOutPdf;

class PdfRasterizerTest extends TestCase
{
    private PdfRasterizer $rasterizer;

    protected function setUp(): void
    {
        // The page is drawn by Ghostscript run on its own under `timeout`
        // (issue #1901): a CI runner may have imagick without Ghostscript,
        // or the other way round.
        $this->rasterizer = new PdfRasterizer();
        if (!$this->rasterizer->isBounded()) {
            $this->markTestSkipped('imagick, Ghostscript and a working timeout are required.');
        }
    }

    protected function tearDown(): void
    {
        ShellExecutor::forceTimeoutUtility(null);
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/fixtures/pdf/' . $name);
        \assert($content !== false);
        return $content;
    }

    public function testRendersFirstPageAsAValidJpeg(): void
    {
        $jpeg = $this->rasterizer->firstPageToJpeg($this->fixture('text_receipt.pdf'));

        $this->assertNotNull($jpeg);
        // JPEG files start with the SOI marker 0xFFD8.
        $this->assertSame("\xFF\xD8", substr($jpeg, 0, 2));
    }

    /**
     * A page whose background is transparent — a scan or photo exported
     * with a mask — comes out on white, its content intact (#1342). It
     * came out black: converted to JPEG before the flattening, whose
     * result was thrown away. A valid JPEG signature proved none of it.
     */
    public function testATransparentBackgroundComesOutWhiteWithItsContent(): void
    {
        $image = new \Imagick();
        $image->newImage(200, 200, new \ImagickPixel('transparent'), 'png');
        $bar = new \ImagickDraw();
        $bar->setFillColor('black');
        $bar->rectangle(20, 90, 180, 110);
        $image->drawImage($bar);
        $image->setImageFormat('pdf');

        $page = $this->decoded($this->rasterizer->firstPageToJpeg($image->getImagesBlob()));

        $this->assertGreaterThan(240, $this->grey($page, 0.05, 0.05), 'the background is white');
        $this->assertLessThan(60, $this->grey($page, 0.5, 0.5), 'the content is still there');
    }

    /**
     * The FIRST page, whole: a two-page document whose second page is all
     * black renders its first, light one, at the page's own proportions.
     */
    public function testRendersTheWholeFirstPageAndNotTheNext(): void
    {
        $page = $this->decoded($this->rasterizer->firstPageToJpeg(self::twoPagePdf()));

        $this->assertGreaterThan(240, $this->grey($page, 0.05, 0.05));
        $this->assertGreaterThan(240, $this->grey($page, 0.95, 0.95));
        // A 200 × 200 pt page at 150 dpi, uncropped.
        $this->assertEqualsWithDelta(417, $page->getImageWidth(), 2);
        $this->assertEqualsWithDelta(417, $page->getImageHeight(), 2);
    }

    private function decoded(?string $jpeg): \Imagick
    {
        $this->assertNotNull($jpeg);
        $this->assertSame("\xFF\xD8", substr($jpeg, 0, 2));
        $image = new \Imagick();
        $image->readImageBlob($jpeg);

        return $image;
    }

    /** The grey level (0–255) at a point given as fractions of the width and height. */
    private function grey(\Imagick $image, float $x, float $y): int
    {
        $colour = $image->getImagePixelColor(
            (int) ($x * ($image->getImageWidth() - 1)),
            (int) ($y * ($image->getImageHeight() - 1))
        )->getColor();

        return (int) round(($colour['r'] + $colour['g'] + $colour['b']) / 3);
    }

    /** Page 1: a line of text on no background. Page 2: entirely black. */
    private static function twoPagePdf(): string
    {
        $pages = ['BT /F1 24 Tf 20 100 Td (PAGE UN) Tj ET', '0 0 0 rg 0 0 200 200 re f'];
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        foreach ($pages as $i => $content) {
            $id = 3 + 2 * $i;
            $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] '
                . '/Resources << /Font << /F1 7 0 R >> >> /Contents ' . ($id + 1) . ' 0 R >>';
            $objects[$id + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        }
        ksort($objects);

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

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    public function testReturnsNullForMalformedContent(): void
    {
        $this->assertNull($this->rasterizer->firstPageToJpeg('not a pdf at all'));
    }

    public function testReturnsNullForEmptyContent(): void
    {
        $this->assertNull($this->rasterizer->firstPageToJpeg(''));
    }

    public function testNeverLeavesATemporaryFileBehind(): void
    {
        $before = count(glob(sys_get_temp_dir() . '/pdf_rasterize_*') ?: []);

        $this->rasterizer->firstPageToJpeg($this->fixture('text_receipt.pdf'));
        $this->rasterizer->firstPageToJpeg('not a pdf at all');

        $after = count(glob(sys_get_temp_dir() . '/pdf_rasterize_*') ?: []);
        $this->assertSame($before, $after);
    }

    /**
     * **The PDF of issue #1901**: a page with no text whose objects draw
     * each other twice over forty levels. Drawn by ImageMagick's delegate
     * it never came back; now it is refused within its limit — null, no
     * image to hand to the AI — and the refusal is journalled with the
     * caller's identifiers, never the content.
     */
    public function testAPdfThatDrawsForeverIsRefusedWithinItsLimitAndJournalled(): void
    {
        $pdf = FanOutPdf::build(40);
        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'pdf_rasterization_refused',
            'warning',
            $this->anything(),
            $this->callback(static fn(array $context): bool => $context['seconds'] === 2
                && $context['bytes'] === strlen($pdf)
                && $context['message_id'] === 7
                && $context['attachment_id'] === 9
                && !array_key_exists('content', $context))
        );

        $started = microtime(true);
        $jpeg = (new PdfRasterizer($journal, 2))->firstPageToJpeg(
            $pdf,
            ['message_id' => 7, 'attachment_id' => 9]
        );
        $elapsed = microtime(true) - $started;

        $this->assertNull($jpeg);
        // The limit and the kill delay of `timeout`, with room for a slow runner.
        $this->assertLessThan(8, $elapsed, 'the render was stopped at its limit, not waited for');
    }

    /**
     * What the issue's reproduction measured: the process, not only the
     * call, ends. `timeout` stops the whole group, so no Ghostscript is
     * left drawing after the abandon (the `PdfCompressor` shell it was
     * told not to copy stopped the shell and left Ghostscript running).
     */
    public function testNoGhostscriptIsLeftRunningAfterAnAbandonedRender(): void
    {
        $before = self::liveGhostscripts();

        (new PdfRasterizer(null, 2))->firstPageToJpeg(FanOutPdf::build(40));
        usleep(300000);

        $this->assertSame($before, self::liveGhostscripts());
        $this->assertSame([], self::liveGhostscripts(), 'no Ghostscript of this renderer is alive');
    }

    public function testAnAbandonedRenderLeavesNoTemporaryFileBehind(): void
    {
        $before = count(glob(sys_get_temp_dir() . '/pdf_rasterize_*') ?: []);

        (new PdfRasterizer(null, 1))->firstPageToJpeg(FanOutPdf::build(40));

        $this->assertSame($before, count(glob(sys_get_temp_dir() . '/pdf_rasterize_*') ?: []));
    }

    /** An ordinary page is not mistaken for a trap: a few levels is drawn, whole. */
    public function testAModeratelyComplexPageIsStillDrawn(): void
    {
        $page = $this->decoded($this->rasterizer->firstPageToJpeg(FanOutPdf::build(8)));

        $this->assertLessThan(60, $this->grey($page, 0.2, 0.8), 'the filled square is there');
    }

    /** A malformed file is not a refusal for taking too long: nothing is journalled. */
    public function testAMalformedPdfIsNullAndNotJournalled(): void
    {
        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->never())->method('log');

        $this->assertNull((new PdfRasterizer($journal))->firstPageToJpeg('not a pdf at all'));
    }

    /**
     * A page declared far larger than the ceilings is refused, and quickly:
     * 14 400 points at 150 dpi is 30 000 pixels a side.
     */
    public function testAPageDeclaredHugeIsRefused(): void
    {
        $started = microtime(true);

        $this->assertNull($this->rasterizer->firstPageToJpeg(FanOutPdf::build(0, 14400)));
        $this->assertLessThan(15, microtime(true) - $started);
    }

    /**
     * **No limit, no render.** Where the host has no working `timeout`, a
     * render could not be stopped: nothing is rasterized, and the question
     * Santé de l'hébergement asks says no.
     */
    public function testWithoutAWorkingTimeoutNothingIsRasterized(): void
    {
        ShellExecutor::forceTimeoutUtility(false);

        $this->assertFalse($this->rasterizer->isBounded());
        $this->assertNull($this->rasterizer->firstPageToJpeg($this->fixture('text_receipt.pdf')));
    }

    public function testAHostWithTheLimitReportsItself(): void
    {
        $this->assertTrue($this->rasterizer->isBounded());
    }

    /**
     * The Ghostscript processes alive right now that this renderer started
     * (its output file is one of ours), zombies excluded.
     *
     * @return list<string>
     */
    private static function liveGhostscripts(): array
    {
        $lines = [];
        exec('ps -eo stat=,args= 2>/dev/null', $lines);
        $alive = [];
        foreach ($lines as $line) {
            if (str_starts_with(ltrim($line), 'Z')) {
                continue;
            }
            if (str_contains($line, ' -sOutputFile=' . sys_get_temp_dir() . '/pdf_rasterize_')) {
                $alive[] = $line;
            }
        }

        return $alive;
    }
}
