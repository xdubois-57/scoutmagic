<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Image;

use Core\Image\HeifStructure;
use Core\Image\PhotoNormalizationException;
use Core\Image\PhotoNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** An HEIC file is judged by all it would decode, not by the size it announces (issue #2102). */
final class HeifStructureTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function photos(): array
    {
        return [
            'a single picture' => [HeifFile::of([['type' => 'hvc1', 'size' => [4000, 3000]]])],
            '12 megapixels, in tiles' => [HeifFile::phonePhoto([4032, 3024], 6, 8)],
            // The tiles alone cover 50.3 megapixels, past the photo's own ceiling.
            '48 megapixels, in tiles' => [HeifFile::phonePhoto([8064, 6048], 12, 16)],
        ];
    }

    #[DataProvider('photos')]
    public function testAPhonesPhotoIsAccepted(string $bytes): void
    {
        HeifStructure::assertDecodable($bytes);

        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{0: string}> */
    public static function lies(): array
    {
        $tile = ['type' => 'hvc1', 'size' => [512, 512]];
        $grid = static fn(array $size, int $rows, int $columns, array $output, array $tiles): array => [
            'type' => 'grid',
            'size' => $size,
            'grid' => ['rows' => $rows, 'columns' => $columns, 'output' => $output, 'tiles' => $tiles],
        ];
        $picture = HeifFile::of([$tile]);

        return [
            'a grid larger than announced' => [HeifFile::gridLargerThanAnnounced()],
            'the last image too large' => [HeifFile::oneImageTooLarge(true)],
            'the first image too large' => [HeifFile::oneImageTooLarge(false)],
            'one tile announced small, repeated' => [
                HeifFile::of([$grid([40, 40], 100, 100, [40, 40], array_fill(0, 10000, 2)), $tile]),
            ],
            'fewer tiles than rows and columns' => [HeifFile::of([$grid([1024, 512], 1, 2, [1024, 512], [2]), $tile])],
            'a grid made of itself' => [HeifFile::of([$grid([512, 512], 1, 1, [512, 512], [1])])],
            'a grid whose tiles do not exist' => [HeifFile::of([$grid([512, 512], 1, 1, [512, 512], [9])])],
            'an image of no size' => [HeifFile::of([['type' => 'hvc1', 'size' => [0, 512]]])],
            'an overlay' => [HeifFile::of([['type' => 'iovl', 'size' => [512, 512]]])],
            'many images that fit one by one' => [
                HeifFile::of(array_fill(0, 3, ['type' => 'hvc1', 'size' => [7000, 7000]])),
            ],
            'many small grids over large tiles' => [HeifFile::manyGridsOfLargeTiles(3)],
            'one tile in many small grids' => [HeifFile::of([
                $grid([40, 40], 1, 1, [40, 40], [4]),
                $grid([40, 40], 1, 1, [40, 40], [4]),
                $grid([40, 40], 1, 1, [40, 40], [4]),
                ['type' => 'hvc1', 'size' => [7000, 7000]],
            ])],
            'two descriptions' => [$picture . substr($picture, 24)],
            'cut short' => [substr($picture, 0, 120)],
            'empty' => [''],
        ];
    }

    #[DataProvider('lies')]
    public function testAFileThatWouldDecodeMoreThanItSaysIsRefused(string $bytes): void
    {
        $this->expectException(PhotoNormalizationException::class);

        HeifStructure::assertDecodable($bytes);
    }

    /** The tables are read in this process: a few megabytes of them cost next to nothing. */
    #[TestWith(['references'])]
    #[TestWith(['sizes'])]
    #[TestWith(['extents'])]
    public function testATableWithoutEndIsNotReadToItsEnd(string $table): void
    {
        $bytes = HeifFile::endlessTable($table);
        memory_reset_peak_usage();
        $held = memory_get_usage();
        $started = microtime(true);

        try {
            HeifStructure::assertDecodable($bytes);
            $this->fail('The file must be refused.');
        } catch (PhotoNormalizationException) {
            $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $held);
            $this->assertLessThan(1.0, microtime(true) - $started);
        }
    }

    /**
     * Wherever the reading stops, in the tables or in the check that follows
     * them, the photo is refused in words: callers catch nothing else.
     */
    public function testTheBoundIsAnsweredInWordsWhereverItIsMet(): void
    {
        $refused = 0;
        // Two reads an extent: one of these ends in the grid's check.
        for ($extents = 49_960; $extents < 50_000; $extents++) {
            try {
                HeifStructure::assertDecodable(HeifFile::endlessTable('grids', $extents));
            } catch (PhotoNormalizationException) {
                $refused++;
            }
        }

        $this->assertSame(40, $refused);
    }

    /** The sentence names the limit that was passed: the tiles have their own. */
    public function testTheSentenceNamesTheLimitThatWasPassed(): void
    {
        $this->expectException(PhotoNormalizationException::class);
        $this->expectExceptionMessage('Image trop grande (8192×8192 pixels) : la limite est de 62 mégapixels.');

        HeifStructure::assertDecodable(HeifFile::phonePhoto([7000, 7000], 16, 16));
    }

    /** Refused from its boxes: nothing is decoded, here or in a child. */
    public function testALyingFileCostsNoMemoryToRefuse(): void
    {
        if (!PhotoNormalizer::serverReadsHeic()) {
            $this->markTestSkipped('This server\'s ImageMagick does not read HEIC.');
        }
        $files = [
            HeifFile::gridLargerThanAnnounced(), HeifFile::oneImageTooLarge(true), HeifFile::oneImageTooLarge(false),
        ];
        // libheif allocates outside PHP: the process is what is measured.
        $before = self::residentMegabytes();
        $refused = 0;
        foreach ([null, ''] as $phpBinary) {
            foreach ($files as $bytes) {
                try {
                    PhotoNormalizer::forThisServer($phpBinary)->normalize($bytes);
                } catch (PhotoNormalizationException) {
                    $refused++;
                }
            }
        }

        $this->assertSame(6, $refused);
        $this->assertLessThan(40, self::residentMegabytes() - $before);
    }

    /** The most this process has held, everything included. */
    private static function residentMegabytes(): float
    {
        return getrusage()['ru_maxrss'] / 1024;
    }
}
