<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

use Modules\Attestations\Value\PdfAnalysis;
use Modules\Attestations\Value\ReadAttestation;
use Smalot\PdfParser\Document;
use Core\File\PdfTextExtractor;
use Smalot\PdfParser\Parser;

/**
 * Reads the federation's PDF and works out where one certificate ends and
 * the next begins, then who each one belongs to.
 *
 * Taken from the previous site, where it ran in production for several
 * years. It touches no database: it is given a file path and a name
 * directory and hands back a structure, which is what makes it testable
 * against a committed fixture.
 *
 * **Where a certificate starts is DETECTED, never asked for.** The reader
 * takes the first text field of page 1 — the marker — and every page that
 * opens with the same field starts a certificate; the pages after it, up to
 * the next marker, belong to it. No setting to get wrong, no assumption about
 * the federation's template, and certificates of different lengths in one
 * file (an annex for some members only, issue #1931) are cut where they
 * really begin rather than every N pages. The size the screen shows is the
 * most frequent one; a certificate that differs from it is flagged there.
 *
 * **It never gives one family another's certificate, and never decides
 * between two names.** Every text field of a certificate's pages is looked up
 * in the directory, not just the first match: when the pages name two
 * different members (a split that swallowed a neighbour's page, a payer who
 * is also a member), the certificate is read as a conflict — every candidate
 * kept, nobody pre-ticked, a human decides after opening the PDF. A split one
 * page out of step would otherwise send the next family's certificate, and
 * nothing downstream would ever catch it: each certificate sits on a
 * member's page under a title that says nothing about whose name is printed
 * inside.
 *
 * **Matching runs over every text field of the certificate's pages**, not
 * just the first: the name sits wherever the template put it, and the only
 * thing this document carries is the name — no Desk identifier, no date of
 * birth.
 */
class AttestationPdfReader
{
    /**
     * How many of a page's text fields are considered when looking for a
     * name (the fields past it can only add a conflict, never make a match). A certificate's identity block is at the top; reading the whole
     * page would eventually meet a street name or a section name that
     * happens to fold onto somebody's name, and a wrong match here is a
     * wrong family. The first match wins, so a low ceiling also keeps the
     * cost linear in the page count rather than in the text volume.
     */
    private const MAX_FIELDS_PER_PAGE = 40;

    public function __construct(private ?Parser $parser = null)
    {
    }

    /**
     * @throws AttestationsException when the file cannot be read as a PDF
     */
    public function analyze(string $pdfPath, MemberNameDirectory $directory): PdfAnalysis
    {
        $pages = $this->readPages($pdfPath);
        $pageCount = count($pages);

        if ($pageCount === 0) {
            throw new AttestationsException(
                'Ce fichier ne contient aucune page lisible. Vérifiez qu\'il s\'agit bien du PDF reçu de la fédération.'
            );
        }

        $ranges = $this->documentRanges($pages);

        $attestations = [];
        foreach ($ranges as [$first, $last]) {
            $attestations[] = $this->readOne($pages, $first, $last, $directory);
        }

        return new PdfAnalysis($pageCount, self::mostFrequentSize($ranges), $attestations);
    }

    /**
     * Where each certificate starts: every page whose first text field is
     * page 1's. The pages in between belong to the certificate they follow.
     *
     * When page 1 has no text, or the marker never recurs, the whole file is
     * ONE certificate — exactly right for a single-member document, and the
     * one shape a reader should look at twice: a ninety-page file arriving as
     * a single line is visible at a glance on the verification screen, which
     * is where a human is meant to catch what a parser cannot decide.
     *
     * @param list<list<string>> $pages
     *
     * @return list<array{0: int, 1: int}> 1-based inclusive [first, last] page of each certificate
     */
    private function documentRanges(array $pages): array
    {
        $count = count($pages);
        $marker = $this->firstField($pages[0] ?? []);
        if ($marker === null) {
            return [[1, $count]];
        }

        $starts = [1];
        for ($index = 1; $index < $count; $index++) {
            if ($this->firstField($pages[$index]) === $marker) {
                $starts[] = $index + 1;
            }
        }

        $ranges = [];
        foreach ($starts as $position => $first) {
            $last = isset($starts[$position + 1]) ? $starts[$position + 1] - 1 : $count;
            $ranges[] = [$first, $last];
        }

        return $ranges;
    }

    /**
     * The size most certificates have; the smaller one when two sizes are
     * equally frequent, so the figure does not depend on the order of the file.
     *
     * @param list<array{0: int, 1: int}> $ranges
     */
    private static function mostFrequentSize(array $ranges): int
    {
        $frequency = [];
        foreach ($ranges as [$first, $last]) {
            $size = $last - $first + 1;
            $frequency[$size] = ($frequency[$size] ?? 0) + 1;
        }

        $best = 0;
        foreach ($frequency as $size => $times) {
            if ($best === 0 || $times > $frequency[$best] || ($times === $frequency[$best] && $size < $best)) {
                $best = $size;
            }
        }

        return $best;
    }

