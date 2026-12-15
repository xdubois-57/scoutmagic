<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\Transport\SeedRoutingOverridesRetirement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The seed boxes' old routing map is deleted, not migrated, and the journal
 * says how many choices went — never which domains (issue #1831, D3).
 */
#[Group('database')]
class SeedRoutingOverridesRetirementTest extends TestCase
{
    public function testTheJournalCountsTheChoicesAndNamesNoDomain(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $journal = new JournalService(new JournalRepository($pdo));

        SeedRoutingOverridesRetirement::journal($journal, '{"outlook.com":2,"dupont-famille.be":3}');

        $read = $pdo->prepare(
            "SELECT level, description, context FROM event_log WHERE event_type = 'mail_seed_routing_overrides_retired'"
        );
        $read->execute();
        $row = $read->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('info', $row['level']);
        $this->assertSame(['removed' => 2], json_decode((string) $row['context'], true));
        $this->assertStringNotContainsString('dupont', implode(' ', $row));
    }

    /** An installation that never had the setting has nothing to say. */
    public function testNothingIsJournalledWhenThereWasNoSetting(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();

        SeedRoutingOverridesRetirement::journal(new JournalService(new JournalRepository($pdo)), null);

        $count = $pdo->prepare('SELECT COUNT(*) FROM event_log');
        $count->execute();
        $this->assertSame(0, (int) $count->fetchColumn());
    }

    public function testAnEmptyOrUnreadableMapHeldNothing(): void
    {
        $this->assertSame(0, SeedRoutingOverridesRetirement::countEntries(''));
        $this->assertSame(0, SeedRoutingOverridesRetirement::countEntries('{pas du json'));
        $this->assertSame(0, SeedRoutingOverridesRetirement::countEntries('"texte"'));
        $this->assertSame(1, SeedRoutingOverridesRetirement::countEntries('{"gmail.com":1}'));
    }
}
