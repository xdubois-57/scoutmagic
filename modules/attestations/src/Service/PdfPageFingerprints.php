<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObject;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfToken;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PdfReader;

/**
 * Whether two pages of one PDF show the same thing (issue #2126).
 *
 * A fingerprint covers what a page draws and what the cut copies of it: its
 * size and rotation, every drawing command with its operands, and each
 * resource those commands use — images byte for byte, colours, patterns,
 * fonts, nested forms. Pages with one text and another logo, figure or
 * layout get different fingerprints.
 *
 * What is only bookkeeping is left out: object numbers, the names a page
 * gives its resources, resources it lists and never uses, structure and
 * modification marks. So is one thing a mail merge changes on every document:
 * the subset of an embedded font, which holds the letters of that document
 * and numbers them its own way. Its text is then compared letter by letter,
 * through the font's own table, with the width of each letter and under the
 * font's name.
 *
 * **The limit that leaves**: the drawing of those letters is not compared. A
 * font whose table lies about what it draws would pass — it would mislead the
 * reading of the names just as well.
 *
 * **Null is « I cannot tell », never « the same »**: a structure this class
 * does not follow, a stream too large, a font without a usable table. FPDI's
 * parser is the one the cut uses, so what it cannot open could not be cut
 * either.
 */
final class PdfPageFingerprints
{
    /**
     * What all the streams read for one page may inflate to together, its
     * forms' and font tables' included; a page's commands are kilobytes.
     */
    private const MAX_CONTENT_BYTES = 2 * 1024 * 1024;

    private const MAX_DEPTH = 40;

    /** How many codes a font's table may name: those of two bytes, twice over. */
    private const MAX_CODES = 0x20000;

    /** Keys that say where an object sits or when it changed, not what it shows. */
    private const BOOKKEEPING = [
        'Parent', 'P', 'StructParent', 'StructParents', 'Metadata', 'LastModified', 'PieceInfo', 'NM', 'M',
        'Length', 'MCID',
    ];

    /** The resource category the name before each operator belongs to. */
    private const NAMED_RESOURCES = [
        'Tf' => 'Font', 'Do' => 'XObject', 'gs' => 'ExtGState', 'cs' => 'ColorSpace', 'CS' => 'ColorSpace',
        'scn' => 'Pattern', 'SCN' => 'Pattern', 'sh' => 'Shading', 'BDC' => 'Properties', 'DP' => 'Properties',
    ];

    private PdfReader $reader;

    /** @var array<int, string|null> object number => digest, null while it is being read */
    private array $digests = [];

    /** @var array<int, string> object number => digest of a form drawn with its own resources */
    private array $forms = [];

    /** @var array<int, array{0: string, 1: array<string, string>|null, 2: int}> object number => font */
    private array $fonts = [];

    /**
     * What each name stands for in one set of resources. A name is followed
     * once, however often the commands repeat it: forms drawing one another
     * twice would otherwise double the work at every level.
     *
     * @var \WeakMap<PdfDictionary, array<string, string>>
     */
    private \WeakMap $named;

    /** @var \WeakMap<PdfDictionary, array<string, array{0: string, 1: array<string, string>|null, 2: int}>> */
    private \WeakMap $namedFonts;

    /** What may still be inflated for the page being read. */
    private int $bytesLeft = 0;

    /**
     * @param int $rawBytesLeft what may still be read of images, embedded
     *                          fonts and the like: the size of the file. Each
     *                          is read once, so only streams laid over one
     *                          another can come to more.
     */
    private function __construct(private PdfParser $parser, private int $rawBytesLeft)
    {
        $this->named = new \WeakMap();
        $this->namedFonts = new \WeakMap();
        $this->reader = new PdfReader($parser);
    }

