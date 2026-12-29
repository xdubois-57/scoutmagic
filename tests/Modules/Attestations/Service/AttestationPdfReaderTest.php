<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Service;

use Modules\Attestations\Service\AttestationPdfReader;
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Service\MemberNameDirectory;
use Modules\Attestations\Value\LineCheck;
use Modules\Attestations\Value\MatchState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Attestations\AttestationsPdfBuilder;
use Tests\Modules\Attestations\AttestationsTestHelper;

/**
 * The golden test: the committed fixture
 * (`tests/fixtures/pdf/attestations_batch_sample.pdf`) read end to end,
 * replayed on every change to the reader.
 *
 * The fixture reproduces the SHAPE of a federation batch — a constant title
 * opening each first page, a different constant opening each second page,
 * the member's name in the identity block — with invented names. Its
 * generator's docblock says what it is and is not.
 */
class AttestationPdfReaderTest extends TestCase
{
    private AttestationPdfReader $reader;

    protected function setUp(): void
    {
        $this->reader = new AttestationPdfReader();
    }

    /**
     * The unit as the fixture assumes it: four of the five names are known,
     * one of them to two different people.
     */
    private function directory(): MemberNameDirectory
    {
        $directory = new MemberNameDirectory();
        $directory->add(1, 'Margaux', 'Vandenbrande');
        $directory->add(2, 'Sacha', 'Meunier');
        $directory->add(3, 'Timéo', 'Roskam');
        // Two members of one name. Ids deliberately not adjacent to the
        // others, so an assertion cannot pass by counting.
        $directory->add(11, 'Zoé', 'Herremans');
        $directory->add(12, 'Zoé', 'Herremans');
        // « Camille Delacroix » is deliberately absent.

        return $directory;
    }

    public function testTheCertificateSizeIsDetectedFromTheFileItself(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());

