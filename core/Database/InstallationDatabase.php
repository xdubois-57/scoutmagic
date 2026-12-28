<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

use Core\Security\EncryptionService;

/**
 * What `/setup` needs to know about a database before it uses it (issue
 * #2138): whether it is this application's own schema with nobody in it,
 * and whether it is THIS site's database. It only reads.
 */
final class InstallationDatabase
{
    /**
     * The two tables that say somebody lives here, each with a column no
     * other application is likely to have: `members` is a common name.
     */
    private const IDENTITY_TABLES = [
        'user_accounts' => 'email_blind_index',
        'members' => 'desk_id',
    ];

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /** @return array<string> */
    public function tables(): array
    {
        return (new SchemaIntrospector($this->pdo))->getTables();
    }

    /**
     * The application's schema, without one account or member: what the
     * wizard created itself before the page was reloaded, or what a full
     * reset left behind. Taken over as it is, nothing to empty.
     *
     * A table the schema files do not declare is somebody else's, whatever
     * the other tables are: such a database keeps the wizard's warning.
     *
     * @param array<string> $schemaFiles every declared schema file
     */
    public function isOwnSchemaWithNobodyInIt(array $schemaFiles): bool
    {
        $tables = $this->tables();
        if (array_diff(array_keys(self::IDENTITY_TABLES), $tables) !== []) {
            return false;
        }

        $declared = [];
        $parser = new SqlParser();
        foreach ($schemaFiles as $file) {
            foreach ($parser->parseFile($file) as $table) {
                $declared[] = $table->name;
            }
        }
        if (array_diff($tables, $declared) !== []) {
            return false;
        }

        $introspector = new SchemaIntrospector($this->pdo);
        foreach (self::IDENTITY_TABLES as $table => $signature) {
            $columns = array_map(
                static fn(ColumnDefinition $column): string => $column->name,
                $introspector->getColumns($table)
            );
            if (!in_array($signature, $columns, true)) {
                return false;
            }
        }

        return !$this->isInhabited();
    }

    /** Whether at least one account's address opens with these keys. */
    public function belongsTo(EncryptionService $encryption): bool
    {
        if (!in_array('user_accounts', $this->tables(), true)) {
            return false;
        }

        try {
            $statement = $this->pdo->query('SELECT email_encrypted FROM user_accounts');
        } catch (\PDOException) {
            // Another application's table of the same name.
            return false;
        }
        while ($statement !== false && ($email = $statement->fetchColumn()) !== false) {
            try {
                $encryption->decrypt((string) $email, 'user_accounts.email');
                $statement->closeCursor();

                return true;
            } catch (\Throwable) {
                // Another site's row, or a damaged one: the next may open.
            }
        }

        return false;
    }

    /** One account or one member is enough. */
    private function isInhabited(): bool
    {
        $statement = $this->pdo->query(
            'SELECT EXISTS (SELECT 1 FROM user_accounts) OR EXISTS (SELECT 1 FROM members)'
        );

        return $statement === false || (int) $statement->fetchColumn() !== 0;
    }
}
