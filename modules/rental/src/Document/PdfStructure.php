<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Document;

use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PageBoundaries;
use setasign\Fpdi\PdfReader\PdfReader;

/**
 * What a PDF's structure says, read with FPDI's parser (issue #1955): its
 * pages' sizes, and whether it still carries what a flattened copy must
 * not — layers, a form, actions, scripts, attached files, annotations.
 *
 * Read as objects, not as text: a search for `/OCProperties` in the bytes
 * misses a name written with an escape (`/OC#50roperties`) and finds one
 * inside a stream that is no entry at all. FPDI's parser decodes names and
 * reads the catalog and every page's dictionary as the file declares them.
 * It is still a parser of the subset FPDI reads — a classic cross-reference
 * table, no object streams — which is what the browser's worker writes,
 * and a file it cannot read is answered "unreadable", never "clean".
 * What this checks is the absence of these structures, not that the copy
 * shows what the original shows: that remains the manager's comparison.
 */
final class PdfStructure
{
    /** What the catalog may hold that acts or hides rather than shows. */
    private const CATALOG_ENTRIES = ['OCProperties', 'OpenAction', 'AA', 'AcroForm', 'JavaScript'];

    /** The catalog's name trees that hold scripts and attached files. */
    private const NAME_TREES = ['JavaScript', 'EmbeddedFiles'];

    /** What a page may hold that acts rather than shows. */
    private const PAGE_ENTRIES = ['Annots', 'AA'];

    /**
     * The entries that should not be there, as `Catalog/OpenAction` or
     * `Page 2/Annots`; empty for a copy carrying none.
     *
     * A document of more than $maxPages pages is refused before any page
     * is read (PdfBeyondLimits), as by pageSizesOf(): the bytes are a
     * client's, and a page budget is what keeps the walk short.
     *
     * @return list<string>
     * @throws PdfStructureUnreadable when FPDI's parser cannot read it
     * @throws PdfBeyondLimits beyond $maxPages
     */
    public static function activeEntriesOf(string $bytes, int $maxPages = PHP_INT_MAX): array
    {
        return self::read($bytes, static function (PdfParser $parser, PdfReader $reader) use ($maxPages): array {
            $count = self::pageCountWithin($reader, $maxPages);
            $found = [];
            $catalog = $parser->getCatalog();
            foreach (self::CATALOG_ENTRIES as $key) {
                if (self::present($catalog, $key, $parser)) {
                    $found[] = 'Catalog/' . $key;
                }
            }
            $names = PdfType::resolve(PdfDictionary::get($catalog, 'Names'), $parser);
            if ($names instanceof PdfDictionary) {
                foreach (self::NAME_TREES as $key) {
                    if (self::present($names, $key, $parser)) {
                        $found[] = 'Catalog/Names/' . $key;
                    }
                }
            }
            for ($number = 1; $number <= $count; $number++) {
                $page = $reader->getPage($number)->getPageDictionary();
                foreach (self::PAGE_ENTRIES as $key) {
                    if (self::present($page, $key, $parser)) {
                        $found[] = 'Page ' . $number . '/' . $key;
                    }
                }
            }

            return $found;
        });
    }

    /**
     * Each page's width and height in points, as displayed (rotation
     * applied, crop box first, as FPDI imports it), scaled by the page's
     * /UserUnit — which FPDI ignores, and which MuPDF folds into the page
     * size when it re-draws a document.
     *
     * A document of more than $maxPages pages is refused before any page
     * is read (PdfBeyondLimits): a long original costs nothing to turn down.
     *
     * @return list<array{0: float, 1: float}>
     * @throws PdfStructureUnreadable when FPDI's parser cannot read it
     * @throws PdfBeyondLimits beyond $maxPages
     */
    public static function pageSizesOf(string $bytes, int $maxPages = PHP_INT_MAX): array
    {
        return self::read($bytes, static function (PdfParser $parser, PdfReader $reader) use ($maxPages): array {
            $count = self::pageCountWithin($reader, $maxPages);
            $sizes = [];
            for ($number = 1; $number <= $count; $number++) {
                $page = $reader->getPage($number);
                $size = $page->getWidthAndHeight(PageBoundaries::CROP_BOX);
                if (!is_array($size)) {
                    throw new PdfStructureUnreadable('Page ' . $number . ' declares no size.');
                }
                $declared = $page->getAttribute('UserUnit', false);
                $unit = $declared === null ? null : PdfType::resolve($declared, $parser);
                $scale = $unit instanceof PdfNumeric && $unit->value > 0 ? (float) $unit->value : 1.0;
                $sizes[] = [(float) $size[0] * $scale, (float) $size[1] * $scale];
            }

            return $sizes;
        });
    }

    /**
     * The document's page count, or PdfBeyondLimits when it is above
     * $maxPages — read from the page tree, before any page is.
     *
     * @throws PdfBeyondLimits
     */
    private static function pageCountWithin(PdfReader $reader, int $maxPages): int
    {
        $count = $reader->getPageCount();
        if ($count > $maxPages) {
            throw new PdfBeyondLimits('The PDF has ' . $count . ' pages, more than ' . $maxPages . '.');
        }

        return $count;
    }

    /**
     * @template T
     * @param \Closure(PdfParser, PdfReader): T $read
     * @return T
     * @throws PdfStructureUnreadable
     * @throws PdfBeyondLimits when $read refuses the document's size
     */
    private static function read(string $bytes, \Closure $read): mixed
    {
        try {
            $parser = new PdfParser(StreamReader::createByString($bytes));
            $reader = new PdfReader($parser);

            return $read($parser, $reader);
        } catch (PdfStructureUnreadable | PdfBeyondLimits $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PdfStructureUnreadable('FPDI cannot read this PDF.', 0, $e);
        }
    }

    /**
     * Whether a dictionary has that key with a value other than null —
     * a reference to an object gone counts as absent, as the standard has it.
     */
    private static function present(PdfDictionary $dictionary, string $key, PdfParser $parser): bool
    {
        $value = PdfDictionary::get($dictionary, $key);
        if ($value instanceof PdfNull) {
            return false;
        }
        try {
            return !(PdfType::resolve($value, $parser) instanceof PdfNull);
        } catch (\Throwable) {
            // A reference FPDI cannot follow: present, as far as a check that must not say "clean" goes.
            return true;
        }
    }
}
