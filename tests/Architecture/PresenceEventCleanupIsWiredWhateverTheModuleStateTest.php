<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Issue #1731: the calendar's « this evening is gone » call must reach the
 * presences cleanup even while the presences module is DISABLED.
 *
 * A disabled module keeps its tables, and no foreign key links them to the
 * calendar (a module never constrains another module's table), so when the
 * only line that provides the cleanup sits inside
 * `if ($isEnabled('presences'))`, deleting an evening with the module off
 * leaves its states, encrypted comments, family notes and short code in the
 * database for good — with no screen left to reach or erase them.
 *
 * Reads public/index.php, like ModuleAttentionProvidersOnlyWhenEnabledTest
 * does for the opposite rule: the invariant is where the line is written.
 */
class PresenceEventCleanupIsWiredWhateverTheModuleStateTest extends TestCase
{
    public function testTheCleanupIsProvidedOutsideTheEnabledBlockOfPresences(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');

        $this->assertSame(
            1,
            substr_count($source, '$calendarPresenceEventCleanup->provide('),
            'exactly one provider: the registry refuses a second one'
        );

        $offset = strpos($source, '$calendarPresenceEventCleanup->provide(');
        $this->assertIsInt($offset);
        $before = substr($source, 0, $offset);

        // The nearest `if (` opened at column 0 is the block the line is in
        // (the composition root keeps its blocks unindented at the top).
        $this->assertGreaterThan(0, preg_match_all('/^if \(([^\n]*)\) \{$/m', $before, $all));
        $condition = (string) end($all[1]);

        $this->assertStringNotContainsString(
            "isEnabled('presences')",
            $condition,
            'the cleanup must not depend on the module being enabled'
        );
        $this->assertSame('$calendarPresenceEventCleanup !== null', $condition);

        // And the cleanup it provides only runs where the tables exist.
        $this->assertStringContainsString('InstalledPresenceEventCleanup(', substr($source, $offset, 400));
    }
}
