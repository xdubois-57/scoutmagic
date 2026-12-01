<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

/**
 * Pure-PHP counterpart to DatabaseDumper: restores a .sql dump (as
 * produced by DatabaseDumper::dump(), i.e. ifsnop/mysqldump-php's output —
 * no DELIMITER changes, no stored routines/triggers in this schema) by
 * executing it over PDO, never shelling out to a `mysql` binary. Same
 * motivation as DatabaseDumper's own docblock: a shared host can lack the
 * `mysql` CLI entirely (disable_functions, or simply not installed) even
 * though PDO's own mysqlnd connection to the same server works fine — this
 * is what a failed dev-branch update's automatic rollback hit in practice
 * (BackupService::restoreDatabase() previously required the `mysql`
 * binary, so a rollback could fail with "mysql n'est pas disponible sur ce
 * serveur" on exactly the hosts most likely to need PHP-only restore).
 */
final class DatabaseRestorer
{
    /** How much of the dump is read at a time. */
    private const READ_BYTES = 1048576;

    /**
     * @throws \RuntimeException on any connection, read, or SQL failure
     */
    public static function restore(
        string $host,
        int $port,
        string $dbName,
        string $user,
        string $password,
        string $sqlFilePath
    ): void {
        // Read piece by piece (issue #1581): a dump larger than memory_limit
        // used to fail before the first statement, the whole file being read
        // and cut into an array first.
        $handle = @fopen($sqlFilePath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Impossible de lire le fichier de sauvegarde : {$sqlFilePath}");
        }

        try {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $dbName);
            $pdo = new \PDO($dsn, $user, $password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);

            $scanner = new SqlStatementScanner();
            while (!feof($handle)) {
                $piece = fread($handle, self::READ_BYTES);
                if ($piece === false) {
                    throw new \RuntimeException("Impossible de lire le fichier de sauvegarde : {$sqlFilePath}");
                }
                foreach ($scanner->feed($piece) as $statement) {
                    $pdo->exec($statement);
                }
            }
            foreach ($scanner->feed('', true) as $statement) {
                $pdo->exec($statement);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Splits a mysqldump-style .sql file into individual statements on
     * `;` — but only outside of quoted strings and comments, since a
     * naive `explode(';', ...)` breaks the moment any dumped text column
     * (a member's remark, an address, ...) contains a semicolon.
     * Backslash-escaped and doubled quotes are both honoured (MySQL
     * accepts both; PDO::quote()/mysqldump-php emit backslash-escaping,
     * but doubled quotes are cheap to also support defensively). `--` and
     * `#` line comments and `/* ... *\/` block comments are tracked so a
     * quote character inside one of them can't desynchronize the scanner
     * — this includes mysqldump's own `/*!40101 ... *\/;` version-gated
     * directives, which are left as their own single "statement" (a
     * comment-only string) and simply produce a no-op PDO::exec() call
     * rather than needing special-case handling.
     *
     * @return array<string>
     */
    public static function splitStatements(string $sql): array
    {
        return (new SqlStatementScanner())->feed($sql, true);
    }
}
