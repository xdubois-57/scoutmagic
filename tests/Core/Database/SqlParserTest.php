<?php

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\SqlParser;
use PHPUnit\Framework\TestCase;

class SqlParserTest extends TestCase
{
    private SqlParser $parser;

    protected function setUp(): void
    {
        $this->parser = new SqlParser();
    }

    public function testParsingSimpleCreateTableWithColumns(): void
    {
        $sql = "CREATE TABLE users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            bio TEXT,
            data BLOB
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";

        $tables = $this->parser->parse($sql);

        $this->assertCount(1, $tables);
        $this->assertSame('users', $tables[0]->name);
        $this->assertCount(4, $tables[0]->columns);

        $idCol = $tables[0]->getColumn('id');
        $this->assertNotNull($idCol);
        $this->assertTrue($idCol->autoIncrement);
        $this->assertFalse($idCol->nullable);

        $nameCol = $tables[0]->getColumn('name');
        $this->assertNotNull($nameCol);
        $this->assertFalse($nameCol->nullable);

        $bioCol = $tables[0]->getColumn('bio');
        $this->assertNotNull($bioCol);
        $this->assertTrue($bioCol->nullable);

        $dataCol = $tables[0]->getColumn('data');
        $this->assertNotNull($dataCol);
        $this->assertStringContainsString('blob', $dataCol->getNormalizedType());
    }

    public function testParsingPrimaryKeyUniqueNotNullDefaultConstraints(): void
    {
        $sql = "CREATE TABLE items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(10) NOT NULL,
            active BOOLEAN NOT NULL DEFAULT TRUE,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE INDEX idx_code (code)
        ) ENGINE=InnoDB;";

        $tables = $this->parser->parse($sql);
        $table = $tables[0];

        // Check PRIMARY KEY index
        $primaryIndex = null;
        foreach ($table->indexes as $idx) {
            if ($idx->primary) {
                $primaryIndex = $idx;
                break;
            }
        }
        $this->assertNotNull($primaryIndex);
        $this->assertSame(['id'], $primaryIndex->columns);

        // Check UNIQUE index
        $uniqueIndex = null;
        foreach ($table->indexes as $idx) {
            if ($idx->name === 'idx_code') {
                $uniqueIndex = $idx;
                break;
            }
        }
        $this->assertNotNull($uniqueIndex);
        $this->assertTrue($uniqueIndex->unique);
        $this->assertSame(['code'], $uniqueIndex->columns);

        // Check defaults
        $activeCol = $table->getColumn('active');
        $this->assertNotNull($activeCol);
        $this->assertSame('TRUE', $activeCol->default);

