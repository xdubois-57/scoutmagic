<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Image;

/**
 * What an HEIC file would really cost to decode, read from its boxes and
 * without decoding anything (issue #2102).
 *
 * The size a header-only read gives is a **declaration** (`ispe`). A phone's
 * photo is a grid of tiles, whose own description says how many are decoded:
 * a file of two kilobytes can announce 40×40 pixels and assemble 65 536
 * copies of one tile. Its files can also carry several images, all of them
 * decoded, of which only one was ever measured. So every image of the file
 * is read here, each grid is held to what it announces, and a file that
 * cannot be followed is refused: guessing is what let it through.
 *
 * It bounds what the file says. What the video stream inside a tile says is
 * only known to the decoder, which is why the decoding itself runs in a
 * child process ({@see PhotoNormalizer}).
 */
final class HeifStructure
{
    /** A 48-megapixel phone photo has some 200 tiles, plus its previews. */
    private const MAX_ITEMS = 2000;

    /**
     * Numbers read in the whole file. This runs in the caller's process, and
     * a table may be long, name images that do not exist, or hold entries of
     * no bytes that are read without end; a photo of 200 tiles takes some
     * 2 400, one of 1 900 tiles some 23 000.
     */
    private const MAX_READS = 200_000;

    /** Tiles overlap the photo's edge; more than a quarter over is not a photo. */
    private const MAX_TILED_PIXELS = 62_500_000;

    /** Every image the decoder reads, previews and gain maps included. */
    private const MAX_TOTAL_PIXELS = 100_000_000;

    /** Item types that hold no picture. */
    private const NOT_IMAGES = ['Exif', 'mime', 'uri ', 'tmap'];

    /** @var array<int, string> item id => type */
    private array $types = [];

    /** @var array<int, array{0: int, 1: int}> item id => announced size */
    private array $sizes = [];

    /** @var array<int, list<int>> derived item id => the items it is made of */
    private array $madeOf = [];

    /** @var array<int, array{0: int, 1: int}> item id => offset and length of its data */
    private array $data = [];

    private int $reads = 0;

    private function __construct(private string $bytes)
    {
    }

    /**
     * @throws PhotoNormalizationException when the file is too large, says
     *         two different things, or cannot be followed
     */
    public static function assertDecodable(string $bytes): void
    {
        $file = new self($bytes);
        try {
            $file->read();
        } catch (\UnexpectedValueException $e) {
            throw new PhotoNormalizationException(PhotoNormalizer::UNREADABLE, 0, $e);
        }
        $file->check();
    }

    private function check(): void
    {
        // Items counted through a grid: its tiles, and itself.
        $counted = [];
        $total = 0;
        foreach ($this->types as $id => $type) {
            if (in_array($type, self::NOT_IMAGES, true)) {
                continue;
            }
            [$width, $height] = $this->sizes[$id] ?? [0, 0];
            if ($width < 1 || $height < 1 || $type === 'iovl') {
                // No announced size, or an overlay, which no phone writes.
                throw new PhotoNormalizationException(PhotoNormalizer::UNREADABLE);
            }
            self::assertPixels($width, $height, ImageDimensionGuard::MAX_PIXELS);
            if ($type === 'grid') {
                // What the grid decodes, never the size it announces: many
                // small ones could each hide a large tile. A tile two grids
                // share is decoded for each.
                $total += $this->checkGrid($id, $width, $height);
                $counted[$id] = true;
                foreach ($this->madeOf[$id] as $tile) {
                    $counted[$tile] = true;
                }
            }
        }
        foreach ($this->sizes as $id => [$width, $height]) {
            $total += isset($counted[$id]) ? 0 : $width * $height;
        }
        if ($this->sizes === [] || $total > self::MAX_TOTAL_PIXELS) {
            throw new PhotoNormalizationException(PhotoNormalizer::UNREADABLE);
        }
    }

