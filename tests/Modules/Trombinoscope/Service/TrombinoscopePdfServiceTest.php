<?php

declare(strict_types=1);

namespace Tests\Modules\Trombinoscope\Service;

use Core\Badge\Badge;
use Core\File\PdfTextExtractor;
use Core\Member\MemberProfile;
use Core\Member\SectionService;
use Modules\Trombinoscope\Pdf\StaffPhotoEmbedder;
use Modules\Trombinoscope\Pdf\TrombinoscopeHtmlBuilder;
use Modules\Trombinoscope\Service\TrombinoscopePdfService;
use Modules\Trombinoscope\Service\TrombinoscopeService;
use PHPUnit\Framework\TestCase;

/**
 * The printable trombinoscope end to end, dompdf included — the one test
 * that proves the layout actually renders rather than merely being valid
 * markup, and that the directory really does hold on a single sheet.
 */
class TrombinoscopePdfServiceTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $sections = [];

    /** @var array<int, array{lead: ?MemberProfile, staff: MemberProfile[]}> */
    private array $staffBySection = [];

    /**
     * @param array<int, string> $sectionTotems
     */
    private function profile(int $id, string $first, string $last, ?string $totem, ?string $mobile = '0496 88 41 20', ?string $email = 'antonin@sv025.be', array $sectionTotems = [], array $badges = []): MemberProfile
    {
        return new MemberProfile(
            memberYearId: $id,
            memberId: $id,
            deskId: 'D' . $id,
            firstName: $first,
            lastName: $last,
            totem: $totem,
            quali: null,
            gender: null,
            birthDate: null,
            phone: null,
            mobile: $mobile,
            email: $email,
            patrol: null,
            formationLevel: null,
            federationMailConsent: false,
            unitMailConsent: false,
            addresses: [],
            functions: [],
            scoutYearLabel: '2025-2026',
            badges: array_map(
                static fn(int $i, string $name): Badge => new Badge($i + 1, $name, false, true),
                array_keys($badges),
                $badges
            ),
            sectionTotems: $sectionTotems
        );
    }

    private function addSection(int $id, string $name, string $deskCode, int $sortOrder, ?string $email, ?MemberProfile $lead, array $staff = []): void
    {
        $this->sections[] = [
            'id' => $id,
            'desk_code' => $deskCode,
            'name' => $name,
            'email' => $email,
            'age_branch_id' => 1,
            'branch_name' => 'Louveteaux',
            'branch_sort_order' => $sortOrder,
            'is_visible' => true,
            'is_active' => true,
            'color' => null,
        ];
        $this->staffBySection[$id] = ['lead' => $lead, 'staff' => $staff];
    }

    private function service(?string $cacheDir = null): TrombinoscopePdfService
    {
        $sections = $this->sections;
        $staff = $this->staffBySection;

        $sectionService = new class($sections) extends SectionService {
            public function __construct(private array $sections)
            {
            }

            public function getAllWithBranches(bool $includeHidden = false): array
            {
                return $this->sections;
            }
        };

        $trombinoscopeService = new class($staff) extends TrombinoscopeService {
            public function __construct(private array $staff)
            {
            }

            public function getSectionStaff(int $sectionId, int $scoutYearId): array
            {
                return $this->staff[$sectionId] ?? ['lead' => null, 'staff' => []];
            }

            public function getSectionStaffForSections(array $sectionIds, int $scoutYearId): array
            {
                $result = [];
                foreach ($sectionIds as $id) {
                    $result[$id] = $this->getSectionStaff($id, $scoutYearId);
                }

                return $result;
            }
        };

        $embedder = new class extends StaffPhotoEmbedder {
            public function __construct()
            {
            }

            public function prime(array $memberIds, int $scoutYearId): void
            {
            }


            public function fileIdFor(int $memberId, int $scoutYearId): ?int

            {

                return null;

            }

            public function dataUriFor(int $memberId, int $scoutYearId): ?string
            {
                return null;
            }
        };

        return new TrombinoscopePdfService($trombinoscopeService, $sectionService, $embedder, new TrombinoscopeHtmlBuilder(), $cacheDir);
    }

    private function generate(bool $showContacts = true): string
    {
        return $this->service()->generate(1, '2025-2026', 'Unité SV025', 'www.sv025.be', $showContacts);
    }

    /**
     * Everything the PDF's text layer holds, as one string — the site's
     * own extractor (Core\File\PdfTextExtractor, pure PHP), so this test
     * needs no external binary. What it reads is exactly what a reader can
     * select, copy or extract out of the delivered file, which is the
     * point when asserting that a hidden contact detail is really absent.
     */
    private function textOf(string $pdf): string
    {
        $text = (new PdfTextExtractor())->extractText($pdf);
        $this->assertNotNull($text, 'The generated PDF carries no readable text layer.');

        return $text;
    }

    private function pageCount(string $pdf): int
    {
        return substr_count($pdf, '/Type /Page') - substr_count($pdf, '/Type /Pages');
    }

    protected function setUp(): void
    {
        $this->sections = [];
        $this->staffBySection = [];
    }

    public function testItProducesOnePageForTheDirectoryPlusOnePerSection(): void
    {
        $this->addSection(1, 'Louveteaux 1', 'LOU01', 20, 'louveteaux1@sv025.be', $this->profile(10, 'Antonin', 'Grandjean', 'Chacal'));
        $this->addSection(2, 'Baladins 1', 'BAL01', 10, 'baladins1@sv025.be', $this->profile(11, 'Lucie', 'Crijns', 'Alouette'));
        $this->addSection(3, "Staff d'U", 'STAFFDU', 90, 'unite@sv025.be', $this->profile(12, 'Xavier', 'Dubois', 'Bouquetin'));

        $pdf = $this->generate();

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(4, $this->pageCount($pdf));
    }

    public function testTheDirectoryHoldsOnOneSheetWhateverTheSectionCount(): void
    {
        // Fourteen sections is well past any real unit, and the third
        // density step still fits it on the single sheet a parent puts on
        // their fridge — page two is already the first section's page.
        for ($i = 1; $i <= 14; $i++) {
            $this->addSection($i, 'Section ' . $i, 'S' . $i, $i, 'section' . $i . '@sv025.be', $this->profile(100 + $i, 'Prénom' . $i, 'Nom' . $i, 'Totem' . $i));
        }

        $this->assertSame(15, $this->pageCount($this->generate()));
    }

    public function testTheStaffDUniteIsASectionLikeAnyOther(): void
    {
        // It has its page and it sits on the directory, and with nobody
        // designated it carries the same mention as anybody else.
        $this->addSection(1, "Staff d'U", 'STAFFDU', 90, 'unite@sv025.be', null);

        $text = $this->textOf($this->generate());

        $this->assertStringContainsString("STAFF D'U", $text);
        $this->assertStringContainsString('Responsable non désigné', $text);
    }

    public function testContactsReachTheDocumentWhenTheSettingIsOn(): void
    {
        $this->addSection(1, 'Louveteaux 1', 'LOU01', 20, 'louveteaux1@sv025.be', $this->profile(10, 'Antonin', 'Grandjean', 'Chacal'));

        $text = $this->textOf($this->generate());

        $this->assertStringContainsString('0496 88 41 20', $text);
        $this->assertStringContainsString('antonin@sv025.be', $text);
        $this->assertStringContainsString('louveteaux1@sv025.be', $text);
    }

    public function testWithTheSettingOffNoPersonalContactIsInTheDocumentAtAll(): void
    {
        // Not hidden behind a layer: absent from the text a reader can
        // select, copy or extract out of the file.
        $this->addSection(1, 'Louveteaux 1', 'LOU01', 20, 'louveteaux1@sv025.be', $this->profile(10, 'Antonin', 'Grandjean', 'Chacal'));

        $text = $this->textOf($this->generate(false));

        $this->assertStringNotContainsString('0496 88 41 20', $text);
        $this->assertStringNotContainsString('antonin@sv025.be', $text);
        // The section's own address is organizational and survives.
        $this->assertStringContainsString('louveteaux1@sv025.be', $text);
    }

    /**
     * Issue #722: the card's title carries the section totem of THIS
     * section — « Chacal (Akela) », « Antonin (Akela) » — and the civil
     * name always follows, whichever of the four cases it is.
     */
    public function testTheCardTitleCarriesTheSectionTotemAndTheCivilNameAlwaysFollows(): void
    {
        $this->addSection(1, 'Louveteaux 1', 'LOU01', 20, null, $this->profile(10, 'Antonin', 'Grandjean', 'Chacal', sectionTotems: [1 => 'Akela']), [
            $this->profile(11, 'Lucie', 'Crijns', null, sectionTotems: [1 => 'Hathi']),
            $this->profile(12, 'Xavier', 'Dubois', 'Bouquetin', sectionTotems: [2 => 'Raksha']),
            $this->profile(13, 'Élie', 'Wathelet', null),
        ]);

        $text = $this->textOf($this->generate());

        $this->assertStringContainsString('Chacal (Akela)', $text);
        $this->assertStringContainsString('Lucie (Hathi)', $text);
        $this->assertStringNotContainsString('Raksha', $text, "another section's totem stays off this section's card");
        foreach (['Antonin Grandjean', 'Lucie Crijns', 'Xavier Dubois', 'Élie Wathelet'] as $civilName) {
            $this->assertStringContainsString($civilName, $text);
        }
    }

    /** A chief setting « Akela » is a new document, not the cached one. */
    /** Issue #2169: Desk's casing never reaches the sheet. */
    public function testNamesAreNormalisedAsOnThePage(): void
    {
        $this->addSection(1, 'Louveteaux', 'LOU', 1, null, $this->profile(1, 'MARIE-CLAIRE', "D'HONDT", null));
        $text = $this->textOf($this->generate());

        $this->assertStringContainsString("Marie-Claire D'Hondt", $text);
        $this->assertStringNotContainsString('MARIE-CLAIRE', $text);
    }

    /** Issue #2169: the badges of the year, on the card and in the cache key. */
    public function testEachBadgeIsOnTheCardAndAChangeIsNotServedFromTheCache(): void
    {
        $cacheDir = sys_get_temp_dir() . '/trombi_badges_' . bin2hex(random_bytes(6));
        $lead = $this->profile(1, 'Antonin', 'Dupont', 'Akela', badges: ['Trésorier', 'Infirmier']);
        $other = $this->profile(2, 'Zoé', 'Martin', 'Bagheera', badges: ['Référent Baladins']);
        $this->addSection(1, 'Louveteaux', 'LOU', 1, null, $lead, [$other]);

        $text = mb_strtoupper($this->textOf($this->service($cacheDir)->generate(1, '2025-2026', 'Unité', 'https://x.example', true)));
        foreach (['RESPONSABLE', 'TRÉSORIER', 'INFIRMIER', 'RÉFÉRENT BALADINS'] as $label) {
            $this->assertStringContainsString($label, $text);
        }

        $this->sections = [];
        $this->staffBySection = [];
        $this->addSection(1, 'Louveteaux', 'LOU', 1, null, $lead, [$this->profile(2, 'Zoé', 'Martin', 'Bagheera', badges: ['Matériel'])]);
        $text = mb_strtoupper($this->textOf($this->service($cacheDir)->generate(1, '2025-2026', 'Unité', 'https://x.example', true)));

        $this->assertStringContainsString('MATÉRIEL', $text);
        $this->assertStringNotContainsString('RÉFÉRENT BALADINS', $text);

        array_map('unlink', glob($cacheDir . '/trombinoscope/*.pdf') ?: []);
        rmdir($cacheDir . '/trombinoscope');
        rmdir($cacheDir);
    }

    public function testASectionTotemChangeIsNotServedFromTheCache(): void
    {
        $cacheDir = sys_get_temp_dir() . '/scoutmagic-trombi-pdf-' . bin2hex(random_bytes(4));
        try {
            $this->addSection(1, 'Louveteaux 1', 'LOU01', 20, null, $this->profile(10, 'Antonin', 'Grandjean', 'Chacal'));
            $this->service($cacheDir)->generate(1, '2025-2026', 'Unité SV025', 'www.sv025.be', true);

            $this->staffBySection = [];
            $this->sections = [];
            $this->addSection(1, 'Louveteaux 1', 'LOU01', 20, null, $this->profile(10, 'Antonin', 'Grandjean', 'Chacal', sectionTotems: [1 => 'Akela']));
            $pdf = $this->service($cacheDir)->generate(1, '2025-2026', 'Unité SV025', 'www.sv025.be', true);

            $this->assertStringContainsString('Chacal (Akela)', $this->textOf($pdf));
        } finally {
            foreach (glob($cacheDir . '/trombinoscope/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($cacheDir . '/trombinoscope');
            @rmdir($cacheDir);
        }
    }

    public function testASectionWithNoNameFallsBackToItsDeskCode(): void
    {
        $this->addSection(1, '', 'LOU01', 20, null, null);
        $this->sections[0]['name'] = null;

        $this->assertStringContainsString('LOU01', $this->textOf($this->generate()));
    }

    public function testTheFileNameCarriesTheScoutYearAndNothingElse(): void
    {
        // Nothing a mail client would show before the file is opened: no
        // unit name, no member name.
        $this->assertSame('trombinoscope-2025-2026.pdf', $this->service()->fileName('2025-2026'));
        $this->assertSame('trombinoscope-annuaire.pdf', $this->service()->fileName('///'));
    }

    public function testAUnitWithNoSectionStillProducesAReadableDocument(): void
    {
        $pdf = $this->generate();

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, $this->pageCount($pdf));
    }

    /**
     * With a cache directory, the document is rendered once and served
     * from disk while its inputs hold; any input change is a different
     * file name, so a stale copy cannot exist.
     */
    public function testTheDocumentIsRenderedOnceAndServedFromTheCacheUntilAnInputChanges(): void
    {
        $cacheDir = sys_get_temp_dir() . '/scoutmagic-trombi-pdf-' . bin2hex(random_bytes(4));
        $staff = ['1' => ['lead' => $this->profile(10, 'Akela', 'Akela', 'Akela'), 'staff' => []]];
        $sections = [['id' => 1, 'desk_code' => 'LOU', 'name' => 'Louveteaux', 'branch_name' => 'Louveteaux', 'color' => '#00aa00', 'email' => null, 'sort_order' => 20]];
        $sectionService = new class($sections) extends SectionService {
            public function __construct(private array $sections)
            {
            }

            public function getAllWithBranches(bool $includeHidden = false): array
            {
                return $this->sections;
            }
        };
        $trombinoscopeService = new class($staff) extends TrombinoscopeService {
            public function __construct(private array $staff)
            {
            }

            public function getSectionStaffForSections(array $sectionIds, int $scoutYearId): array
            {
                $result = [];
                foreach ($sectionIds as $id) {
                    $result[$id] = $this->staff[$id] ?? ['lead' => null, 'staff' => []];
                }

                return $result;
            }
        };
        $embedder = new class extends StaffPhotoEmbedder {
            public int $renders = 0;

            public function __construct()
            {
            }

            public function prime(array $memberIds, int $scoutYearId): void
            {
            }

            public function fileIdFor(int $memberId, int $scoutYearId): ?int
            {
                return 42;
            }

            public function dataUriFor(int $memberId, int $scoutYearId): ?string
            {
                $this->renders++;

                return null;
            }
        };
        $service = new TrombinoscopePdfService($trombinoscopeService, $sectionService, $embedder, new TrombinoscopeHtmlBuilder(), $cacheDir);

        try {
            $first = $service->generate(1, '2025-2026', 'Unité', 'www.example.invalid', true);
            $this->assertSame(1, $embedder->renders);
            $this->assertCount(1, glob($cacheDir . '/trombinoscope/1-*.pdf') ?: []);

            $second = $service->generate(1, '2025-2026', 'Unité', 'www.example.invalid', true);
            $this->assertSame($first, $second);
            $this->assertSame(1, $embedder->renders, 'served from disk, no portrait re-encoded');

            $service->generate(1, '2025-2026', 'Unité', 'www.example.invalid', false);
            $this->assertSame(2, $embedder->renders, 'a different setting is a different document');
            $this->assertCount(1, glob($cacheDir . '/trombinoscope/1-*.pdf') ?: [], 'the superseded copy is removed');

            // #227. This directory holds names, portraits and — with the
            // setting on — the cadres' contact details: 0700, like the
            // section roster's, never 0755 on shared hosting.
            $this->assertSame('0700', substr(sprintf('%o', fileperms($cacheDir . '/trombinoscope')), -4));

            // And nothing survives CACHE_TTL_DAYS. A past season's sheet
            // used to stay on disk for as long as the installation lived:
            // the year-scoped purge never looked at it, and no scheduled
            // task did either.
            $old = $cacheDir . '/trombinoscope/9-' . str_repeat('a', 8) . '.pdf';
            file_put_contents($old, '%PDF-old');
            touch($old, time() - (8 * 24 * 60 * 60));
            $service->generate(1, '2025-2026', 'Unité', 'www.example.invalid', true);
            $this->assertFileDoesNotExist($old, 'a stale document survived a write');

            // Expired on READ too, or a document whose inputs never change
            // is never swept and is served for ever.
            $current = (glob($cacheDir . '/trombinoscope/1-*.pdf') ?: [])[0];
            touch($current, time() - (8 * 24 * 60 * 60));
            $rendersBefore = $embedder->renders;
            $service->generate(1, '2025-2026', 'Unité', 'www.example.invalid', true);
            $this->assertGreaterThan($rendersBefore, $embedder->renders, 'a stale document was served');
        } finally {
            foreach (glob($cacheDir . '/trombinoscope/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($cacheDir . '/trombinoscope');
            @rmdir($cacheDir);
        }
    }
}
