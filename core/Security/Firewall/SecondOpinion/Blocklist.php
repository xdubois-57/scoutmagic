<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Security\Firewall\AddressRange;

/**
 * The CrowdSec list on this site's own disk (#2108, D4 a). Looked up here:
 * no address of a visitor leaves the site for it.
 *
 * One file of sorted, merged ranges — first and last address, 16 bytes each,
 * an IPv4 address in its IPv6 form — so that a lookup is a dozen reads
 * however long the list, and a new list replaces the old in one rename().
 * In front of them, the number of entries received and the date.
 */
final class Blocklist
{
    /** Past this, addresses have changed hands: a list no longer refreshed says nothing. */
    public const MAX_AGE_DAYS = 30;

    private const MAGIC = 'SMBL0001';
    private const HEADER_BYTES = 24;
    private const ADDRESS_BYTES = 16;
    private const RECORD_BYTES = 32;

    /** @param string $directory created on the first download */
    public function __construct(private string $directory)
    {
    }

    /** Whether the address is on the list; null when there is no usable list. */
    public function contains(string $address, \DateTimeImmutable $now): ?bool
    {
        $range = AddressRange::parse($address);
        $file = $range === null ? false : $this->open();
        if ($range === null || $file === false) {
            return null;
        }
        try {
            $header = self::readHeader($file);

            return $header === null || $header['at'] < $now->modify('-' . self::MAX_AGE_DAYS . ' days')
                ? null
                : self::search($file, $header['ranges'], $range->bounds()[0]);
        } finally {
            fclose($file);
        }
    }

    /** @return array{at: \DateTimeImmutable, entries: int, ranges: int}|null null when absent or damaged */
    public function header(): ?array
    {
        $file = $this->open();
        if ($file === false) {
            return null;
        }
        try {
            return self::readHeader($file);
        } finally {
            fclose($file);
        }
    }

    /** @return resource|false */
    private function open()
    {
        return is_file($this->path()) ? @fopen($this->path(), 'rb') : false;
    }

    /**
     * From the handle the ranges are then read with: a new list may take the
     * place of this one between the two.
     *
     * @param resource $file
     * @return array{at: \DateTimeImmutable, entries: int, ranges: int}|null
     */
    private static function readHeader($file): ?array
    {
        $header = (string) fread($file, self::HEADER_BYTES);
        if (strlen($header) !== self::HEADER_BYTES || !str_starts_with($header, self::MAGIC)) {
            return null;
        }
        /** @var array{at: int, entries: int, ranges: int} $values */
        $values = unpack('Jat/Nentries/Nranges', $header, strlen(self::MAGIC));
        if ((fstat($file)['size'] ?? null) !== self::HEADER_BYTES + $values['ranges'] * self::RECORD_BYTES) {
            return null;
        }

        return ['at' => (new \DateTimeImmutable())->setTimestamp($values['at'])] + $values;
    }

    /** One range as the file holds it. Strings, not objects: a list may have 300 000 of them. */
    public static function record(AddressRange $range): string
    {
        return implode('', $range->bounds());
    }

    /** @param non-empty-list<string> $records of record() */
    public function replace(array $records, \DateTimeImmutable $at): void
    {
        $entries = count($records);
        $ranges = self::merge($records);
        $content = self::MAGIC
            . pack('JNN', $at->getTimestamp(), $entries, intdiv(strlen($ranges), self::RECORD_BYTES))
            . $ranges;
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('The firewall list directory could not be created.');
        }
        $temporary = $this->path() . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $this->path())) {
            @unlink($temporary);
            throw new \RuntimeException('The firewall list could not be written.');
        }
    }

    /** False when the file is still there. */
    public function remove(): bool
    {
        clearstatcache(true, $this->path());

        return !is_file($this->path()) || @unlink($this->path());
    }

    private function path(): string
    {
        return $this->directory . '/crowdsec.bin';
    }

    /**
     * The last range that starts at or before the address decides: they are
     * sorted and never overlap.
     *
     * @param resource $file
     */
    private static function search($file, int $ranges, string $address): ?bool
    {
        $low = 0;
        $high = $ranges - 1;
        $end = '';
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            fseek($file, self::HEADER_BYTES + $middle * self::RECORD_BYTES);
            $record = (string) fread($file, self::RECORD_BYTES);
            if (strlen($record) !== self::RECORD_BYTES) {
                return null;
            }
            if (strcmp(substr($record, 0, self::ADDRESS_BYTES), $address) > 0) {
                $high = $middle - 1;
                continue;
            }
            $end = substr($record, self::ADDRESS_BYTES);
            $low = $middle + 1;
        }

        return $end !== '' && strcmp($address, $end) <= 0;
    }

    /**
     * Sorted, and those that overlap made one: search() relies on both.
     *
     * @param non-empty-list<string> $records
     */
    private static function merge(array $records): string
    {
        sort($records, SORT_STRING);
        $merged = '';
        $start = substr($records[0], 0, self::ADDRESS_BYTES);
        $end = substr($records[0], self::ADDRESS_BYTES);
        foreach ($records as $record) {
            $nextStart = substr($record, 0, self::ADDRESS_BYTES);
            $nextEnd = substr($record, self::ADDRESS_BYTES);
            if (strcmp($nextStart, $end) > 0) {
                $merged .= $start . $end;
                [$start, $end] = [$nextStart, $nextEnd];
            } elseif (strcmp($nextEnd, $end) > 0) {
                $end = $nextEnd;
            }
        }

        return $merged . $start . $end;
    }
}
