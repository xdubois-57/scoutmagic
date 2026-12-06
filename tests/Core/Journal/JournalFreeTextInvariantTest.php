<?php

declare(strict_types=1);

namespace Tests\Core\Journal;

use Core\Journal\JournalTextRedaction;
use PHPUnit\Framework\TestCase;

/**
 * Every exception message handed to the journal lands where the journal
 * redacts it (SECURITY.md §11).
 *
 * JournalService::log() redacts the description and every context value
 * under a free-text key (JournalTextRedaction::isFreeTextKey()). A message
 * placed under any other key — `'msg' => $e->getMessage()`, a list entry —
 * would reach the journal as it was thrown, and nothing at the call site
 * would say so. This walks every `->log(` call on a journal receiver in
 * core/, modules/ and public/, and fails on each `getMessage()` in its
 * arguments that is neither in the description nor under a free-text key.
 */
final class JournalFreeTextInvariantTest extends TestCase
{
    /** The position of the description among JournalService::log()'s arguments. */
    private const DESCRIPTION_ARGUMENT = 3;

    public function testEveryJournaledExceptionMessageIsUnderARedactedField(): void
    {
        $root = dirname(__DIR__, 3);
        $violations = [];
        $calls = 0;

        foreach (['core', 'modules', 'public'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $root . '/' . $dir,
                \FilesystemIterator::SKIP_DOTS
            ));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (!str_contains($source, '->log(') || !str_contains($source, 'getMessage')) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                foreach (self::violationsIn($source, $calls) as $line) {
                    $violations[] = $relative . ':' . $line;
                }
            }
        }

        // The walk found the calls it is about: zero would mean the parser,
        // not the code base, is what passes.
        $this->assertGreaterThan(40, $calls, 'Too few journal calls carrying getMessage() were found');
        $this->assertSame(
            [],
            $violations,
            "An exception message goes to the journal under a key JournalService does not redact.\n"
            . 'Put it under `error` (or another key JournalTextRedaction::isFreeTextKey() accepts).'
        );
    }

    public function testTheWalkerSeesWhatItIsMeantToSee(): void
    {
        $calls = 0;
        $source = <<<'PHP'
            <?php
            $this->journal->log('core', 'a', 'error', 'Échec : ' . $e->getMessage(), ['error' => $e->getMessage()]);
            $this->journalService->log('core', 'b', 'error', 'x', ['id' => 1, 'msg' => $e->getMessage()]);
            $journal->log('core', 'c', 'error', 'x', ['errors' => ['first' => $e->getMessage()]]);
            $this->journal->log('core', 'd', 'error', 'x', [$e->getMessage()]);
            $this->journal->log('core', 'e', 'error', 'x', ['rollback_error' => Redact::of($e->getMessage(), 3)]);
            $this->logger->log('debug', $e->getMessage());
            PHP;

        $this->assertSame([3, 5], self::violationsIn($source, $calls));
        $this->assertSame(5, $calls);
    }

    /**
     * The lines of $source where a journal call carries getMessage()
     * outside the description and outside every free-text key; $calls
     * counts the journal calls carrying getMessage() at all.
     *
     * @return list<int>
     */
    private static function violationsIn(string $source, int &$calls): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $violations = [];

        for ($i = 2; $i < $count; $i++) {
            if (!self::isJournalLogCall($tokens, $i)) {
                continue;
            }

            $found = false;
            // One frame per open bracket: whether it is an array, and the
            // key of the element being read in it.
            /** @var list<array{array: bool, key: ?string, argument: int}> $frames */
            $frames = [];
            for ($j = $i + 1; $j < $count; $j++) {
                $token = $tokens[$j];
                $text = is_array($token) ? $token[1] : $token;

                if ($text === '(' || $text === '[' || $token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $frames[] = ['array' => $text === '[', 'key' => null, 'argument' => 0];
                    continue;
                }
                if ($text === ')' || $text === ']' || $text === '}') {
                    array_pop($frames);
                    if ($frames === []) {
                        break;
                    }
                    continue;
                }
                if ($frames === []) {
                    continue;
                }
                $top = count($frames) - 1;
                if ($text === ',') {
                    $frames[$top]['key'] = null;
                    $frames[$top]['argument']++;
                    continue;
                }
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && $frames[$top]['array']) {
                    $next = self::nextMeaningful($tokens, $j);
                    if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_DOUBLE_ARROW) {
                        $frames[$top]['key'] = substr($token[1], 1, -1);
                    }
                    continue;
                }
                if (is_array($token) && $token[0] === T_STRING && $token[1] === 'getMessage') {
                    $found = true;
                    if (!self::isRedacted($frames)) {
                        $violations[] = $token[2];
                    }
                }
            }
            if ($found) {
                $calls++;
            }
        }

        return $violations;
    }

    /**
     * In the description of the call, or under a free-text key at some
     * depth (JournalTextRedaction::redactContext() descends).
     *
     * @param list<array{array: bool, key: ?string, argument: int}> $frames
     */
    private static function isRedacted(array $frames): bool
    {
        foreach ($frames as $frame) {
            if ($frame['array'] && $frame['key'] !== null && JournalTextRedaction::isFreeTextKey($frame['key'])) {
                return true;
            }
        }

        return $frames[0]['argument'] === self::DESCRIPTION_ARGUMENT;
    }

    /**
     * `->log(` called on a receiver whose name says it is the journal:
     * `$this->journal`, `$this->journalService`, `$journalService`.
     *
     * @param array<int, mixed> $tokens
     */
    private static function isJournalLogCall(array $tokens, int $i): bool
    {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'log') {
            return false;
        }
        $arrow = $tokens[$i - 1];
        if (!is_array($arrow) || !in_array($arrow[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            return false;
        }
        $receiver = $tokens[$i - 2];
        $next = self::nextMeaningful($tokens, $i);

        return is_array($receiver)
            && in_array($receiver[0], [T_STRING, T_VARIABLE], true)
            && stripos($receiver[1], 'journal') !== false
            && $next !== null
            && $tokens[$next] === '(';
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private static function nextMeaningful(array $tokens, int $i): ?int
    {
        for ($k = $i + 1, $count = count($tokens); $k < $count; $k++) {
            if (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $k;
        }

        return null;
    }
}
