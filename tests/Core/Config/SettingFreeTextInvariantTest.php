<?php

declare(strict_types=1);

namespace Tests\Core\Config;

use PHPUnit\Framework\TestCase;

/**
 * No exception message is written into a setting as it was thrown.
 *
 * A setting that records a failure (`statistics_last_failure_reason`, and
 * whatever the next « last failure » becomes) is read on an administration
 * page and copied into the support package, like the journal — but it has
 * no sink that redacts it. An exception's message quotes what it was
 * handed: an address, a token in a URL, a credential, the value a unique
 * index refused. The journal's own redaction (`JournalTextRedaction`) is
 * therefore applied at the write site, or the message replaced by the
 * French sentence `UserFacingMessage::from()` decides on.
 *
 * The same walk as `Tests\Core\Journal\JournalFreeTextInvariantTest`, over
 * the setting writes: every `->setInternal(`, `->setManyInternal(`, and
 * `->set(` on a receiver named after the settings, in core/, modules/ and
 * public/. It fails on each `getMessage()` in their arguments that is not
 * inside `JournalTextRedaction::redact(` or `UserFacingMessage::from(`.
 * A message carried in a variable is beyond a token walk: that is what the
 * writer's own test is for (StatisticsSenderTest).
 */
final class SettingFreeTextInvariantTest extends TestCase
{
    /** The calls through which a message reaches a setting safely. */
    private const SAFE_CALLS = [
        'JournalTextRedaction::redact',
        'UserFacingMessage::from',
    ];

    public function testNoExceptionMessageReachesASettingUnredacted(): void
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
                if (!str_contains($source, 'set')) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                foreach (self::violationsIn($source, $calls) as $line) {
                    $violations[] = $relative . ':' . $line;
                }
            }
        }

        // The walk found the calls it is about: a handful would mean the
        // parser, not the code base, is what passes.
        $this->assertGreaterThan(100, $calls, 'Too few setting writes were found');
        $this->assertSame(
            [],
            $violations,
            "An exception message is written into a setting as it was thrown.\n"
            . 'Pass it through JournalTextRedaction::redact() (or UserFacingMessage::from()) first.'
        );
    }

    public function testTheWalkerSeesWhatItIsMeantToSee(): void
    {
        $calls = 0;
        $source = <<<'PHP'
            <?php
            $this->settingService->setInternal('a_reason', $e->getMessage());
            $this->settingService->setInternal('b_reason', JournalTextRedaction::redact($e->getMessage(), 200));
            $settings->setManyInternal(['c_at' => 'x', 'c_reason' => 'http: ' . $e->getMessage()], 'mod');
            $this->settings->set('d', UserFacingMessage::from($e, 'Échec.'));
            $this->coreSettingService->set('e', trim($e->getMessage()));
            $this->cache->set('f', $e->getMessage());
            $this->journal->log('core', 'g', 'error', $e->getMessage());
            PHP;

        $this->assertSame([2, 4, 6], self::violationsIn($source, $calls));
        $this->assertSame(5, $calls);
    }

    /**
     * The lines of $source where a setting write carries getMessage()
     * outside every safe call; $calls counts the setting writes.
     *
     * @return list<int>
     */
    private static function violationsIn(string $source, int &$calls): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $violations = [];

        for ($i = 2; $i < $count; $i++) {
            if (!self::isSettingWrite($tokens, $i)) {
                continue;
            }
            $calls++;

            // One entry per open bracket: whether it opens a safe call.
            /** @var list<bool> $frames */
            $frames = [];
            for ($j = $i + 1; $j < $count; $j++) {
                $token = $tokens[$j];
                $text = is_array($token) ? $token[1] : $token;

                if ($text === '(' || $text === '[' || $text === '{'
                    || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
                ) {
                    $frames[] = $text === '(' && self::closesASafeCallName($tokens, $j);
                    continue;
                }
                if ($text === ')' || $text === ']' || $text === '}') {
                    array_pop($frames);
                    if ($frames === []) {
                        break;
                    }
                    continue;
                }
                if (is_array($token) && $token[0] === T_STRING && $token[1] === 'getMessage'
                    && !in_array(true, $frames, true)
                ) {
                    $violations[] = $token[2];
                }
            }
        }

        return $violations;
    }

    /**
     * `->setInternal(`, `->setManyInternal(`, or `->set(` on a receiver
     * whose name says it is the settings (`$this->settingService`,
     * `$settings`, `$this->coreSettingService`).
     *
     * @param array<int, mixed> $tokens
     */
    private static function isSettingWrite(array $tokens, int $i): bool
    {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_STRING
            || !in_array($token[1], ['setInternal', 'setManyInternal', 'set'], true)
        ) {
            return false;
        }
        $arrow = $tokens[$i - 1];
        if (!is_array($arrow) || !in_array($arrow[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            return false;
        }
        $next = self::nextMeaningful($tokens, $i);
        if ($next === null || $tokens[$next] !== '(') {
            return false;
        }
        if ($token[1] !== 'set') {
            return true;
        }
        $receiver = $tokens[$i - 2];

        return is_array($receiver)
            && in_array($receiver[0], [T_STRING, T_VARIABLE], true)
            && stripos($receiver[1], 'setting') !== false;
    }

    /**
     * Whether the `(` at $j opens `JournalTextRedaction::redact(` or
     * `UserFacingMessage::from(` (with or without a leading namespace).
     *
     * @param array<int, mixed> $tokens
     */
    private static function closesASafeCallName(array $tokens, int $j): bool
    {
        $method = $tokens[$j - 1] ?? null;
        $colons = $tokens[$j - 2] ?? null;
        $class = $tokens[$j - 3] ?? null;
        if (!is_array($method) || !is_array($colons) || $colons[0] !== T_DOUBLE_COLON || !is_array($class)) {
            return false;
        }
        $className = ltrim((string) substr((string) strrchr('\\' . $class[1], '\\'), 1), '\\');

        return in_array($className . '::' . $method[1], self::SAFE_CALLS, true);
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
