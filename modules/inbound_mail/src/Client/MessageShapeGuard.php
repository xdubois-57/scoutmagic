<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Client;

/**
 * Whether the mail library may be handed a message at all (issue #2102).
 *
 * `webklex/php-imap` bounds nothing of its own: it copies a body once per
 * level of nesting and once per line of each part's header, splits a header
 * character by character, and compares recipients with one another. A few
 * hundred kilobytes written for it exhaust the host's memory, which no
 * `catch` sees, or keep the scheduler for minutes. And it parses a message
 * whole, the moment it is given one.
 *
 * So the message is walked here first, the way the library will walk it —
 * the same boundary expression, the same end of header — but by position
 * in the string, without copying it. What the library would do is added up
 * on the way, and the walk stops at the first ceiling passed.
 *
 * The ceilings are far above what mail clients write: an ordinary message
 * nests three levels and has a dozen parts.
 */
final class MessageShapeGuard
{
    /** One header block. A long chain of relays and signatures is some 20 KB. */
    public const MAX_HEADER_BYTES = 128 * 1024;

    /** Every header block of the message together. */
    private const MAX_ALL_HEADER_BYTES = 1024 * 1024;

    private const MAX_HEADER_LINES = 10_000;

    /** `;` in the header blocks: one per parameter, continuations included. */
    private const MAX_PARAMETERS = 5_000;

    /**
     * The library's work on addresses grows with the square of their
     * number: 5 000 recipients in one block take it a third of a second,
     * 30 000 took thirteen.
     */
    private const MAX_ADDRESS_WORK = 25_000_000;

    /**
     * Words in the header blocks. The library decodes a displayed name word
     * by word, an empty one included, a third of a millisecond each.
     */
    private const MAX_WORDS = 10_000;

    /** A date the library cannot read costs it the square of its length. */
    private const MAX_DATE_BYTES = 1_000;

    private const MAX_DEPTH = 10;

    private const MAX_PARTS = 500;

    /** What the library copies to find where each part's header ends. */
    private const MAX_COPIED_BYTES = 2_000_000_000;

    /**
     * What parsing holds at its peak, measured: 4 bytes for one of message,
     * and 3 more for each level that byte is nested in. An attachment is
     * then decoded and stored, which at one level is what weighs most.
     */
    private const MEMORY_PER_BYTE = 4.2;
    private const MEMORY_PER_NESTED_BYTE = 3.0;
    private const MEMORY_TO_STORE_A_BYTE = 8.5;

    /** How deep a mail client puts an attachment: « related » in « mixed ». */
    private const ORDINARY_DEPTH = 2;

    /** Room left for storing what was parsed. */
    private const MEMORY_RESERVE = 8 * 1024 * 1024;

    /** What a pass holds before it reads a message. */
    private const MEMORY_OF_A_PASS = 25 * 1024 * 1024;

    private int $headerBytes = 0;
    private int $headerLines = 0;
    private int $parameters = 0;
    private int $addressWork = 0;
    private int $words = 0;
    private int $parts = 0;
    private int $copied = 0;

    private function __construct(private string $body)
    {
    }

    /** Whether this header block alone is too much, before any body is fetched. */
    public static function refusesHeader(string $header): bool
    {
        return !(new self(''))->acceptsHeader($header);
    }

    /**
     * @param int|null $availableMemory bytes this process may still allocate;
     *        null reads `memory_limit`
     */
    public static function refuses(string $header, string $body, ?int $availableMemory = null): bool
    {
        $walk = new self($body);
        if (!$walk->acceptsHeader($header)) {
            return true;
        }
        $boundary = self::boundary($header);
        $nested = $boundary === null
            ? strlen($body) * self::MEMORY_PER_NESTED_BYTE
            : $walk->pieces($boundary, 0, strlen($body), 1);
        if ($nested === null) {
            return true;
        }

        $needed = self::MEMORY_RESERVE + max(
            strlen($body) * self::MEMORY_TO_STORE_A_BYTE,
            strlen($body) * self::MEMORY_PER_BYTE + $nested
        );
        // The body is in memory already, and is part of what is needed.
        $available = $availableMemory ?? self::availableMemory(strlen($body));

        // Only what is large enough to matter: with next to nothing left,
        // an ordinary message must still be tried rather than refused.
        return $available !== null && strlen($body) > 1024 * 1024 && $needed > $available;
    }

    /**
     * The largest message this process can still parse, never under a
     * megabyte: what is set above it is not fetched either (issue #2102).
     */
    public static function largestReadableBytes(?int $availableMemory = null): int
    {
        $available = $availableMemory ?? self::availableMemory(0);
        if ($available === null) {
            return PHP_INT_MAX;
        }

        return max(1024 * 1024, (int) (($available - self::MEMORY_RESERVE) / self::MEMORY_TO_STORE_A_BYTE));
    }

