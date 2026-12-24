<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * The last argument of `JournalService::log()` is the ACCOUNT that acts
 * (`event_log.user_account_id`), and seven calls of the rental module gave it
 * a member's id (issue #2037): the journal then named another person's
 * account, or nobody. Both are `?int`, so neither PHP nor PHPStan can tell
 * them apart — only the name of what is passed does.
 */
final class RentalJournalNamesTheAccountTest extends TestCase
{
    public function testNoJournalEntryOfTheModuleIsGivenAMembersId(): void
    {
        $actors = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            dirname(__DIR__, 2) . '/modules/rental/src',
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                foreach (self::actorsOf((string) file_get_contents($file->getPathname())) as $line => $actor) {
                    $actors[$file->getFilename() . ':' . $line] = $actor;
                }
            }
        }

        $this->assertGreaterThan(15, count($actors), 'the scan no longer finds the calls that name an account');
        $this->assertSame([], array_filter($actors, static fn(string $actor): bool => !self::namesAnAccount($actor)));
    }

    public function testTheScanCatchesAMembersId(): void
    {
        $code = <<<'PHP'
            <?php
            $this->journal->log('rental', 'a', 'info', 'Entrée (x, y)', ['b' => [1, 2]], $actorMemberId);
            $this->journal->log('rental', 'b', 'info', 'Entrée', ['c' => f(1, 2)], $actorUserAccountId);
            $this->journal->log('rental', 'c', 'info', 'Entrée', userId: $memberId);
            $this->journal->log('rental', 'd', 'info', 'Entrée', []);
            PHP;

        $actors = self::actorsOf($code);

        $this->assertSame([2 => '$actorMemberId', 3 => '$actorUserAccountId', 4 => '$memberId'], $actors);
        $this->assertSame(
            [false, true, false],
            array_values(array_map(self::namesAnAccount(...), $actors))
        );
    }

    /** `$userId` is the name `log()` itself and the asset services give the account. */
    private static function namesAnAccount(string $actor): bool
    {
        return stripos($actor, 'member') === false
            && (stripos($actor, 'account') !== false || in_array($actor, ['$userId', 'null'], true));
    }

    /**
     * What each `->log(…)` passes as the acting account, by line.
     *
     * @return array<int, string>
     */
    private static function actorsOf(string $code): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn(\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
        ));
        $actors = [];
        foreach ($tokens as $i => $token) {
            if (!$token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                || ($tokens[$i + 1]->text ?? '') !== 'log' || ($tokens[$i + 2]->text ?? '') !== '('
            ) {
                continue;
            }
            $arguments = [''];
            $depth = 1;
            for ($j = $i + 3; $depth > 0 && isset($tokens[$j]); $j++) {
                $text = $tokens[$j]->text;
                $depth += match ($text) {
                    '(', '[', '{', '${' => 1,
                    ')', ']', '}' => -1,
                    default => 0,
                };
                if ($depth === 1 && $text === ',') {
                    $arguments[] = '';
                } elseif ($depth > 0) {
                    $arguments[array_key_last($arguments)] .= $text;
                }
            }
            $named = array_values(array_filter(
                $arguments,
                static fn(string $argument): bool => str_starts_with($argument, 'userId:')
            ));
            $actor = $named !== [] ? substr($named[0], strlen('userId:')) : ($arguments[5] ?? '');
            if ($actor !== '') {
                $actors[$token->line] = $actor;
            }
        }

        return $actors;
    }
}
