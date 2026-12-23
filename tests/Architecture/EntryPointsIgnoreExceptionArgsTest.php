<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * No stack trace of the site carries call arguments, whatever the host's
 * php.ini says (issue #2020). Each entry point turns that on itself, first
 * thing: the web and task wirings have diverged before.
 */
class EntryPointsIgnoreExceptionArgsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function entryPoints(): array
    {
        return [
            'web' => ['public/index.php'],
            'cron' => ['public/cron.php'],
            'shared wiring' => ['public/scheduler-bootstrap.php'],
        ];
    }

    #[DataProvider('entryPoints')]
    public function testItIsTheFirstStatement(string $file): void
    {
        $code = php_strip_whitespace(dirname(__DIR__, 2) . '/' . $file);

        $this->assertMatchesRegularExpression(
            '/^<\?php\s+declare\s*\(strict_types=1\);\s*ini_set\(\'zend\.exception_ignore_args\', \'1\'\);/',
            $code,
            $file . ' must turn zend.exception_ignore_args on before anything that can throw.'
        );
    }
}