    /** Null when the file cannot be opened: nothing in it can be compared. */
    public static function open(string $pdfPath): ?self
    {
        if (!is_readable($pdfPath)) {
            return null;
        }

        try {
            return new self(new PdfParser(StreamReader::createByFile($pdfPath)), (int) filesize($pdfPath));
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param int $page 1-based */
    public function of(int $page): ?string
    {
        // An object left half read by a page that failed is no cycle.
        $this->digests = array_filter($this->digests, is_string(...));
        $this->bytesLeft = self::MAX_CONTENT_BYTES;

        try {
            return $this->read($page);
        } catch (\Throwable) {
            return null;
        }
    }

    private function read(int $number): string
    {
        $page = $this->reader->getPage($number);
        $dictionary = $page->getPageDictionary();

        $parts = [];
        foreach (['MediaBox', 'CropBox', 'Rotate'] as $key) {
            $value = $page->getAttribute($key);
            $parts[] = $key . '=' . ($value === null ? '' : $this->digest($value));
        }
        foreach (['UserUnit', 'Group'] as $key) {
            $parts[] = $key . '=' . $this->digest(PdfDictionary::get($dictionary, $key));
        }
        $parts[] = 'Annots=' . $this->annotations(PdfDictionary::get($dictionary, 'Annots'));

        $contents = PdfType::resolve(PdfDictionary::get($dictionary, 'Contents'), $this->parser);
        $streams = $contents instanceof PdfArray ? $contents->value : [$contents];
        $commands = '';
        foreach ($streams as $stream) {
            $commands .= $this->commandsOf(PdfStream::ensure(PdfType::resolve($stream, $this->parser))) . "\n";
        }

        $resources = $page->getAttribute('Resources');
        $parts[] = $this->drawing($commands, $this->dictionary($resources), 0);

        return hash('sha256', implode("\n", $parts));
    }

    /** What is drawn over the page. A link draws nothing and is not carried into the cut. */
    private function annotations(PdfType $value): string
    {
        $value = PdfType::resolve($value, $this->parser);
        if ($value instanceof PdfNull) {
            return '';
        }

        $digests = [];
        foreach (PdfArray::ensure($value)->value as $annotation) {
            $subtype = PdfDictionary::get($this->dictionary($annotation), 'Subtype');
            if (!$subtype instanceof PdfName || $subtype->value !== 'Link') {
                $digests[] = $this->digest($annotation);
            }
        }

        return implode(',', $digests);
    }

    private function dictionary(mixed $value): PdfDictionary
    {
        $value = $value instanceof PdfType ? PdfType::resolve($value, $this->parser) : null;

        return $value instanceof PdfDictionary ? $value : new PdfDictionary();
    }

    /** A content stream, inflated within what is left for the page. */
    private function commandsOf(PdfStream $stream): string
    {
        $bytes = (string) $stream->getStream();
        $read = strlen($bytes);
        $filters = array_map(
            fn(PdfType $filter): PdfType => PdfType::resolve($filter, $this->parser),
            $this->filtersOf($stream)
        );
        foreach ($filters as $filter) {
            $parameters = PdfType::resolve(PdfDictionary::get($stream->value, 'DecodeParms'), $this->parser);
            $isPlainFlate = $filter instanceof PdfName
                && in_array($filter->value, ['FlateDecode', 'Fl'], true)
                && count($filters) === 1
                && $parameters instanceof PdfNull;
            $inflated = $isPlainFlate ? @gzuncompress($bytes, max(1, $this->bytesLeft)) : false;
            if ($inflated === false) {
                throw new \UnexpectedValueException('A content stream that cannot be read within bounds.');
            }
            $bytes = $inflated;
        }
        // As read or as inflated: a few commands may be followed by megabytes
        // that inflate to nothing.
        $this->bytesLeft -= max($read, strlen($bytes));
        if ($this->bytesLeft < 0) {
            throw new \UnexpectedValueException('Streams larger together than a page of commands.');
        }

        return $bytes;
    }

    /** @return list<PdfType> */
    private function filtersOf(PdfStream $stream): array
    {
        $value = PdfType::resolve(PdfDictionary::get($stream->value, 'Filter'), $this->parser);

        return match (true) {
            $value instanceof PdfNull => [],
            $value instanceof PdfArray => array_values($value->value),
            default => [$value],
        };
    }

    /**
     * The digest of a sequence of drawing commands, each resource name
     * replaced by the digest of what it stands for.
     */
    private function drawing(string $commands, PdfDictionary $resources, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('Forms nested too deep.');
        }
        // The bytes of an image written among the commands are not commands:
        // such a page is compared as it is written, whole.
        if (preg_match('/(?:^|\s)BI\s/', $commands) === 1) {
            return hash('sha256', $commands . "\n" . $this->digest($resources));
        }

        $parser = new PdfParser(StreamReader::createByString($commands . "\n"));
        $hash = hash_init('sha256');
        $operands = [];
        $font = null;
        $saved = [];
        while (($value = $parser->readValue()) !== false) {
            if (!$value instanceof PdfToken) {
                $operands[] = $value;
                continue;
            }

            $operator = $value->value;
            if ($operator === 'q') {
                $saved[] = $font;
            } elseif ($operator === 'Q') {
                $font = array_pop($saved);
            } elseif ($operator === 'Tf') {
                $font = $this->namedFont(PdfName::ensure($operands[0] ?? null), $resources);
            }

            $written = $this->operands($operator, $operands, $resources, $font, $depth);
            hash_update($hash, implode(' ', $written) . ' ' . $operator . "\n");
            $operands = [];
        }

        return hash_final($hash);
    }

    /**
     * @param list<PdfType>                                                $operands
     * @param array{0: string, 1: array<string, string>|null, 2: int}|null $font
     *
     * @return list<string>
     */
    private function operands(
        string $operator,
        array $operands,
        PdfDictionary $resources,
        ?array $font,
        int $depth
    ): array {
        if (in_array($operator, ['Tj', 'TJ', '\'', '"'], true)) {
            return array_map(fn(PdfType $operand): string => $this->shownText($operand, $font), $operands);
        }

        $category = self::NAMED_RESOURCES[$operator] ?? null;
        $written = [];
        foreach ($operands as $index => $operand) {
            // The first name of a marked-content command is its tag.
            $isResource = $category !== null && $operand instanceof PdfName
                && ($category !== 'Properties' || $index === 1);
            $written[] = $isResource
                ? $this->resource($category, $operand, $resources, $font, $depth)
                : $this->digest($operand);
        }

        return $written;
    }

    /** @param array{0: string, 1: array<string, string>|null, 2: int}|null $font */
    private function resource(
        string $category,
        PdfName $name,
        PdfDictionary $resources,
        ?array $font,
        int $depth
    ): string {
        if ($category === 'Font') {
            return (string) ($font[0] ?? '');
        }

        $known = $this->named[$resources] ?? [];
        $key = $category . '/' . $name->value;
        if (!isset($known[$key])) {
            $digest = $this->followed($category, $name, $resources, $depth);
            // Read again: following the name may have followed others.
            $known = $this->named[$resources] ?? [];
            $known[$key] = $digest;
            $this->named[$resources] = $known;
        }

        return $known[$key];
    }

    private function followed(string $category, PdfName $name, PdfDictionary $resources, int $depth): string
    {
        $value = PdfDictionary::get(
            $this->dictionary(PdfDictionary::get($resources, $category)),
            $name->value
        );
        $resolved = PdfType::resolve($value, $this->parser);
        if ($resolved instanceof PdfNull) {
            // A device colour space, or a name the page never declared.
            return '/' . $name->value;
        }
        if ($category === 'ExtGState' && isset($this->dictionary($resolved)->value['Font'])) {
            throw new \UnexpectedValueException('A font set by a graphics state.');
        }
        $subtype = $category === 'XObject' && $resolved instanceof PdfStream
            ? PdfDictionary::get($resolved->value, 'Subtype')
            : null;

        return $resolved instanceof PdfStream && $subtype instanceof PdfName && $subtype->value === 'Form'
            ? $this->form($value, $resolved, $resources, $depth)
            : $this->digest($value);
    }

    private function form(PdfType $reference, PdfStream $form, PdfDictionary $inherited, int $depth): string
    {
        // A form without resources of its own draws with its page's, so its
        // digest is only good for that page.
        $own = isset($form->value->value['Resources']);
        $number = $own && $reference instanceof PdfIndirectObjectReference ? (int) $reference->value : null;
        if ($number !== null && isset($this->forms[$number])) {
            return $this->forms[$number];
        }

        $parts = [];
        foreach (['BBox', 'Matrix', 'Group', 'OC'] as $key) {
            $parts[] = $this->digest(PdfDictionary::get($form->value, $key));
        }
        $parts[] = $this->drawing(
            $this->commandsOf($form),
            $own ? $this->dictionary(PdfDictionary::get($form->value, 'Resources')) : $inherited,
            $depth + 1
        );
        $digest = hash('sha256', implode("\n", $parts));
        if ($number !== null) {
            $this->forms[$number] = $digest;
        }

        return $digest;
    }

    /** @return array{0: string, 1: array<string, string>|null, 2: int} */
    private function namedFont(PdfName $name, PdfDictionary $resources): array
    {
        $known = $this->namedFonts[$resources] ?? [];
        $key = 'Font/' . $name->value;
        if (!isset($known[$key])) {
            $known[$key] = $this->font($name, $resources);
            $this->namedFonts[$resources] = $known;
        }

        return $known[$key];
    }

    /**
     * A font as a text command uses it: its digest, and — for the subset of
     * an embedded font, which differs from one document to the next — the
     * letter behind each code and the length of a code.
     *
     * @return array{0: string, 1: array<string, string>|null, 2: int}
     */
    private function font(PdfName $name, PdfDictionary $resources): array
    {
        $fonts = $this->dictionary(PdfDictionary::get($resources, 'Font'));
        $reference = PdfDictionary::get($fonts, $name->value);
        $number = $reference instanceof PdfIndirectObjectReference ? (int) $reference->value : null;
        if ($number !== null && isset($this->fonts[$number])) {
            return $this->fonts[$number];
        }

        $dictionary = $this->dictionary($reference);
        $base = PdfType::resolve(PdfDictionary::get($dictionary, 'BaseFont'), $this->parser);
        $table = PdfType::resolve(PdfDictionary::get($dictionary, 'ToUnicode'), $this->parser);
        $isSubset = $base instanceof PdfName && preg_match('/^[A-Z]{6}\+/', $base->value) === 1;
        if ($isSubset && $table instanceof PdfStream) {
            [$letters, $length] = self::letters($this->commandsOf($table));
            $widths = $this->widths($dictionary);
            foreach ($letters as $code => $letter) {
                $letters[$code] = $letter . '/' . ($widths[(int) hexdec((string) $code)] ?? $widths['']);
            }
            $font = [
                'subset ' . $this->digest(PdfDictionary::get($dictionary, 'Subtype')) . substr($base->value, 7),
                $letters,
                $length,
            ];
        } else {
            $font = [$this->digest($reference), null, 1];
        }
        if ($number !== null) {
            $this->fonts[$number] = $font;
        }

        return $font;
    }

    /**
     * How far each code of a font moves the text along, and under '' how far
     * the codes it does not list do.
     *
     * @return array<int|string, string>
     */
    private function widths(PdfDictionary $font): array
    {
        $descendants = PdfType::resolve(PdfDictionary::get($font, 'DescendantFonts'), $this->parser);
        if (!$descendants instanceof PdfArray) {
            $descriptor = $this->dictionary(PdfDictionary::get($font, 'FontDescriptor'));
            $first = PdfType::resolve(PdfDictionary::get($font, 'FirstChar'), $this->parser);
            $first = $first instanceof PdfNumeric ? (int) $first->value : 0;
            $widths = ['' => $this->digest(PdfDictionary::get($descriptor, 'MissingWidth'))];
            foreach ($this->items(PdfDictionary::get($font, 'Widths')) as $index => $width) {
                $widths[$first + $index] = $this->digest($width);
            }

            return $widths;
        }

        // Under any other encoding a code is not the number of its letter.
        $encoding = PdfType::resolve(PdfDictionary::get($font, 'Encoding'), $this->parser);
        if (!$encoding instanceof PdfName || $encoding->value !== 'Identity-H') {
            throw new \UnexpectedValueException('A font whose letters are numbered through another table.');
        }

        $descendant = $this->dictionary($descendants->value[0] ?? null);
        $widths = ['' => $this->digest(PdfDictionary::get($descendant, 'DW'))];
        // « 5 [500 600] » gives 5 and 6 their widths, « 5 9 500 » all from 5 to 9.
        $items = $this->items(PdfDictionary::get($descendant, 'W'));
        $codes = 0;
        for ($index = 0; $index + 1 < count($items);) {
            $from = (int) PdfNumeric::ensure(PdfType::resolve($items[$index], $this->parser))->value;
            $next = PdfType::resolve($items[$index + 1], $this->parser);
            if ($next instanceof PdfArray) {
                foreach (array_values($next->value) as $offset => $width) {
                    $widths[$from + $offset] = $this->digest($width);
                }
                $codes += count($next->value);
                $index += 2;
            } else {
                $to = (int) PdfNumeric::ensure($next)->value;
                $codes += max(0, $to - $from) + 1;
                $width = $this->digest($items[$index + 2] ?? new PdfNull());
                for ($code = $from; $code <= $to && $codes <= self::MAX_CODES; $code++) {
                    $widths[$code] = $width;
                }
                $index += 3;
            }
            if ($codes > self::MAX_CODES) {
                throw new \UnexpectedValueException('More widths than a font has letters.');
            }
        }

        return $widths;
    }

    /** @return list<PdfType> */
    private function items(PdfType $value): array
    {
        $value = PdfType::resolve($value, $this->parser);

        return $value instanceof PdfArray ? array_values($value->value) : [];
    }

    /**
     * A ToUnicode table: the letters (UTF-16, in hexadecimal) behind each
     * code (in hexadecimal), and how many bytes a code takes.
     *
     * @return array{0: array<string, string>, 1: int}
     */
    private static function letters(string $table): array
    {
        preg_match_all('/begincodespacerange(.*?)endcodespacerange/s', $table, $spaces);
        preg_match_all('/<\s*([0-9A-Fa-f]+)\s*>/', implode(' ', $spaces[1]), $bounds);
        $lengths = array_values(array_unique(array_map(strlen(...), $bounds[1])));
        if (count($lengths) !== 1 || !in_array($lengths[0], [2, 4], true)) {
            throw new \UnexpectedValueException('A font whose codes have no single length.');
        }
        $digits = $lengths[0];

        $letters = [];
        preg_match_all('/beginbfchar(.*?)endbfchar/s', $table, $blocks);
        preg_match_all('/<\s*([0-9A-Fa-f]+)\s*>\s*<\s*([0-9A-Fa-f]+)\s*>/', implode(' ', $blocks[1]), $pairs);
        foreach ($pairs[1] as $index => $code) {
            $letters[strtoupper($code)] = strtoupper($pairs[2][$index]);
        }

        preg_match_all('/beginbfrange(.*?)endbfrange/s', $table, $blocks);
        preg_match_all(
            '/<\s*([0-9A-Fa-f]+)\s*>\s*<\s*([0-9A-Fa-f]+)\s*>\s*(?:<\s*([0-9A-Fa-f]+)\s*>|\[(.*?)\])/s',
            implode(' ', $blocks[1]),
            $ranges,
            PREG_SET_ORDER
        );
        $codes = 0;
        foreach ($ranges as $range) {
            [$from, $to] = [(int) hexdec($range[1]), (int) hexdec($range[2])];
            $codes += max(0, $to - $from) + 1;
            if ($codes > self::MAX_CODES) {
                throw new \UnexpectedValueException('More codes than a font has.');
            }
            preg_match_all('/<\s*([0-9A-Fa-f]+)\s*>/', $range[4] ?? '', $listed);
            $first = $range[3];
            for ($code = $from; $code <= $to; $code++) {
                $letter = $first !== ''
                    ? substr($first, 0, -4) . sprintf('%04X', (int) hexdec(substr($first, -4)) + $code - $from)
                    : ($listed[1][$code - $from] ?? null);
                if ($letter !== null) {
                    $letters[sprintf('%0' . $digits . 'X', $code)] = strtoupper($letter);
                }
            }
        }

        // « Unknown », nothing, or a number of the font's own: two different
        // drawings may share it, so such a code stands for no letter.
        $letters = array_filter(
            $letters,
            static fn(string $letter): bool => preg_match('/^(?:(?!0000|FFFD|E|F[0-8])[0-9A-F]{4})+$/', $letter) === 1
        );

        return [$letters, intdiv($digits, 2)];
    }

    /** @param array{0: string, 1: array<string, string>|null, 2: int}|null $font */
    private function shownText(PdfType $operand, ?array $font): string
    {
        if ($operand instanceof PdfArray) {
            $items = array_map(fn(PdfType $item): string => $this->shownText($item, $font), $operand->value);

            return '[' . implode(' ', $items) . ']';
        }
        if (!$operand instanceof PdfString && !$operand instanceof PdfHexString) {
            return $this->digest($operand);
        }
        if ($font === null) {
            throw new \UnexpectedValueException('Text shown before any font is chosen.');
        }

        $hex = strtoupper(bin2hex(self::bytes($operand)));
        if ($font[1] === null || $hex === '') {
            return '(' . $hex . ')';
        }

        $letters = [];
        foreach (str_split($hex, $font[2] * 2) as $code) {
            // A code the table leaves out could draw anything.
            $letters[] = $font[1][$code] ?? throw new \UnexpectedValueException('A letter the font does not name.');
        }

        return '(' . implode('.', $letters) . ')';
    }

    private static function bytes(PdfString|PdfHexString $value): string
    {
        if ($value instanceof PdfString) {
            return PdfString::unescape($value->value);
        }
        $hex = (string) preg_replace('/\s+/', '', $value->value);

        return (string) hex2bin(strlen($hex) % 2 === 0 ? $hex : $hex . '0');
    }

    /**
     * What a value holds, whatever the object numbers it is spread over.
     *
     * Each object is read once for the whole file. One that leads back to
     * itself, or to a page, says something of its place in the document
     * rather than of what is drawn: no answer.
     */
    private function digest(mixed $value, int $depth = 0): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('Values nested too deep.');
        }
        if ($value instanceof PdfIndirectObjectReference) {
            return $this->digestOfObject((int) $value->value, $depth);
        }
        if ($value instanceof PdfIndirectObject) {
            return $this->digest($value->value, $depth);
        }

