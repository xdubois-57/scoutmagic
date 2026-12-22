<?php

declare(strict_types=1);

namespace Tests\Core\Pdf;

use Core\Pdf\PdfCompressor;
use PHPUnit\Framework\TestCase;

class PdfCompressorTest extends TestCase
{
    private string $tempDirectory;

    protected function setUp(): void
    {
        $this->tempDirectory = sys_get_temp_dir() . '/pdf_compressor_test_' . uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDirectory)) {
            foreach (scandir($this->tempDirectory) as $item) {
                if ($item !== '.' && $item !== '..') {
                    @unlink($this->tempDirectory . '/' . $item);
                }
            }
            @rmdir($this->tempDirectory);
        }
    }

    public function testCompressReturnsNullWhenBackendIsNone(): void
    {
        $compressor = new PdfCompressor($this->tempDirectory);

        $result = $compressor->compress('%PDF-1.4 anything', PdfCompressor::BACKEND_NONE, PdfCompressor::QUALITY_BALANCED);

        $this->assertNull($result);
    }

    /**
     * Definition of done: "the compressor's 'output is bigger → keep
     * original' path" — a fake backend that succeeds but produces a
     * larger valid PDF must still be rejected.
     */
    public function testCompressReturnsNullWhenTheOutputIsNotSmallerThanTheInput(): void
    {
        $compressor = $this->fakeCompressor(fn(string $out) => file_put_contents($out, '%PDF-1.4' . str_repeat('X', 1000)) !== false);

        $result = $compressor->compress('%PDF-1.4 small', PdfCompressor::BACKEND_GHOSTSCRIPT, PdfCompressor::QUALITY_BALANCED);

        $this->assertNull($result);
    }

    public function testCompressReturnsTheOutputWhenSmallerAndAValidPdf(): void
    {
        $compressor = $this->fakeCompressor(fn(string $out) => file_put_contents($out, '%PDF-1.4x') !== false);

        $result = $compressor->compress('%PDF-1.4 ' . str_repeat('padding ', 100), PdfCompressor::BACKEND_GHOSTSCRIPT, PdfCompressor::QUALITY_BALANCED);

        $this->assertSame('%PDF-1.4x', $result);
    }

    public function testCompressReturnsNullWhenTheOutputIsNotAValidPdf(): void
    {
        $compressor = $this->fakeCompressor(fn(string $out) => file_put_contents($out, 'not a pdf') !== false);

        $result = $compressor->compress('%PDF-1.4 ' . str_repeat('padding ', 100), PdfCompressor::BACKEND_GHOSTSCRIPT, PdfCompressor::QUALITY_BALANCED);

        $this->assertNull($result);
    }

    public function testCompressReturnsNullWhenTheBackendProducesNoOutputAtAll(): void
    {
        $compressor = $this->fakeCompressor(fn(string $out) => false);

        $result = $compressor->compress('%PDF-1.4 ' . str_repeat('padding ', 100), PdfCompressor::BACKEND_GHOSTSCRIPT, PdfCompressor::QUALITY_BALANCED);

        $this->assertNull($result);
    }

    public function testCompressCleansUpTempFiles(): void
    {
        $compressor = $this->fakeCompressor(fn(string $out) => file_put_contents($out, '%PDF-1.4x') !== false);

        $compressor->compress('%PDF-1.4 ' . str_repeat('padding ', 100), PdfCompressor::BACKEND_GHOSTSCRIPT, PdfCompressor::QUALITY_BALANCED);

        $remaining = array_diff(scandir($this->tempDirectory) ?: [], ['.', '..']);
        $this->assertSame([], array_values($remaining));
    }

    /**
     * Definition of done: "the 'no backend' path" — compress() with
     * BACKEND_NONE (what detectBackend() returns on a server with no
     * Ghostscript/qpdf/pdftocairo on PATH, or with proc_open disabled)
     * must short-circuit before touching the filesystem at all, never
     * throw.
     */
    public function testCompressWithNoBackendNeverTouchesTheFilesystem(): void
    {
        $compressor = new PdfCompressor($this->tempDirectory);

        $this->assertNull($compressor->compress('%PDF-1.4', PdfCompressor::BACKEND_NONE, PdfCompressor::QUALITY_BALANCED));
        $this->assertDirectoryDoesNotExist($this->tempDirectory);
    }

    public function testDetectBackendFindsGhostscriptWhenAvailableOnThisMachine(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }

        $compressor = new PdfCompressor($this->tempDirectory);
        $this->assertSame(PdfCompressor::BACKEND_GHOSTSCRIPT, $compressor->detectBackend());
    }

    /**
     * A PDF written with compressed cross-references — what a phone's
     * scanner produces, and what FPDI's free parser refuses — comes back
     * as a classic PDF 1.4 FPDI reads (#708, IT-16). Skipped without
     * Ghostscript, which is the only thing that can rewrite it.
     */
    public function testRewriteForImportProducesAPdfFpdiReads(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }

        // Ghostscript itself, asked for PDF 1.7 with object streams, is
        // the simplest way to get a file the free parser refuses.
        $source = $this->tempDirectory . '/source.pdf';
        $modern = $this->tempDirectory . '/modern.pdf';
        @mkdir($this->tempDirectory, 0755, true);
        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Text(20, 20, 'Contrat signe');
        file_put_contents($source, $pdf->Output('S'));
        exec(sprintf(
            'gs -dSAFER -dBATCH -dNOPAUSE -dQUIET -sDEVICE=pdfwrite -dCompatibilityLevel=1.7 -dWriteObjStms=true -dWriteXRefStm=true -sOutputFile=%s %s',
            escapeshellarg($modern),
            escapeshellarg($source)
        ));
        $bytes = (string) file_get_contents($modern);
        @unlink($source);
        @unlink($modern);

        $rewritten = (new PdfCompressor($this->tempDirectory))->rewriteForImport($bytes);

        $this->assertIsString($rewritten);
        $this->assertStringStartsWith('%PDF-1.4', $rewritten);
        $path = $this->tempDirectory . '/rewritten.pdf';
        file_put_contents($path, $rewritten);
        $this->assertSame(1, (new \setasign\Fpdi\Fpdi())->setSourceFile($path));
        @unlink($path);
    }

    private function requireGhostscript(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }
    }

    /**
     * What a file that starts with `%PDF-` but cannot be read does to
     * Ghostscript: it reports « Couldn't initialise file » and « No pages
     * will be processed » on its output, EXITS 0, and writes a valid PDF of
     * one blank page. That page was then countersigned as the renter's
     * contract. Anything that did not actually carry a document over must
     * come back as null — « could not be read », never a blank page.
     *
     * @return array<string, array{string}>
     */
    public static function unreadableFilesThatLookLikePdfs(): array
    {
        return [
            'header and prose' => ["%PDF-1.7\nthis is not really a pdf, no xref, nothing\n"],
            'header only' => ["%PDF-1.4\n"],
            'header and binary noise' => ["%PDF-1.7\n" . str_repeat("\x00\xff\x13\x37", 256)],
            'header and a cut-off object' => ["%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableFilesThatLookLikePdfs')]
    public function testRewriteForImportAnswersNullForAnUnreadableFileThatStartsLikeAPdf(string $content): void
    {
        $this->requireGhostscript();

        $this->assertNull(
            (new PdfCompressor($this->tempDirectory))->rewriteForImport($content),
            'an unreadable file must be refused, not turned into a blank page'
        );
    }

    public function testRewriteForImportKeepsEveryPageOfARealDocument(): void
    {
        $this->requireGhostscript();

        // The other direction: refusing the unreadable must not refuse a
        // real multi-page document written the way a phone scanner does.
        @mkdir($this->tempDirectory, 0755, true);
        $source = $this->tempDirectory . '/source.pdf';
        $modern = $this->tempDirectory . '/modern.pdf';
        $pdf = new \FPDF();
        foreach (['Page un', 'Page deux', 'Page trois'] as $text) {
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', '', 12);
            $pdf->Text(20, 20, $text);
        }
        file_put_contents($source, $pdf->Output('S'));
        exec(sprintf(
            'gs -dSAFER -dBATCH -dNOPAUSE -dQUIET -sDEVICE=pdfwrite -dCompatibilityLevel=1.7 '
                . '-dWriteObjStms=true -dWriteXRefStm=true -sOutputFile=%s %s',
            escapeshellarg($modern),
            escapeshellarg($source)
        ));
        $bytes = (string) file_get_contents($modern);
        @unlink($source);
        @unlink($modern);

        $rewritten = (new PdfCompressor($this->tempDirectory))->rewriteForImport($bytes);

        $this->assertIsString($rewritten);
        $path = $this->tempDirectory . '/rewritten.pdf';
        file_put_contents($path, $rewritten);
        $this->assertSame(3, (new \setasign\Fpdi\Fpdi())->setSourceFile($path));
        @unlink($path);
    }

    /**
     * The same two preconditions the method checks: this PHP may start a
     * process, and `gs -version` answers — never merely a `gs` on PATH.
     */
    public function testGhostscriptAvailableSaysWhatThisMachineHas(): void
    {
        $compressor = new PdfCompressor($this->tempDirectory);
        $answers = false;
        if ($compressor->canUseProcOpen()) {
            exec('gs -version 2>/dev/null', $out, $exit);
            $answers = $exit === 0;
        }

        $this->assertSame($answers, $compressor->ghostscriptAvailable());
    }

    /**
     * The text a rewritten PDF carries, read by the parser the suite uses.
     */
    private function rewrittenText(string $content): string
    {
        $rewritten = (new PdfCompressor($this->tempDirectory))->rewriteForImport($content);
        $this->assertIsString($rewritten);
        $this->assertStringNotContainsString('/Annots', $rewritten, 'no annotation is left to a reader');
        $this->assertStringNotContainsString('/AcroForm', $rewritten, 'no form is left to a reader');

        return (new \Smalot\PdfParser\Parser())->parseContent($rewritten)->getText();
    }

    /**
     * #1532: FPDI keeps a page's content and drops its annotations, so the
     * rewrite draws them in — here the signature a « fill and sign » tool
     * placed, not even flagged for printing, which a screen shows all the
     * same.
     */
    public function testRewriteForImportDrawsAnAnnotationIntoThePage(): void
    {
        $this->requireGhostscript();

        $text = $this->rewrittenText(\Tests\AnnotatedPdf::signatureAsAnnotation('Lu et approuve, Jeanne Martin'));

        $this->assertStringContainsString('Signature du locataire', $text);
        $this->assertStringContainsString('Lu et approuve, Jeanne Martin', $text);
    }

    public function testRewriteForImportDrawsTheValueOfAFilledFormField(): void
    {
        $this->requireGhostscript();

        $text = $this->rewrittenText(\Tests\AnnotatedPdf::filledFormField('Jeanne Formulaire'));

        $this->assertStringContainsString('Jeanne Formulaire', $text);
    }

    /**
     * What a SCREEN shows, never more: an annotation flagged never to be
     * shown stays away, and optional content follows the default view.
     */
    public function testRewriteForImportShowsWhatAScreenShowsAndNothingElse(): void
    {
        $this->requireGhostscript();

        $hidden = $this->rewrittenText(\Tests\AnnotatedPdf::hiddenAnnotation('Jamais a l ecran'));
        $this->assertStringContainsString('Page visible', $hidden);
        $this->assertStringNotContainsString('Jamais a l ecran', $hidden);

        $layers = $this->rewrittenText(\Tests\AnnotatedPdf::layers('Calque masque', 'Calque affiche'));
        $this->assertStringContainsString('Calque affiche', $layers);
        $this->assertStringNotContainsString('Calque masque', $layers);
    }

    /**
     * The audit's « 50 under 500 »: rewritten, the page shows what a
     * screen showed of the original — the box and its 500 on top.
     */
    public function testRewriteForImportShowsTheBoxOverThePriceAsAScreenDid(): void
    {
        $this->requireGhostscript();
        @mkdir($this->tempDirectory, 0755, true);
        $original = $this->tempDirectory . '/original.pdf';
        $flattened = $this->tempDirectory . '/flattened.pdf';
        file_put_contents($original, \Tests\AnnotatedPdf::priceUnderABox());

        $rewritten = (new PdfCompressor($this->tempDirectory))->rewriteForImport((string) file_get_contents($original));
        $this->assertIsString($rewritten);
        file_put_contents($flattened, $rewritten);

        $text = (new \Smalot\PdfParser\Parser())->parseContent($rewritten)->getText();
        $this->assertStringContainsString('500,00 EUR', $text);
        $shown = \Tests\AnnotatedPdf::pixelsOf($original);
        $this->assertNotNull($shown);
        $this->assertSame($shown, \Tests\AnnotatedPdf::pixelsOf($flattened));
        @unlink($original);
        @unlink($flattened);
    }

    public function testRewriteForImportAnswersNullForSomethingThatIsNotAPdf(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }

        $this->assertNull((new PdfCompressor($this->tempDirectory))->rewriteForImport('not a pdf at all'));
    }

    /**
     * Real Ghostscript round-trip — skipped if unavailable. Doesn't
     * assert a specific size outcome (Ghostscript can legitimately grow
     * a trivial input, per the class's own contract), only that the
     * result always satisfies "null, or a smaller valid PDF" — the
     * contract compress() promises regardless of backend.
     */
    public function testCompressWithRealGhostscriptNeverReturnsSomethingBiggerOrInvalid(): void
    {
        exec('which gs 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('Ghostscript not available in this environment.');
        }

        $content = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
            . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";

        $compressor = new PdfCompressor($this->tempDirectory);
        $result = $compressor->compress($content, PdfCompressor::BACKEND_GHOSTSCRIPT, PdfCompressor::QUALITY_BALANCED);

        $this->assertTrue(
            $result === null
                || (str_starts_with($result, '%PDF-') && strlen($result) < strlen($content)),
            'compress() must answer null or a smaller, valid PDF; it answered '
                . ($result === null ? 'null' : strlen($result) . ' bytes starting with ' . substr($result, 0, 8))
        );
        // Whichever of the two it was, the scratch files are gone
        // (SECURITY.md §5: temporary files are removed on success and on
        // failure alike).
        $this->assertSame([], array_values(array_diff(
            (array) scandir($this->tempDirectory),
            ['.', '..']
        )));
    }

    private function fakeCompressor(\Closure $writeOutput): PdfCompressor
    {
        return new class ($this->tempDirectory, $writeOutput) extends PdfCompressor {
            public function __construct(string $tempDirectory, private \Closure $writeOutput)
            {
                parent::__construct($tempDirectory);
            }

            protected function executeBackend(string $backend, string $inputPath, string $outputPath, string $quality): bool
            {
                return ($this->writeOutput)($outputPath);
            }
        };
    }

    /**
     * #1913: the deadline stops the program itself. A shell between PHP and
     * it took the signal alone, and the program ran on.
     */
    public function testNothingSurvivesACommandThatOverrunsItsTime(): void
    {
        $this->requirePgrep();
        $compressor = new class ($this->tempDirectory, 1) extends PdfCompressor {
            public function run(string $command): bool
            {
                return $this->runWithTimeout($command);
            }
        };
        $seconds = '31.' . random_int(100000, 999999);

        // Redirected, as the Ghostscript commands are: that is what made the shell stay.
        $this->assertFalse($compressor->run('sleep ' . $seconds . ' > /dev/null 2>&1'));

        $this->assertSame([], $this->processesMatching('sleep ' . $seconds));
    }

    /** A program that ends during the last wait finished: it is not a timeout. */
    public function testAProgramThatEndsDuringTheLastWaitIsNotCalledTooSlow(): void
    {
        $compressor = new class ($this->tempDirectory, 0) extends PdfCompressor {
            public function run(string $command): bool
            {
                return $this->runWithTimeout($command);
            }
        };

        $this->assertTrue($compressor->run('sleep 0.03'));
    }

    public function testGhostscriptIsKilledOnAPdfThatTakesTooLong(): void
    {
        $this->requireGhostscript();
        $this->requirePgrep();
        $compressor = new PdfCompressor($this->tempDirectory, 1);

        $this->assertNull($compressor->rewriteForImport($this->nestedFormsPdf(9)));

        $this->assertTrue($compressor->rewriteTimedOut());
        $this->assertSame([], $this->processesMatching($this->tempDirectory));
    }

    private function requirePgrep(): void
    {
        exec('command -v pgrep 2>/dev/null', $out, $exit);
        if ($exit !== 0) {
            $this->markTestSkipped('pgrep not available in this environment.');
        }
    }

    /** @return list<string> */
    private function processesMatching(string $pattern): array
    {
        // The shell exec() starts carries the pattern too: the bracket keeps
        // it from matching itself.
        exec('pgrep -f ' . escapeshellarg('[' . $pattern[0] . ']' . substr(preg_quote($pattern), 1)), $out);

        return $out;
    }

    /** A few kilobytes that draw ten times more for each level: form XObjects calling one another. */
    private function nestedFormsPdf(int $levels): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R'
                . ' /Resources << /XObject << /F ' . (4 + $levels) . ' 0 R >> >> >>',
            4 => "<< /Length 6 >>\nstream\n/F Do\n\nendstream",
        ];
        for ($level = 1; $level <= $levels; $level++) {
            $body = $level === 1 ? '0 0 100 100 re f' : str_repeat('/F Do ', 10);
            $resources = $level === 1 ? '' : ' /Resources << /XObject << /F ' . (3 + $level) . ' 0 R >> >>';
            $objects[4 + $level] = '<< /Type /XObject /Subtype /Form /BBox [0 0 200 200]' . $resources
                . ' /Length ' . strlen($body) . " >>\nstream\n" . $body . "\nendstream";
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
