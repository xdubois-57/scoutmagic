<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A raw stack carries every argument of every call, and in the journal that
 * was the AI provider's key and a whole prompt (issue #2020), earlier a
 * member's e-mail address. Core\Http\ErrorHandler::sanitizeTrace() is the one
 * way to write a stack; it is also the one file allowed to read a raw one.
 * debug_backtrace() keeps the arguments whatever zend.exception_ignore_args
 * says, so it is refused too without DEBUG_BACKTRACE_IGNORE_ARGS.
 */
class NoRawStackTraceTest extends TestCase
{
    private const ALLOWED = 'core/Http/ErrorHandler.php';

    public function testOnlyTheErrorHandlerReadsARawStackTrace(): void
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/public/*.php') ?: [];
        foreach (['core', 'modules'] as $directory) {
            $tree = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($tree as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        $this->assertGreaterThan(100, count($files));

        $offenders = [];
        foreach ($files as $path) {
            $relative = substr($path, strlen($root) + 1);
            if ($relative !== self::ALLOWED && self::readsARawTrace((string) file_get_contents($path))) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, 'Write a stack with Core\\Http\\ErrorHandler::sanitizeTrace().');
    }

    public function testTheCheckSeesACallAndIgnoresACommentAboutOne(): void
    {
        $this->assertTrue(self::readsARawTrace('<?php $a = array_slice($e->getTrace(), 0, 5);'));
        $this->assertTrue(self::readsARawTrace('<?php log($e?->getTraceAsString ());'));
        $this->assertFalse(self::readsARawTrace('<?php // never $e->getTrace() here'));
        $this->assertFalse(self::readsARawTrace('<?php ErrorHandler::sanitizeTrace($e);'));
        $this->assertTrue(self::readsARawTrace('<?php log(debug_backtrace());'));
        $this->assertTrue(self::readsARawTrace('<?php $s = \debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2);'));
        $this->assertTrue(self::readsARawTrace('<?php debug_print_backtrace();'));
        $this->assertFalse(self::readsARawTrace('<?php debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);'));
        $this->assertFalse(self::readsARawTrace('<?php debug_print_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);'));
    }

    private static function readsARawTrace(string $code): bool
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $token): bool => !$token->isIgnorable()
        ));
        foreach ($tokens as $index => $token) {
            if (
                $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && in_array(strtolower($tokens[$index + 1]->text ?? ''), ['gettrace', 'gettraceasstring'], true)
            ) {
                return true;
            }
            if (
                in_array(ltrim(strtolower($token->text), '\\'), ['debug_backtrace', 'debug_print_backtrace'], true)
                && ($tokens[$index + 1]->text ?? '') === '('
                && !self::callNames($tokens, $index + 1, 'DEBUG_BACKTRACE_IGNORE_ARGS')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the parenthesised list opening at $open names $constant.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function callNames(array $tokens, int $open, string $constant): bool
    {
        $depth = 0;
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $depth += match ($tokens[$i]->text) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return false;
            }
            if (ltrim($tokens[$i]->text, '\\') === $constant) {
                return true;
            }
        }

        return false;
    }
}
