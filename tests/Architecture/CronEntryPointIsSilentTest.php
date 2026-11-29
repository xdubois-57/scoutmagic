<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * `public/cron.php` prints nothing on stdout in normal operation (#1508).
 *
 * Most hosts mail whatever a cron job prints to the account holder, and the
 * documented crontab line redirects nothing: one line printed per pass is
 * one email per pass, at least every five minutes once the deferred mail
 * queue is drained, every minute while the site is not yet installed.
 *
 * Asserted on the tokens because no test executes a cron script (see
 * CronPassSingleFlightTest): every construct that writes to stdout — the
 * output statements, the printing functions, an `exit`/`die` given
 * anything but an integer status, a stream opened on stdout, inline HTML
 * outside the PHP tags — is refused anywhere in the file. A real error
 * still reaches stderr, which PHP writes on its own.
 *
 * Each detector returns what it found rather than asserting, so the same
 * detectors run once on the file (nothing found) and once on a sample that
 * prints in every one of those ways (each found): a detector broken into
 * finding nothing fails the second run instead of passing the first.
 */
final class CronEntryPointIsSilentTest extends TestCase
{
    private const PRINTING_FUNCTIONS = [
        'print_r', 'printf', 'vprintf', 'var_dump', 'var_export', 'debug_zval_dump',
        'readfile', 'fpassthru', 'passthru', 'system', 'flush', 'ob_end_flush', 'ob_flush',
    ];

    private const SAMPLE = <<<'PHP'
        <?php
        echo 'a';
        print 'b';
        printf('%s', 'c');
        $logger->printf('not a print');
        fwrite(STDOUT, 'd');
        $out = fopen('php://output', 'w');
        \var_dump($out);
        fwrite(\STDOUT, 'e');
        system('ls');
        exit;
        exit();
        exit(1);
        exit('Site not initialized.');
        ?>
        inline
        PHP;

    public function testNoOutputStatement(): void
    {
        $this->assertSame([], self::outputStatements(self::cronTokens()));
    }

    public function testNoPrintingFunctionCall(): void
    {
        $this->assertSame([], self::printingCalls(self::cronTokens()));
    }

    public function testNoStreamOnStdout(): void
    {
        $this->assertSame([], self::stdoutStreams(self::cronTokens()));
    }

    /**
     * `exit('…')` and `die('…')` print their argument before they stop; only
     * a bare `exit`, `exit()` or an integer status prints nothing. The site
     * that used to say « Site not initialized. » is one edit away from it.
     */
    public function testNoExitThatPrints(): void
    {
        $this->assertSame([], self::printingExits(self::cronTokens()));
    }

    /**
     * The same detectors on a sample that prints in each of those ways:
     * every one is found, on its line, and the forms that print nothing —
     * a method that happens to be called printf, a bare or integer exit —
     * are not.
     */
    public function testEachDetectorFindsWhatItLooksFor(): void
    {
        $tokens = array_values(token_get_all(self::SAMPLE));

        $this->assertSame(['line 2: T_ECHO', 'line 3: T_PRINT', 'line 16: T_INLINE_HTML'], self::outputStatements($tokens));
        $this->assertSame(['line 4: printf()', 'line 8: var_dump()', 'line 10: system()'], self::printingCalls($tokens));
        $this->assertSame(['line 6: STDOUT', "line 7: 'php://output'", 'line 9: STDOUT'], self::stdoutStreams($tokens));
        $this->assertSame(['line 14: exit()'], self::printingExits($tokens));
    }

    /**
     * @return list<array{0: int, 1: string, 2: int}|string>
     */
    private static function cronTokens(): array
    {
        $source = @file_get_contents(dirname(__DIR__, 2) . '/public/cron.php');
        self::assertNotFalse($source, 'public/cron.php must be readable');

        return array_values(token_get_all($source));
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function outputStatements(array $tokens): array
    {
        $found = [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO, T_INLINE_HTML], true)) {
                $found[] = sprintf('line %d: %s', $token[2], token_name($token[0]));
            }
        }

        return $found;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function printingCalls(array $tokens): array
    {
        $found = [];
        foreach ($tokens as $index => $token) {
            $name = self::globalName($token);
            if ($name === null || !in_array(strtolower($name), self::PRINTING_FUNCTIONS, true)) {
                continue;
            }
            $previous = self::significant($tokens, $index, -1);
            $isMember = is_array($previous)
                && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
            if (!$isMember && self::significant($tokens, $index, 1) === '(') {
                $found[] = sprintf('line %d: %s()', $token[2], $name);
            }
        }

        return $found;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function stdoutStreams(array $tokens): array
    {
        $found = [];
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                continue;
            }
            $name = self::globalName($token);
            if ($name !== null && strtoupper($name) === 'STDOUT') {
                $found[] = sprintf('line %d: STDOUT', $token[2]);
            }
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('#php://(stdout|output)#i', $token[1]) === 1) {
                $found[] = sprintf('line %d: %s', $token[2], $token[1]);
            }
        }

        return $found;
    }

    /**
     * The global name a token spells, with or without its leading
     * backslash: since PHP 8.0 `\printf` and `\STDOUT` are one
     * T_NAME_FULLY_QUALIFIED token, not a T_STRING. Null for any other
     * token, a namespaced name included (`\Core\printf` is not PHP's).
     *
     * @param array{0: int, 1: string, 2: int}|string $token
     */
    private static function globalName(array|string $token): ?string
    {
        if (!is_array($token)) {
            return null;
        }
        if ($token[0] === T_STRING) {
            return $token[1];
        }
        if ($token[0] === T_NAME_FULLY_QUALIFIED && substr_count($token[1], '\\') === 1) {
            return ltrim($token[1], '\\');
        }

        return null;
    }

    /**
     * An exit whose argument is anything but an integer literal: a string,
     * a variable, an expression — what PHP prints rather than returns as
     * the status.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function printingExits(array $tokens): array
    {
        $found = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_EXIT) {
                continue;
            }
            $open = self::significantIndex($tokens, $index, 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $argument = self::significantIndex($tokens, $open, 1);
            if ($argument === null || $tokens[$argument] === ')') {
                continue;
            }
            $isStatus = is_array($tokens[$argument]) && $tokens[$argument][0] === T_LNUMBER
                && self::significant($tokens, $argument, 1) === ')';
            if (!$isStatus) {
                $found[] = sprintf('line %d: %s()', $token[2], strtolower($token[1]));
            }
        }

        return $found;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function significant(array $tokens, int $index, int $step): array|string|null
    {
        $at = self::significantIndex($tokens, $index, $step);

        return $at === null ? null : $tokens[$at];
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function significantIndex(array $tokens, int $index, int $step): ?int
    {
        for ($i = $index + $step; isset($tokens[$i]); $i += $step) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }
}
