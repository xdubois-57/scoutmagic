<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Issue #1937: a value inside a `<script type="application/json">` block is
 * encoded with JSON_HEX_TAG and JSON_HEX_AMP, so no text in it can close the
 * block or open a comment in it.
 */
final class JsonIslandsAreHexEncodedTest extends TestCase
{
    public function testEveryJsonIslandUsesTheHexFlags(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        $islands = 0;
        foreach (['core', 'modules'] as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (!str_ends_with($file->getFilename(), '.twig')) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $source = (string) preg_replace('/\{#.*?#\}/s', '', $source);
                preg_match_all('#<script type="application/json"[^>]*>(.*?)</script>#s', $source, $blocks);
                foreach ($blocks[1] as $block) {
                    $islands++;
                    // Every expression that encodes, whatever follows the call.
                    preg_match_all('/\{\{.*?\}\}|\{%.*?%\}/s', $block, $tags);
                    foreach ($tags[0] as $tag) {
                        if (!str_contains($tag, 'json_encode')) {
                            continue;
                        }
                        $flags = str_contains($tag, 'json_flags') ? $this->jsonFlagsOf($source) : $tag;
                        if (!str_contains($flags, 'JSON_HEX_TAG') || !str_contains($flags, 'JSON_HEX_AMP')) {
                            $offenders[] = str_replace($root . '/', '', $file->getPathname());
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(10, $islands);
        $this->assertSame([], array_values(array_unique($offenders)));
    }

    private function jsonFlagsOf(string $source): string
    {
        preg_match('/\{%-?\s*set json_flags\s*=.*?%\}/s', $source, $set);

        return $set[0] ?? '';
    }
}
