<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A stream wrapper under which every path « exists » as a regular file and
 * no `unlink()` ever succeeds — the way a read-only volume, a lock or a
 * missing right behaves, and the only way to reproduce it here: the tests
 * run as root where a permission bit stops nothing.
 *
 * Use it as the storage root of an {@see \Core\File\EncryptedFileStorageService}:
 * `UnremovableFiles::root()` is a path whose files cannot be removed. Used
 * for issue #1705, where a failed `unlink` must keep the `files` record.
 */
final class UnremovableFiles
{
    public const SCHEME = 'smunremovable';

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
        $stat = [
            'dev' => 1, 'ino' => 1, 'mode' => 0100644, 'nlink' => 1, 'uid' => 0, 'gid' => 0,
            'rdev' => 0, 'size' => 1, 'atime' => 0, 'mtime' => 0, 'ctime' => 0,
            'blksize' => -1, 'blocks' => -1,
        ];

        return array_merge(array_values($stat), $stat);
    }

    public function unlink(string $path): bool
    {
        return false;
    }
}
