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
 * output statements, the printing functions, a stream opened on stdout,
 * inline HTML outside the PHP tags — is refused anywhere in the file. A
 * real error still reaches stderr, which PHP writes on its own.
 */
final class CronEntryPointIsSilentTest extends TestCase
{
    private const PRINTING_FUNCTIONS = [
        'print_r', 'printf', 'vprintf', 'var_dump', 'var_export', 'debug_zval_dump',
        'readfile', 'fpassthru', 'passthru', 'flush', 'ob_end_flush', 'ob_flush',
    ];

    /** @var list<array{0: int, 1: string, 2: int}|string> */
    private array $tokens;

    protected function setUp(): void
    {
        $source = @file_get_contents(dirname(__DIR__, 2) . '/public/cron.php');
        $this->assertNotFalse($source, 'public/cron.php must be readable');
        $this->tokens = array_values(token_get_all($source));
    }

    public function testNoOutputStatement(): void
    {
        foreach ($this->tokens as $token) {
            if (!is_array($token)) {
                continue;
            }
            $this->assertNotContains(
                $token[0],
                [T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO, T_INLINE_HTML],
                sprintf('public/cron.php line %d writes to stdout (%s): one cron email per pass', $token[2], token_name($token[0]))
            );
        }
    }

    public function testNoPrintingFunctionCall(): void
    {
        foreach ($this->tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING) {
                continue;
            }
            if (!in_array(strtolower($token[1]), self::PRINTING_FUNCTIONS, true)) {
                continue;
            }
            $this->assertFalse(
                $this->isCall($index),
                sprintf('public/cron.php line %d calls %s(), which prints to stdout', $token[2], $token[1])
            );
        }
    }

    public function testNoStreamOnStdout(): void
    {
        foreach ($this->tokens as $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_STRING && strtoupper($token[1]) === 'STDOUT') {
                $this->fail(sprintf('public/cron.php line %d writes to STDOUT', $token[2]));
            }
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $this->assertDoesNotMatchRegularExpression(
                    '#php://(stdout|output)#i',
                    $token[1],
                    sprintf('public/cron.php line %d opens a stream on stdout', $token[2])
                );
            }
        }
    }

    /**
     * The guard itself: a file that prints is caught, so a passing run is
     * not a tokenizer that matched nothing.
     */
    public function testThePrintingConstructsAreRecognised(): void
    {
        $tokens = token_get_all("<?php\necho 'x';\nprint 'y';\nprintf('%s', 'z');\n");
        $kinds = array_map(static fn ($t) => is_array($t) ? $t[0] : null, $tokens);
        $this->assertContains(T_ECHO, $kinds);
        $this->assertContains(T_PRINT, $kinds);
        $names = array_map(static fn ($t) => is_array($t) && $t[0] === T_STRING ? $t[1] : null, $tokens);
        $this->assertContains('printf', $names);
    }

    private function isCall(int $index): bool
    {
        $previous = $this->significant($index, -1);
        if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
            return false;
        }
        $next = $this->significant($index, 1);

        return $next === '(';
    }

    /**
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function significant(int $index, int $step): array|string|null
    {
        for ($i = $index + $step; isset($this->tokens[$i]); $i += $step) {
            $token = $this->tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }
}
