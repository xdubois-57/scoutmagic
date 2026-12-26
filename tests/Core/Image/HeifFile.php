<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Image;

/**
 * HEIF containers written box by box, to say what a real encoder never
 * writes: the pictures themselves are a few meaningless bytes.
 */
final class HeifFile
{
    /**
     * @param list<array{type: string, size: array{0: int, 1: int},
     *     grid?: array{rows: int, columns: int, output: array{0: int, 1: int}, tiles: list<int>}}> $items
     *     numbered from 1, in order
     */
    public static function of(array $items): string
    {
        $box = static fn(string $type, string $payload): string => pack('N', 8 + strlen($payload)) . $type . $payload;
        $full = static fn(string $type, int $version, string $payload): string
            => $box($type, chr($version) . "\0\0\0" . $payload);

        $infe = $iref = $data = $properties = $associations = '';
        $extents = [];
        $announced = [];
        foreach ($items as $index => $item) {
            $id = $index + 1;
            $infe .= $full('infe', 2, pack('nn', $id, 0) . $item['type'] . "\0");
            $property = array_search($item['size'], $announced, true);
            if ($property === false) {
                $property = count($announced);
                $announced[] = $item['size'];
                $properties .= $full('ispe', 0, pack('NN', ...$item['size']));
            }
            $associations .= pack('n', $id) . "\x01" . chr($property + 1);
            $content = str_repeat("\0", 16);
            if (isset($item['grid'])) {
                $grid = $item['grid'];
                $content = "\0\x01" . chr($grid['rows'] - 1) . chr($grid['columns'] - 1)
                    . pack('NN', ...$grid['output']);
                $iref .= $box('dimg', pack('nn', $id, count($grid['tiles'])) . pack('n*', ...$grid['tiles']));
            }
            $extents[$id] = [strlen($data), strlen($content)];
            $data .= $content;
        }

        $meta = static function (int $offset) use (
            $box,
            $full,
            $extents,
            $items,
            $infe,
            $iref,
            $properties,
            $associations
        ): string {
            $iloc = "\x44\x00" . pack('n', count($extents));
            foreach ($extents as $id => [$at, $length]) {
                $iloc .= pack('nnnNN', $id, 0, 1, $offset + $at, $length);
            }

            return $full(
                'meta',
                0,
                $full('hdlr', 0, pack('N', 0) . 'pict' . str_repeat("\0", 13))
                    . $full('pitm', 0, pack('n', 1))
                    . $full('iloc', 0, $iloc)
                    . $full('iinf', 0, pack('n', count($items)) . $infe)
                    . ($iref === '' ? '' : $full('iref', 0, $iref))
                    . $box('iprp', $box('ipco', $properties)
                        . $full('ipma', 0, pack('N', count($items)) . $associations))
            );
        };
        $ftyp = $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');

        return $ftyp . $meta(strlen($ftyp) + strlen($meta(0)) + 8) . $box('mdat', $data);
    }

    /**
     * What a phone writes: a grid, its tiles, a thumbnail.
     *
     * @param array{0: int, 1: int} $size
     */
    public static function phonePhoto(array $size, int $rows, int $columns, int $tile = 512): string
    {
        $tiles = $rows * $columns;
        $items = [[
            'type' => 'grid',
            'size' => $size,
            'grid' => ['rows' => $rows, 'columns' => $columns, 'output' => $size, 'tiles' => range(2, $tiles + 1)],
        ]];
        for ($i = 0; $i < $tiles; $i++) {
            $items[] = ['type' => 'hvc1', 'size' => [$tile, $tile]];
        }
        $items[] = ['type' => 'hvc1', 'size' => [320, 240]];

        return self::of($items);
    }

    /** 65 536 copies of one tile behind an announced 40×40 pixels. */
    public static function gridLargerThanAnnounced(): string
    {
        return self::of([
            ['type' => 'grid', 'size' => [40, 40], 'grid' => [
                'rows' => 256, 'columns' => 256, 'output' => [131072, 131072], 'tiles' => array_fill(0, 65535, 2),
            ]],
            ['type' => 'hvc1', 'size' => [512, 512]],
        ]);
    }

    /** Grids of 40×40 announced pixels, each over a tile of 49 megapixels of its own. */
    public static function manyGridsOfLargeTiles(int $grids): string
    {
        $items = [];
        for ($i = 0; $i < $grids; $i++) {
            $items[] = ['type' => 'grid', 'size' => [40, 40], 'grid' => [
                'rows' => 1, 'columns' => 1, 'output' => [40, 40], 'tiles' => [$grids + $i + 1],
            ]];
        }

        return self::of(array_merge(
            $items,
            array_fill(0, $grids, ['type' => 'hvc1', 'size' => [7000, 7000]])
        ));
    }

    /**
     * Tables written to be read, not to describe a picture: they come before
     * anything says how many images there are.
     *
     * @param string $table « references », « sizes », « extents » or « grids »
     */
    public static function endlessTable(string $table, int $extents = 0): string
    {
        $box = static fn(string $type, string $payload): string => pack('N', 8 + strlen($payload)) . $type . $payload;
        $entries = match ($table) {
            'references' => $box('iref', "\0\0\0\0" . implode('', array_map(
                static fn(int $id): string => $box('dimg', pack('nn', $id, 60_000) . str_repeat("\0\x02", 60_000)),
                range(1, 60)
            ))),
            // Its reading ends just under the bound, its checking passes it.
            'grids' => $box('iinf', "\0\0\0\0" . pack('n', 1)
                . $box('infe', "\x02\0\0\0" . pack('nn', 1, 0) . "grid\0"))
                . $box('iprp', $box('ipco', $box('ispe', pack('NNN', 0, 40, 40)))
                    . $box('ipma', "\0\0\0\0" . pack('N', 1) . pack('n', 1) . "\x01\x01"))
                . $box('idat', "\0\0\0\0" . pack('nn', 40, 40))
                . $box('iloc', "\x01\0\0\0\x44\0" . pack('n', 3) . pack('nnnnNN', 1, 1, 0, 1, 0, 8)
                    . pack('nnnn', 2, 0, 0, 50_000) . str_repeat("\0", 8 * 50_000)
                    . pack('nnnn', 3, 0, 0, $extents) . str_repeat("\0", 8 * $extents)),
            'sizes' => $box('iprp', $box('ipco', $box('ispe', pack('NNN', 0, 40, 40)))
                . $box('ipma', "\x01\0\0\0" . pack('N', 1_000_000) . implode('', array_map(
                    static fn(int $id): string => pack('N', $id) . "\x01\x01",
                    range(1, 1_000_000)
                )))),
            // Extents of no bytes at all: the same place is read 65 535 times.
            'extents' => $box('iloc', "\0\0\0\0\0\0" . pack('n', 60_000)
                . str_repeat(pack('nnn', 1, 0, 65_535), 60_000)),
            default => throw new \InvalidArgumentException($table),
        };

        return $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . $box('meta', "\0\0\0\0" . $entries);
    }

    /** An ordinary image first, or last, and one of 90 megapixels beside it. */
    public static function oneImageTooLarge(bool $last): string
    {
        $small = ['type' => 'hvc1', 'size' => [40, 40]];
        $large = ['type' => 'hvc1', 'size' => [10000, 9000]];

        return self::of($last ? [$small, $large] : [$large, $small]);
    }
}