    /**
     * The grid's own description, against the announced size and its tiles.
     *
     * @return int the pixels its tiles hold together
     */
    private function checkGrid(int $id, int $width, int $height): int
    {
        $refused = new PhotoNormalizationException(PhotoNormalizer::UNREADABLE);
        [$offset, $length] = $this->data[$id] ?? [0, 0];
        if ($length < 8) {
            throw $refused;
        }
        $wide = (ord($this->bytes[$offset + 1]) & 1) === 1;
        if ($length < ($wide ? 12 : 8)) {
            throw $refused;
        }
        $rows = ord($this->bytes[$offset + 2]) + 1;
        $columns = ord($this->bytes[$offset + 3]) + 1;
        $size = $wide ? 4 : 2;
        $outputWidth = $this->number($offset + 4, $size);
        $outputHeight = $this->number($offset + 4 + $size, $size);

        $parts = $this->madeOf[$id] ?? [];
        if ($outputWidth !== $width || $outputHeight !== $height || count($parts) !== $rows * $columns) {
            throw $refused;
        }
        $pixels = 0;
        foreach (array_count_values($parts) as $tile => $times) {
            // A grid of grids multiplies without end; a tile is a picture.
            if (($this->types[$tile] ?? 'grid') === 'grid') {
                throw $refused;
            }
            [$tileWidth, $tileHeight] = $this->sizes[$tile] ?? [0, 0];
            if ($tileWidth * $columns < $width || $tileHeight * $rows < $height) {
                throw $refused;
            }
            self::assertPixels($tileWidth * $columns, $tileHeight * $rows, self::MAX_TILED_PIXELS);
            $pixels += $times * $tileWidth * $tileHeight;
        }

        return $pixels;
    }

    private static function assertPixels(int $width, int $height, int $most): void
    {
        // Divided, not multiplied: two 32-bit sizes can overflow an int.
        if ($width > intdiv($most, $height)) {
            throw new PhotoNormalizationException(sprintf(
                'Image trop grande (%d×%d pixels) : la limite est de %d mégapixels.',
                $width,
                $height,
                intdiv(ImageDimensionGuard::MAX_PIXELS, 1_000_000)
            ));
        }
    }

    private function read(): void
    {
        $meta = null;
        foreach ($this->boxes(0, strlen($this->bytes)) as [$type, $start, $end]) {
            if ($type === 'meta') {
                // One only: with two, this and the decoder could read different ones.
                if ($meta !== null) {
                    throw new \UnexpectedValueException('two meta boxes');
                }
                $meta = [$start + 4, $end];
            }
        }
        if ($meta === null) {
            throw new \UnexpectedValueException('no meta box');
        }

        $idat = null;
        $locations = null;
        $seen = [];
        foreach ($this->boxes($meta[0], $meta[1]) as [$type, $start, $end]) {
            if (isset($seen[$type]) && in_array($type, ['iinf', 'iref', 'iprp', 'iloc', 'idat'], true)) {
                throw new \UnexpectedValueException('a doubled box');
            }
            $seen[$type] = true;
            match ($type) {
                'iinf' => $this->readTypes($start, $end),
                'iref' => $this->readReferences($start, $end),
                'iprp' => $this->readSizes($start, $end),
                'iloc' => $locations = [$start, $end],
                'idat' => $idat = [$start, $end],
                default => null,
            };
        }
        if ($locations === null) {
            throw new \UnexpectedValueException('no iloc box');
        }
        $this->readLocations($locations[0], $locations[1], $idat);
    }

    private function readTypes(int $start, int $end): void
    {
        $version = $this->number($start, 1);
        foreach ($this->boxes($start + ($version === 0 ? 6 : 8), $end) as [$type, $from, $to]) {
            if ($type !== 'infe') {
                continue;
            }
            $infeVersion = $this->number($from, 1);
            if ($infeVersion < 2) {
                throw new \UnexpectedValueException('an item without a type');
            }
            $idSize = $infeVersion === 2 ? 2 : 4;
            if ($from + 4 + $idSize + 6 > $to || count($this->types) >= self::MAX_ITEMS) {
                throw new \UnexpectedValueException('too many items');
            }
            $this->types[$this->number($from + 4, $idSize)] = substr($this->bytes, $from + 4 + $idSize + 2, 4);
        }
    }

    private function readReferences(int $start, int $end): void
    {
        $idSize = $this->number($start, 1) === 0 ? 2 : 4;
        foreach ($this->boxes($start + 4, $end) as [$type, $from, $to]) {
            if ($type !== 'dimg') {
                continue;
            }
            $id = $this->number($from, $idSize);
            $count = $this->number($from + $idSize, 2);
            if (isset($this->madeOf[$id]) || $from + $idSize + 2 + $count * $idSize > $to) {
                throw new \UnexpectedValueException('a reference list that does not fit');
            }
            $this->madeOf[$id] = [];
            for ($i = 0; $i < $count; $i++) {
                $this->madeOf[$id][] = $this->number($from + $idSize + 2 + $i * $idSize, $idSize);
            }
        }
    }

