<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\LeftoverDatabaseDump;
use PHPUnit\Framework\TestCase;

/** Issue #2139: the export an earlier restore left at the root of the site. */
final class LeftoverDatabaseDumpTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/leftover_dump_' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->root . '/*') ?: [], glob($this->root . '/.*') ?: []) as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->root);
    }

    public function testAnExportOfTheSiteIsRemoved(): void
    {
        file_put_contents(
            $this->root . '/database.sql',
            LeftoverDatabaseDump::HEADER . "\n--\n-- Host: localhost\n"
        );

        $this->assertTrue(LeftoverDatabaseDump::remove($this->root));
        $this->assertFileDoesNotExist($this->root . '/database.sql');
    }

    /** A file of the same name the operator put there is not the site's to delete. */
    public function testAnyOtherFileOfThatNameStays(): void
    {
        file_put_contents($this->root . '/database.sql', "-- written by hand\nSELECT 1;\n");

        $this->assertFalse(LeftoverDatabaseDump::remove($this->root));
        $this->assertFileExists($this->root . '/database.sql');
    }

    /** The header must be the whole first line, not its beginning. */
    public function testAFirstLineThatOnlyStartsWithTheHeaderStays(): void
    {
        file_put_contents($this->root . '/database.sql', LeftoverDatabaseDump::HEADER . " (copie)\n");

        $this->assertFalse(LeftoverDatabaseDump::remove($this->root));
        $this->assertFileExists($this->root . '/database.sql');
    }

    public function testNothingThereIsNothingRemoved(): void
    {
        $this->assertFalse(LeftoverDatabaseDump::remove($this->root));
    }

    public function testALinkIsNeverFollowed(): void
    {
        $target = $this->root . '/elsewhere.sql';
        file_put_contents($target, LeftoverDatabaseDump::HEADER . "\n");
        symlink($target, $this->root . '/database.sql');

        $this->assertFalse(LeftoverDatabaseDump::remove($this->root));
        $this->assertFileExists($target);
    }
}
