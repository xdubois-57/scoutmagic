<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Issue #1835: no request that asks a model to infer leaves the server
 * without being counted against the installation's daily budget.
 *
 * The budget is spent in ONE place, `Provider\HttpTransport::postJson()`,
 * so a caller added tomorrow is counted without knowing the budget exists.
 * What can still go wrong is a construction that forgets to hand the budget
 * down — a driver built with no budget sends uncounted — and a driver that
 * stops going through the transport. Both are caught here, from the tokens
 * of the production code, so that a comment is not a call:
 *
 * - every `new <Driver>Provider(` and every `new LlmConnectorService(` in
 *   production code passes a budget (the three composition roots, the
 *   scheduler's, the connection test and the scheduled refresh);
 * - the drivers reach the network only through HttpTransport;
 * - HttpTransport spends the budget on every POST, before the request.
 *
 * The two modules' own tests build budget-less drivers on purpose, against a
 * stub server; `tests/` is not scanned.
 */
final class LlmCallsAreBudgetedTest extends TestCase
{
    private const SCANNED = ['core', 'modules', 'public', 'bootstrap'];

    private const BUDGETED_CLASSES = [
        'AnthropicProvider', 'MistralProvider', 'ScalewayProvider', 'LlmConnectorService', 'HttpTransport',
    ];

    public function testEveryProductionConstructionPassesTheBudget(): void
    {
        $root = dirname(__DIR__, 2);
        $missing = [];
        $constructions = 0;
        foreach ($this->phpFiles($root) as $relative) {
            foreach ($this->constructions((string) file_get_contents($root . '/' . $relative)) as [$class, $arguments]) {
                $constructions++;
                if (!str_contains(strtolower($arguments), 'budget')) {
                    $missing[] = $relative . ': new ' . $class . '(…) passes no budget';
                }
            }
        }

        $this->assertGreaterThanOrEqual(
            8,
            $constructions,
            'The scan found fewer constructions than the code has — the scanner itself is broken.'
        );
        $this->assertSame(
            [],
            $missing,
            'Hand the DailyCallBudget to every driver and connector the application builds (#1835): '
            . 'one built without it sends requests that no counter sees.'
        );
    }

    public function testTheDriversReachTheNetworkOnlyThroughTheTransport(): void
    {
        $root = dirname(__DIR__, 2) . '/modules/llm_connector/src/Provider';
        $offenders = [];
        foreach (glob($root . '/*.php') ?: [] as $file) {
            if (basename($file) === 'HttpTransport.php') {
                continue;
            }
            $code = $this->codeOnly((string) file_get_contents($file));
            foreach (['BoundedHttpClient', 'curl_init', 'file_get_contents(', 'fopen(', 'stream_socket_client', 'fsockopen'] as $needle) {
                if (str_contains($code, $needle)) {
                    $offenders[] = basename($file) . ' uses ' . $needle;
                }
            }
        }

        $this->assertSame([], $offenders, 'A driver must send through HttpTransport, where the budget is spent.');
    }

    public function testTheTransportSpendsTheBudgetBeforeEveryPostAndNeverOnAGet(): void
    {
        $code = $this->codeOnly((string) file_get_contents(
            dirname(__DIR__, 2) . '/modules/llm_connector/src/Provider/HttpTransport.php'
        ));

        $post = substr($code, (int) strpos($code, 'function postJson'));
        $get = substr($code, (int) strpos($code, 'function getJson'), (int) strpos($code, 'function postJson') - (int) strpos($code, 'function getJson'));

        $this->assertStringContainsString('budget?->reserve(', $post);
        $this->assertLessThan(
            (int) strpos($post, "->request('POST'"),
            (int) strpos($post, 'budget?->reserve('),
            'the budget is spent before the request leaves'
        );
        $this->assertStringNotContainsString('reserve(', $get, 'reading a catalogue is free');
    }

    /** @return list<string> repository-relative paths */
    private function phpFiles(string $root): array
    {
        $files = [];
        foreach (self::SCANNED as $directory) {
            if (!is_dir($root . '/' . $directory)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files);
        // The two entry scripts at the web root.
        foreach (['public/index.php', 'public/scheduler-bootstrap.php'] as $entry) {
            if (is_file($root . '/' . $entry) && !in_array($entry, $files, true)) {
                $files[] = $entry;
            }
        }

        return $files;
    }

    /**
     * @return list<array{string, string}> the class and the text of its constructor arguments
     */
    private function constructions(string $source): array
    {
        $tokens = token_get_all($source);
        $found = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_NEW) {
                continue;
            }
            $name = '';
            $j = $i + 1;
            for (; $j < $count; $j++) {
                $token = $tokens[$j];
                if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $name .= $token[1];
                    continue;
                }
                break;
            }
            $short = ltrim((string) strrchr('\\' . $name, '\\'), '\\');
            if (!in_array($short, self::BUDGETED_CLASSES, true) || ($tokens[$j] ?? null) !== '(') {
                continue;
            }
            $depth = 0;
            $arguments = '';
            for (; $j < $count; $j++) {
                $token = $tokens[$j];
                $text = is_array($token) ? $token[1] : $token;
                if ($text === '(') {
                    $depth++;
                } elseif ($text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $arguments .= $text;
                }
            }
            $found[] = [$short, $arguments];
        }

        return $found;
    }

    /** The source without comments, so a word in prose is not a call. */
    private function codeOnly(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
