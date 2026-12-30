<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

use Modules\Attestations\Value\LineCheck;
use Modules\Attestations\Value\PdfAnalysis;
use Modules\Attestations\Value\ReadAttestation;
use Modules\Attestations\Value\SectionMention;
use Smalot\PdfParser\Document;
use Core\File\PdfTextExtractor;
use Core\Service\TextNormalizerService;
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
 * **A cut it cannot vouch for is never ticked in advance** (issue #2036). A
 * page without a marker and without a known name is attached to the
 * certificate before it, so the line says so (Value\LineCheck): a page with
 * no readable text, a following page naming no member or carrying several
 * names, a first page naming no member on a certificate matched by a later
 * one, or a file of several pages in which nothing marks a second certificate
 * (a cover letter on page 1).
 *
 * **A page every certificate carries is nobody's** (issue #2126). A following
 * page naming no member holds its line back unless the very same page — all
 * that it draws, not its text alone — is in the certificates of several
 * unrelated members of this file ({@see commonPages()}).
 *
 * **A certificate its first and last pages both name is whole** (issue
 * #2157). Pages are cut in a row, so what lies between two pages of the same
 * member is theirs: a page there that names nobody holds nothing back. On
 * those two pages the name is looked for wherever the template put it
 * ({@see membersNamedOn()}), but only to confirm the member already matched.
 *
 * **Matching runs over every text field of the certificate's pages**, not
 * just the first: the name sits wherever the template put it, and the only
 * thing this document carries is the name — no Desk identifier, no date of
 * birth.
 */
class AttestationPdfReader
{
    /**
     * How many of a page's text fields can MAKE a match when looking for a
     * name. A certificate's identity block is at the top; reading the whole
     * page would eventually meet a street name or a section name that
     * happens to fold onto somebody's name, and a wrong match here is a
     * wrong family. The fields past this ceiling are still looked up, but
     * only to notice a second member (a conflict), never to name the first.
     */
    private const MAX_FIELDS_PER_PAGE = 40;

    /**
     * How many members sharing no name must carry a page before it is
     * nobody's. More than one: brothers and sisters can hold the same page
     * about their parents.
     */
    private const UNRELATED_MEMBERS = 3;

    /**
     * How many holders of a page are compared three by three: more than
     * enough to find three strangers, and a bound on the work when a whole
     * unit shares its names.
     */
    private const MAX_HOLDERS = 100;

    /**
     * How many bytes of text a page may hold and still be searched for a
     * name: many times what fits on one. A longer page is not cut short, for
     * a name could be in the part left out: it stays to check.
     */
    private const MAX_PAGE_TEXT = 50_000;

    /**
     * A section as Desk codes it: the unit (`SV025`), a letter for the
     * branch, and usually a number. A word glued behind the number is a
     * column the PDF did not separate. The unit's code alone names no section.
     */
    private const SECTION_CODE = '/(?<![\p{L}\d])[A-Z]{2}\d{3}[A-Z](?:\d{1,2}(?!\d)|(?![\p{L}\d]))/u';

    /** The words of a surname two families share without being related. */
    private const NAME_PARTICLES = ['de', 'du', 'des', 'van', 'von', 'der', 'den', 'le', 'la', 'd'];

    /** The word a form prints before each half of a name. */
    private const NAME_LABEL = '/(?<!\p{L})(?:pr[ée])?noms?(?!\p{L})/iu';

    /**
     * A title and a capital (« M. Dupont »), or two capitalised words in a
     * row, particles aside. Street addresses are taken out first.
     */
    private const NAME_IN_A_SENTENCE = '/(?<!\p{L})(?:'
        . '(?:Mr?|Mme|Mlle|Monsieur|Madame|Mademoiselle)\.?\s+\p{Lu}'
        . '|\p{Lu}[\p{L}\'’-]+(?:\s+(?:de|du|des|van|von|der|den|le|la))*\s+(?:d[\'’])?\p{Lu}[\p{L}\'’-]+)/u';

    /**
     * A street and its number (« Rue Haute, 12 »): a word that means nothing
     * but a street, then capitals and particles only. A number alone proves
     * nothing, « MARTIN Alice 41,00 » is a row of a table; nor does « place »,
     * as in « payé sur place ». Neither an amount nor a date is a house number.
     */
    private const STREET_ADDRESS = '/(?<!\p{L})(?:[Rr]ue|[Aa]venue|[Bb]oulevard|[Cc]haussée|[Dd]rève)'
        . '(?:\s+(?:de|du|des|la|le|les|[dl][\'’]\p{Lu}[\p{L}\'’-]*|\p{Lu}[\p{L}\'’-]*)){1,6}'
        . ',?\s*\d{1,4}(?![.,\/]?\d)/u';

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

        $boilerplate = self::fieldsOfSeveralCertificates($pages, $ranges);
        // Does this file print the member's name on the page that opens a
        // certificate? If so, an opening page without one is not this line's.
        $namesOnFirstPages = array_filter(
            $ranges,
            static fn(array $range): bool => self::namesAMember($pages[$range[0] - 1], $directory)
        ) !== [];

        $readings = array_map(
            fn(array $range): ReadAttestation => $this->readOne($pages, $range[0], $range[1], $directory),
            $ranges
        );
        $commonPages = self::commonPages($pdfPath, $pages, $readings, $directory);

        $attestations = [];
        foreach ($readings as $read) {
            [$first, $last] = [$read->firstPage, $read->lastPage];
            $read = $read->withSection(self::sectionOf($pages, $first, $last, $commonPages));
            $cleared = $commonPages + self::pagesBetweenTheSameName($pages, $read, $directory, $boilerplate);
            [$check, $checkPage] = count($ranges) === 1 && $pageCount > 1
                ? [LineCheck::SingleDocument, null]
                : $this->pageToCheck(
                    $pages,
                    $first,
                    $last,
                    $directory,
                    $boilerplate,
                    $namesOnFirstPages,
                    $cleared
                );
            $attestations[] = $check === null ? $read : $read->toCheck($check, $checkPage);
        }

        return new PdfAnalysis($pageCount, self::mostFrequentSize($ranges), $attestations, count($commonPages));
    }

    /**
     * The section a certificate's own pages name, once or on every page. A
     * page every certificate carries is nobody's, so what it names is not
     * this member's section.
     *
     * @param list<list<string>> $pages
     * @param array<int, true>   $commonPages
     */
    private static function sectionOf(array $pages, int $firstPage, int $lastPage, array $commonPages): SectionMention
    {
        $codes = [];
        for ($page = $firstPage; $page <= $lastPage; $page++) {
            if (isset($commonPages[$page])) {
                continue;
            }
            foreach ($pages[$page - 1] as $field) {
                preg_match_all(self::SECTION_CODE, mb_scrub($field, 'UTF-8'), $found);
                array_push($codes, ...$found[0]);
            }
        }

        return SectionMention::of($codes);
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
     * The first page of a certificate that a person has to look at, and why.
     * A following page never opens on the marker — that would have started
     * another certificate — so it must show by itself that it belongs here.
     * The first page can be somebody else's too, when the next certificate
     * lost its marker: it is held back when it names no member and either
     * prints a name the site does not know, or other certificates do name
     * their member there.
     * The page is numbered inside the certificate: the cut PDF is the only
     * one a person can open, the deposited file being gone.
     *
     * @param list<list<string>>  $pages
     * @param array<string, true> $boilerplate fields printed on several certificates
     * @param array<int, true>    $cleared     pages of the file that need not name the member
     *
     * @return array{0: LineCheck|null, 1: int|null}
     */
    private function pageToCheck(
        array $pages,
        int $firstPage,
        int $lastPage,
        MemberNameDirectory $directory,
        array $boilerplate,
        bool $namesOnFirstPages,
        array $cleared
    ): array {
        foreach (array_slice($pages, $firstPage - 1, $lastPage - $firstPage + 1) as $index => $fields) {
            $page = $index + 1;
            if ($fields === []) {
                return [LineCheck::UnreadablePage, $page];
            }
            if (isset($cleared[$firstPage + $index])) {
                continue;
            }
            if ($index === 0) {
                // A one-page certificate that names nobody is unmatched
                // already.
                if ($lastPage > $firstPage
                    && !self::namesAMember($fields, $directory)
                    && ($namesOnFirstPages || self::personNames($fields, $boilerplate) !== [])
                ) {
                    return [LineCheck::UnnamedPage, $page];
                }
                continue;
            }
            if (!self::namesAMember($fields, $directory)) {
                // A member named in a sentence beside somebody else's name:
                // « ne nomme aucun membre » would be false.
                $named = self::personNames(self::fieldsNamingNoMember($fields, $directory), $boilerplate) !== []
                    && (self::membersNamedOn($fields, $directory) ?? []) !== [];

                return [$named ? LineCheck::SeveralNames : LineCheck::UnnamedPage, $page];
            }
            if (count(self::personNames($fields, $boilerplate)) > 1) {
                return [LineCheck::SeveralNames, $page];
            }
        }

        return [null, null];
    }

    /**
     * The pages, 1-based in the file, that a certificate's own first and last
     * pages answer for: both name its member and nobody else, no page of it
     * names another member, and the page itself seems to name nobody else.
     *
     * Every page is looked at. One that cannot be searched, or a name several
     * members share, answers for nothing and the usual checks apply.
     *
     * @param list<list<string>>  $pages
     * @param array<string, true> $boilerplate fields printed on several certificates
     *
     * @return array<int, true>
     */
    private static function pagesBetweenTheSameName(
        array $pages,
        ReadAttestation $read,
        MemberNameDirectory $directory,
        array $boilerplate
    ): array {
        $member = $read->matchedMemberId();
        if ($member === null || $read->pageCount() === 1) {
            return [];
        }

        $cleared = [];
        for ($page = $read->firstPage; $page <= $read->lastPage; $page++) {
            $fields = $pages[$page - 1];
            $named = self::membersNamedOn($fields, $directory);
            $isAnEnd = $page === $read->firstPage || $page === $read->lastPage;
            if ($named === null
                || array_filter($named, static fn(array $ids): bool => $ids !== [$member]) !== []
                || ($isAnEnd && $named === [])
            ) {
                return [];
            }
            // A page with the name in a field of its own needs no clearing:
            // it goes through the usual checks.
            $namesSomebodyElse = $named === []
                ? self::mayNameAStranger($fields, $directory, $boilerplate)
                : self::personNames(self::fieldsNamingNoMember($fields, $directory), $boilerplate) !== [];
            if (!$namesSomebodyElse && !self::namesAMember($fields, $directory)) {
                $cleared[$page] = true;
            }
        }

        return $cleared;
    }

    /**
     * Whether a page that names no member may still be about somebody: a
     * national number, a title before a capital, two capitalised words in a
     * row in the middle of a sentence, or a « Nom » label with a value of its
     * own. Wide on purpose, for the site does not know every family: what it
     * cannot rule out stays to check. A line several certificates carry is
     * the template's, and a street followed by its number is no name.
     *
     * @param list<string>        $fields
     * @param array<string, true> $boilerplate fields printed on several certificates
     */
    private static function mayNameAStranger(array $fields, MemberNameDirectory $directory, array $boilerplate): bool
    {
        if (self::isAboutSomebody($fields, $directory)) {
            return true;
        }

        $isOwn = static fn(?string $field): bool => $field !== null && !isset($boilerplate[mb_strtolower($field)]);
        foreach ($fields as $index => $field) {
            $words = (string) preg_replace(self::STREET_ADDRESS, ' ; ', $field);
            $named = $isOwn($field) && preg_match(self::NAME_IN_A_SENTENCE, $words) === 1;
            $labelled = preg_match(self::NAME_LABEL, $field) === 1
                && ($isOwn($field) || $isOwn($fields[$index + 1] ?? null));
            if ($named || $labelled) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields that are not the name of a member, whole or with one word
     * before or after it (« Bénéficiaire Jean DUPONT »): a single word more is
     * a label, never a second person.
     *
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private static function fieldsNamingNoMember(array $fields, MemberNameDirectory $directory): array
    {
        $others = [];
        foreach ($fields as $field) {
            $readings = self::candidates($field);
            $value = $readings[count($readings) - 1];
            $readings[] = (string) preg_replace('/^\S+\s+/u', '', $value);
            $readings[] = (string) preg_replace('/\s+\S+$/u', '', $value);
            $people = array_map($directory->lookup(...), $readings);
            if (array_filter($people) === []) {
                $others[] = $field;
            }
        }

        return $others;
    }

    /**
     * Everybody a page names, wherever the template put the name: past the
     * first fields, inside a sentence, or in two fields (« Nom : DUPONT »
     * then « Prénom : Jean », the labels apart or not). Far wider than what
     * makes a match, so it never makes one.
     *
     * @param list<string> $fields
     *
     * @return list<list<int>>|null one list of candidates per name; null when
     *                              the page holds more text than is searched
     */
    private static function membersNamedOn(array $fields, MemberNameDirectory $directory): ?array
    {
        $text = implode(' ', $fields);
        if (strlen($text) > self::MAX_PAGE_TEXT) {
            return null;
        }

        $values = [];
        foreach ($fields as $field) {
            if (preg_match('/[:–—]$/u', $field) !== 1) {
                $candidates = self::candidates($field);
                $values[] = $candidates[count($candidates) - 1];
            }
        }

        $named = [];
        foreach ([
            $text,
            (string) preg_replace(self::NAME_LABEL, ' ', $text),
            (string) preg_replace(self::NAME_LABEL, ' ', implode(' ', $values)),
        ] as $reading) {
            array_push($named, ...$directory->namedIn($reading));
        }

        return array_values(array_unique($named, SORT_REGULAR));
    }

    /**
     * The following pages, 1-based in the file, that belong to no member in
     * particular: naming none, and drawn exactly alike in the certificates of
     * at least UNRELATED_MEMBERS members whose names have no word in common.
     *
     * The text is compared first, because it is already read: a page is only
     * fingerprinted when enough other certificates hold the same words. Every
     * page is looked at once, never against each other.
     *
     * Only a certificate matched to one member counts, and a member once:
     * the same certificate deposited twice proves nothing. The page is then
     * nobody's wherever it sits, in a certificate held back for another
     * reason too — that reason stands.
     *
     * @param list<list<string>>     $pages
     * @param list<ReadAttestation>  $readings
     *
     * @return array<int, true>
     */
    private static function commonPages(
        string $pdfPath,
        array $pages,
        array $readings,
        MemberNameDirectory $directory
    ): array {
        $byText = [];
        $holders = [];
        foreach ($readings as $read) {
            for ($page = $read->firstPage + 1; $page <= $read->lastPage; $page++) {
                $fields = $pages[$page - 1];
                if ($fields === []) {
                    continue;
                }
                $byText[hash('sha256', implode("\n", $fields))][] = $page;
                $member = $read->matchedMemberId();
                if ($member !== null) {
                    $holders[$page] = [$member, self::wordsOfAName((string) $read->readName)];
                }
            }
        }

        $candidates = array_filter(
            $byText,
            static fn(array $same): bool => self::areUnrelated($same, $holders)
                && !self::isAboutSomebody($pages[$same[0] - 1], $directory)
        );
        $fingerprints = $candidates === [] ? null : PdfPageFingerprints::open($pdfPath);
        if ($fingerprints === null) {
            return [];
        }

        $common = [];
        foreach ($candidates as $same) {
            $byDrawing = [];
            foreach ($same as $page) {
                $fingerprint = $fingerprints->of($page);
                if ($fingerprint !== null) {
                    $byDrawing[$fingerprint][] = $page;
                }
            }
            foreach ($byDrawing as $alike) {
                if (self::areUnrelated($alike, $holders)) {
                    $common += array_fill_keys($alike, true);
                }
            }
        }

        return $common;
    }

    /** @return array<string, true> the words that tell a family, particles left out */
    private static function wordsOfAName(string $name): array
    {
        $words = array_diff(explode(' ', TextNormalizerService::fold($name)), self::NAME_PARTICLES, ['']);

        return array_fill_keys($words, true);
    }

    /**
     * Whether UNRELATED_MEMBERS of the members holding these pages have no
     * name in common, two by two. The order of the certificates only matters
     * past MAX_HOLDERS members, where a trio can be missed: the page is then
     * still to check.
     *
     * A member counts once, under every name it was read with: the directory
     * also knows the names somebody had in earlier years.
     *
     * @param list<int>                                         $pages
     * @param array<int, array{0: int, 1: array<string, true>}> $holders page => member and words of its name
     */
    private static function areUnrelated(array $pages, array $holders): bool
    {
        $names = [];
        foreach ($pages as $page) {
            [$member, $words] = $holders[$page] ?? [0, []];
            if ($words !== []) {
                $names[$member] = ($names[$member] ?? []) + $words;
            }
        }

        return self::hasStrangers(array_slice(array_values($names), 0, self::MAX_HOLDERS), self::UNRELATED_MEMBERS);
    }

    /**
     * Whether $count of these names share no word with one another.
     *
     * @param list<array<string, true>> $names
     */
    private static function hasStrangers(array $names, int $count): bool
    {
        if ($count === 0) {
            return true;
        }
        foreach ($names as $index => $name) {
            $strangers = array_values(array_filter(
                array_slice($names, $index + 1),
                static fn(array $other): bool => array_intersect_key($name, $other) === []
            ));
            if (count($strangers) >= $count - 1 && self::hasStrangers($strangers, $count - 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a page is one person's however many times it is printed: it
     * names a member anywhere, inside a sentence included, or carries a
     * Belgian national number. The number is read with its check digits, so
     * that a telephone number is not taken for one, and however its groups
     * are set apart: spaces, any dash, a new line.
     *
     * @param list<string> $fields
     */
    private static function isAboutSomebody(array $fields, MemberNameDirectory $directory): bool
    {
        $text = implode("\n", $fields);
        if (strlen($text) > self::MAX_PAGE_TEXT || $directory->appearsIn(implode(' ', $fields))) {
            return true;
        }

        $gap = '[^\d\p{L}]{0,3}';
        $number = '\d{2}' . $gap . '\d{2}' . $gap . '\d{2}' . $gap . '\d{3}';
        // Looked for from every digit: one that starts too early hides none.
        $pattern = '/(?<![\d+])(?=(' . $number . ')' . $gap . '(\d{2})(?!\d))/u';
        preg_match_all($pattern, mb_scrub($text, 'UTF-8'), $found, PREG_SET_ORDER);
        foreach ($found as [, $number, $check]) {
            $number = (int) preg_replace('/\D/', '', $number);
            // The digits of somebody born since 2000 are read behind a 2.
            foreach ([$number, 2_000_000_000 + $number] as $value) {
                if (97 - $value % 97 === (int) $check) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<string> $fields */
    private static function namesAMember(array $fields, MemberNameDirectory $directory): bool
    {
        foreach (array_slice($fields, 0, self::MAX_FIELDS_PER_PAGE) as $field) {
            foreach (self::candidates($field) as $candidate) {
                if ($directory->lookup($candidate) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A word a printed name is made of: capitalised, or the particle of a surname. */
    private const NAME_WORD = '/^(?:(?:d[\'’])?\p{Lu}[\p{L}\'’-]*|de|du|des|van|von|der|den|le|la)$/u';

    /**
     * The distinct people a page seems to name, known to the site or not:
     * two to five words, all capitalised apart from the particles of a
     * surname. One person printed twice, in either order, counts once; a
     * line every certificate carries is nobody's name.
     *
     * @param list<string>        $fields
     * @param array<string, true> $boilerplate
     *
     * @return array<string, true>
     */
    private static function personNames(array $fields, array $boilerplate): array
    {
        $names = [];
        foreach ($fields as $field) {
            if (isset($boilerplate[mb_strtolower($field)])) {
                continue;
            }
            $candidates = self::candidates($field);
            $words = explode(' ', $candidates[count($candidates) - 1]);
            $isName = count($words) >= 2 && count($words) <= 5
                && preg_grep(self::NAME_WORD, $words, PREG_GREP_INVERT) === []
                && count(preg_grep('/^\p{Lu}/u', $words) ?: []) >= 2;
            if ($isName) {
                $words = array_map(mb_strtolower(...), $words);
                sort($words);
                $names[implode(' ', $words)] = true;
            }
        }

        return $names;
    }

    /**
     * The fields found on two certificates or more: titles, the federation's
     * name, a fixed sentence.
     *
     * @param list<list<string>>          $pages
     * @param list<array{0: int, 1: int}> $ranges
     *
     * @return array<string, true>
     */
    private static function fieldsOfSeveralCertificates(array $pages, array $ranges): array
    {
        $seenIn = [];
        $repeated = [];
        foreach ($ranges as $certificate => [$first, $last]) {
            for ($page = $first; $page <= $last; $page++) {
                foreach ($pages[$page - 1] as $field) {
                    $key = mb_strtolower($field);
                    if (($seenIn[$key] ??= $certificate) !== $certificate) {
                        $repeated[$key] = true;
                    }
                }
            }
        }

        return $repeated;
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
