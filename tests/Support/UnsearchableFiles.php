<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A stream wrapper under which the root is a directory nobody may search:
 * the directory itself can be seen, and everything inside it answers « no
 * such file » — what `is_file()` says for a file that is there but cannot
 * be reached (a directory that lost its search right). Tests run as root,
 * where a permission bit stops nothing, so the situation can only be
 * reproduced this way. Issue #1705.
 */
final class UnsearchableFiles
{
    public const SCHEME = 'smunsearchable';

    /** @var resource|null set by PHP */
    public $context;

    /** Registers the scheme once and returns the root to hand a storage. */
    public static function root(): string
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        return self::SCHEME . '://root';
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        if ($path !== self::root()) {
            return false;
        }

        $stat = [
            'dev' => 1, 'ino' => 1, 'mode' => 040600, 'nlink' => 1, 'uid' => 0, 'gid' => 0,
            'rdev' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0, 'ctime' => 0,
            'blksize' => -1, 'blocks' => -1,
        ];

        return array_merge(array_values($stat), $stat);
    }
}
