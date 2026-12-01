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

    public function testSweepRemovesOldLeftoversOfItsPrefixOnly(): void
    {
        mkdir($this->root, 0700, true);
        $oldFile = $this->root . '/gallery_zip_old';
        $oldDir = $this->root . '/gallery_zip_spool_old';
        $freshFile = $this->root . '/gallery_zip_fresh';
        $otherOld = $this->root . '/restore_upload_old';
        mkdir($oldDir);
        file_put_contents($oldDir . '/0', 'x');
        foreach ([$oldFile, $freshFile, $otherOld] as $file) {
            file_put_contents($file, 'x');
        }
        foreach ([$oldFile, $oldDir . '/0', $oldDir, $otherOld] as $path) {
            touch($path, time() - 7200);
        }

        TemporaryDirectory::sweepOlderThan($this->root, 'gallery_zip_', 3600);

        $this->assertFileDoesNotExist($oldFile);
        $this->assertDirectoryDoesNotExist($oldDir);
        $this->assertFileExists($freshFile);
        $this->assertFileExists($otherOld);

        @unlink($freshFile);
        @unlink($otherOld);
    }

    public function testSweepOfAMissingDirectoryIsANoOp(): void
    {
        TemporaryDirectory::sweepOlderThan($this->root . '/absent', 'x_', 60);

        $this->assertDirectoryDoesNotExist($this->root . '/absent');
    }

    public function testSweepNeverThrowsOverAnUnreadableLeftover(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read any directory.');
        }
        mkdir($this->root, 0700, true);
        $locked = $this->root . '/gallery_zip_locked';
        mkdir($locked, 0700);
        touch($locked, time() - 7200);
        chmod($locked, 0000);

        try {
            // Opening it raises inside the sweep; the call still returns.
            TemporaryDirectory::sweepOlderThan($this->root, 'gallery_zip_', 3600);
            $this->addToAssertionCount(1);
        } finally {
            if (is_dir($locked)) {
                chmod($locked, 0700);
                @rmdir($locked);
            }
        }
    }
}
