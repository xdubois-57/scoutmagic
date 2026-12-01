<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/**
 * A temporary directory readable by the account running the site and nobody
 * else (issue #1581).
 */
final class TemporaryDirectoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/temporary_directory_test_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $child) {
            @rmdir($child);
        }
        @rmdir($this->root);
    }

    public function testItCreatesAnEmptyDirectoryReadableByTheOwnerOnly(): void
    {
        $path = TemporaryDirectory::createIn($this->root, 'reset_preserve_');

        $this->assertDirectoryExists($path);
        $this->assertSame(0700, fileperms($path) & 0777);
        $this->assertSame([], array_values(array_diff(scandir($path) ?: [], ['.', '..'])));
    }

    public function testItIsCreatedInTheDirectoryAskedForWithThePrefixGiven(): void
    {
        $path = TemporaryDirectory::createIn($this->root . '/', 'gallery_video_7_');

        $this->assertSame($this->root, dirname($path));
        $this->assertStringStartsWith('gallery_video_7_', basename($path));
    }

    /** The parent that did not exist is made private too: a 0755 parent would list the 0700 child. */
    public function testAMissingParentIsCreatedPrivate(): void
    {
        TemporaryDirectory::createIn($this->root, 'x_');

        $this->assertSame(0700, fileperms($this->root) & 0777);
    }

    public function testTwoCallsGiveTwoDirectories(): void
    {
        $this->assertNotSame(
            TemporaryDirectory::createIn($this->root, 'x_'),
            TemporaryDirectory::createIn($this->root, 'x_')
        );
    }

    public function testADirectoryThatCannotBeCreatedIsAnException(): void
    {
        $file = $this->root . '.file';
        file_put_contents($file, 'not a directory');

        try {
            $this->expectException(\RuntimeException::class);
            TemporaryDirectory::createIn($file . '/inside', 'x_');
        } finally {
            @unlink($file);
        }
    }
}
