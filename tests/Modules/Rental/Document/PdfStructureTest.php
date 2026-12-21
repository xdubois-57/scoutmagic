<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Document;

use Modules\Rental\Document\PdfStructure;
use Modules\Rental\Document\PdfStructureUnreadable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What PdfStructure reads of a PDF (issue #1955) — the structures a
 * flattened copy must not carry, found as objects rather than as text.
 */
final class PdfStructureTest extends TestCase
{
    public function testAFlattenedPageCarriesNothing(): void
    {
        $this->assertSame([], PdfStructure::activeEntriesOf(self::pdf()));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function activeEntries(): iterable
    {
        yield 'layers' => ['/OCProperties << /OCGs [] >>', '', 'Catalog/OCProperties'];
        yield 'layers, the name escaped' => ['/OC#50roperties << /OCGs [] >>', '', 'Catalog/OCProperties'];
        yield 'an opening script' => ['/OpenAction << /S /JavaScript /JS (app.alert(1)) >>', '', 'Catalog/OpenAction'];
        yield 'a closing action' => ['/AA << /WC << /S /JavaScript /JS (x) >> >>', '', 'Catalog/AA'];
        yield 'a form' => ['/AcroForm << /Fields [] >>', '', 'Catalog/AcroForm'];
        yield 'document scripts' => ['/Names << /JavaScript << /Names [] >> >>', '', 'Catalog/Names/JavaScript'];
        yield 'attached files' => ['/Names << /EmbeddedFiles << /Names [] >> >>', '', 'Catalog/Names/EmbeddedFiles'];
        yield 'an annotation' => ['', '/Annots [<< /Type /Annot /Subtype /Square /Rect [0 0 1 1] >>]', 'Page 1/Annots'];
        yield 'a page action' => ['', '/AA << /O << /S /JavaScript /JS (x) >> >>', 'Page 1/AA'];
    }

    #[DataProvider('activeEntries')]
    public function testWhatActsOrHidesIsFoundAsAnObject(string $catalog, string $page, string $expected): void
    {
        $this->assertSame([$expected], PdfStructure::activeEntriesOf(self::pdf($catalog, $page)));
    }

    public function testAnEntryInsideAStreamIsNoEntry(): void
    {
        // Text a page draws is not a catalog entry: the old search on the
        // bytes refused this, the structure does not.
        $this->assertSame([], PdfStructure::activeEntriesOf(self::pdf('', '', '(/OCProperties) Tj')));
    }

    public function testANullEntryIsAbsent(): void
    {
        $this->assertSame([], PdfStructure::activeEntriesOf(self::pdf('/OpenAction null', '/Annots null')));
    }

    public function testPageSizesAreReadAsDisplayed(): void
    {
        $this->assertSame([[595.0, 842.0]], PdfStructure::pageSizesOf(self::pdf()));
        $this->assertSame([[842.0, 595.0]], PdfStructure::pageSizesOf(self::pdf('', '/Rotate 90')));
    }

    /**
     * FPDI ignores /UserUnit; MuPDF folds it into the page size when it
     * re-draws a document, so both sides of the comparison are scaled.
     */
    public function testAPageSizeIsScaledByItsUserUnit(): void
    {
        $this->assertSame([[1190.0, 1684.0]], PdfStructure::pageSizesOf(self::pdf('', '/UserUnit 2')));
    }

    public function testADocumentLongerThanAllowedIsRefusedBeforeItsPagesAreRead(): void
    {
        $this->assertCount(1, PdfStructure::pageSizesOf(self::pdf(), 1));

        $this->expectException(\Modules\Rental\Document\PdfBeyondLimits::class);
        PdfStructure::pageSizesOf(self::pdf(), 0);
    }

    public function testActiveEntriesAreNotSoughtInADocumentLongerThanAllowed(): void
    {
        $this->assertSame([], PdfStructure::activeEntriesOf(self::pdf(), 1));

        $this->expectException(\Modules\Rental\Document\PdfBeyondLimits::class);
        PdfStructure::activeEntriesOf(self::pdf('', '/Annots []'), 0);
    }

    public function testWhatFpdiCannotReadIsNeverSaidClean(): void
    {
        $this->expectException(PdfStructureUnreadable::class);
        PdfStructure::activeEntriesOf("%PDF-1.7\nnothing here\n");
    }

    /**
     * A one-page PDF with a classic cross-reference table, its catalog and
     * its page carrying the given extra entries.
     */
    private static function pdf(string $catalog = '', string $page = '', string $content = ''): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R ' . $catalog . ' >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R ' . $page . ' >>',
            '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
