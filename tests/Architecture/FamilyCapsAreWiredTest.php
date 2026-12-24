<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * The ceilings of issue #2042 are counted by an AccountActionLog the two
 * services take as an OPTIONAL argument, where null means no ceiling at
 * all. Nothing else notices a composition root that leaves it out, so this
 * reads them.
 */
final class FamilyCapsAreWiredTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string}> */
    public static function constructions(): iterable
    {
        yield 'confirmation e-mails, web' => ['public/index.php', 'new \\Core\\Member\\MemberEmailService('];
        yield 'confirmation e-mails, scheduled send' => [
            'modules/mass_mail/src/Task/SendBatchHandler.php',
            'new \\Core\\Member\\MemberEmailService(',
        ];
        yield 'late refusals and changes' => [
            'public/index.php',
            'new \\Modules\\Presences\\Family\\FamilyAbsenceService(',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('constructions')]
    public function testTheServiceIsBuiltWithItsCounter(string $file, string $construction): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $start = strpos($source, $construction);
        $this->assertNotFalse($start, $construction . ' must be built in ' . $file);
        $end = strpos($source, ");\n", $start);
        $this->assertNotFalse($end);

        $this->assertStringContainsString(
            'new \\Core\\Security\\AccountActionLog($pdo)',
            substr($source, $start, $end - $start),
            'Without its counter the service has no ceiling, and nothing says so.'
        );
    }
}