    /**
     * The largest setting this memory limit honours for a message built as
     * mail clients build them, in megabytes; null when there is no limit.
     * What the setting's page warns from.
     */
    public static function advisedMegabytes(string $memoryLimit): ?int
    {
        $limit = ini_parse_quantity($memoryLimit);
        if ($limit <= 0) {
            return null;
        }
        $perByte = self::MEMORY_PER_BYTE + self::ORDINARY_DEPTH * self::MEMORY_PER_NESTED_BYTE;

        return max(1, intdiv(
            (int) (($limit - self::MEMORY_OF_A_PASS - self::MEMORY_RESERVE) / $perByte),
            1024 * 1024
        ));
    }

    /** Bytes `memory_limit` leaves this process, null when it has none. */
    private static function availableMemory(int $alreadyCounted): ?int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 ? null : $limit - memory_get_usage() + $alreadyCounted;
    }

    /**
     * The library's own reading of a boundary: the first `boundary=`
     * anywhere in the block, up to a `;`, whatever header it stands in,
     * then rid of the same strings in the same order. Two of them are a
     * backslash and a letter: read otherwise, the walk looks for a line the
     * body does not have, and passes what the library then descends into.
     */
    public static function boundary(string $header): ?string
    {
        if (preg_match('/boundary=(.*?(?=;)|(.*))/i', $header, $matches) !== 1) {
            return null;
        }

        return str_replace(['"', '\r', '\n', "\n", "\r", ';', '\s'], '', $matches[1]);
    }

    private function acceptsHeader(string $header): bool
    {
        $commas = substr_count($header, ',');
        $this->headerBytes += strlen($header);
        $this->headerLines += substr_count($header, "\n");
        $this->parameters += substr_count($header, ';');
        $this->addressWork += $commas * $commas;
        // A fold reads as a space, a tab after it included.
        $this->words += substr_count($header, ' ') + substr_count($header, "\r\n\t");

        return strlen($header) <= self::MAX_HEADER_BYTES
            && $this->headerBytes <= self::MAX_ALL_HEADER_BYTES
            && $this->headerLines <= self::MAX_HEADER_LINES
            && $this->parameters <= self::MAX_PARAMETERS
            && $this->addressWork <= self::MAX_ADDRESS_WORK
            && $this->words <= self::MAX_WORDS
            && !self::hasEndlessDate($header);
    }

    private static function hasEndlessDate(string $header): bool
    {
        // Unfolded and split as the library does.
        foreach (explode("\r\n", (string) preg_replace("/\r\n\s/", ' ', $header)) as $line) {
            if (strlen($line) > self::MAX_DATE_BYTES && preg_match('/^\s*date\s*:/i', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * What stands between two boundary lines, each read as a part.
     *
     * @return float|null what the deepest one adds to the peak, null when refused
     */
    private function pieces(string $boundary, int $start, int $end, int $depth): ?float
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $delimiter = '--' . $boundary;
        $heaviest = 0.0;
        $at = $start;
        do {
            $found = strpos($this->body, $delimiter, $at);
            // A part without its delimiter is searched to the end of the
            // message: that counts too.
            $this->copied += ($found === false ? strlen($this->body) : $found) - $at;
            if ($this->copied > self::MAX_COPIED_BYTES) {
                return null;
            }
            $stop = $found === false || $found > $end ? $end : $found;
            // The library drops two characters, the end of the delimiter's line.
            $piece = min($at + 2, $stop);
            $length = $stop - $piece;
            if ($length > 0 && !($length === 2 && in_array(substr($this->body, $piece, 2), ['--', "\r\n"], true))) {
                $weight = $this->part($piece, $stop, $depth);
                if ($weight === null) {
                    return null;
                }
                $heaviest = max($heaviest, $weight);
            }
            $at = $stop + strlen($delimiter);
        } while ($stop < $end && $at <= $end);

        return $heaviest + ($end - $start) * self::MEMORY_PER_NESTED_BYTE;
    }

    /** @return float|null what this part adds to the peak, null when refused */
    private function part(int $start, int $end, int $depth): ?float
    {
        if (++$this->parts > self::MAX_PARTS) {
            return null;
        }

        // The header ends at the first empty line, or never: then every
        // line is one, and each costs the library a copy of what follows.
        $at = $start;
        $lines = 0;
        while (($line = strpos($this->body, "\r\n", $at)) !== false && $line < $end && $line !== $at) {
            $at = $line + 2;
            $this->copied += $end - $at;
            if (++$lines > self::MAX_HEADER_LINES || $this->copied > self::MAX_COPIED_BYTES
                || $at - $start > self::MAX_HEADER_BYTES) {
                return null;
            }
        }

        $header = substr($this->body, $start, $at - $start);
        if (!$this->acceptsHeader($header)) {
            return null;
        }
        $boundary = self::boundary($header);

        return $boundary === null
            ? ($end - $at) * self::MEMORY_PER_NESTED_BYTE
            : $this->pieces($boundary, $at, $end, $depth + 1);
    }
}
