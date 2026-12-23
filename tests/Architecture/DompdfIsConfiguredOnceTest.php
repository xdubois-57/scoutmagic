<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Pdf\DompdfOptions;
use PHPUnit\Framework\TestCase;

/**
 * Issue #2041: every PDF of the site is made with the same restricted
 * dompdf — no JavaScript in the file, nothing fetched, no PHP. Four classes
 * each set their own options, and all four had left the script default on.
 */
final class DompdfIsConfiguredOnceTest extends TestCase
{
    public function testTheConfigurationRefusesScriptsPhpAndRemoteFiles(): void
    {
        $options = DompdfOptions::restricted();

        self::assertFalse($options->getIsJavascriptEnabled());
        self::assertFalse($options->getIsPhpEnabled());
        self::assertFalse($options->getIsRemoteEnabled());
    }

    public function testEveryDompdfIsBuiltWithIt(): void
    {
        $root = dirname(__DIR__, 2);
        $built = 0;
        foreach (['core', 'modules', 'public', 'bootstrap'] as $directory) {
            if (!is_dir($root . '/' . $directory)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $all = preg_match_all('~\bnew\s+[\\\\\w]*\bDompdf\s*\(~', $source);
                $restricted = substr_count($source, 'new Dompdf(DompdfOptions::restricted())');
                self::assertSame($all, $restricted, $file->getPathname() . ' builds dompdf with its own options');
                $built += $restricted;
            }
        }

        self::assertGreaterThanOrEqual(4, $built, 'the scan found the PDF services');
    }
}
