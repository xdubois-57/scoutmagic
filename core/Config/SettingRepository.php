<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Config;

class SettingRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            // The composite unique index does not hold a NULL core scope
            // (`uq_settings_core_key` does, since #1808), and a database
            // the migration has not yet settled may still hold duplicates:
            // the first registration remains authoritative for every read.
            'SELECT * FROM settings
             WHERE module_id IS NOT NULL OR id IN (
                 SELECT MIN(id) FROM settings WHERE module_id IS NULL GROUP BY setting_key
             )
             ORDER BY module_id, sort_order, setting_key'
        );
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByModuleAndKey(?string $moduleId, string $key): ?array
    {
        if ($moduleId === null) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM settings WHERE module_id IS NULL AND setting_key = ? ORDER BY id LIMIT 1'
            );
            $stmt->execute([$key]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM settings WHERE module_id = ? AND setting_key = ?'
            );
            $stmt->execute([$moduleId, $key]);
        }
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * A core setting's value read by a LOCKING read: inside a transaction,
     * a second session's locking read or write of the same row waits for
     * this one to commit — the read-modify-write of a list two writers
     * append to (Core\Privacy\Review\PrivacyReviewService). Null when
     * the row does not exist. Nothing to lock on SQLite, which has no such
     * clause and one writer at a time anyway.
     */
    public function findValueForUpdate(string $key): ?string
    {
        $find = $this->pdo->prepare(
            'SELECT id FROM settings WHERE module_id IS NULL AND setting_key = ? ORDER BY id LIMIT 1'
        );
        $find->execute([$key]);
        $id = $find->fetchColumn();
        if ($id === false) {
            return null;
        }

        // Locked by its primary key, not by (module_id, setting_key): a NULL
        // module_id makes that unique index a non-unique search for InnoDB,
        // which then also locks the neighbouring key — on MariaDB, the next
        // setting's row (Tests\Core\Privacy\Review\PrivacyReviewOnMysqlTest).
        $lock = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare('SELECT setting_value FROM settings WHERE id = ?' . $lock);
        $stmt->execute([(int) $id]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    public function insert(
        ?string $moduleId,
        string $key,
        string $value,
        string $type,
        string $label,
        string $description,
        ?string $regex,
        ?string $selectOptions,
        bool $editable,
        int $sortOrder
    ): void {
        $values = [
            $moduleId,
            $key,
            $value,
            $value,
            $type,
            $label,
            $description,
            $regex,
            $selectOptions,
            $editable ? 1 : 0,
            $sortOrder,
        ];

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO settings (module_id, setting_key, core_setting_key, setting_value, default_value, '
                    . 'setting_type, label, description, validation_regex, select_options, editable, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            // `core_setting_key` is what makes a second first registration
            // of a CORE key refuse (issue #1808): the composite unique index
            // cannot, NULL being different from every NULL in it.
            $stmt->execute(array_merge([$moduleId, $key, $moduleId === null ? $key : null], array_slice($values, 2)));
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42S22') {
                throw $e;
            }
            // The column does not exist YET: cron registers its settings
            // before it migrates the schema (public/cron.php), so on the
            // first tick after an update the table is still the earlier
            // one. The row is written as it always was — the migration
            // gives it its key (Core\Database\CoreSettingKeys) — rather than
            // the cron stopping on a column only the migration can add.
            $this->pdo->prepare(
                'INSERT INTO settings (module_id, setting_key, setting_value, default_value, setting_type, label, '
                    . 'description, validation_regex, select_options, editable, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute($values);
        }
    }

    /**
     * Self-heal default_value on an existing row — the register() call
     * site is the single source of truth for what a setting's declared
     * default is, and Core\Maintenance\Task\ResetSettingsHandler trusts
     * this column blindly. Without this, every setting registered before
     * this column existed (or whose declared default later changed) would
     * silently reset to NULL/empty instead of its real default the first
     * time "Paramètres par défaut" runs. SettingService::register() only
     * calls this when the stored default actually differs.
     *
     * **A value nobody customised follows the new default** (issue #355).
     * A row whose value still equals the default being replaced never
     * held anybody's choice — it holds what the release that created it
     * shipped. When a later release moves that default (a federation page
     * moved, say), leaving the value behind would keep every installed
     * site on the dead one for ever, the new default reaching fresh
     * installs only. So the same statement moves the value too, and only
     * that value: anything else was typed by someone and stays.
     *
     * One UPDATE, so the decision and the write cannot be separated by a
     * concurrent save: the comparison reads the row as it is when the
     * statement runs, not a snapshot taken earlier. `setting_value` is
     * assigned FIRST, and that order is load-bearing on MySQL/MariaDB,
     * which evaluate a single-table UPDATE's assignments left to right —
     * the CASE must see the OLD default_value (SQLite, and MariaDB's
     * SIMULTANEOUS_ASSIGNMENT mode, give every assignment the old values
     * anyway).
     *
     * The boundaries, each deliberate:
     * - compared as bytes on MySQL/MariaDB — the column's collation is
     *   case- and trailing-space-insensitive, and a value typed in another
     *   case is a customised value (SQLite's `=` is already binary);
     * - an old default of '' also matches a NULL value, the convention
     *   replaceIfUnchanged() and claimIfEmpty() follow: a value stored
     *   either way depending on how the row was created is not a choice;
     * - an old default of NULL (a row predating the column) matches
     *   nothing: there is no way to tell what the value was compared to;
     * - only a `url` setting follows. A URL default is a fact a release
     *   ships (a federal page, a destination); other defaults can be
     *   computed per installation — `site_name` is read from secrets.enc,
     *   an E2E harness pins numbers and switches — and a second
     *   registration with another default would take the unit's own value
     *   for an untouched one and overwrite it. A `secret` is therefore
     *   never moved either.
     */
    public function updateDefaultValue(?string $moduleId, string $key, string $defaultValue): void
    {
        $sameBytes = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'CAST(setting_value AS BINARY) = CAST(default_value AS BINARY)'
            : 'setting_value = default_value';

        $sql = "UPDATE settings SET setting_value = CASE WHEN setting_type = 'url' AND ({$sameBytes} "
            . "OR (default_value = '' AND setting_value IS NULL)) THEN ? ELSE setting_value END, "
            . 'default_value = ? WHERE setting_key = ? AND '
            . ($moduleId === null ? 'module_id IS NULL' : 'module_id = ?');

        $parameters = [$defaultValue, $defaultValue, $key];
        if ($moduleId !== null) {
            $parameters[] = $moduleId;
        }

        $this->pdo->prepare($sql)->execute($parameters);
    }

    /**
     * Rewrite the words of an existing row — label, description, sort
     * order — to what its register() call site now declares. Never the
     * value, the type or the validation: only what the Réglages page reads
     * to describe the setting.
     */
    public function updatePresentation(
        ?string $moduleId,
        string $key,
        string $label,
        string $description,
        int $sortOrder
    ): void {
        $sql = 'UPDATE settings SET label = ?, description = ?, sort_order = ? WHERE setting_key = ? AND '
            . ($moduleId === null ? 'module_id IS NULL' : 'module_id = ?');

        $parameters = [$label, $description, $sortOrder, $key];
        if ($moduleId !== null) {
            $parameters[] = $moduleId;
        }

        $this->pdo->prepare($sql)->execute($parameters);
    }

    /**
     * Rewrite what a row accepts — its type, validation expression and
     * select options — to what its register() call site now declares.
     * Never the value: SettingService::register() only calls this when the
     * stored value already satisfies the new rule (issue #1593).
     *
     * **Conditional on the value being `$expectedValue` still**, compared as
     * bytes where the engine's collation would call « A » and « a » equal,
     * so that a save landing between the check and this write cannot leave
     * a value the new rule refuses. A NULL value reads as `''`, the way the
     * service reads it.
     *
     * @param string|null $selectOptionsJson JSON list, null when none
     *
     * @return bool whether the rule was written (false: the value moved)
     */
    public function updateRule(
        ?string $moduleId,
        string $key,
        string $type,
        ?string $validationRegex,
        ?string $selectOptionsJson,
        string $expectedValue
    ): bool {
        $sameBytes = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'CAST(setting_value AS BINARY) = CAST(? AS BINARY)'
            : 'setting_value = ?';

        $sql = 'UPDATE settings SET setting_type = ?, validation_regex = ?, select_options = ? '
            . "WHERE setting_key = ? AND ({$sameBytes} OR (? = '' AND setting_value IS NULL)) AND "
            . ($moduleId === null ? 'module_id IS NULL' : 'module_id = ?');

        $parameters = [$type, $validationRegex, $selectOptionsJson, $key, $expectedValue, $expectedValue];
        if ($moduleId !== null) {
            $parameters[] = $moduleId;
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->rowCount() > 0;
    }

    /**
     * Resets every setting's value back to its declared default — module
     * spec "Paramètres par défaut" (Core\Maintenance\Task\
     * ResetSettingsHandler). A single UPDATE covering every row (core and
     * every module), not filtered by editable: `editable` false says a
     * setting is not edited on Réglages, not that it is no configuration —
     * many are written by a page of their own (the registration's
     * automatic decisions, the fee scale's year, the remote backup's
     * destination, the privacy delegate) and are reset like the others;
     * internal bookkeeping (e.g. cron_last_run) tolerates its default.
     *
     * Except the core settings the caller names in $keepCoreKeys: those
     * whose default would break something — a record of something that
     * happened (a review confirmed, its author), a one-time migration's
     * marker whose rerun would be harmful. Which keys those are, and why,
     * is the caller's knowledge, not this repository's
     * (ResetSettingsHandler::KEPT_ON_RESET).
     *
     * @param list<string> $keepCoreKeys
     */
    public function resetAllToDefaults(array $keepCoreKeys = []): void
    {
        if ($keepCoreKeys === []) {
            $this->pdo->exec('UPDATE settings SET setting_value = default_value');

            return;
        }
        $placeholders = implode(', ', array_fill(0, count($keepCoreKeys), '?'));
        $this->pdo->prepare(
            'UPDATE settings SET setting_value = default_value '
                . "WHERE NOT (module_id IS NULL AND setting_key IN ({$placeholders}))"
        )->execute($keepCoreKeys);
    }

    /**
     * Deletes named CORE settings rows (`module_id IS NULL`) outright.
     *
     * Core settings have no pruning mechanism at all: the one that exists
     * (deleteUndeclaredEditable() above, driven by
     * Core\Module\ModuleManager) is scoped to a module_id, and nothing
     * anywhere removes a `module_id IS NULL` row that stopped being
     * registered by the composition root. So a core setting that is
     * removed from public/index.php lives on forever in every installed
     * site's table — and, when it was editable, keeps rendering as a row
     * on Configuration > Réglages that no longer does anything.
     *
     * This is the deliberate, named counterpart: the caller lists exactly
     * the keys it is retiring, in a one-time guarded block (the
     * `scheduler_chain_settings_pruned` cleanup in public/index.php is the
     * first). Never call it with a list built by difference against what
     * is currently registered — the registration order in the composition
     * root is not a manifest, and half of it runs behind module-enabled
     * conditions.
     *
     * Returns the number of rows actually removed.
     *
     * @param string[] $keys
     */
    public function deleteCoreSettings(array $keys): int
    {
        if ($keys === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $stmt = $this->pdo->prepare(
            "DELETE FROM settings WHERE module_id IS NULL AND setting_key IN ({$placeholders})"
        );
        $stmt->execute(array_values($keys));

        return $stmt->rowCount();
    }

    /**
     * Deletes a module's `settings` rows that its manifest no longer
     * declares — the rows a removed setting leaves behind. Without this, a
     * setting dropped from a module.json stayed in the table forever and
     * kept rendering as an editable row on Configuration > Réglages, doing
     * nothing: the very confusion that dropping it was meant to end (the
     * calendar module's `event_reminder_hour` is the case that surfaced it).
     *
     * **Only editable rows**, and that restriction is what makes this safe:
     * every setting a module registers at RUNTIME rather than from its
     * manifest — finance's `..._seeded`/`..._running` bookkeeping flags,
     * and any future one — is registered with `editable = false` precisely
     * because it must never show up as a row someone can hand-edit. A
     * non-editable row is therefore never a candidate here, so an internal
     * flag can never be deleted for the crime of not being in the manifest.
     * Keep that contract: a runtime-registered module setting is always
     * non-editable.
     *
     * Returns the number of rows deleted. An empty $declaredKeys is a
     * no-op rather than "delete everything" — a manifest with no settings
     * at all is far more likely to be a caller mistake than a deliberate
     * "clear this module's settings".
     *
     * @param string[] $declaredKeys the keys the manifest declares
     */
    public function deleteUndeclaredEditable(string $moduleId, array $declaredKeys): int
    {
        if ($declaredKeys === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($declaredKeys), '?'));
        $stmt = $this->pdo->prepare(
            "DELETE FROM settings
             WHERE module_id = ? AND editable = 1 AND setting_key NOT IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$moduleId], array_values($declaredKeys)));

        return $stmt->rowCount();
    }

    /**
     * Conditional write: set the value only while the setting is still
     * empty, and report whether THIS call is the one that wrote it.
     *
     * Needed for lazily-generated, write-once values (Core\Statistics\
     * InstallationIdentityService's installation id): two concurrent
     * requests both finding the setting empty would otherwise both write,
     * and the installation would change identity depending on which UPDATE
     * landed last. A single `WHERE ... AND (setting_value IS NULL OR
     * setting_value = '')` statement makes the claim atomic — the loser
     * gets rowCount() 0 and adopts the winner's value on re-read.
     *
     * Returns false when the row doesn't exist at all, which the caller
     * must treat as a wiring error rather than as "already claimed".
     */
    public function claimIfEmpty(?string $moduleId, string $key, string $value): bool
    {
        if ($moduleId === null) {
            $stmt = $this->pdo->prepare(
                "UPDATE settings SET setting_value = ? WHERE module_id IS NULL AND setting_key = ? AND (setting_value "
                    . "IS NULL OR setting_value = '')"
            );
            $stmt->execute([$value, $key]);
        } else {
            $stmt = $this->pdo->prepare(
                "UPDATE settings SET setting_value = ? WHERE module_id = ? AND setting_key = ? AND (setting_value IS "
                    . "NULL OR setting_value = '')"
            );
            $stmt->execute([$value, $moduleId, $key]);
        }

        return $stmt->rowCount() === 1;
    }

    /**
     * Replace a setting's value only if it still holds $expected.
     *
     * The compare-and-swap sibling of {@see self::claimIfEmpty()}, and it
     * exists for the same class of bug one step further on: a value that
     * is READ, modified and written back — a list something appends to —
     * loses one of two concurrent appends, because both callers read the
     * same value before either wrote. `claimIfEmpty()` only guards the
     * FIRST write; this one guards every write after it.
     *
     * The loser gets `false` and re-reads, which is the whole protocol:
     * one statement decides, the database arbitrates, and no lock is held
     * across application code. `Core\Support\Ticket\SupportTicketSender`
     * is the caller this was written for (issue #199).
     *
     * An empty $expected matches a NULL column too, because a setting
     * registered with no value is stored either way depending on how it
     * was created, and a caller reading '' cannot tell which it saw.
     *
     * Returns false when the row does not exist at all, which the caller
     * must treat as a wiring error rather than as « somebody else won ».
     *
     * **A write of the value already there is reported as won, not lost.**
     * Without `MYSQL_ATTR_FOUND_ROWS` — this application does not set it —
     * MySQL's `rowCount()` counts rows it CHANGED, not rows it matched, so
     * an UPDATE writing back an identical value answers 0 and is
     * indistinguishable from « somebody else got there first ». A caller
     * retrying on false would then spin for ever. The state the caller
     * wanted is the state on disk, so the honest answer is true.
     */
    public function replaceIfUnchanged(?string $moduleId, string $key, string $expected, string $value): bool
    {
        if ($value === $expected) {
            return true;
        }

        // Compared as bytes on MySQL/MariaDB, like updateRule(): the
        // column's collation calls « Été » and « ete » equal, so a value
        // written meanwhile that differs only in case, accents or trailing
        // spaces would pass for the one the caller read, and the swap would
        // overwrite it (review of #1715). SQLite's `=` is already binary.
        $asBytes = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
        $stored = $asBytes ? 'CAST(setting_value AS BINARY)' : 'setting_value';
        $matchesExpected = $expected === ''
            ? "(setting_value IS NULL OR {$stored} = '')"
            : $stored . ' = ' . ($asBytes ? 'CAST(? AS BINARY)' : '?');

        $parameters = [$value];
        if ($moduleId === null) {
            // By the row's id, the one every read answers from (the lowest):
            // by (module_id, setting_key) the statement touched every
            // duplicate a core key could once hold and reported `false` for
            // ever, the write having happened (issue #1808).
            $id = $this->firstCoreRowId($key);
            if ($id === null) {
                return false;
            }
            $sql = 'UPDATE settings SET setting_value = ? WHERE id = ? AND '
                . $matchesExpected;
            $parameters[] = $id;
        } else {
            $sql = 'UPDATE settings SET setting_value = ? WHERE module_id = ? AND setting_key = ? AND '
                . $matchesExpected;
            $parameters[] = $moduleId;
            $parameters[] = $key;
        }

        if ($expected !== '') {
            $parameters[] = $expected;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parameters);

        return $stmt->rowCount() === 1;
    }

    /**
     * The id of a core setting's row — the lowest, which is the one every
     * read of it answers from — or null when the key has none.
     */
    private function firstCoreRowId(string $key): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM settings WHERE module_id IS NULL AND setting_key = ? ORDER BY id LIMIT 1'
        );
        $stmt->execute([$key]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id === false ? null : (int) $id;
    }

    /**
     * Whether a transaction is open on the connection — the caller's own,
     * once transactionally() has returned.
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Run a set of writes as one, so a failure half-way leaves nothing.
     *
     * Nested-transaction aware: a caller that already opened one keeps
     * ownership of it, because committing somebody else's transaction
     * early is a subtler bug than the one this method exists to prevent.
     *
     * @param callable(): void $writes
     */
    public function transactionally(callable $writes): void
    {
        if ($this->pdo->inTransaction()) {
            $writes();

            return;
        }

        $this->pdo->beginTransaction();
        try {
            $writes();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    public function updateValue(?string $moduleId, string $key, string $value): void
    {
        if ($moduleId === null) {
            $stmt = $this->pdo->prepare(
                'UPDATE settings SET setting_value = ? WHERE module_id IS NULL AND setting_key = ?'
            );
            $stmt->execute([$value, $key]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE settings SET setting_value = ? WHERE module_id = ? AND setting_key = ?'
            );
            $stmt->execute([$value, $moduleId, $key]);
        }
    }

    /**
     * @return array<
     *     string,
     *     array{label: string, icon: string|null, description: string|null, settings: array<int, array<string, mixed>>}
     * >
     */
    public function findAllGrouped(): array
    {
        $all = $this->findAll();
        $groups = [];

        foreach ($all as $row) {
            $groupId = $row['module_id'] ?? 'core';
            if (!isset($groups[$groupId])) {
                $groups[$groupId] = [
                    'label' => $groupId === 'core' ? 'Paramètres généraux' : ucfirst($groupId),
                    'icon' => $groupId === 'core' ? 'bi-gear' : 'bi-puzzle',
                    'description' => null,
                    'settings' => [],
                ];
            }
            $groups[$groupId]['settings'][] = $row;
        }

        return $groups;
    }
}