    /**
     * @param list<list<string>> $pages
     */
    private function readOne(
        array $pages,
        int $firstPage,
        int $lastPage,
        MemberNameDirectory $directory
    ): ReadAttestation
    {
        $fallback = null;
        // Every distinct set of members a field of this certificate resolves
        // to, keyed by the set: two fields naming the same members agree, two
        // fields naming different ones are the conflict this method exists to
        // surface.
        $found = [];
        // The same, for the fields past the ceiling: they never make a match
        // by themselves (a street name far down a page must not name a
        // family), but a member named there is still a member the
        // certificate names, so it counts against a single match.
        $beyondCeiling = [];

        for ($page = $firstPage; $page <= $lastPage; $page++) {
            foreach ($pages[$page - 1] as $position => $field) {
                $withinCeiling = $position < self::MAX_FIELDS_PER_PAGE;
                $text = self::clean($field);
                if ($text === '') {
                    continue;
                }

                foreach (self::candidates($text) as $candidate) {
                    $memberIds = $directory->lookup($candidate);
                    if ($memberIds !== []) {
                        $key = implode(',', $memberIds);
                        if ($withinCeiling) {
                            $found[$key] ??= [$candidate, $memberIds];
                        } else {
                            $beyondCeiling[$key] ??= [$candidate, $memberIds];
                        }
                        continue 2;
                    }
                }

                // What the screen shows when nothing matched: the first
                // plausible-looking line of the certificate, so the reader
                // sees WHAT was read rather than an empty cell they cannot
                // act on. Two words or more, no digits — the shape of a
                // name rather than of a reference or an amount.
                if ($withinCeiling && $fallback === null && self::looksLikeAName($text)) {
                    $fallback = $text;
                }
            }
        }

        if ($found === []) {
            return new ReadAttestation($firstPage, $lastPage, $fallback, []);
        }

        $found += $beyondCeiling;

        $names = array_column($found, 0);
        if (count($found) === 1) {
            return new ReadAttestation($firstPage, $lastPage, $names[0], array_values($found)[0][1]);
        }

        $union = array_values(array_unique(array_merge(...array_column($found, 1))));
        sort($union);

        return new ReadAttestation($firstPage, $lastPage, implode(' / ', $names), $union, true);
    }

    /**
     * One list of text fields per page, in reading order.
     *
     * @return list<list<string>>
     */
    private function readPages(string $pdfPath): array
    {
        $content = @file_get_contents($pdfPath);
        if ($content === false || $content === '') {
            throw new AttestationsException(
                'Ce fichier n\'a pas pu être lu. Déposez-le à nouveau.'
            );
        }

        try {
            // Decompression bounded like every reading of an uploaded PDF
            // (issue #1528): a stream that inflates without end refuses the
            // file instead of exhausting the request's memory.
            $document = ($this->parser ?? PdfTextExtractor::boundedParser())->parseContent($content);
        } catch (\Throwable $e) {
            throw new AttestationsException(
                'Ce fichier n\'a pas pu être ouvert comme un PDF. S\'il est protégé par un mot de passe, '
                . 'demandez à la fédération une version qui ne l\'est pas.',
                0,
                $e
            );
        }

        return $this->pageFields($document);
    }

    /**
     * @return list<list<string>>
     */
    private function pageFields(Document $document): array
    {
        $pages = [];

        foreach ($document->getPages() as $page) {
            try {
                $fields = $page->getTextArray();
            } catch (\Throwable) {
                // A page whose text layer cannot be read is a page with no
                // fields, never a reason to abandon the file: the page
                // COUNT is what the arithmetic runs on, and a certificate
                // whose name could not be read comes out unmatched, which
                // is a line a human resolves rather than a batch nobody
                // can deposit.
                $fields = [];
            }

            $clean = [];
            foreach ($fields as $field) {
                $text = self::clean((string) $field);
                if ($text !== '') {
                    $clean[] = $text;
                }
            }

            $pages[] = $clean;
        }

        return $pages;
    }

    /** @param list<string> $fields */
    private function firstField(array $fields): ?string
    {
        return $fields[0] ?? null;
    }

    /**
     * What a text field might be a name of: the field itself, and — when it
     * carries a label — what follows the label.
     *
     * Templates routinely print « Bénéficiaire : DUPONT Jean », and a whole
     * field match alone leaves that line unmatched for a member the site
     * knows perfectly well. Splitting on an explicit separator is NOT
     * substring matching: each candidate is still looked up whole against
     * the directory, so « Rue Camille Delacroix 12 » (no separator, and no
     * whole-field match) still resolves to nobody. Widening this to "does
     * any part of the line look like a name" is what would start matching
     * street names to members, which on a nominative document is the one
     * class of error that must stay impossible.
     *
     * @return list<string>
     */
    private static function candidates(string $text): array
    {
        $candidates = [$text];

        foreach ([':', '–', '—'] as $separator) {
            $position = mb_strrpos($text, $separator);
            if ($position === false) {
                continue;
            }

            $tail = self::clean(mb_substr($text, $position + mb_strlen($separator)));
            if ($tail !== '' && $tail !== $text) {
                $candidates[] = $tail;
            }
        }

        return $candidates;
    }

    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function looksLikeAName(string $text): bool
    {
        return preg_match('/\d/', $text) !== 1
            && mb_strlen($text) <= 80
            && str_contains($text, ' ');
    }
}