        return match (true) {
            $value instanceof PdfStream => 'stream ' . $this->digest($value->value, $depth)
                . $this->digestOfBytes($value),
            $value instanceof PdfDictionary => $this->digestOfDictionary($value, $depth),
            $value instanceof PdfArray => $this->digestOfArray($value, $depth),
            $value instanceof PdfString, $value instanceof PdfHexString => '(' . bin2hex(self::bytes($value)) . ')',
            $value instanceof PdfName => '/' . PdfName::unescape($value->value),
            $value instanceof PdfNumeric => (string) round((float) $value->value, 4),
            $value instanceof PdfBoolean => $value->value ? 'true' : 'false',
            $value instanceof PdfNull => 'null',
            default => throw new \UnexpectedValueException('A value of no known kind.'),
        };
    }

    private function digestOfArray(PdfArray $array, int $depth): string
    {
        $items = array_map(fn(mixed $item): string => $this->digest($item, $depth + 1), $array->value);

        return '[' . implode(' ', $items) . ']';
    }

    /** The bytes of a stream that is no drawing commands, as they are written. */
    private function digestOfBytes(PdfStream $stream): string
    {
        if ($this->rawBytesLeft < 0) {
            throw new \UnexpectedValueException('Streams larger together than their file.');
        }
        $bytes = (string) $stream->getStream();
        $this->rawBytesLeft -= strlen($bytes);

        return hash('sha256', $bytes);
    }

    private function digestOfObject(int $number, int $depth): string
    {
        if (array_key_exists($number, $this->digests)) {
            return $this->digests[$number]
                ?? throw new \UnexpectedValueException('An object that leads back to itself.');
        }

        $this->digests[$number] = null;
        $object = $this->parser->getIndirectObject($number)->value;
        $digest = $this->digest($object, $depth + 1);
        // Whether an optional layer is shown is said elsewhere in the file,
        // by the layer's own number.
        $type = $object instanceof PdfDictionary ? PdfDictionary::get($object, 'Type') : null;
        if ($type instanceof PdfName && in_array($type->value, ['OCG', 'OCMD'], true)) {
            $digest .= ' layer ' . $number;
        }

        return $this->digests[$number] = hash('sha256', $digest);
    }

    private function digestOfDictionary(PdfDictionary $dictionary, int $depth): string
    {
        $type = PdfDictionary::get($dictionary, 'Type');
        $type = $type instanceof PdfName ? $type->value : '';
        if (in_array($type, ['Page', 'Pages', 'Catalog'], true)) {
            throw new \UnexpectedValueException('A drawing that refers to a page.');
        }

        $entries = [];
        foreach ($dictionary->value as $key => $value) {
            // `Name` is what an old image or font calls itself on its page.
            $isLabel = $key === 'Name' && in_array($type, ['XObject', 'Font'], true);
            if (!$isLabel && !in_array((string) $key, self::BOOKKEEPING, true)) {
                $entries[(string) $key] = $key . ' ' . $this->digest($value, $depth + 1);
            }
        }
        ksort($entries);

        return '<<' . implode(' ', $entries) . '>>';
    }
}