        $this->assertSame(10, $analysis->pageCount);
        // Nothing was configured: the reader met page 1's first text field
        // again on page 3, so a certificate is two pages.
        $this->assertSame(2, $analysis->pagesPerDocument);
        $this->assertCount(5, $analysis->attestations);
    }

    public function testEachCertificateCoversItsOwnPages(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());

        $ranges = array_map(
            static fn($a): string => $a->pageRangeLabel(),
            $analysis->attestations
        );

        $this->assertSame(['1–2', '3–4', '5–6', '7–8', '9–10'], $ranges);
    }

    public function testANamePrintedSurnameFirstIsMatched(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());
        $first = $analysis->attestations[0];

        $this->assertSame(MatchState::Matched, $first->state());
        $this->assertSame(1, $first->matchedMemberId());
        $this->assertSame('VANDENBRANDE Margaux', $first->readName);
    }

    /**
     * The same file prints the second person the other way round. A
     * certificate carries no clue which half is the surname, so the
     * directory indexes both orders and this has to match just as well.
     */
    public function testANamePrintedGivenNameFirstIsMatchedToo(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());
        $second = $analysis->attestations[1];

        $this->assertSame(MatchState::Matched, $second->state());
        $this->assertSame(2, $second->matchedMemberId());
    }

    /**
     * The fixture's PDF text layer is WinAnsi, so « Timéo » survives the
     * round trip; the directory folds the accent on both sides.
     */
    public function testAnAccentedNameIsMatched(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());
        $third = $analysis->attestations[2];

        $this->assertSame(MatchState::Matched, $third->state());
        $this->assertSame(3, $third->matchedMemberId());
    }

    /**
     * The behaviour this whole module is built around. Two members carry
     * the name on pages 7–8, so the line comes out ambiguous with BOTH
     * candidates — never the first one found, which is what the previous
     * site did and what sends a family the wrong document.
     */
    public function testAHomonymIsAmbiguousAndKeepsEveryCandidate(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());
        $fourth = $analysis->attestations[3];

        $this->assertSame(MatchState::Ambiguous, $fourth->state());
        $this->assertSame([11, 12], $fourth->memberIds);
        $this->assertNull($fourth->matchedMemberId());
    }

    public function testANameNobodyCarriesIsUnmatchedAndStillShowsWhatWasRead(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());
        $fifth = $analysis->attestations[4];

        $this->assertSame(MatchState::Unmatched, $fifth->state());
        $this->assertSame([], $fifth->memberIds);
        // The screen has to show WHAT was read, or the reader has an empty
        // cell and nothing to act on.
        $this->assertSame('Camille DELACROIX', $fifth->readName);
    }

    public function testTheAnalysisCountsWhatStillNeedsAHuman(): void
    {
        $analysis = $this->reader->analyze(AttestationsTestHelper::goldenFixturePath(), $this->directory());

        // The homonym and the unknown name.
        $this->assertSame(2, $analysis->pendingCount());
        $this->assertSame([1, 2, 3], $analysis->matchedMemberIds());
    }

    /**
     * Issue #1931, case A of the ticket: the first certificate has an annex,
     * the next two do not (2 + 1 + 1 = 4 pages). The old fixed slices of two
     * pages accepted it with the second certificate holding the third
     * member's page too.
     */
    public function testACertificateWithAnAnnexIsCutWhereEachOneBegins(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'suite'],
            ['ATTESTATION FISCALE', 'Sacha MEUNIER'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(4, $analysis->pageCount);
            $this->assertSame(
                ['1–2', '3', '4'],
                array_map(static fn($a): string => $a->pageRangeLabel(), $analysis->attestations)
            );
            $this->assertSame(
                [1, 2, 3],
                array_map(static fn($a): ?int => $a->matchedMemberId(), $analysis->attestations)
            );
            // The annex names nobody: that line waits on a person (issue #2036).
            $this->assertSame(1, $analysis->pendingCount());
            // The size the screen shows is the most frequent one.
            $this->assertSame(1, $analysis->pagesPerDocument);
        } finally {
            @unlink($path);
        }
    }

    /** Case B of the ticket: two certificates have a second annex page (2 + 3 + 2 + 3). */
    public function testCertificatesOfTwoAndThreePagesAreEachCutWhole(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'suite'],
            ['ATTESTATION FISCALE', 'Sacha MEUNIER'],
            ['ANNEXE', 'suite'],
            ['ANNEXE 2', 'fin'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
            ['ANNEXE', 'suite'],
            ['ATTESTATION FISCALE', 'Zoé HERREMANS'],
            ['ANNEXE', 'suite'],
            ['ANNEXE 2', 'fin'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(
                ['1–2', '3–5', '6–7', '8–10'],
                array_map(static fn($a): string => $a->pageRangeLabel(), $analysis->attestations)
            );
            $this->assertSame([1, 2, 3], $analysis->matchedMemberIds());
            // Two sizes equally frequent: the smaller one, whatever the order.
            $this->assertSame(2, $analysis->pagesPerDocument);
        } finally {
            @unlink($path);
        }
    }

    /** A file whose last certificate is one page shorter is no longer a refusal. */
    public function testATotalThatIsNotAMultipleIsNoLongerRefused(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'suite'],
            ['ATTESTATION FISCALE', 'Sacha MEUNIER'],
            ['ANNEXE', 'suite'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertCount(3, $analysis->attestations);
            $this->assertSame('5', $analysis->attestations[2]->pageRangeLabel());
        } finally {
            @unlink($path);
        }
    }

    /**
     * The cross-check, whatever the cut: a certificate whose pages name two
     * different members is never matched, never pre-ticked, and keeps both as
     * candidates — it is what a cut that swallowed a neighbour's page looks
     * like when the marker was missing from that page.
     */
    public function testACertificateNamingTwoMembersIsAConflictAndKeepsBothCandidates(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'Sacha MEUNIER'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());
            $first = $analysis->attestations[0];

            $this->assertSame(MatchState::Conflict, $first->state());
            $this->assertNull($first->matchedMemberId());
            $this->assertSame([1, 2], $first->memberIds);
            $this->assertTrue($first->mixedNames);
            $this->assertSame('VANDENBRANDE Margaux / Sacha MEUNIER', $first->readName);
            // The conflict needs a human; the clean neighbour is untouched.
            $this->assertSame(1, $analysis->pendingCount());
            $this->assertSame(3, $analysis->attestations[1]->matchedMemberId());
        } finally {
            @unlink($path);
        }
    }

    /**
     * The per-page ceiling on fields limits where a name can be MATCHED, not
     * where a second member can be noticed: a certificate that names Margaux
     * in its second field and Sacha in its forty-first is a conflict.
     */
    public function testASecondMemberPastTheFieldCeilingStillMakesAConflict(): void
    {
        $fields = ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'];
        for ($i = 0; $i < 38; $i++) {
            $fields[] = 'Ligne ' . $i;
        }
        $fields[] = 'Sacha MEUNIER';
        $this->assertSame('Sacha MEUNIER', $fields[40]);

        $path = AttestationsTestHelper::writeTemporaryPdf([$fields]);

        try {
            $line = $this->reader->analyze($path, $this->directory())->attestations[0];

            $this->assertSame(MatchState::Conflict, $line->state());
            $this->assertSame([1, 2], $line->memberIds);
        } finally {
            @unlink($path);
        }
    }

    /** …but a name that only appears past the ceiling never makes a match on its own. */
    public function testANameOnlyPastTheFieldCeilingMatchesNobody(): void
    {
        $fields = ['ATTESTATION FISCALE'];
        for ($i = 0; $i < 40; $i++) {
            $fields[] = 'Ligne ' . $i;
        }
        $fields[] = 'Sacha MEUNIER';

        $path = AttestationsTestHelper::writeTemporaryPdf([$fields]);

        try {
            $line = $this->reader->analyze($path, $this->directory())->attestations[0];

            $this->assertSame(MatchState::Unmatched, $line->state());
        } finally {
            @unlink($path);
        }
    }

    /** The same member named on several pages of one certificate is not a conflict. */
    public function testTheSameNameOnEveryPageOfACertificateIsNotAConflict(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'Margaux VANDENBRANDE'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(MatchState::Matched, $analysis->attestations[0]->state());
            $this->assertFalse($analysis->attestations[0]->mixedNames);
        } finally {
            @unlink($path);
        }
    }

    /** A homonym and a second member on one certificate: all three are candidates. */
    public function testAHomonymAndAnotherMemberOnOneCertificateAreAllCandidates(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'Zoé HERREMANS'],
            ['ANNEXE', 'Sacha MEUNIER'],
        ]);

        try {
            $line = $this->reader->analyze($path, $this->directory())->attestations[0];

            $this->assertSame(MatchState::Conflict, $line->state());
            $this->assertSame([2, 11, 12], $line->memberIds);
        } finally {
            @unlink($path);
        }
    }

    /**
     * One certificate per page is the same mechanism, not a special case:
     * page 1's first field recurs on page 2, so the size is 1.
     */
    public function testAOnePageCertificateIsDetectedJustTheSame(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION', 'VANDENBRANDE Margaux'],
            ['ATTESTATION', 'Sacha MEUNIER'],
            ['ATTESTATION', 'Timéo ROSKAM'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(1, $analysis->pagesPerDocument);
            $this->assertCount(3, $analysis->attestations);
            $this->assertSame('1', $analysis->attestations[0]->pageRangeLabel());
            $this->assertSame(0, $analysis->pendingCount());
        } finally {
            @unlink($path);
        }
    }

    /**
     * A file whose first field never recurs is ONE certificate — right for
     * a single-member document, and the shape a human is meant to catch on
     * the verification screen when it is not.
     */
    public function testAFirstFieldThatNeverRecursMakesTheWholeFileOneCertificate(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['Page un', 'VANDENBRANDE Margaux'],
            ['Page deux', 'suite'],
            ['Page trois', 'fin'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(3, $analysis->pagesPerDocument);
            $this->assertCount(1, $analysis->attestations);
            $this->assertSame('1–3', $analysis->attestations[0]->pageRangeLabel());
            $this->assertSame(1, $analysis->attestations[0]->matchedMemberId());
            $this->assertSame(LineCheck::SingleDocument, $analysis->attestations[0]->check);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Issue #2036, the other side: the shapes that were already right stay
     * ticked — every following page carries its member's name, whatever the
     * lengths, and titles or the federation's name are nobody's second name.
     */
    public function testCertificatesWhoseEveryPageNamesItsMemberAreNotHeldBack(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'Les Scouts', 'VANDENBRANDE Margaux'],
            ['ANNEXE DETAIL', 'Les Scouts', 'Margaux Vandenbrande', 'Cotisation annuelle : 39,00 EUR'],
            ['ATTESTATION FISCALE', 'Les Scouts', 'Sacha MEUNIER'],
            ['ATTESTATION FISCALE', 'Les Scouts', 'Timéo ROSKAM'],
            ['ANNEXE DETAIL', 'Les Scouts', 'Beneficiaire : Timéo ROSKAM'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());
        } finally {
            @unlink($path);
        }

        $this->assertSame(
            [null, null, null],
            array_map(static fn($a) => $a->check, $analysis->attestations)
        );
    }

    /**
     * The name is matched wherever the template put it, not only on the
     * first line — the identity block moves around between templates and
     * the name is all the document carries.
     */
    public function testTheNameIsFoundOnTheSecondPageWhenTheFirstDoesNotCarryIt(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'Les Scouts ASBL'],
            ['ANNEXE', 'Beneficiaire : Sacha MEUNIER'],
            ['ATTESTATION FISCALE', 'Les Scouts ASBL'],
            ['ANNEXE', 'VANDENBRANDE Margaux'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(2, $analysis->pagesPerDocument);
            $this->assertSame(2, $analysis->attestations[0]->matchedMemberId());
            $this->assertSame(1, $analysis->attestations[1]->matchedMemberId());
        } finally {
            @unlink($path);
        }
    }

    /**
     * A page whose text layer cannot be read — its content array names an
     * object the file does not hold — is a page with no fields: it still
     * counts, so the cut stays in step, and the certificate whose name it
     * carried comes out for a human to resolve.
     */
    public function testADamagedPageCountsAsAPageWithNoText(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'Les Scouts ASBL'],
            ['ANNEXE', 'VANDENBRANDE Margaux'],
            ['ATTESTATION FISCALE', 'Les Scouts ASBL'],
            null,
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());
        } finally {
            @unlink($path);
        }

        $this->assertSame(4, $analysis->pageCount);
        $this->assertSame(2, $analysis->pagesPerDocument);
        $this->assertSame(
            ['1–2', '3–4'],
            array_map(static fn($a): string => $a->pageRangeLabel(), $analysis->attestations)
        );
        $this->assertSame(1, $analysis->attestations[0]->matchedMemberId());
        $this->assertNull($analysis->attestations[1]->matchedMemberId());
        $this->assertSame(1, $analysis->pendingCount());
        $this->assertSame(LineCheck::UnreadablePage, $analysis->attestations[1]->check);
        // Page 4 of the deposited file, page 2 of the PDF cut for this line.
        $this->assertSame(2, $analysis->attestations[1]->checkPage);
    }

    /**
     * A labelled field resolves on what follows the label, because that is
     * how templates print an identity block. The line the screen shows is
     * the name, not the label — the reader stored what it matched.
     */
    public function testALabelledFieldResolvesOnWhatFollowsTheLabel(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION', 'Beneficiaire : VANDENBRANDE Margaux'],
            ['ATTESTATION', 'Beneficiaire : Sacha MEUNIER'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(1, $analysis->attestations[0]->matchedMemberId());
            $this->assertSame('VANDENBRANDE Margaux', $analysis->attestations[0]->readName);
            $this->assertSame(2, $analysis->attestations[1]->matchedMemberId());
        } finally {
            @unlink($path);
        }
    }

    /**
     * The other half of the rule above, and the one that matters: reading
     * the tail of a labelled field is not substring matching. A street
     * carrying a member's name still resolves to nobody, because every
     * candidate is looked up WHOLE.
     */
    public function testALineMerelyContainingANameMatchesNobody(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION', 'Rue Camille Delacroix 12', 'Adresse : Rue Margaux Vandenbrande 3'],
            ['ATTESTATION', 'Rue Camille Delacroix 12', 'Adresse : Rue Margaux Vandenbrande 3'],
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());

            $this->assertSame(MatchState::Unmatched, $analysis->attestations[0]->state());
            $this->assertSame(MatchState::Unmatched, $analysis->attestations[1]->state());
        } finally {
            @unlink($path);
        }
    }

    /**
     * A refusal a chef d'unité can act on: French, a whole sentence, and
     * naming nothing internal (AGENTS.md § Exception messages that reach a
     * visitor). The library's own English message rides on $previous, for
     * the journal.
     */
    public function testAFileThatIsNotAPdfIsRefusedWithASentenceAChiefCanAct(): void
    {
        $path = sys_get_temp_dir() . '/attestations_not_a_pdf_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($path, "Ceci n'est pas un PDF.");

        try {
            $this->reader->analyze($path, $this->directory());
            $this->fail('A file that is not a PDF must be refused.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('PDF', $e->getMessage());
            $this->assertStringNotContainsString('\\', $e->getMessage());
            $this->assertStringNotContainsString('Smalot', $e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    /**
     * Issue #1528: the reader builds its parser with decompression
     * bounded, like every reading of an uploaded PDF. A stream that would
     * inflate to some 300 MB stops at the bound — the request answers
     * instead of dying of `memory_limit`.
     */
    public function testAStreamThatInflatesWithoutEndDoesNotExhaustMemory(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'attestations_bomb_');
        file_put_contents($path, \Tests\Core\File\PdfTextExtractorTest::bomb());
        // The peak of this analysis alone, not of an earlier test.
        memory_reset_peak_usage();
        $before = memory_get_usage();

        try {
            $this->reader->analyze($path, $this->directory());
        } catch (AttestationsException) {
            // Refusing the file is a fine answer too: what matters is that
            // there is one.
        } finally {
            @unlink($path);
        }

        $this->assertLessThan(160 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testAMissingFileIsRefused(): void
    {
        $this->expectException(AttestationsException::class);
        $this->reader->analyze(sys_get_temp_dir() . '/attestations_no_such_file.pdf', $this->directory());
    }

    // ── pages every certificate carries (issue #2126) ─────────────────

    private const LONG_NAME_SENTENCE = 'Montant pour Anne Marie Van Den Berg De Smet : 39,00';

    private const COMMON = ['Cadre I', 'Organisme de garde', 'Les Scouts ASBL', 'Rue de Dublin 21, 1050 Ixelles'];

    /** @return list<string> */
    private static function endlessText(): array
    {
        return array_fill(0, 1_000, str_repeat('mot ', 15));
    }

    /**
     * The federation's shape: a letter naming the member, a page about the
     * organisation, the member's own figures.
     *
     * @param list<string> $common
     *
     * @return list<list<string>>
     */
    private static function threePages(string $name, array $common = self::COMMON): array
    {
        return [
            ['Chers parents,', $name],
            $common,
            ['Cadre II', 'Reference : ' . strlen($name), $name],
        ];
    }

    /**
     * The same pages with the one about the organisation at the end, where
     * the member's name on both sides of it says nothing about it (#2157).
     *
     * @param list<string> $common
     *
     * @return list<list<string>>
     */
    private static function commonPageLast(string $name, array $common = self::COMMON): array
    {
        [$letter, , $figures] = self::threePages($name);

        return [$letter, $figures, $common];
    }

    /**
     * @param list<list<string>|null> $pages
     *
     * @return list<array{0: LineCheck|null, 1: int|null}>
     */
    private function checksOf(array $pages, ?MemberNameDirectory $directory = null): array
    {
        $path = AttestationsTestHelper::writeTemporaryPdf($pages);

        try {
            return array_map(
                static fn($read): array => [$read->check, $read->checkPage],
                $this->reader->analyze($path, $directory ?? $this->directory())->attestations
            );
        } finally {
            @unlink($path);
        }
    }

    public function testAPageEveryCertificateCarriesHoldsNobodyBack(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ...self::threePages('VANDENBRANDE Margaux'),
            ...self::threePages('Sacha MEUNIER'),
            ...self::threePages('Timéo ROSKAM'),
        ]);

        try {
            $analysis = $this->reader->analyze($path, $this->directory());
        } finally {
            @unlink($path);
        }

        $this->assertSame(0, $analysis->pendingCount());
        $this->assertSame([1, 2, 3], $analysis->matchedMemberIds());
        $this->assertSame(3, $analysis->commonPages);
        $this->assertSame(
            ['1–3', '4–6', '7–9'],
            array_map(static fn($read): string => $read->pageRangeLabel(), $analysis->attestations)
        );
    }

    /** Certificates of several lengths, the page at another place in each (issue #1931). */
    public function testTheCommonPageIsKnownWhereverItSits(): void
    {
        $this->assertSame(
            [[null, null], [null, null], [null, null]],
            $this->checksOf([
                ['Chers parents,', 'VANDENBRANDE Margaux'],
                self::COMMON,
                ['Chers parents,', 'Sacha MEUNIER'],
                ['Cadre II', 'Sacha MEUNIER'],
                self::COMMON,
                ...self::threePages('Timéo ROSKAM'),
            ])
        );
    }

    /** @return array<string, array{0: list<list<string>|null>, 1: list<array{0: LineCheck|null, 1: int|null}>}> */
    public static function pagesStillToCheck(): array
    {
        $unnamed = [LineCheck::UnnamedPage, 3];
        $kept = [null, null];

        return [
            'one word apart in each' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', [...self::COMMON, 'Montant : 39,00']),
                    ...self::commonPageLast('Sacha MEUNIER', [...self::COMMON, 'Montant : 41,00']),
                    ...self::commonPageLast('Timéo ROSKAM', [...self::COMMON, 'Montant : 43,00']),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'two certificates only' => [
                [...self::commonPageLast('VANDENBRANDE Margaux'), ...self::commonPageLast('Sacha MEUNIER')],
                [$unnamed, $unnamed],
            ],
            'one of a kind among common ones' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ...self::commonPageLast('Timéo ROSKAM'),
                    ...self::commonPageLast('Alix PEETERS', ['Cadre I', 'Une annexe à part']),
                ],
                [$kept, $kept, $kept, $unnamed],
            ],
            'three times in one certificate' => [
                [
                    ['Chers parents,', 'VANDENBRANDE Margaux'],
                    self::COMMON,
                    self::COMMON,
                    self::COMMON,
                    ['Chers parents,', 'Sacha MEUNIER'],
                ],
                [[LineCheck::UnnamedPage, 2], $kept],
            ],
            'the same certificate three times' => [
                [
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'certificates nobody could be matched to' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ...self::commonPageLast('MARTIN Alice'),
                    ...self::commonPageLast('Zoé HERREMANS'),
                ],
                [$unnamed, $unnamed, [LineCheck::UnnamedPage, 1], $unnamed],
            ],
            'brothers and sisters, a page about their parents' => [
                [
                    ...self::commonPageLast('Alix PEETERS', ['Debiteur', 'Annexe commune']),
                    ...self::commonPageLast('Billie PEETERS', ['Debiteur', 'Annexe commune']),
                    ...self::commonPageLast('Charlie PEETERS', ['Debiteur', 'Annexe commune']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Debiteur', 'Autre annexe']),
                ],
                [$unnamed, $unnamed, $unnamed, $unnamed],
            ],
            'families sharing no more than « de »' => [
                [
                    ...self::commonPageLast('Lou DE SMET'),
                    ...self::commonPageLast('Noa DE WOLF'),
                    ...self::commonPageLast('Sam DE BACKER'),
                ],
                [$kept, $kept, $kept],
            ],
            'a page naming a member inside a sentence' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', 'Que Zoé Herremans campe.']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', 'Que Zoé Herremans campe.']),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', 'Que Zoé Herremans campe.']),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'a page naming a member of seven words' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', self::LONG_NAME_SENTENCE]),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', self::LONG_NAME_SENTENCE]),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', self::LONG_NAME_SENTENCE]),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'one member under two names' => [
                [
                    ...self::commonPageLast('Alicia DUPONT'),
                    ...self::commonPageLast('Alicette DURANT'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            // The first one shares a word with each of the next two; the last
            // three are strangers all the same.
            'three strangers behind a common name' => [
                [
                    ...self::commonPageLast('Sacha PEETERS'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ...self::commonPageLast('Alix PEETERS'),
                    ...self::commonPageLast('Timéo ROSKAM'),
                ],
                [$kept, $kept, $kept, $kept],
            ],
            'a page carrying a national number' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', 'N° 85.07.30-033.28']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', 'N° 85.07.30-033.28']),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', 'N° 85.07.30-033.28']),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'a national number with spaces round its dash' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', 'N° 85.07.30 - 033.28']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', 'N° 85.07.30 - 033.28']),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', 'N° 85.07.30 - 033.28']),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'a national number with a long dash' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', 'N° 85.07.30 – 033.28']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', 'N° 85.07.30 – 033.28']),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', 'N° 85.07.30 – 033.28']),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'a national number after another number' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', 'Page 12 85.07.30-033.28']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', 'Page 12 85.07.30-033.28']),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', 'Page 12 85.07.30-033.28']),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'a page with more text than a page can hold' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', self::endlessText()),
                    ...self::commonPageLast('Sacha MEUNIER', self::endlessText()),
                    ...self::commonPageLast('Timéo ROSKAM', self::endlessText()),
                ],
                [$unnamed, $unnamed, $unnamed],
            ],
            'a telephone number of as many digits' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux', ['Annexe', 'GSM 32475123456']),
                    ...self::commonPageLast('Sacha MEUNIER', ['Annexe', 'GSM 32475123456']),
                    ...self::commonPageLast('Timéo ROSKAM', ['Annexe', 'GSM 32475123456']),
                ],
                [$kept, $kept, $kept],
            ],
            'pages without text, however alike' => [
                [
                    ['Chers parents,', 'VANDENBRANDE Margaux'], [],
                    ['Chers parents,', 'Sacha MEUNIER'], [],
                    ['Chers parents,', 'Timéo ROSKAM'], [],
                ],
                [[LineCheck::UnreadablePage, 2], [LineCheck::UnreadablePage, 2], [LineCheck::UnreadablePage, 2]],
            ],
            'another trouble after the common page' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ...self::commonPageLast('Timéo ROSKAM'),
                    ['Attestation', 'MARTIN Alice'],
                ],
                [$kept, $kept, [LineCheck::UnnamedPage, 4]],
            ],
            'another trouble before the common page' => [
                [
                    ...self::commonPageLast('VANDENBRANDE Margaux'),
                    ...self::commonPageLast('Sacha MEUNIER'),
                    ['Chers parents,', 'Timéo ROSKAM'],
                    ['Attestation', 'MARTIN Alice'],
                    self::COMMON,
                ],
                [$kept, $kept, [LineCheck::UnnamedPage, 2]],
            ],
        ];
    }

    /**
     * @param list<list<string>|null>                      $pages
     * @param list<array{0: LineCheck|null, 1: int|null}>  $expected
     */
    #[DataProvider('pagesStillToCheck')]
    public function testOnlyAPageThatIsReallyNobodysIsLetThrough(array $pages, array $expected): void
    {
        $directory = $this->directory();
        $people = [
            ['Alix', 'Peeters'], ['Billie', 'Peeters'], ['Charlie', 'Peeters'], ['Sacha', 'Peeters'],
            ['Anne Marie', 'Van Den Berg De Smet'], ['Lou', 'De Smet'], ['Noa', 'De Wolf'], ['Sam', 'De Backer'],
        ];
        foreach ($people as $index => [$first, $last]) {
            $directory->add(20 + $index, $first, $last);
        }

        // The same person, before and after a change of name.
        $directory->add(50, 'Alicia', 'Dupont');
        $directory->add(50, 'Alicette', 'Durant');

        $this->assertSame($expected, $this->checksOf($pages, $directory));
    }

    /** The same words over another drawing are another page: the text alone proves nothing. */
    public function testTheSameTextOverAnotherDrawingIsStillToCheck(): void
    {
        $objects = [1000 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        $pages = [];
        foreach (['VANDENBRANDE Margaux', 'Sacha MEUNIER', 'Tim\\351o ROSKAM'] as $index => $name) {
            $texts = [
                'BT /F1 11 Tf 60 800 Td (Chers parents,) Tj ET BT /F1 11 Tf 60 780 Td (' . $name . ') Tj ET',
                'BT /F1 11 Tf 60 800 Td (Cadre I) Tj ET 0 0 ' . (10 + $index) . ' 9 re f',
            ];
            foreach ($texts as $position => $text) {
                $number = 1001 + 2 * $index + $position;
                $objects[$number] = AttestationsPdfBuilder::stream($text);
                $pages[] = '/Resources << /Font << /F1 1000 0 R >> >> /Contents ' . $number . ' 0 R';
            }
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'attestations_drawing_');
        file_put_contents($path, AttestationsPdfBuilder::buildRaw($pages, $objects));
        try {
            $analysis = $this->reader->analyze($path, $this->directory());
        } finally {
            @unlink($path);
        }

        $this->assertSame([1, 2, 3], $analysis->matchedMemberIds());
        $this->assertSame(3, $analysis->pendingCount());
        $this->assertSame(0, $analysis->commonPages);
    }

    /** The batch of the ticket: 127 certificates, 381 pages, all ready. */
    public function testABatchOfTheUsualSizeIsReadyInReasonableTime(): void
    {
        $directory = new MemberNameDirectory();
        $pages = [];
        for ($i = 0; $i < 127; $i++) {
            $surname = 'Nom' . chr(97 + intdiv($i, 26)) . chr(97 + $i % 26);
            $first = 'Prenom' . chr(97 + $i % 26) . chr(97 + intdiv($i, 26));
            $directory->add($i + 1, $first, $surname);
            array_push($pages, ...self::threePages(
                $first . ' ' . $surname,
                array_map(static fn(int $line): string => 'Ligne commune numéro ' . $line, range(1, 60))
            ));
        }
        $path = AttestationsTestHelper::writeTemporaryPdf($pages);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $start = microtime(true);

        try {
            $analysis = $this->reader->analyze($path, $directory);
        } finally {
            @unlink($path);
        }

        $this->assertSame(381, $analysis->pageCount);
        $this->assertCount(127, $analysis->attestations);
        $this->assertSame(0, $analysis->pendingCount());
        $this->assertSame(127, $analysis->commonPages);
        // Wide bounds: what they catch is a comparison of every page with
        // every other, not a slow machine.
        $this->assertLessThan(30.0, microtime(true) - $start);
        $this->assertLessThan(96 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    // --- first and last pages naming the same member (issue #2157) --------

    /**
     * The certificate under test comes second, so that a page number counted
     * from the start of the file would show.
     *
     * @return array<string, array{0: list<list<string>|null>, 1: LineCheck|null, 2: int|null}>
     */
    public static function certificatesNamedAtBothEnds(): array
    {
        $first = ['ATTESTATION', 'Sacha MEUNIER'];
        $figures = ['Cadre II', 'Sacha MEUNIER', 'Montant : 41,00'];
        $annex = ['Cadre I', 'Une annexe propre à ce membre 41'];

        return [
            'three pages, the middle one unlike any other' => [[$first, $annex, $figures], null, null],
            'two pages' => [[$first, $figures], null, null],
            'five pages' => [[$first, $annex, ['Suite 1'], ['Suite 2'], $figures], null, null],
            'the other order, no capitals, no accents' => [[$first, $annex, ['Cadre II', 'meunier sacha']], null, null],
            'a label before the name' => [[$first, $annex, ['Cadre II', 'Enfant : MEUNIER Sacha']], null, null],
            'the name in two labelled fields' => [
                [$first, $annex, ['Cadre II', 'Nom : MEUNIER', 'Prénom : Sacha']], null, null,
            ],
            'labels in fields of their own' => [
                [$first, $annex, ['Cadre II', 'Nom', 'MEUNIER', 'Prénom', 'Sacha']], null, null,
            ],
            'longer labels' => [
                [$first, $annex, ['Cadre II', 'Nom de l\'enfant :', 'MEUNIER', 'Prénom de l\'enfant :', 'Sacha']],
                null, null,
            ],
            'both labels in one field' => [
                [$first, $annex, ['Cadre II', 'Nom : MEUNIER Prénom : Sacha']], null, null,
            ],
            'the name in a sentence' => [
                [$first, $annex, ['Cadre II', 'Montant payé pour Sacha Meunier en 2025.']], null, null,
            ],
            'the name far down the page' => [
                [$first, $annex, [...array_map(static fn(int $n): string => 'Ligne ' . $n, range(1, 60)), 'Sacha MEUNIER']],
                null, null,
            ],
            'nobody on the last page' => [[$first, $annex, ['Cadre II']], LineCheck::UnnamedPage, 2],
            'half the name on the last page' => [
                [$first, $annex, ['Cadre II', 'Nom : MEUNIER', 'Prénom : Zoé']], LineCheck::UnnamedPage, 2,
            ],
            'a page without text in the middle' => [[$first, null, $figures], LineCheck::UnreadablePage, 2],
            'a page without text at the end' => [[$first, $figures, null], LineCheck::UnreadablePage, 3],
            'an unknown person in the middle' => [
                [$first, ['Attestation', 'MARTIN Alice'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'an unknown person in a sentence in the middle' => [
                [$first, ['Reçu de Martin Dupont, pour le camp.'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'an unknown person behind a title' => [
                [$first, ['Le montant payé par M. Dupont.'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'an unknown person with a particle' => [
                [$first, ['Reçu de Lou van den Berg.'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'an unknown person in two labelled fields' => [
                [$first, ['Nom : MARTIN', 'Prénom : Alice'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'an unknown person behind the template\'s label' => [
                [$first, ['Nom', 'MARTIN'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a national number in the middle' => [
                [$first, ['Annexe', 'N° 85.07.30-033.28'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'an address and an amount in the middle' => [
                [$first, ['Séjour à Rue Haute, 12', 'Montant : 41,00', 'Le total vaut 41.'], $figures], null, null,
            ],
            'another member in a sentence in the middle' => [
                [$first, ['Nous certifions que Timéo Roskam campe.'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'another member in a sentence on the last page' => [
                [$first, $annex, ['Cadre II', 'Sacha MEUNIER', 'Avec Timéo Roskam.']], LineCheck::UnnamedPage, 2,
            ],
            'a second name on the last page' => [
                [$first, $annex, [...$figures, 'MARTIN Alice']], LineCheck::SeveralNames, 3,
            ],
            'a second name beside a sentence' => [
                [$first, ['Cadre II', 'Montant payé pour Sacha Meunier.', 'MARTIN Alice']], LineCheck::SeveralNames, 2,
            ],
            'a stranger and an amount in one field' => [
                [$first, ['MARTIN Alice 41,00'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a stranger and a birth date in one field' => [
                [$first, ['Alice Martin, 12/05/2015'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a stranger behind a street and its number' => [
                [$first, ['Rue Haute, 12, MARTIN Alice 41'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a stranger behind a street word, and a date' => [
                [$first, ['Place MARTIN Alice 12/05/2015'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a stranger behind an ordinary word' => [
                [$first, ['Place MARTIN Alice 41'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a stranger who paid on the spot' => [
                [$first, ['Montant payé sur place pour MARTIN Alice 41'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'a stranger in a sentence about a street' => [
                [$first, ['Reçu rue Haute pour MARTIN Alice 41'], $figures], LineCheck::UnnamedPage, 2,
            ],
            'streets with particles' => [
                [$first, ["Rue de l'Église Saint-Martin 12", 'avenue du Roi Albert, 3'], $figures], null, null,
            ],
            'a street named after somebody' => [
                [$first, ['Avenue Louise Delacroix 12, 1050 Ixelles'], $figures], null, null,
            ],
            'a word before the name, in one field' => [
                [$first, $annex, ['Cadre II', 'Bénéficiaire Sacha MEUNIER']], null, null,
            ],
            'a word before the name, nobody at the end' => [
                [$first, ['Cadre II', 'Bénéficiaire Sacha MEUNIER'], ['Cadre I']], LineCheck::UnnamedPage, 2,
            ],
            'two people in one field' => [
                [$first, $annex, ['Cadre II', 'Sacha MEUNIER Alice MARTIN']], LineCheck::SeveralNames, 3,
            ],
            // The letter is often addressed to a parent: it opens the
            // certificate and names the member, so it is this one's.
            'a parent on the first page' => [
                [['ATTESTATION', 'MARTIN Alice', 'Sacha MEUNIER'], $annex, $figures], null, null,
            ],
            'the member alone far down a page, nobody at the end' => [
                [
                    $first,
                    [...array_map(static fn(int $n): string => 'Ligne ' . $n, range(1, 60)), 'Sacha MEUNIER'],
                    ['Cadre II'],
                ],
                LineCheck::UnnamedPage, 2,
            ],
            'more text than a page can hold' => [[$first, self::endlessText(), $figures], LineCheck::UnnamedPage, 2],
        ];
    }

    /** @param list<list<string>|null> $pages */
    #[DataProvider('certificatesNamedAtBothEnds')]
    public function testPagesBetweenTheSameNameHoldNothingBack(array $pages, ?LineCheck $check, ?int $page): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            // The headings are the template's: on every certificate.
            ['ATTESTATION', 'VANDENBRANDE Margaux'],
            ['Cadre I', 'Une annexe propre à ce membre 39', 'Nom', 'Annexe'],
            ['Cadre II', 'VANDENBRANDE Margaux'],
            ...$pages,
            ['ATTESTATION', 'Timéo ROSKAM'],
            ['Nom', 'Annexe'],
        ]);

        try {
            $read = $this->reader->analyze($path, $this->directory())->attestations[1];
        } finally {
            @unlink($path);
        }

        $this->assertSame([2], $read->memberIds);
        $this->assertSame(count($pages), $read->pageCount());
        $this->assertSame([$check, $page], [$read->check, $read->checkPage]);
    }

    /** Two members of one name at both ends: known to be one of them, not which. */
    public function testANameTwoMembersShareAnswersForNoPage(): void
    {
        $this->assertSame(
            [[LineCheck::UnnamedPage, 2], [null, null]],
            $this->checksOf([
                ['ATTESTATION', 'Zoé HERREMANS'],
                ['Une annexe'],
                ['Zoé HERREMANS'],
                ['ATTESTATION', 'Sacha MEUNIER'],
            ])
        );
    }

    /** Two members named at the two ends stay a conflict, both kept. */
    public function testTwoMembersAtTheTwoEndsStayAConflict(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION', 'Sacha MEUNIER'],
            ['Une annexe'],
            ['Timéo ROSKAM'],
            ['ATTESTATION', 'VANDENBRANDE Margaux'],
        ]);

        try {
            $read = $this->reader->analyze($path, $this->directory())->attestations[0];
        } finally {
            @unlink($path);
        }

        $this->assertTrue($read->mixedNames);
        $this->assertSame([2, 3], $read->memberIds);
        $this->assertSame([LineCheck::UnnamedPage, 2], [$read->check, $read->checkPage]);
    }

    // --- the section a certificate names (issue #2156) --------------------

    /**
     * @param list<list<string>> $extra fields added to each page of the first certificate
     */
    #[DataProvider('sectionProvider')]
    public function testTheSectionIsReadFromTheCertificatesOwnPages(array $extra, ?string $code, bool $several): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION', 'VANDENBRANDE Margaux', ...$extra[0]],
            ['ANNEXE', 'VANDENBRANDE Margaux', ...$extra[1]],
            ['ATTESTATION', 'Sacha MEUNIER', 'Section SV025L2'],
            ['ANNEXE', 'Sacha MEUNIER'],
        ]);
        try {
            [$first, $second] = $this->reader->analyze($path, $this->directory())->attestations;
        } finally {
            @unlink($path);
        }

        $this->assertSame([$code, $several], [$first->section?->code, $first->section?->several]);
        $this->assertSame('SV025L2', $second->section?->code, 'the neighbour keeps its own');
        $this->assertSame([1, null], [$first->matchedMemberId(), $first->check], 'the section changes no check');
    }

    /** @return array<string, array{list<list<string>>, ?string, bool}> */
    public static function sectionProvider(): array
    {
        return [
            'none' => [[[], []], null, false],
            'on the first page only' => [[['Section : SV025B1'], []], 'SV025B1', false],
            'on the annex only' => [[[], ['SV025B1']], 'SV025B1', false],
            'repeated' => [[['SV025B1 et SV025B1'], ['(SV025B1)']], 'SV025B1', false],
            'glued to the next column' => [[['SV025B1COTISATION'], []], 'SV025B1', false],
            'without a number' => [[['SV025U'], []], 'SV025U', false],
            'two of them' => [[['SV025B1'], ['SV025L1']], null, true],
            'the unit alone names no section' => [[['Unité SV025', 'SV025 UNITE'], []], null, false],
            'references that only look alike' => [
                [['BE68539007547034', 'REF-XSV025B1', 'SV025UNITE', 'SV025B123', 'sv025b1'], []],
                null,
                false,
            ],
        ];
    }

    /** What every certificate prints belongs to none of them. */
    public function testACodeOnACommonPageIsNobodysSection(): void
    {
        $pages = [];
        foreach (['VANDENBRANDE Margaux', 'Sacha MEUNIER', 'Timéo ROSKAM'] as $name) {
            array_push($pages, ['Chers parents,', $name], ['Cadre I', 'Exemple : SV025B1'], ['Cadre II', $name]);
        }
        $path = AttestationsTestHelper::writeTemporaryPdf($pages);
        try {
            $analysis = $this->reader->analyze($path, $this->directory());
        } finally {
            @unlink($path);
        }

        $this->assertSame(3, $analysis->commonPages);
        foreach ($analysis->attestations as $attestation) {
            $this->assertNull($attestation->section?->code);
        }
    }
}
