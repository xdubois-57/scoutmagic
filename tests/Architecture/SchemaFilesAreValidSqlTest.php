<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Database\SchemaFiles;
use PHPUnit\Framework\TestCase;
use Tests\SchemaSqlScanner;

/**
 * No schema file has a comma before a closing parenthesis (issue #1517).
 *
 * `modules/rental/schema.sql` ended the `rental_assets` definition with a
 * comma and then a comment announcing an index that did not exist. The
 * site's own parser (`Core\Database\SqlParser`) tolerates that, so nothing
 * failed; the `mysql` client loading the file by hand answered
 * `ERROR 1064` at that table and then failed every table that references
 * it. The schema files present themselves as the one source of truth for
 * the schema, so they have to be SQL a server accepts, not SQL this
 * project's parser forgives.
 *
 * This is the cheap half, run on every `phpunit`: a `, )` is never valid in
 * any statement these files hold. The other half loads each raw file on the
 * engine production runs — `Tests\Core\Database\RawSchemaFilesOnMysqlTest`,
 * group `database`.
 */
final class SchemaFilesAreValidSqlTest extends TestCase
{
    public function testNoSchemaFileHasACommaBeforeAClosingParenthesis(): void
    {
        $root = dirname(__DIR__, 2);
        $files = SchemaFiles::all($root);
        $offenders = [];

        foreach ($files as $path) {
            foreach (SchemaSqlScanner::trailingCommaLines((string) file_get_contents($path)) as $line) {
                $offenders[] = str_replace($root . '/', '', $path) . ':' . $line;
            }
        }

        $this->assertGreaterThanOrEqual(10, count($files), 'the scan found almost no schema files to read');
        $this->assertSame(
            [],
            $offenders,
            "A comma before a closing parenthesis is a syntax error on MySQL and MariaDB (ERROR 1064), "
            . "although SqlParser forgives it (issue #1517):\n  " . implode("\n  ", $offenders) . "\n"
        );
    }

    /**
     * A reader that finds nothing approves everything: it is shown the shape
     * of the real defect — a comma, a comment, a parenthesis — and the shapes
     * that look like it and are not.
     */
    public function testTheDetectorSeesTheDefectAndNothingThatResemblesIt(): void
    {
        $defect = "CREATE TABLE t (\n    a INT,\n    KEY idx_a (a),\n    -- an index that is not there\n) ENGINE=InnoDB;\n";
        // The line of the comma itself, not of the parenthesis that follows the comment.
        $this->assertSame([3], SchemaSqlScanner::trailingCommaLines($defect));
        $this->assertSame([1], SchemaSqlScanner::trailingCommaLines("SELECT (1,\n)"));
        $this->assertSame([1], SchemaSqlScanner::trailingCommaLines("f(a,/* x */)"));

        $this->assertSame([], SchemaSqlScanner::trailingCommaLines("CREATE TABLE t (\n    a INT,\n    b INT\n);"));
        $this->assertSame([], SchemaSqlScanner::trailingCommaLines("CREATE TABLE t (a ENUM('a,)', 'b') COMMENT 'x, )');"));
        $this->assertSame([], SchemaSqlScanner::trailingCommaLines("-- a, )\nCREATE TABLE t (a INT /* b, ) */);"));
        $this->assertSame([], SchemaSqlScanner::trailingCommaLines("CREATE TABLE t (a VARCHAR(5) DEFAULT 'it''s, )');"));
    }

    public function testTheReaderSplitsStatementsWithoutCuttingLiteralsOrComments(): void
    {
        $sql = "-- header; not a statement\nCREATE TABLE a (x INT COMMENT 'a;b');\n/* c; */ CREATE TABLE b (y INT);\n";

        $this->assertSame(
            ["CREATE TABLE a (x INT COMMENT 'a;b')", 'CREATE TABLE b (y INT)'],
            SchemaSqlScanner::statements($sql)
        );
    }
}
