<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every outbound HTTP request goes through Core\Http\BoundedHttpClient
 * (issue #1576): the stream wrapper's `timeout` bounds each read, not the
 * transfer, so a server dripping one byte per second held a request open
 * for as long as it liked. Coming back to the stream wrapper is silent —
 * the request still works — so it is checked by machine.
 */
final class OutboundHttpArchitectureTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function forbiddenPatterns(): array
    {
        return [
            'an http stream context' => ["/['\"]http['\"]\\s*=>\\s*\\[/", 'build the request with BoundedHttpClient'],
            'the deprecated magic variable' => ['/\$http_response_header\b/', 'PHP 8.5 emits a notice for every use'],
            'the stream wrapper headers' => ['/\bhttp_get_last_response_headers\s*\(/', 'read BoundedHttpResponse'],
        ];
    }

    #[DataProvider('forbiddenPatterns')]
    public function testNoOutboundRequestBypassesTheBoundedClient(string $pattern, string $why): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        foreach (['core', 'modules', 'public'] as $tree) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                if (preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($offenders);
        $this->assertSame([], $offenders, $why);
    }
}
