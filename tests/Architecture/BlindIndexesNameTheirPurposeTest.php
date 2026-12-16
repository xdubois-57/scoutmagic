<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * SECURITY.md § 30: every `EncryptionService::blindIndex()` call passes a
 * purpose label as its second argument (issue #1586).
 *
 * The label is what keeps one index family from ever matching another:
 * `blindIndex()` joins purpose and value with a NUL byte, which no value
 * carries. Five calls of the support module glued the label onto the value
 * instead (`blindIndex('support_intake_ip:' . $ip)`), which collides with
 * nothing today but follows a rule of its own, and nothing caught it.
 *
 * Every `->blindIndex(` call on an encryption service (`$this->encryption`,
 * `$encryption`, `$encryptionService`) is read token by token and its
 * top-level arguments counted; a call with one is refused. A class's own
 * one-argument wrapper (`$this->blindIndex($x)`, `$this->notifyAddress->…`)
 * is not the service: the scan reads the service call inside the wrapper.
 */
final class BlindIndexesNameTheirPurposeTest extends TestCase
{
    public function testEveryBlindIndexCallPassesAPurpose(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(self::phpFiles($root . '/core'), self::phpFiles($root . '/modules'));
        $this->assertNotSame([], $files);

        $offenders = [];
        $calls = 0;
        foreach ($files as $file) {
            foreach (self::blindIndexCalls((string) file_get_contents($file)) as [$line, $arguments]) {
                $calls++;
                if ($arguments < 2) {
                    $offenders[] = substr($file, strlen($root) + 1) . ':' . $line;
                }
            }
        }

        $this->assertGreaterThan(10, $calls, 'The scan found almost no blindIndex() call: it would prove nothing.');
        $this->assertSame(
            [],
            $offenders,
            "blindIndex() called without a purpose label (pass it as the second argument):\n"
            . implode("\n", $offenders)
        );
    }

    public function testTheScanCountsArgumentsAtTheTopLevelOnly(): void
    {
        $code = '<?php $this->encryption->blindIndex(sprintf("%s:%s", $a, $b));'
            . ' $encryption->blindIndex(strtolower($x), "purpose");'
            . ' $this->blindIndex($y); $this->notifyAddress->blindIndex($z);'
            . ' $this->encryption' . "\n" . '    ->blindIndex($w);'
            . ' $encryption->blindIndex($v,); $encryption->blindIndex([$k, $l], "p",); $encryption->blindIndex();';

        $this->assertSame([[1, 1], [1, 2], [2, 1], [2, 1], [2, 2], [2, 0]], self::blindIndexCalls($code));
    }

    /**
     * Each `->blindIndex(` call on an encryption service, as
     * [line, number of top-level arguments].
     *
     * @return list<array{int, int}>
     */
    private static function blindIndexCalls(string $code): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn(\PhpToken $token): bool => !$token->isIgnorable()
        ));

        $calls = [];
        $count = count($tokens);
        for ($i = 2; $i < $count - 1; $i++) {
            if (
                !$tokens[$i]->is(T_STRING)
                || $tokens[$i]->text !== 'blindIndex'
                || !$tokens[$i - 1]->is(T_OBJECT_OPERATOR)
                || $tokens[$i + 1]->text !== '('
            ) {
                continue;
            }
            $receiver = $tokens[$i - 2];
            if (
                !$receiver->is([T_VARIABLE, T_STRING])
                || stripos($receiver->text, 'encryption') === false
            ) {
                continue;
            }

            // An argument counts only once it holds a token: PHP accepts a
            // trailing comma, and `blindIndex($value,)` is one argument.
            $depth = 0;
            $arguments = 0;
            $hasContent = false;
            for ($j = $i + 1; $j < $count; $j++) {
                $text = $tokens[$j]->text;
                if (in_array($text, ['(', '[', '{'], true) || $tokens[$j]->is(T_CURLY_OPEN)) {
                    $depth++;
                    $hasContent = $hasContent || $depth > 1;
                    continue;
                }
                if (in_array($text, [')', ']', '}'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        $arguments += $hasContent ? 1 : 0;
                        break;
                    }
                    continue;
                }
                if ($depth === 1 && $text === ',') {
                    $arguments += $hasContent ? 1 : 0;
                    $hasContent = false;
                    continue;
                }
                $hasContent = true;
            }
            $calls[] = [$tokens[$i]->line, $arguments];
        }

        return $calls;
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
