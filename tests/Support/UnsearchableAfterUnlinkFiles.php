<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A stream wrapper where the file is there, `unlink()` fails, and the
 * directory stops being searchable right after — so that the file then
 * answers « no such file » while its bytes stay (issue #1705). Root runs the
 * tests, where a permission bit stops nothing.
 */
final class UnsearchableAfterUnlinkFiles
{
    public const SCHEME = 'smvanishing';

    /** @var resource|null set by PHP */
    public $context;

    private static bool $searchable = true;

    /** Registers the scheme once, resets the state and returns the root. */
    public static function root(): string
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        self::$searchable = true;

        return self::SCHEME . '://root';
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $isRoot = $path === self::SCHEME . '://root';
        if (!$isRoot && !self::$searchable) {
            return false;
        }

        $mode = $isRoot ? (self::$searchable ? 040755 : 040600) : 0100644;
        $stat = [
            'dev' => 1, 'ino' => 1, 'mode' => $mode, 'nlink' => 1, 'uid' => 0, 'gid' => 0,
            'rdev' => 0, 'size' => 1, 'atime' => 0, 'mtime' => 0, 'ctime' => 0,
            'blksize' => -1, 'blocks' => -1,
        ];

        return array_merge(array_values($stat), $stat);
    }

    public function unlink(string $path): bool
    {
        self::$searchable = false;

        return false;
    }
}
