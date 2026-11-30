<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\UnreferencedDump;
use PHPUnit\Framework\TestCase;

final class UnreferencedDumpTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/unreferenced_dump_test_' . uniqid();
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testAnExistingExportIsDeletedAndReportedSo(): void
    {
        $path = $this->dir . '/database.sql';
        file_put_contents($path, '-- dump');

        $this->assertTrue(UnreferencedDump::remove($path));
        $this->assertFileDoesNotExist($path);
    }

    public function testAnExportThatWasNeverWrittenIsNotReportedAsRemoved(): void
    {
        $this->assertFalse(UnreferencedDump::remove(null));
        $this->assertFalse(UnreferencedDump::remove(''));
        $this->assertFalse(UnreferencedDump::remove($this->dir . '/absent.sql'));
    }

    public function testADirectoryIsNeverRemoved(): void
    {
        $this->assertFalse(UnreferencedDump::remove($this->dir));
        $this->assertDirectoryExists($this->dir);
    }
}
