<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Restore;

use Core\Database\SqlStatementScanner;
use Core\Maintenance\BackupException;
use Core\Maintenance\BackupPresence;
use Core\Maintenance\ConfigOnlyRestore;
use Core\Maintenance\RestoreArchiveCheck;
use Core\Security\EncryptionService;

/**
 * What an uploaded archive is, read from what it holds and never from its
 * name (issue #2139).
 *
 * A backup of this server is restored by its `backups` row, whose type says
 * what it is. An uploaded archive has no row: its name is whatever the
 * browser kept, and a « Configuration seule » archive used to be replayed
 * as a whole database — every table dropped and recreated, two of them
 * filled, the members and the finances gone. So the dump is read once,
 * before anything is written:
 *
 * - **configuration**: rows in `settings`, and in no table but `settings`
 *   and `module_registry` — restored by {@see ConfigOnlyRestore}, exactly as
 *   from the list;
 * - **export**: nothing beside the dump, and rows of other tables — a
 *   « Base de données » export, refused with the sentence the list uses;
 * - **full**: the site's files beside the dump. Its encrypted columns must
 *   read with this site's keys, or nobody could sign in once it is
 *   restored: the address of its first account is decrypted, and an archive
 *   whose address does not decrypt — another installation's — is refused,
 *   as is one that holds no account at all.
 *
 * **Nothing of the dump is run here.** The account's address is read out of
 * the `INSERT` by a parser of the one format the site writes
 * (`Core\Database\DatabaseDumper`): this check happens before the safety
 * copy, and an archive that is refused must have changed nothing.
 */
final class UploadedBackup
{
    /** Said when the archive's encrypted columns do not read with this site's keys. */
    public const FOREIGN_REFUSAL = 'Restauration refusée. Cette sauvegarde vient d\'une autre installation : '
        . 'ses données chiffrées ne se lisent pas avec les clés de ce site, et plus personne ne pourrait '
        . 'se connecter. Pour transporter un site, faites une sauvegarde portable et restaurez-la avec sa '
        . 'phrase de passe. Rien n\'a été modifié.';

    /** Said when a full archive holds no account. */
    public const NO_ACCOUNT_REFUSAL = 'Restauration refusée. Cette sauvegarde ne contient aucun compte : '
        . 'plus personne ne pourrait se connecter au site restauré. Rien n\'a été modifié.';

    private const READ_BYTES = 1048576;

    private const ACCOUNTS_TABLE = 'user_accounts';

    private const EMAIL_COLUMN = 'email_encrypted';

    /** The context the address is encrypted with (`Core\Security\UserAccountRepository`). */
    private const EMAIL_CONTEXT = 'user_accounts.email';

    /** What a backslash stands for in a MySQL string literal; any other character stands for itself. */
    private const ESCAPES = ['0' => "\0", 'b' => "\x08", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1A"];

    /**
     * @param array<string, true> $tablesWithRows
     */
    private function __construct(
        private readonly array $tablesWithRows,
        private readonly bool $holdsFiles,
        private readonly ?string $accountsCreate,
        private readonly ?string $accountsInsert
    ) {
    }

    /**
     * Reads the archive's entry names and its extracted dump, a piece at a
     * time: the memory this takes is that of the dump's longest statement,
     * as for the restore itself.
     *
     * @throws BackupException when either cannot be read
     */
    public static function inspect(string $zipPath, string $dumpPath): self
    {
        return self::fromDump($dumpPath, self::archiveHoldsFiles($zipPath));
    }

    /**
     * The dump alone, with what the archive around it holds already known.
     *
     * @throws BackupException
     */
    public static function fromDump(string $dumpPath, bool $holdsFiles): self
    {
        $handle = @fopen($dumpPath, 'rb');
        if ($handle === false) {
            throw new BackupException('La base de données de cette sauvegarde est illisible.');
        }

        $tables = [];
        $create = null;
        $insert = null;
        $scanner = new SqlStatementScanner();
        try {
            do {
                $piece = fread($handle, self::READ_BYTES);
                if ($piece === false) {
                    throw new BackupException('La base de données de cette sauvegarde est illisible.');
                }
                $final = feof($handle);
                foreach ($scanner->feed($piece, $final) as $statement) {
                    $statement = self::withoutLeadingComments($statement);
                    if (preg_match('/^INSERT\s+INTO\s+`([^`]+)`/i', $statement, $match) === 1) {
                        $tables[$match[1]] = true;
                        if ($match[1] === self::ACCOUNTS_TABLE) {
                            $insert ??= $statement;
                        }
                    } elseif (preg_match('/^CREATE\s+TABLE\s+`' . self::ACCOUNTS_TABLE . '`/i', $statement) === 1) {
                        $create = $statement;
                    }
                }
            } while (!$final);
        } finally {
            fclose($handle);
        }

        return new self($tables, $holdsFiles, $create, $insert);
    }

    /**
     * A « Configuration seule » archive: rows in `settings`, and in no table
     * but the two {@see ConfigOnlyRestore} brings back.
     */
    public function isConfiguration(): bool
    {
        return isset($this->tablesWithRows['settings'])
            && array_diff(array_keys($this->tablesWithRows), ConfigOnlyRestore::TABLES) === [];
    }

    /**
     * Why this archive is not restored here, as `[reason, sentence]`, or
     * null when it is.
     *
     * @return array{0: string, 1: string}|null
     */
    public function refusal(EncryptionService $encryption): ?array
    {
        if ($this->isConfiguration()) {
            return null;
        }
        if (!$this->holdsFiles) {
            return ['export_only', BackupPresence::EXPORT_REFUSAL];
        }
        if ($this->accountsInsert === null) {
            return ['no_account', self::NO_ACCOUNT_REFUSAL];
        }

        $address = $this->firstAccountAddress();
        if ($address === null) {
            return ['foreign', self::FOREIGN_REFUSAL];
        }
        try {
            $encryption->decrypt($address, self::EMAIL_CONTEXT);
        } catch (\Throwable) {
            return ['foreign', self::FOREIGN_REFUSAL];
        }

        return null;
    }

    /**
     * Whether the archive holds a file beside its dump: the site's own
     * trees, which an export and a configuration archive never carry.
     *
     * @throws BackupException
     */
    private static function archiveHoldsFiles(string $zipPath): bool
    {
        $zip = new \ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new BackupException('Ce fichier n\'est pas une archive de sauvegarde lisible.');
        }

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                if ($name !== RestoreArchiveCheck::DATABASE_MEMBER && !str_ends_with($name, '/')) {
                    return true;
                }
            }

