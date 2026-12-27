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

    /**
     * How long the pages of one file may take together. The limits below
     * hold for a page, and a file can have thousands: past this, the pages
     * left give no answer. Several hundred certificates take a second or two.
     */
    private const MAX_SECONDS = 10.0;

    /**
     * What the letter tables of a page's fonts may weigh together. Read
     * entry by entry, they take many times their size in memory; a font of
     * one document has a table of a few kilobytes.
     */
    private const MAX_TABLE_BYTES = 256 * 1024;

    /** How many operands one command may be given, and how long one text may be. */
    private const MAX_OPERANDS = 1024;
    private const MAX_TEXT_BYTES = 0xFFFF;

    /** How many widths the fonts of a page may list one by one, together. */
    private const MAX_WIDTHS = 0x20000;

    /** Colour spaces every page has without declaring them. */
    private const DEVICE_COLOURS = ['DeviceGray', 'DeviceRGB', 'DeviceCMYK', 'Pattern'];

    /**
     * Keys that say where an object sits or when it changed, not what it
     * shows. `Parent` is none of them: a form field may keep its value there.
     */
    private const BOOKKEEPING = [
        'StructParent', 'StructParents', 'Metadata', 'LastModified', 'PieceInfo', 'NM', 'M',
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

    /** @var array<int, array{0: string, 1: PdfSubsetFont|null}> object number => font */
    private array $fonts = [];

    /**
     * What each name stands for in one set of resources. A name is followed
     * once, however often the commands repeat it: forms drawing one another
     * twice would otherwise double the work at every level.
     *
     * @var \WeakMap<PdfDictionary, array<string, string>>
     */
    private \WeakMap $named;

    /** @var \WeakMap<PdfDictionary, array<string, array{0: string, 1: PdfSubsetFont|null}>> */
    private \WeakMap $namedFonts;

    /** How many drawings and values are being read, one inside the other. */
    private int $depth = 0;

    /** What may still be inflated for the page being read. */
    private int $bytesLeft = 0;

    /** What may still be read of its fonts' letter tables. */
    private int $tableBytesLeft = 0;

    /** How many widths may still be read for it. */
    private int $widthsLeft = 0;

    /**
     * @param int $rawBytesLeft what may still be read of images, embedded
     *                          fonts and the like: the size of the file. Each
     *                          is read once, so only streams laid over one
     *                          another can come to more.
     * @param float $deadline   on the clock of {@see now()}
     */
    private function __construct(private PdfParser $parser, private int $rawBytesLeft, private float $deadline)
    {
        $this->named = new \WeakMap();
        $this->namedFonts = new \WeakMap();
        $this->reader = new PdfReader($parser);
    }

    /** Null when the file cannot be opened: nothing in it can be compared. */
    public static function open(string $pdfPath, float $seconds = self::MAX_SECONDS): ?self
    {
        if (!is_readable($pdfPath)) {
            return null;
        }

        try {
            $parser = new PdfParser(StreamReader::createByFile($pdfPath));

            return new self($parser, (int) filesize($pdfPath), self::now() + $seconds);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Seconds on a clock nobody sets. */
    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** @param int $page 1-based */
    public function of(int $page): ?string
    {
        if (self::now() >= $this->deadline) {
            return null;
        }

        // An object left half read by a page that failed is no cycle.
        $this->digests = array_filter($this->digests, is_string(...));
        // Fonts are the one thing kept whole: for a page, not for the file.
        $this->fonts = [];
        $this->depth = 0;
        $this->bytesLeft = self::MAX_CONTENT_BYTES;
        $this->tableBytesLeft = self::MAX_TABLE_BYTES;
        $this->widthsLeft = self::MAX_WIDTHS;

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

        $contents = $this->resolved(PdfDictionary::get($dictionary, 'Contents'));
        $streams = $contents instanceof PdfArray ? $contents->value : [$contents];
        $commands = '';
        foreach ($streams as $stream) {
            $commands .= $this->commandsOf(PdfStream::ensure($this->resolved($stream))) . "\n";
        }

        $resources = $page->getAttribute('Resources');
        $parts[] = $this->drawing($commands, $this->dictionary($resources));

        return hash('sha256', implode("\n", $parts));
    }

    /** What is drawn over the page. A link draws nothing and is not carried into the cut. */
    private function annotations(PdfType $value): string
    {
        $value = $this->resolved($value);
        if ($value instanceof PdfNull) {
            return '';
        }

        $digests = [];
        foreach (PdfArray::ensure($value)->value as $annotation) {
            $subtype = PdfDictionary::get($this->dictionary($annotation), 'Subtype');
            if ($this->name($subtype) !== 'Link') {
                $digests[] = $this->digest($annotation);
            }
        }

        return implode(',', $digests);
    }

    /**
     * A name as it reads, or nothing for what is no name: a file may write
     * `Form` as `F#6Frm`, or keep it in an object of its own.
     */
    private function name(mixed $value): string
    {
        $value = $value instanceof PdfType ? $this->resolved($value) : null;

        return $value instanceof PdfName ? PdfName::unescape($value->value) : '';
    }

    /** The value behind a reference, or behind a few that follow one another. */
    private function resolved(PdfType $value): PdfType
    {
        for ($step = 0; $step < self::MAX_DEPTH; $step++) {
            if ($value instanceof PdfIndirectObjectReference) {
                $value = $this->parser->getIndirectObject((int) $value->value);
            }
            if (!$value instanceof PdfIndirectObject) {
                return $value;
            }
            $value = $value->value;
        }

        throw new \UnexpectedValueException('References that lead to no value.');
    }

    private function dictionary(mixed $value): PdfDictionary
    {
        $value = $value instanceof PdfType ? $this->resolved($value) : null;

        return $value instanceof PdfDictionary ? $value : PdfDictionary::create();
    }

    /** A content stream, inflated within what is left for the page. */
    private function commandsOf(PdfStream $stream): string
    {
        $bytes = (string) $stream->getStream();
        $read = strlen($bytes);
        $filters = array_map(
            fn(PdfType $filter): PdfType => $this->resolved($filter),
            $this->filtersOf($stream)
        );
        foreach ($filters as $filter) {
            $parameters = $this->resolved(PdfDictionary::get($stream->value, 'DecodeParms'));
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
        $value = $this->resolved(PdfDictionary::get($stream->value, 'Filter'));

        return match (true) {
            $value instanceof PdfNull => [],
            $value instanceof PdfArray => array_values($value->value),
            default => [$value],
        };
    }

    /**
     * The digest of a sequence of drawing commands, each resource name
     * replaced by the digest of what it stands for.
     *
     * A name these resources do not declare gives no answer: a viewer may
     * look it up in those of the page around, and draw there what this
     * comparison would not have seen.
     */
    private function drawing(string $commands, PdfDictionary $resources): string
    {
        $this->goDeeper();
        $digest = $this->commandsRead($commands, $resources);
        $this->depth--;

        return $digest;
    }

    /**
     * One level more, of drawings and of values together: each can lead to
     * the other, and a count that began again on the way would bound nothing.
     * A page that fails leaves it where it was, and the next begins at zero.
     */
    private function goDeeper(): void
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new \UnexpectedValueException('Drawings or values nested too deep.');
        }
    }

    private function commandsRead(string $commands, PdfDictionary $resources): string
    {
        // The bytes of an image written among the commands are not commands:
        // such a page is compared as it is written, whole.
        if (preg_match('/(?:^|\s)BI\s/', $commands) === 1) {
            if ($this->depth > 1) {
                throw new \UnexpectedValueException('An image written inside a form, whose names are not read.');
            }

            return hash('sha256', $commands . "\n" . $this->digest($resources));
        }

        // The parser stops the same way at the end and at what it cannot
        // read: only this word, which no file can know, tells them apart.
        $end = 'end' . bin2hex(random_bytes(8));
        $parser = new PdfParser(StreamReader::createByString($commands . "\n" . $end . "\n"));
        $hash = hash_init('sha256');
        // Declared, these change what the device colours look like.
        $colours = $this->dictionary(PdfDictionary::get($resources, 'ColorSpace'));
        foreach (['DefaultGray', 'DefaultRGB', 'DefaultCMYK'] as $name) {
            hash_update($hash, $this->digest(PdfDictionary::get($colours, $name)) . "\n");
        }
        $operands = [];
        $font = null;
        $saved = [];
        while (true) {
            $value = $parser->readValue();
            if ($value === false) {
                throw new \UnexpectedValueException('Commands that cannot be read to their end.');
            }
            if (!$value instanceof PdfToken) {
                $operands[] = $value;
                if (count($operands) > self::MAX_OPERANDS) {
                    throw new \UnexpectedValueException('More operands than a command takes.');
                }
                continue;
            }

            $operator = $value->value;
            if ($operator === $end) {
                return hash_final($hash);
            }
            if ($operator === 'BI') {
                throw new \UnexpectedValueException('An image written among the commands, met too late.');
            }
            if ($operator === 'q') {
                $saved[] = $font;
            } elseif ($operator === 'Q') {
                $font = array_pop($saved);
            } elseif ($operator === 'Tf') {
                $font = $this->namedFont(PdfName::ensure($operands[0] ?? null), $resources);
            }

            $written = $this->operands($operator, $operands, $resources, $font);
            hash_update($hash, implode(' ', $written) . ' ' . $operator . "\n");
            $operands = [];
        }
    }

    /**
     * @param list<PdfType>                                                $operands
     * @param array{0: string, 1: PdfSubsetFont|null}|null $font
     *
     * @return list<string>
     */
    private function operands(
        string $operator,
        array $operands,
        PdfDictionary $resources,
        ?array $font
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
                ? $this->resource($category, $operand, $resources, $font)
                : $this->digest($operand);
        }

        return $written;
    }

    /** @param array{0: string, 1: PdfSubsetFont|null}|null $font */
    private function resource(
        string $category,
        PdfName $name,
        PdfDictionary $resources,
        ?array $font
    ): string {
        if ($category === 'Font') {
            return (string) ($font[0] ?? '');
        }

        $known = $this->named[$resources] ?? [];
        $key = $category . '/' . $name->value;
        if (!isset($known[$key])) {
            $digest = $this->followed($category, $name, $resources);
            // Read again: following the name may have followed others.
            $known = $this->named[$resources] ?? [];
            $known[$key] = $digest;
            $this->named[$resources] = $known;
        }

        return $known[$key];
    }

    private function followed(string $category, PdfName $name, PdfDictionary $resources): string
    {
        $value = PdfDictionary::get(
            $this->dictionary(PdfDictionary::get($resources, $category)),
            $name->value
        );
        $resolved = $this->resolved($value);
        if ($resolved instanceof PdfNull) {
            if ($category === 'ColorSpace' && in_array($name->value, self::DEVICE_COLOURS, true)) {
                return '/' . $name->value;
            }
            throw new \UnexpectedValueException('A name these resources do not declare.');
        }
        if ($category === 'ExtGState' && isset($this->dictionary($resolved)->value['Font'])) {
            throw new \UnexpectedValueException('A font set by a graphics state.');
        }
        if ($category !== 'XObject') {
            return $this->digest($value);
        }

        $stream = PdfStream::ensure($resolved);

        return match ($this->name(PdfDictionary::get($stream->value, 'Subtype'))) {
            'Form' => $this->form($value, $stream, $resources),
            'Image' => $this->digest($value),
            default => throw new \UnexpectedValueException('Neither a form nor an image.'),
        };
    }

    private function form(PdfType $reference, PdfStream $form, PdfDictionary $inherited): string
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
            $own ? $this->dictionary(PdfDictionary::get($form->value, 'Resources')) : $inherited
        );
        $digest = hash('sha256', implode("\n", $parts));
        if ($number !== null) {
            $this->forms[$number] = $digest;
        }

        return $digest;
    }

    /** @return array{0: string, 1: PdfSubsetFont|null} */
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
     * an embedded font, which differs from one document to the next — what
     * its codes write.
     *
     * @return array{0: string, 1: PdfSubsetFont|null}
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
        if ($dictionary->value === []) {
            throw new \UnexpectedValueException('A font these resources do not declare.');
        }
        $base = $this->name(PdfDictionary::get($dictionary, 'BaseFont'));
        $table = $this->resolved(PdfDictionary::get($dictionary, 'ToUnicode'));
        // The letters of a Type3 font are drawings of any kind, whatever it
        // calls itself: only these are known by the letters they write.
        $kind = $this->name(PdfDictionary::get($dictionary, 'Subtype'));
        $isSubset = preg_match('/^[A-Z]{6}\+/', $base) === 1
            && in_array($kind, ['Type0', 'Type1', 'MMType1', 'TrueType'], true);
        if ($isSubset && $table instanceof PdfStream) {
            $font = ['subset ' . $kind . ' ' . substr($base, 7), $this->subset($dictionary, $table)];
        } else {
            $font = [$this->digest($reference) . $this->glyphDrawings($dictionary), null];
        }
        if ($number !== null) {
            $this->fonts[$number] = $font;
        }

        return $font;
    }

    /** The letters of a font that draws them with commands, as any drawing. */
    private function glyphDrawings(PdfDictionary $font): string
    {
        $digests = '';
        $resources = $this->dictionary(PdfDictionary::get($font, 'Resources'));
        foreach ($this->dictionary(PdfDictionary::get($font, 'CharProcs'))->value as $glyph) {
            $glyph = PdfStream::ensure($this->resolved($glyph));
            $digests .= ' ' . $this->drawing($this->commandsOf($glyph), $resources);
        }

        return $digests;
    }

    private function subset(PdfDictionary $font, PdfStream $table): PdfSubsetFont
    {
        $commands = $this->commandsOf($table);
        $this->tableBytesLeft -= strlen($commands);
        if ($this->tableBytesLeft < 0) {
            throw new \UnexpectedValueException('Letter tables larger together than the fonts of a page.');
        }

        $descendants = $this->resolved(PdfDictionary::get($font, 'DescendantFonts'));
        if ($descendants instanceof PdfArray) {
            // Under any other encoding a code is not the number of its letter.
            if ($this->name(PdfDictionary::get($font, 'Encoding')) !== 'Identity-H') {
                throw new \UnexpectedValueException('A font whose letters are numbered through another table.');
            }
            $descendant = $this->dictionary($descendants->value[0] ?? null);
            $widths = $this->widthsByNumber($this->items(PdfDictionary::get($descendant, 'W')));
            $default = PdfDictionary::get($descendant, 'DW');
        } else {
            $first = $this->resolved(PdfDictionary::get($font, 'FirstChar'));
            $widths = new PdfCodeRanges();
            $this->addWidths(
                $widths,
                $first instanceof PdfNumeric ? (int) $first->value : 0,
                $this->items(PdfDictionary::get($font, 'Widths'))
            );
            $descriptor = $this->dictionary(PdfDictionary::get($font, 'FontDescriptor'));
            $default = PdfDictionary::get($descriptor, 'MissingWidth');
        }

        $letters = self::letters($commands);

        return new PdfSubsetFont($letters, self::codeLength($commands), $widths, $this->digest($default));
    }

    /**
     * « 5 [500 600] » gives 5 and 6 their widths, « 5 9 500 » all from 5 to 9.
     *
     * @param list<PdfType> $items
     */
    private function widthsByNumber(array $items): PdfCodeRanges
    {
        $widths = new PdfCodeRanges();
        $index = 0;
        while ($index + 1 < count($items)) {
            $first = (int) PdfNumeric::ensure($this->resolved($items[$index]))->value;
            $next = $this->resolved($items[$index + 1]);
            if ($next instanceof PdfArray) {
                $this->addWidths($widths, $first, array_values($next->value));
                $index += 2;
            } else {
                $this->countWidths(1);
                $width = $this->digest($items[$index + 2] ?? new PdfNull());
                $widths->add($first, (int) PdfNumeric::ensure($next)->value, $width);
                $index += 3;
            }
        }

        return $widths;
    }

    /** @param list<PdfType> $listed */
    private function addWidths(PdfCodeRanges $widths, int $first, array $listed): void
    {
        $this->countWidths(count($listed));
        $digests = array_map(fn(PdfType $width): string => $this->digest($width), $listed);
        $widths->add($first, $first + count($listed) - 1, $digests);
    }

    private function countWidths(int $count): void
    {
        $this->widthsLeft -= $count;
        if ($this->widthsLeft < 0) {
            throw new \UnexpectedValueException('More widths than the fonts of a page have.');
        }
    }

    /** @return list<PdfType> */
    private function items(PdfType $value): array
    {
        $value = $this->resolved($value);

        return $value instanceof PdfArray ? array_values($value->value) : [];
    }

    /** How many bytes a code takes, as a ToUnicode table declares it. */
    private static function codeLength(string $table): int
    {
        preg_match_all('/begincodespacerange(.*?)endcodespacerange/s', $table, $spaces);
        preg_match_all('/<\s*([0-9A-Fa-f]+)\s*>/', implode(' ', $spaces[1]), $bounds);
        $digits = array_values(array_unique(array_map(strlen(...), $bounds[1])));
        if (count($digits) !== 1 || !in_array($digits[0], [2, 4], true)) {
            throw new \UnexpectedValueException('A font whose codes have no single length.');
        }

        return intdiv($digits[0], 2);
    }

    /** The letters behind each code, UTF-16 in hexadecimal, in a ToUnicode table. */
    private static function letters(string $table): PdfCodeRanges
    {
        $letters = new PdfCodeRanges();
        preg_match_all('/beginbfchar(.*?)endbfchar/s', $table, $blocks);
        preg_match_all('/<\s*([0-9A-Fa-f]+)\s*>\s*<\s*([0-9A-Fa-f]+)\s*>/', implode(' ', $blocks[1]), $pairs);
        foreach ($pairs[1] as $index => $code) {
            $letters->add((int) hexdec($code), (int) hexdec($code), $pairs[2][$index]);
        }

        preg_match_all('/beginbfrange(.*?)endbfrange/s', $table, $blocks);
        preg_match_all(
            '/<\s*([0-9A-Fa-f]+)\s*>\s*<\s*([0-9A-Fa-f]+)\s*>\s*(?:<\s*([0-9A-Fa-f]+)\s*>|\[(.*?)\])/s',
            implode(' ', $blocks[1]),
            $ranges,
            PREG_SET_ORDER
        );
        foreach ($ranges as $range) {
            $value = $range[3];
            if ($value === '') {
                preg_match_all('/<\s*([0-9A-Fa-f]+)\s*>/', $range[4] ?? '', $listed);
                $value = $listed[1];
            }
            $letters->add((int) hexdec($range[1]), (int) hexdec($range[2]), $value);
        }

        return $letters;
    }

    /** @param array{0: string, 1: PdfSubsetFont|null}|null $font */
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

        $bytes = self::bytes($operand);
        if (strlen($bytes) > self::MAX_TEXT_BYTES) {
            throw new \UnexpectedValueException('A text longer than one command shows.');
        }

        return '(' . ($font[1] === null ? bin2hex($bytes) : $font[1]->read($bytes)) . ')';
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
    private function digest(mixed $value): string
    {
        $this->goDeeper();
        $digest = $this->valueRead($value);
        $this->depth--;

        return $digest;
    }

    private function valueRead(mixed $value): string
    {
        if ($value instanceof PdfIndirectObjectReference) {
            return $this->digestOfObject((int) $value->value);
        }
        if ($value instanceof PdfIndirectObject) {
            return $this->digest($value->value);
        }

        return match (true) {
            $value instanceof PdfStream => 'stream ' . $this->digest($value->value)
                . $this->digestOfBytes($value) . $this->drawingOf($value),
            $value instanceof PdfDictionary => $this->digestOfDictionary($value),
            $value instanceof PdfArray => $this->digestOfArray($value),
            $value instanceof PdfString, $value instanceof PdfHexString => '(' . bin2hex(self::bytes($value)) . ')',
            $value instanceof PdfName => '/' . PdfName::unescape($value->value),
            $value instanceof PdfNumeric => (string) round((float) $value->value, 4),
            $value instanceof PdfBoolean => $value->value ? 'true' : 'false',
            $value instanceof PdfNull => 'null',
            default => throw new \UnexpectedValueException('A value of no known kind.'),
        };
    }

    /**
     * What a stream met outside the page's own commands draws — a pattern, a
     * mask, what an annotation shows —, or nothing when it is no drawing.
     */
    private function drawingOf(PdfStream $stream): string
    {
        // One that draws has a box to draw in, whatever else it leaves out; so
        // has a shading, whose bytes are no commands.
        $entries = $stream->value->value;
        $isForm = $this->name($entries['Subtype'] ?? null) === 'Form' || isset($entries['BBox']);
        if (isset($entries['ShadingType']) || (!$isForm && !isset($entries['PatternType']))) {
            return '';
        }
        $resources = $this->dictionary(PdfDictionary::get($stream->value, 'Resources'));

        return ' ' . $this->drawing($this->commandsOf($stream), $resources);
    }

    private function digestOfArray(PdfArray $array): string
    {
        $items = array_map(fn(mixed $item): string => $this->digest($item), $array->value);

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

    private function digestOfObject(int $number): string
    {
        if (array_key_exists($number, $this->digests)) {
            return $this->digests[$number]
                ?? throw new \UnexpectedValueException('An object that leads back to itself.');
        }

        $this->digests[$number] = null;
        $object = $this->parser->getIndirectObject($number)->value;
        $digest = $this->digest($object);
        // Whether an optional layer is shown is said elsewhere in the file,
        // by the layer's own number.
        $type = $object instanceof PdfDictionary ? $this->name(PdfDictionary::get($object, 'Type')) : '';
        if (in_array($type, ['OCG', 'OCMD'], true)) {
            $digest .= ' layer ' . $number;
        }

        return $this->digests[$number] = hash('sha256', $digest);
    }

    private function isPage(PdfType $value): bool
    {
        return $this->name(PdfDictionary::get($this->dictionary($value), 'Type')) === 'Page';
    }

    private function digestOfDictionary(PdfDictionary $dictionary): string
    {
        $type = $this->name(PdfDictionary::get($dictionary, 'Type'));
        if (in_array($type, ['Page', 'Pages', 'Catalog'], true)) {
            throw new \UnexpectedValueException('A drawing that refers to a page.');
        }

        $entries = [];
        foreach ($dictionary->value as $key => $value) {
            // `Name` is what an old image or font calls itself on its page.
            $isLabel = $key === 'Name' && in_array($type, ['XObject', 'Font'], true);
            // `P` is the page an annotation is on, and other things elsewhere.
            $isPlace = $key === 'P' && $this->isPage($value);
            if (!$isLabel && !$isPlace && !in_array((string) $key, self::BOOKKEEPING, true)) {
                $entries[(string) $key] = $key . ' ' . $this->digest($value);
            }
        }
        ksort($entries);

        return '<<' . implode(' ', $entries) . '>>';
    }
}