    private function readSizes(int $start, int $end): void
    {
        $announced = [];
        $associations = [];
        foreach ($this->boxes($start, $end) as [$type, $from, $to]) {
            if ($type === 'ipma') {
                $associations[] = [$from, $to];
            }
            if ($type !== 'ipco') {
                continue;
            }
            foreach ($this->boxes($from, $to) as $index => [$property, $at]) {
                if ($property === 'ispe') {
                    // Properties are numbered from 1.
                    $announced[$index + 1] = [$this->number($at + 4, 4), $this->number($at + 8, 4)];
                }
            }
        }
        foreach ($associations as [$at, $to]) {
            $idSize = $this->number($at, 1) === 0 ? 2 : 4;
            $wide = ($this->number($at + 1, 3) & 1) === 1;
            $entries = $this->number($at + 4, 4);
            $at += 8;
            for ($i = 0; $i < $entries && $at < $to; $i++) {
                $id = $this->number($at, $idSize);
                $count = $this->number($at + $idSize, 1);
                $at += $idSize + 1;
                for ($j = 0; $j < $count; $j++) {
                    $property = $this->number($at, $wide ? 2 : 1) & ($wide ? 0x7FFF : 0x7F);
                    $at += $wide ? 2 : 1;
                    if (!isset($announced[$property])) {
                        continue;
                    }
                    if (isset($this->sizes[$id]) && $this->sizes[$id] !== $announced[$property]) {
                        throw new \UnexpectedValueException('an image announced at two sizes');
                    }
                    $this->sizes[$id] = $announced[$property];
                }
            }
        }
    }

    /** @param array{0: int, 1: int}|null $idat */
    private function readLocations(int $start, int $end, ?array $idat): void
    {
        $version = $this->number($start, 1);
        $sizes = $this->number($start + 4, 2);
        $offsetSize = $sizes >> 12;
        $lengthSize = ($sizes >> 8) & 15;
        $baseSize = ($sizes >> 4) & 15;
        $indexSize = $version === 0 ? 0 : $sizes & 15;
        $idSize = $version < 2 ? 2 : 4;
        $count = $this->number($start + 6, $idSize);
        $at = $start + 6 + $idSize;
        for ($i = 0; $i < $count && $at < $end; $i++) {
            $id = $this->number($at, $idSize);
            $at += $idSize;
            $method = 0;
            if ($version > 0) {
                $method = $this->number($at, 2) & 15;
                $at += 2;
            }
            $base = $this->number($at + 2, $baseSize);
            $at += 2 + $baseSize;
            $extents = $this->number($at, 2);
            $at += 2;
            for ($j = 0; $j < $extents && $at < $end; $j++) {
                $at += $indexSize;
                $offset = $base + $this->number($at, $offsetSize);
                $length = $this->number($at + $offsetSize, $lengthSize);
                $at += $offsetSize + $lengthSize;
                if (($this->types[$id] ?? '') !== 'grid') {
                    continue;
                }
                // A grid's description is a dozen bytes, in one piece.
                $limit = strlen($this->bytes);
                if ($method === 1 && $idat !== null) {
                    $offset += $idat[0];
                    $limit = $idat[1];
                }
                if ($method > 1 || $extents !== 1 || $offset + $length > $limit) {
                    throw new \UnexpectedValueException('a grid that is not where it says');
                }
                $this->data[$id] = [$offset, $length];
            }
        }
    }

    /**
     * The boxes between two offsets.
     *
     * @return list<array{0: string, 1: int, 2: int}> type, content start, content end
     */
    private function boxes(int $start, int $end): array
    {
        $boxes = [];
        while ($start < $end) {
            $size = $this->number($start, 4);
            $type = substr($this->bytes, $start + 4, 4);
            $header = 8;
            if ($size === 1) {
                $size = $this->number($start + 8, 8);
                $header = 16;
            } elseif ($size === 0) {
                $size = $end - $start;
            }
            if ($size < $header || $size > $end - $start || count($boxes) > 2 * self::MAX_ITEMS) {
                throw new \UnexpectedValueException('a box that does not fit');
            }
            $boxes[] = [$type, $start + $header, $start + $size];
            $start += $size;
        }

        return $boxes;
    }

    /** A big-endian number of $size bytes. */
    private function number(int $offset, int $size): int
    {
        if ($offset < 0 || $offset + $size > strlen($this->bytes)) {
            throw new \UnexpectedValueException('past the end of the file');
        }
        if (++$this->reads > self::MAX_READS) {
            throw new \UnexpectedValueException('a table without end');
        }
        $value = 0;
        for ($i = 0; $i < $size; $i++) {
            $value = ($value << 8) | ord($this->bytes[$offset + $i]);
        }
        if ($value < 0) {
            throw new \UnexpectedValueException('a number too large');
        }

        return $value;
    }
}
