<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Mail;

/**
 * A message's text as a bubble of the Messages page shows it (#1966, D9):
 * the words written for this message in full, the long ones cut after
 * `SHOWN_LINES` with « Lire la suite », and what it quotes of the earlier
 * exchange folded — « Le 29/11/2026, 25 SV a écrit : … afficher ».
 *
 * Plain text in, plain text out: the template escapes it. The managers'
 * page keeps the original, HTML included, one « Voir l'original » away
 * (lot E); the renter's page shows the text alone.
 */
final class MessageText
{
    /** Beyond this many lines, the rest waits behind « Lire la suite ». */
    public const SHOWN_LINES = 15;

    /**
     * Where the quoted part starts: a line quoted with `>`, the line that
     * introduces a reply (« Le … a écrit : », « On … wrote: »), or the
     * separator a mail client puts above a forwarded original.
     */
    private const QUOTE_START = '/^\s*(?:>|-{2,}\s*(?:Original Message|Message d\'origine|Message original)'
        . '|(?:Le|On)\s.{0,300}(?:a écrit|wrote)\s*:\s*$)/u';

    /** The second half of an introduction a client wrapped over two lines. */
    private const QUOTE_START_SECOND_LINE = '/^\s*(?:a écrit|wrote)\s*:\s*$/u';

    /**
     * @return array{shown: string, more: string, quote_intro: string, quoted: string}
     */
    public static function of(string $text): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        $start = self::quoteStart($lines);
        $own = $start === null ? $lines : array_slice($lines, 0, $start);
        $quoted = $start === null ? [] : array_slice($lines, $start);

        // A message that is all quote — a bare forward — is shown whole:
        // folding everything would leave an empty bubble. So is a reply
        // written below or between the lines it quotes: folding from the
        // first quote would hide the words written after it.
        // Shown whole then, without « Lire la suite »: a long quote above a
        // short answer would otherwise push the answer behind it.
        $interleaved = self::writtenAfterTheQuote($quoted);
        if (trim(implode("\n", $own)) === '' || $interleaved) {
            $own = $lines;
            $quoted = [];
        }

        $own = self::trimmed($own);
        $shownLines = $interleaved ? count($own) : self::SHOWN_LINES;

        return [
            'shown' => implode("\n", array_slice($own, 0, $shownLines)),
            'more' => implode("\n", array_slice($own, $shownLines)),
            'quote_intro' => $quoted === [] ? '' : self::introOf($quoted),
            'quoted' => implode("\n", self::trimmed($quoted)),
        ];
    }

    /**
     * @param list<string> $lines
     */
    private static function quoteStart(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            if (preg_match(self::QUOTE_START, $line) === 1) {
                return $index;
            }
            $next = $lines[$index + 1] ?? null;
            if ($next !== null
                && preg_match('/^\s*(?:Le|On)\s/u', $line) === 1
                && preg_match(self::QUOTE_START_SECOND_LINE, $next) === 1
            ) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Whether a line after a `>` quote (or after the « … a écrit : » that
     * introduces one) is no longer quoted: the reply goes on below it. A
     * forwarded original (« Original Message ») is unquoted by nature and
     * folds whole.
     *
     * @param list<string> $quoted
     */
    private static function writtenAfterTheQuote(array $quoted): bool
    {
        if ($quoted === [] || preg_match('/^\s*-{2,}/u', $quoted[0]) === 1) {
            return false;
        }
        $rest = $quoted;
        if (!str_starts_with(trim($rest[0]), '>')) {
            array_shift($rest);
            if ($rest !== [] && preg_match(self::QUOTE_START_SECOND_LINE, $rest[0]) === 1) {
                array_shift($rest);
            }
        }
        foreach ($rest as $line) {
            if (trim($line) !== '' && !str_starts_with(ltrim($line), '>')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line that says whose words follow, when there is one; « Message
     * cité » for a bare `>` quote.
     *
     * @param list<string> $quoted
     */
    private static function introOf(array $quoted): string
    {
        $first = trim($quoted[0]);
        if (str_starts_with($first, '>')) {
            return 'Message cité';
        }
        $second = isset($quoted[1]) ? trim($quoted[1]) : '';

        return preg_match(self::QUOTE_START_SECOND_LINE, $second) === 1 ? $first . ' ' . $second : $first;
    }

    /**
     * Without the blank lines around it.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function trimmed(array $lines): array
    {
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }
        while ($lines !== [] && trim($lines[count($lines) - 1]) === '') {
            array_pop($lines);
        }

        return $lines;
    }
}
