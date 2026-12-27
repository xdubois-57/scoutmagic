<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

/**
 * The subset of an embedded font, read for what each code writes: a letter,
 * and how far it moves the text along (issue #2126). The codes themselves
 * belong to one document and say nothing.
 */
final class PdfSubsetFont
{
    /**
     * @param PdfCodeRanges $letters      codes => UTF-16 in hexadecimal; within a
     *                                    range, each code is the next letter
     * @param int           $codeLength   how many bytes a code takes
     * @param PdfCodeRanges $widths       codes => width
     * @param string        $defaultWidth of the codes $widths leaves out
     */
    public function __construct(
        private PdfCodeRanges $letters,
        private int $codeLength,
        private PdfCodeRanges $widths,
        private string $defaultWidth
    ) {
    }

    /**
     * A text as this font writes it, comparable with another subset's.
     *
     * @throws \UnexpectedValueException for a code the font does not name: it
     *                                   could draw anything
     */
    public function read(string $bytes): string
    {
        $codes = $bytes === '' ? [] : str_split($bytes, max(1, $this->codeLength));

        return implode('.', array_map(fn(string $code): string => $this->letter((int) hexdec(bin2hex($code))), $codes));
    }

    private function letter(int $code): string
    {
        [$first, $offset] = $this->letters->find($code)
            ?? throw new \UnexpectedValueException('A letter the font does not name.');
        $letter = strtoupper(substr($first, 0, -4))
            . sprintf('%04X', (int) hexdec(substr($first, -4)) + $offset);

        // « Unknown », nothing, or a number of the font's own: two different
        // drawings may share it, so such a code stands for no letter.
        if (preg_match('/^(?:(?!0000|FFFD|E|F[0-8])[0-9A-F]{4})+$/', $letter) !== 1) {
            throw new \UnexpectedValueException('A letter the font cannot tell.');
        }

        return $letter . '/' . ($this->widths->find($code)[0] ?? $this->defaultWidth);
    }
}