            return false;
        } finally {
            $zip->close();
        }
    }

    /** The `--` and `#` lines the dump writes before a statement. */
    private static function withoutLeadingComments(string $statement): string
    {
        return ltrim((string) preg_replace('/^(?:\s*(?:--|#)[^\n]*(?:\n|$))+/', '', $statement));
    }

    /**
     * The encrypted address of the first account the dump inserts, as raw
     * bytes, or null when the statement is not in the form the site writes.
     */
    private function firstAccountAddress(): ?string
    {
        $insert = (string) $this->accountsInsert;
        $pattern = '/^INSERT\s+INTO\s+`' . self::ACCOUNTS_TABLE . '`\s*(?:\(([^)]*)\)\s*)?VALUES\s*\(/i';
        if (preg_match($pattern, $insert, $match) !== 1) {
            return null;
        }

        $columns = ($match[1] ?? '') !== ''
            ? self::quotedNames($match[1])
            : self::quotedNames(self::columnLines((string) $this->accountsCreate));
        $position = array_search(self::EMAIL_COLUMN, $columns, true);
        if ($position === false) {
            return null;
        }

        $values = self::firstRow($insert, strlen($match[0]));

        return isset($values[$position]) ? self::bytesOf($values[$position]) : null;
    }

    /**
     * The column lines of a `CREATE TABLE`: those starting with a quoted
     * name, never a key or a constraint.
     */
    private static function columnLines(string $create): string
    {
        preg_match_all('/^\s*(`[^`]+`)\s/m', $create, $matches);

        return implode(',', $matches[1]);
    }

    /**
     * @return list<string>
     */
    private static function quotedNames(string $list): array
    {
        preg_match_all('/`([^`]+)`/', $list, $matches);

        return $matches[1];
    }

    /**
     * The values of the row starting at `$offset`, each as
     * `[quoted, text]` — the text unescaped when it was a string literal,
     * as written otherwise. Empty when the row does not end.
     *
     * @return list<array{0: bool, 1: string}>
     */
    private static function firstRow(string $insert, int $offset): array
    {
        $values = [];
        $length = strlen($insert);
        $i = $offset;
        while ($i < $length) {
            while ($i < $length && ctype_space($insert[$i])) {
                $i++;
            }
            if ($i < $length && $insert[$i] === '\'') {
                [$text, $i] = self::stringLiteral($insert, $i + 1);
                if ($text === null) {
                    return [];
                }
                $values[] = [true, $text];
            } else {
                $start = $i;
                while ($i < $length && $insert[$i] !== ',' && $insert[$i] !== ')') {
                    $i++;
                }
                $values[] = [false, trim(substr($insert, $start, $i - $start))];
            }
            while ($i < $length && ctype_space($insert[$i])) {
                $i++;
            }
            if ($i >= $length) {
                return [];
            }
            if ($insert[$i] === ')') {
                return $values;
            }
            $i++;
        }

        return [];
    }

    /**
     * A string literal from just after its opening quote: its text and the
     * position after its closing quote, or a null text when it never closes.
     *
     * @return array{0: ?string, 1: int}
     */
    private static function stringLiteral(string $sql, int $i): array
    {
        $text = '';
        $length = strlen($sql);
        while ($i < $length) {
            $char = $sql[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $text .= self::ESCAPES[$sql[$i + 1]] ?? $sql[$i + 1];
                $i += 2;
                continue;
            }
            if ($char === '\'') {
                if ($i + 1 < $length && $sql[$i + 1] === '\'') {
                    $text .= '\'';
                    $i += 2;
                    continue;
                }

                return [$text, $i + 1];
            }
            $text .= $char;
            $i++;
        }

        return [null, $i];
    }

    /**
     * The bytes a value stands for: a hexadecimal literal decoded (the form
     * the dump writes a BLOB in), a string literal as unescaped, NULL and
     * anything else as no value.
     *
     * @param array{0: bool, 1: string} $value
     */
    private static function bytesOf(array $value): ?string
    {
        [$quoted, $text] = $value;
        if ($quoted) {
            return $text;
        }
        if (preg_match('/^0x((?:[0-9A-Fa-f]{2})+)$/', $text, $match) === 1) {
            $bytes = hex2bin($match[1]);

            return $bytes === false ? null : $bytes;
        }

        return null;
    }
}
