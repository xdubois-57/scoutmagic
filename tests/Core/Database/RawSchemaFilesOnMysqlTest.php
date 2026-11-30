<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\SchemaFiles;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\SchemaSqlScanner;
use Tests\UsesProductionEngine;

/**
 * Every schema file loads, as written, on the engine production runs
 * (issue #1517).
 *
 * The suite reads these files through `Core\Database\SqlParser`, which
 * forgives what a server does not: `modules/rental/schema.sql` carried a
 * trailing comma for as long as nobody loaded it by hand, and the `mysql`
 * client answered `ERROR 1064` at that table and then failed every table
 * that references it. The files present themselves as the one source of
 * truth for the schema, so they are submitted to a server the way a
 * maintainer would: core first, then each module, statement by statement,
 * into a database that holds nothing yet.
 *
 * Statement by statement, because PDO's `exec()` of a multi-statement
 * string reports only the first statement's error and silently drops the
 * rest — a defect in the third table would pass. Comments are removed by
 * `Tests\SchemaSqlScanner` before sending, which changes nothing a server
 * would read.
 *
 * Its own database, not the fixture's: `UsesProductionEngine::
 * productionEngine()` builds a database through the migration, which is the
 * very reading this test refuses to rely on. The trait supplies the
 * connection, and the skip-or-fail rule when no server answers.
 */
#[Group('database')]
final class RawSchemaFilesOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private string $database = '';

    protected function tearDown(): void
    {
        if ($this->database !== '') {
            self::productionEngineConnection()->getPdo()->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
            $this->database = '';
        }
    }

    public function testEveryRawSchemaFileLoadsOnAnEmptyDatabase(): void
    {
        // Generated here from `[a-z0-9_]` only — an identifier cannot be a
        // bound parameter (see UsesProductionEngine::createProductionEngineDatabase()).
        $this->database = 'sm_rawschema_' . getmypid() . '_' . bin2hex(random_bytes(3));
        self::productionEngineConnection()->getPdo()->exec(
            'CREATE DATABASE `' . $this->database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
        $pdo = self::productionEngineConnection($this->database)->getPdo();

        $files = SchemaFiles::all(dirname(__DIR__, 3));
        $this->assertGreaterThanOrEqual(10, count($files), 'the load found almost no schema files to read');

        $failures = [];
        $loaded = 0;
        foreach ($files as $file) {
            $name = str_replace(dirname(__DIR__, 3) . '/', '', $file);
            foreach (SchemaSqlScanner::statements((string) file_get_contents($file)) as $statement) {
                try {
                    $pdo->exec($statement);
                    $loaded++;
                } catch (\PDOException $e) {
                    $failures[] = $name . ': ' . substr(preg_replace('/\s+/', ' ', $statement) ?? '', 0, 60)
                        . '… → ' . $e->getMessage();
                }
            }
        }

        $this->assertSame(
            [],
            $failures,
            "A schema file is not SQL the server accepts as written (issue #1517):\n  "
            . implode("\n  ", $failures) . "\n"
        );
        $tables = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        )->fetchColumn();
        $this->assertSame($loaded, $tables, 'every statement is a CREATE TABLE: each one is expected to leave a table');
    }

    /** The premise: this runs on a real server, where a trailing comma is an error — not on SQLite, which would not say. */
    public function testThisEngineRefusesATrailingComma(): void
    {
        $this->assertNotSame('sqlite', self::productionEngineConnection()->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));

        $this->expectException(\PDOException::class);
        self::productionEngineConnection()->getPdo()->exec('SELECT 1 FROM (SELECT 1,)  AS t');
    }
}