        $createdCol = $table->getColumn('created_at');
        $this->assertNotNull($createdCol);
        $this->assertSame('CURRENT_TIMESTAMP', $createdCol->default);
    }

    public function testParsingForeignKeyReferences(): void
    {
        $sql = "CREATE TABLE orders (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB;";

        $tables = $this->parser->parse($sql);
        $table = $tables[0];

        $this->assertCount(1, $table->foreignKeys);
        $fk = $table->foreignKeys[0];
        $this->assertSame('fk_orders_user', $fk->name);
        $this->assertSame('user_id', $fk->column);
        $this->assertSame('users', $fk->referencedTable);
        $this->assertSame('id', $fk->referencedColumn);
        $this->assertSame('CASCADE', $fk->onDelete);
    }

    /**
     * An ON UPDATE without an ON DELETE leaves the ON DELETE group unmatched
     * in the middle of the pattern — the one position where preg_match()
     * answers '' rather than leaving the key out. Both FK spellings.
     */
    public function testParsingForeignKeyWithOnUpdateButNoOnDelete(): void
    {
        $sql = "CREATE TABLE orders (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            shop_id INT UNSIGNED NOT NULL,
            CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE,
            FOREIGN KEY (shop_id) REFERENCES shops (id) ON UPDATE CASCADE
        ) ENGINE=InnoDB;";

        $foreignKeys = $this->parser->parse($sql)[0]->foreignKeys;

        $this->assertCount(2, $foreignKeys);
        foreach ($foreignKeys as $fk) {
            $this->assertNull($fk->onDelete, $fk->name);
            $this->assertSame('CASCADE', $fk->onUpdate, $fk->name);
        }
    }

    public function testParsingIndexDefinitions(): void
    {
        $sql = "CREATE TABLE logs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            event_type VARCHAR(50) NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_event_type (event_type),
            INDEX idx_created (created_at)
        ) ENGINE=InnoDB;";

        $tables = $this->parser->parse($sql);
        $table = $tables[0];

        $eventIdx = $table->getIndex('idx_event_type');
        $this->assertNotNull($eventIdx);
        $this->assertFalse($eventIdx->unique);
        $this->assertSame(['event_type'], $eventIdx->columns);

        $createdIdx = $table->getIndex('idx_created');
        $this->assertNotNull($createdIdx);
        $this->assertSame(['created_at'], $createdIdx->columns);
    }

    public function testParsingMultipleCreateTableStatements(): void
    {
        $sql = "
        CREATE TABLE table_a (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL
        ) ENGINE=InnoDB;

        CREATE TABLE table_b (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            value TEXT
        ) ENGINE=InnoDB;

        CREATE TABLE table_c (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY
        ) ENGINE=InnoDB;
        ";

        $tables = $this->parser->parse($sql);

        $this->assertCount(3, $tables);
        $this->assertSame('table_a', $tables[0]->name);
        $this->assertSame('table_b', $tables[1]->name);
        $this->assertSame('table_c', $tables[2]->name);
    }

    public function testParsingCommentsAreIgnored(): void
    {
        $sql = "
        -- This is a comment
        /* This is a multi-line
           comment */
        CREATE TABLE test_table (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            -- inline comment about name
            name VARCHAR(50) NOT NULL
        ) ENGINE=InnoDB;
        ";

        $tables = $this->parser->parse($sql);

        $this->assertCount(1, $tables);
        $this->assertSame('test_table', $tables[0]->name);
        $this->assertCount(2, $tables[0]->columns);
    }

    public function testParsingActualCoreSqlFileSucceeds(): void
    {
        $schemaPath = dirname(__DIR__, 3) . '/schema/core.sql';
        $tables = $this->parser->parseFile($schemaPath);

        $this->assertCount(95, $tables);

        $tableNames = array_map(fn($t) => $t->name, $tables);
        $this->assertContains('sent_email_claims', $tableNames);
        $this->assertContains('held_documents', $tableNames);
        $this->assertContains('firewall_credentials', $tableNames);
        // Free-text pages, the one table a route is born from
        // (ARCHITECTURE.md §8.116).
        $this->assertContains('text_pages', $tableNames);
        // The privacy policy's archived versions and who took note of
        // which (ARCHITECTURE.md §8.7ter, chantier RGPD IT-06).
        $this->assertContains('privacy_policy_versions', $tableNames);
        $this->assertContains('privacy_policy_acknowledgements', $tableNames);
        // The unit's additions to the register of processing activities
        // (ARCHITECTURE.md §8.7ter, chantier RGPD IT-08).
        $this->assertContains('privacy_register_complements', $tableNames);
        $this->assertContains('privacy_register_processings', $tableNames);
        $this->assertContains('privacy_requests', $tableNames);
        $this->assertContains('privacy_request_notes', $tableNames);
        // The copy of a person's data a request is answered with, while it
        // is prepared and until it is downloaded (chantier RGPD IT-11).
        $this->assertContains('privacy_exports', $tableNames);
        // A staff member's totem in one section for one year (#722).
        $this->assertContains('member_section_totems', $tableNames);
        // Where a mailing run actually landed (ARCHITECTURE.md §8.106).
        $this->assertContains('mail_seed_copies', $tableNames);
        // A location's safety copy on another (ARCHITECTURE.md §8.110).
        $this->assertContains('storage_protections', $tableNames);
        // The outbound transport's three (ARCHITECTURE.md §8.106).
        $this->assertContains('mail_providers', $tableNames);
        $this->assertContains('mail_lane_entries', $tableNames);
        // The credentials an address-book client authenticates with
        // (ARCHITECTURE.md §8.116).
        $this->assertContains('device_credentials', $tableNames);
        // An account's personal signature (ARCHITECTURE.md §8.125).
        $this->assertContains('user_account_signatures', $tableNames);
        // The per-account budget of push registrations (issue #1529).
        $this->assertContains('push_subscription_request_log', $tableNames);
        // The budget of secondary-address security alerts (issue #1531).
        $this->assertContains('member_email_alert_log', $tableNames);
        // The security-alert slots (issue #1531).
        $this->assertContains('security_alert_slots', $tableNames);
        $this->assertContains('mail_send_counters', $tableNames);
        // And the two the reserve, the queue and the circuit breaker need.
        $this->assertContains('mail_provider_health', $tableNames);
        $this->assertContains('mail_deferred_messages', $tableNames);
        // The seed copies (roadmap IT-07) — named for the reason below.
        $this->assertContains('mail_seed_copies', $tableNames);
        // The DMARC reports and their source lines (roadmap IT-06). Named
        // rather than merely counted: a count alone goes green for the
        // wrong two tables as readily as the right ones.
        $this->assertContains('mail_dmarc_reports', $tableNames);
        $this->assertContains('mail_dmarc_sources', $tableNames);
        // Which provider really hosts a recipient domain, read from its MX
        // records off the send path (issue #422).
        $this->assertContains('mail_domain_providers', $tableNames);
        // And the round trip that says whether what comes back reaches
        // anybody (roadmap IT-03).
        $this->assertContains('mail_return_probes', $tableNames);
        // Named as well as counted: a rename paired with any other table
        // addition keeps the total at 61 and would slip through (IT-05).
        $this->assertContains('mail_bounce_states', $tableNames);
        $this->assertContains('mail_send_receipts', $tableNames);
        $this->assertContains('operational_alerts', $tableNames);
        // Declared destinations for bytes (Core\Storage\Location) — in
        // core, not in the gallery that was only its first consumer.
        $this->assertContains('storage_locations', $tableNames);
        $this->assertContains('scout_years', $tableNames);
        $this->assertContains('members', $tableNames);
        $this->assertContains('user_accounts', $tableNames);
        $this->assertContains('magic_links', $tableNames);
        $this->assertContains('editable_contents', $tableNames);
        $this->assertContains('entity_changes', $tableNames);
        $this->assertContains('email_template_overrides', $tableNames);
        // The help assistant's quota and answer cache (§8.87).
        $this->assertContains('help_assistant_rate_limits', $tableNames);
        $this->assertContains('help_assistant_cache', $tableNames);
        $this->assertContains('help_topics_seen', $tableNames);
        // Moved in from modules/fees with the roster snapshot itself.
        $this->assertContains('fees_roster_snapshots', $tableNames);
        $this->assertContains('fees_roster_snapshot_members', $tableNames);
        $this->assertContains('member_desk_id_aliases', $tableNames);
        $this->assertContains('member_duplicate_candidates', $tableNames);
        $this->assertContains('files', $tableNames);
        $this->assertContains('age_branches', $tableNames);
        $this->assertContains('sections', $tableNames);
        $this->assertContains('member_photos', $tableNames);
        $this->assertContains('section_staff_photos', $tableNames);
        $this->assertContains('member_emails', $tableNames);
        $this->assertContains('member_section_periods', $tableNames);
        $this->assertContains('section_documents', $tableNames);
        $this->assertContains('badges', $tableNames);
        $this->assertContains('member_badges', $tableNames);
        $this->assertContains('push_subscriptions', $tableNames);
        $this->assertContains('notifications', $tableNames);
        $this->assertContains('backups', $tableNames);
        $this->assertContains('update_history', $tableNames);
        $this->assertContains('scout_year_transition_steps', $tableNames);

        // Verify scout_years structure
        $scoutYears = null;
        foreach ($tables as $table) {
            if ($table->name === 'scout_years') {
                $scoutYears = $table;
                break;
            }
        }
        $this->assertNotNull($scoutYears);
        $this->assertNotNull($scoutYears->getColumn('id'));
        $this->assertNotNull($scoutYears->getColumn('label'));
        $this->assertNotNull($scoutYears->getColumn('start_date'));
        $this->assertNotNull($scoutYears->getColumn('end_date'));
        $this->assertNotNull($scoutYears->getColumn('is_current'));
        $this->assertNotNull($scoutYears->getColumn('created_at'));

        // Verify members structure
        $members = null;
        foreach ($tables as $table) {
            if ($table->name === 'members') {
                $members = $table;
                break;
            }
        }
        $this->assertNotNull($members);
        $this->assertNotNull($members->getColumn('id'));
        $this->assertNotNull($members->getColumn('desk_id'));
    }

    public function testParsingFileThrowsForMissingFile(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->parser->parseFile('/nonexistent/path/schema.sql');
    }

    public function testParseDropsExtractsTableAndColumn(): void
    {
        $sql = 'ALTER TABLE badges DROP COLUMN icon;';

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([['table' => 'badges', 'column' => 'icon']], $drops);
    }

    /**
     * `DROP EMPTY COLUMN` (#1736) marks the drop and nothing else: the
     * statement after it is read as usual, and a plain drop carries no mark.
     */
    public function testParseDropsReadsDropEmptyColumn(): void
    {
        $sql = "ALTER TABLE camp_places DROP EMPTY COLUMN `address`;\n"
            . "ALTER TABLE camp_places DROP COLUMN legacy;\n"
            . "ALTER TABLE camp_places DROP INDEX idx_old;";

        $this->assertSame([
            ['table' => 'camp_places', 'column' => 'address', 'when_empty' => true],
            ['table' => 'camp_places', 'column' => 'legacy'],
            ['table' => 'camp_places', 'index' => 'idx_old'],
        ], $this->parser->parseDrops($sql));
    }

    /**
     * A rollback or a restore extracts older code over the tree and leaves a
     * newer drops.sql in place. The pattern below is the parser's as it was
     * before #1736, copied verbatim: it must find no drop in any guarded line
     * of the repository, or an older runner would drop values not yet carried
     * over.
     */
    public function testAParserOlderThanDropEmptyColumnSeesNoDropInAGuardedLine(): void
    {
        $preDropEmptyPattern = '/ALTER\s+TABLE\s+[`]?(\w+)[`]?\s+DROP\s+'
            . '(?:COLUMN\s+[`]?(\w+)[`]?|FOREIGN\s+KEY\s+[`]?(\w+)[`]?|INDEX\s+[`]?(\w+)[`]?)/si';
        $preDropEmptyTablePattern = '/DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?[`]?(\w+)[`]?/si';

        $files = array_merge(
            glob(dirname(__DIR__, 3) . '/modules/*/drops.sql') ?: [],
            glob(dirname(__DIR__, 3) . '/schema/drops.sql') ?: []
        );
        $guarded = 0;
        foreach ($files as $file) {
            foreach (explode(';', (string) file_get_contents($file)) as $statement) {
                $statement = preg_replace('/^\s*--.*$/m', '', $statement) ?? '';
                if (preg_match('/DROP\s+EMPTY\s+COLUMN/i', $statement) !== 1) {
                    continue;
                }
                $guarded++;
                $where = $file . ': ' . trim($statement);
                $this->assertSame(0, preg_match($preDropEmptyPattern, $statement), $where);
                $this->assertSame(0, preg_match($preDropEmptyTablePattern, $statement), $where);
            }
        }
        $this->assertGreaterThan(0, $guarded, 'No guarded drop found: the test would prove nothing.');
    }

    public function testParseDropsHandlesMultipleStatementsAndBackticks(): void
    {
        $sql = "ALTER TABLE `badges` DROP COLUMN `icon`;\nALTER TABLE members DROP COLUMN legacy_flag;";

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([
            ['table' => 'badges', 'column' => 'icon'],
            ['table' => 'members', 'column' => 'legacy_flag'],
        ], $drops);
    }

    public function testParseDropsExtractsAnIndexDrop(): void
    {
        $sql = "ALTER TABLE `presences_event_links` DROP INDEX `idx_presences_link_event`;\n"
            . 'ALTER TABLE badges DROP FOREIGN KEY fk_badges_old;';

        $this->assertSame([
            ['table' => 'presences_event_links', 'index' => 'idx_presences_link_event'],
            ['table' => 'badges', 'constraint' => 'fk_badges_old'],
        ], $this->parser->parseDrops($sql));
    }

    public function testParseDropsIgnoresCommentedOutStatements(): void
    {
        $sql = "-- ALTER TABLE badges DROP COLUMN icon;\nSELECT 1;";

        $this->assertSame([], $this->parser->parseDrops($sql));
    }

    public function testParseDropsIgnoresNonDropStatements(): void
    {
        $sql = 'CREATE TABLE badges (id INT, name VARCHAR(100));';

        $this->assertSame([], $this->parser->parseDrops($sql));
    }

    public function testParseDropsExtractsTableAndConstraintForForeignKeyDrop(): void
    {
        $sql = 'ALTER TABLE finance_transactions DROP FOREIGN KEY fk_ft_fiscal_year;';

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([['table' => 'finance_transactions', 'constraint' => 'fk_ft_fiscal_year']], $drops);
    }

    public function testParseDropsHandlesMixedColumnAndForeignKeyDropsInOrder(): void
    {
        $sql = "ALTER TABLE badges DROP COLUMN icon;\nALTER TABLE finance_transactions DROP FOREIGN KEY fk_ft_fiscal_year;\nALTER TABLE members DROP COLUMN legacy_flag;";

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([
            ['table' => 'badges', 'column' => 'icon'],
            ['table' => 'finance_transactions', 'constraint' => 'fk_ft_fiscal_year'],
            ['table' => 'members', 'column' => 'legacy_flag'],
        ], $drops);
    }

    public function testParseDropsExtractsWholeTableDrops(): void
    {
        $sql = 'DROP TABLE sos_calendar_sync;';

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([['table' => 'sos_calendar_sync', 'drop_table' => true]], $drops);
    }

    public function testParseDropsAcceptsIfExistsAndBackticksOnTableDrops(): void
    {
        $sql = 'DROP TABLE IF EXISTS `sos_calendar_sync`;';

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([['table' => 'sos_calendar_sync', 'drop_table' => true]], $drops);
    }

    public function testParseDropsIgnoresCommentedOutTableDrops(): void
    {
        $sql = "-- DROP TABLE sos_calendar_sync;\nSELECT 1;";

        $this->assertSame([], $this->parser->parseDrops($sql));
    }

    public function testParseDropsDoesNotMistakeAColumnDropForATableDrop(): void
    {
        // The two forms coexist in one file; a column drop must never
        // additionally surface as a whole-table drop.
        $sql = "ALTER TABLE badges DROP COLUMN icon;\nDROP TABLE sos_calendar_sync;";

        $drops = $this->parser->parseDrops($sql);

        $this->assertSame([
            ['table' => 'badges', 'column' => 'icon'],
            ['table' => 'sos_calendar_sync', 'drop_table' => true],
        ], $drops);
    }

    public function testParseDropsFileReadsTheSosModuleTableDrop(): void
    {
        $drops = $this->parser->parseDropsFile(dirname(__DIR__, 3) . '/modules/sos_staff/drops.sql');

        $this->assertContains(['table' => 'sos_calendar_sync', 'drop_table' => true], $drops);
    }

    public function testParseDropsFileReturnsEmptyArrayForMissingFile(): void
    {
        $this->assertSame([], $this->parser->parseDropsFile('/nonexistent/drops.sql'));
    }

    public function testParseDropsFileReadsRealDropsFile(): void
    {
        $drops = $this->parser->parseDropsFile(dirname(__DIR__, 3) . '/schema/drops.sql');

        $this->assertContains(['table' => 'badges', 'column' => 'icon'], $drops);
    }
}
