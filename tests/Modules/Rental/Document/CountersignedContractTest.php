<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Document;

use Modules\Rental\Document\CountersignedContract;
use Modules\Rental\Document\PdfBeyondLimits;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;
use Tests\RelocatedTfpdfFontCache;

final class CountersignedContractTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testACopiedFontCacheStillEmbedsTheCurrentInstallationsFont(): void
    {
        $name = 'Ayşe Gül — Bartosz Wiśniewski';
        $bytes = RelocatedTfpdfFontCache::render(static function () use ($name): string {
            $pdf = new CountersignedContract();
            $pdf->AddPage();
            $pdf->SetFont('DejaVuSans', '', 12);
            $pdf->Text(10, 10, $name);

            return $pdf->render();
        });

        $this->assertSame($name, trim((new Parser())->parseContent($bytes)->getText()));
    }

    public function testAContractOfAHundredPagesIsTakenWhole(): void
    {
        $pdf = new CountersignedContract();

        $this->assertSame(CountersignedContract::MAX_PAGES, $pdf->addPdfPages($this->pages(CountersignedContract::MAX_PAGES)));
    }

    public function testADocumentBeyondAHundredPagesIsRefusedBeforeAnyPageIsImported(): void
    {
        $pdf = new CountersignedContract();

        try {
            $pdf->addPdfPages($this->pages(CountersignedContract::MAX_PAGES + 1));
            $this->fail('A document beyond the page limit was imported.');
        } catch (PdfBeyondLimits) {
            $this->assertSame(0, $pdf->PageNo());
        }
    }

    public function testAPageBeyondThreeMetresIsRefused(): void
    {
        $pdf = new CountersignedContract();

        $this->expectException(PdfBeyondLimits::class);
        $pdf->addPdfPages($this->pages(1, [CountersignedContract::MAX_PAGE_SIDE_MM + 1, 200]));
    }

    public function testAnA0IsTaken(): void
    {
        $this->assertSame(1, (new CountersignedContract())->addPdfPages($this->pages(1, [841, 1189])));
    }

    /**
     * A PDF of that many pages, each of that size in millimetres.
     *
     * @param array{0: float|int, 1: float|int} $size
     */
    private function pages(int $count, array $size = [210, 297]): string
    {
        $pdf = new \FPDF('P', 'mm', $size);
        for ($i = 0; $i < $count; $i++) {
            $pdf->AddPage();
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'pages-');
        file_put_contents($path, $pdf->Output('S'));
        $this->temporary[] = $path;

        return $path;
    }

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
    }
}
