<?php

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\DatabaseRestorer;
use Core\Database\SqlStatementScanner;
use PHPUnit\Framework\TestCase;

/**
 * The scanner that lets a restore read a dump piece by piece (issue
 * #1581): the same statements whatever the size of the pieces, and a
 * memory use that does not grow with the dump.
 */
final class SqlStatementScannerTest extends TestCase
{
    /**
     * Every construct whose two characters may be cut apart by a piece
     * boundary: `--`, `/*`, `*\/`, a doubled quote, a backslash escape.
     */
    private const DUMP = "SET NAMES utf8mb4;\n"
        . "-- a comment with a 'quote and a ; semicolon\n"
        . "INSERT INTO t VALUES ('a;b', 'it''s', \"d;q\", 'back\\'slash; ok', 'z\\\\');\n"
        . "/*!40101 SET x=1 */;\n"
        . "/* block ' with ; inside */ DELETE FROM t;\n"
        . "# a hash comment with ' and ;\n"
        . "SELECT 'fin'\n"
        . ";SELECT 1";

    public function testTheWholeTextGivesTheStatementsTheOldSplitterGave(): void
    {
        $this->assertSame([
            'SET NAMES utf8mb4;',
            "-- a comment with a 'quote and a ; semicolon\n"
                . "INSERT INTO t VALUES ('a;b', 'it''s', \"d;q\", 'back\\'slash; ok', 'z\\\\');",
            '/*!40101 SET x=1 */;',
            "/* block ' with ; inside */ DELETE FROM t;",
            "# a hash comment with ' and ;\nSELECT 'fin'\n;",
            'SELECT 1',
        ], DatabaseRestorer::splitStatements(self::DUMP));
    }

    /** @return iterable<string, array{int}> */
    public static function pieceSizes(): iterable
    {
        foreach ([1, 2, 3, 4, 5, 7, 11, 13, 64, 1000] as $size) {
            yield "pieces of {$size} byte(s)" => [$size];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pieceSizes')]
    public function testTheStatementsDoNotDependOnWhereTheInputWasCut(int $size): void
    {
        $scanner = new SqlStatementScanner();
        $statements = [];
        foreach (str_split(self::DUMP, $size) as $piece) {
            array_push($statements, ...$scanner->feed($piece));
        }
        array_push($statements, ...$scanner->feed('', true));

        $this->assertSame(DatabaseRestorer::splitStatements(self::DUMP), $statements);
    }

    public function testASplitInsideAMultibyteCharacterChangesNothing(): void
    {
        $dump = "INSERT INTO t VALUES ('réunion à 14h; prévoir ses chaussures de marche');\nSELECT 'é';";
        $scanner = new SqlStatementScanner();
        $statements = [];
        foreach (str_split($dump, 3) as $piece) {
            array_push($statements, ...$scanner->feed($piece));
        }
        array_push($statements, ...$scanner->feed('', true));

        $this->assertSame(DatabaseRestorer::splitStatements($dump), $statements);
    }

    public function testNothingIsReturnedBeforeTheStatementEndsOrTheInputDoes(): void
    {
        $scanner = new SqlStatementScanner();

        $this->assertSame([], $scanner->feed("INSERT INTO t VALUES ('a"));
        $this->assertSame([], $scanner->feed(";b'"));
        // The last character of a piece waits for the next one, which may
        // continue a two-character token: the `;` is still held here.
        $this->assertSame([], $scanner->feed(");"));
        $this->assertSame(
            ["INSERT INTO t VALUES ('a;b');", 'SELECT 1'],
            $scanner->feed("\nSELECT 1", true)
        );
    }

    public function testAnEmptyInputGivesNothing(): void
    {
        $this->assertSame([], (new SqlStatementScanner())->feed('', true));
        $this->assertSame([], (new SqlStatementScanner())->feed("  \n ", true));
    }

    /**
     * What the restore is for: a dump larger than the memory it may use.
     * Sixteen megabytes go through a megabyte at a time; the memory held
     * stays near that of one piece, not near that of the dump.
     */
    public function testTheMemoryUsedDoesNotGrowWithTheSizeOfTheDump(): void
    {
        $statement = "INSERT INTO t VALUES (1, '" . str_repeat('x', 990) . "');\n";
        $piece = str_repeat($statement, (int) floor(1048576 / strlen($statement)));
        $perPiece = substr_count($piece, ';');
        $scanner = new SqlStatementScanner();

        gc_collect_cycles();
        // The peak is the process's: an earlier test's must not count here.
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $count = 0;
        for ($i = 0; $i < 16; $i++) {
            $count += count($scanner->feed($piece));
        }
        $count += count($scanner->feed('', true));
        $peak = memory_get_peak_usage() - $before;

        $this->assertSame(16 * $perPiece, $count);
        $this->assertLessThan(8 * 1048576, memory_get_usage() - $before, 'nothing of the dump is kept');
        $this->assertLessThan(16 * 1048576, $peak, 'sixteen pieces went through, not sixteen pieces held');
    }
}
