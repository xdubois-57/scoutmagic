<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Config;

class SettingService
{
    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /**
     * Declared default per setting, loaded together with $cache. Lets
     * register() decide "row exists, default unchanged" from memory —
     * the boot path calls register() once per declared setting, and each
     * call used to cost a SELECT plus an unconditional UPDATE.
     *
     * @var array<string, string|null>|null
     */
    private ?array $defaults = null;

    /**
     * Declared label, description and sort order per setting, loaded with
     * $cache — the same zero-SQL decision as $defaults, for the words the
     * Réglages page shows. Those belong to the register() call site, like
     * the default: a reworded setting must reach a site that already has
     * the row, or its page goes on describing what the setting no longer
     * does.
     *
     * @var array<string, array{0: string, 1: string, 2: int}>|null
     */
    private ?array $presentation = null;

    /**
     * Type, validation expression and select options per setting, loaded
     * with $cache — what a row ACCEPTS, decided from memory like the rest
     * (issue #1593). Select options are kept decoded, so that the engine's
     * own JSON formatting never reads as a change.
     *
     * @var array<string, array{0: string, 1: string, 2: array<mixed>|null}>|null
     */
    private ?array $rules = null;

    /**
     * The declared rule of a `select` whose stored value the new list does
     * not offer, kept for this process only (issue #1660): what the Réglages
     * screen needs in order to offer the new choices beside the stored ones,
     * and what saving one of them needs in order to apply the list. Nothing
     * is stored for it — every boot re-declares the rule, so a process that
     * did not see the register() call has nothing to remember.
     *
     * @var array<string, array{0: string, 1: array<int, string>}>
     */
    private array $pendingSelects = [];

    /**
     * Lists written inside a caller's transaction that is not over yet:
     * their pending entry stays (a rollback must leave the call retryable)
     * and is settled once the outermost transaction has committed.
     *
     * @var array<int, array{0: ?string, 1: string}>
     */
    private array $unsettled = [];

    /** How many transactionally() calls of this service are running (nested ones count). */
    private int $transactionDepth = 0;

    private ?\Core\Journal\JournalService $journalService = null;

    public function __construct(private SettingRepository $repository)
    {
    }

    /**
     * Where a rule that cannot reach an existing row is said once. Optional,
     * like every setJournalService() of this codebase: a process that never
     * sets it (a test, a script) simply stays silent.
     */
    public function setJournalService(\Core\Journal\JournalService $journalService): void
    {
        $this->journalService = $journalService;
    }

    /**
     * Get a setting value.
     */
    public function get(string $key, ?string $moduleId = null, mixed $default = null): mixed
    {
        $this->loadCache();
        $cacheKey = ($moduleId ?? '_core_') . '::' . $key;
        return $this->cache[$cacheKey] ?? $default;
    }

    /**
     * Set a setting value. Only works if the setting is editable.
     *
     * @throws SettingException
     */
    public function set(string $key, string $value, ?string $moduleId = null): void
    {
        $pending = $this->assertWritable($key, $value, $moduleId);
        if ($pending === null) {
            $this->repository->updateValue($moduleId, $key, $value);
            $this->clearCache();

            return;
        }

        // The value and the list it belongs to are one decision: both, or
        // neither (a value left under the old list is what #1660 repairs).
        $applied = false;
        $this->repository->transactionally(function () use ($moduleId, $key, $value, $pending, &$applied): void {
            $this->repository->updateValue($moduleId, $key, $value);
            $applied = $this->applyPendingSelect($moduleId, $key, $value, $pending);
        });
        $this->settlePendingSelects($applied ? [[$moduleId, $key]] : []);
        $this->clearCache();
    }

    /**
     * Save several settings as one decision — all of them, or none.
     *
     * **The atomicity is the point, not a nicety.** `set()` is one UPDATE
     * per call on a path that opens no transaction, so a form saving five
     * related values and failing on the fourth leaves three written, two
     * not, and a screen saying nothing was saved. For a set of values
     * that only make sense together — the addresses a site sends under,
     * say — that half-state is worse than the refusal, because the next
     * reader has no way to tell it from a deliberate configuration.
     *
     * Every value is validated the way `set()` validates it, and the
     * first refusal aborts the whole batch before anything is written.
     *
     * @param array<string, string> $values setting key => value
     * @throws SettingException
     */
    public function setMany(array $values, ?string $moduleId = null): void
    {
        // Validated in full BEFORE the transaction opens: the ordinary
        // failure here is a value a person typed, and refusing it without
        // having touched the database at all is both cheaper and easier
        // to reason about than rolling back.
        $pendingRules = [];
        foreach ($values as $key => $value) {
            $pendingRules[$key] = $this->assertWritable($key, $value, $moduleId);
        }

        $applied = [];
        $this->repository->transactionally(function () use ($values, $moduleId, $pendingRules, &$applied): void {
            $applied = [];
            foreach ($values as $key => $value) {
                $this->repository->updateValue($moduleId, $key, $value);
                if ($pendingRules[$key] !== null
                    && $this->applyPendingSelect($moduleId, $key, $value, $pendingRules[$key])
                ) {
                    $applied[] = [$moduleId, $key];
                }
            }
        });
        // Only once the batch is through: a rollback leaves the list pending
        // and the call retryable (#1660).
        $this->settlePendingSelects($applied);

        $this->clearCache();
    }

    /**
     * Run $writes as one transaction on the settings' connection — settings
     * together with another table on that same connection, such as a mode
     * and the text it selects (Core\Privacy\PrivacyPolicyService reads the
     * pair, and must never see one without the other). A caller's own
     * transaction stays its own. The cache is cleared either way.
     *
     * @template T
     * @param callable(): T $writes
     * @return T
     */
    public function transactionally(callable $writes): mixed
    {
        $result = null;
        $mark = count($this->unsettled);
        $this->transactionDepth++;
        try {
            $this->repository->transactionally(function () use ($writes, &$result): void {
                $result = $writes();
            });
        } catch (\Throwable $e) {
            // Rolled back (or the caller's transaction will be): the lists
            // written meanwhile stay pending, the call stays retryable.
            array_splice($this->unsettled, $mark);

            throw $e;
        } finally {
            $this->transactionDepth--;
            $this->clearCache();
        }

        if ($this->transactionDepth === 0) {
            // Committed, unless a transaction of the caller's own is still
            // open around us: then nothing says it will, and the lists stay
            // pending.
            $queued = $this->unsettled;
            $this->unsettled = [];
            if (!$this->repository->inTransaction()) {
                $this->settlePendingSelects($queued);
            }
        }

        return $result;
    }

    /**
     * A core setting's value as the database holds it now, read by a
     * locking read (SettingRepository::findValueForUpdate()) — never the
     * cache. Meant for inside transactionally(): the row stays locked until
     * the transaction ends, so a value read, changed and written back
     * cannot lose a concurrent writer's change. '' for a missing row or a
     * NULL value.
     */
    public function lockedValue(string $key): string
    {
        return $this->repository->findValueForUpdate($key) ?? '';
    }

    /**
     * The checks `set()` makes, without the write — so a batch can make
     * all of them before it writes any of it.
     *
     * @return array<int, string>|null the pending list of a `select` this
     *         value belongs to (see $pendingSelects): the caller applies it
     *         together with the write
     * @throws SettingException
     */
    private function assertWritable(string $key, string $value, ?string $moduleId): ?array
    {
        $setting = $this->repository->findByModuleAndKey($moduleId, $key);
        if ($setting === null) {
            throw new SettingException("Le réglage « {$key} » est introuvable — il a peut-être été supprimé, "
                . "rechargez la page.");
        }
        if (!(bool) $setting['editable']) {
            throw new SettingException("Le réglage « {$key} » n'est pas modifiable depuis cette page.");
        }

        // A choice of the list the code now declares: saving it is what
        // lets the list apply (#1660). Judged first, because a value both
        // lists offer must apply it too.
        // Against the WHOLE pending rule — its expression as well as its
        // list — so a value is never saved under a rule it does not satisfy.
        $pending = $this->pendingSelects[($moduleId ?? '_core_') . '::' . $key] ?? null;
        if ($pending !== null && $this->validateValue($value, [
            'setting_type' => 'select',
            'validation_regex' => $pending[0] !== '' ? $pending[0] : null,
            'select_options' => json_encode($pending[1]),
        ])) {
            return $pending[1];
        }

        if (!$this->validateValue($value, $setting)) {
            throw new SettingException("La valeur saisie pour le réglage « {$key} » est invalide — vérifiez le "
                . "format attendu.");
        }

        return null;
    }

    /**
     * Writes the declared list of a `select` whose stored value did not
     * offer it, now that the value saved is one of its choices (#1660).
     * Conditional on the value being the one just written, like every rule
     * write (SettingRepository::updateRule()).
     *
     * The pending list is NOT dropped here: this runs inside the caller's
     * transaction, which may still roll back, and the call must stay
     * retryable then. settlePendingSelects() does it, once the writes are
     * through.
     *
     * @param array<int, string> $options
     * @return bool whether the list was written (false: the value moved)
     */
    private function applyPendingSelect(?string $moduleId, string $key, string $value, array $options): bool
    {
        $pendingRegex = $this->pendingSelects[($moduleId ?? '_core_') . '::' . $key][0] ?? '';
        $encoded = json_encode($options);

        return $this->repository->updateRule(
            $moduleId,
            $key,
            'select',
            $pendingRegex !== '' ? $pendingRegex : null,
            $encoded !== false ? $encoded : null,
            $value
        );
    }

    /**
     * Forgets the pending lists that were written, and says so in the
     * journal — after the transaction, never inside it, so that a rolled
     * back write leaves neither a lost list nor a line about it. The
     * setting is named, never its value.
     *
     * @param array<int, array{0: ?string, 1: string}> $applied module id and key of each list written
     */
    private function settlePendingSelects(array $applied): void
    {
        // Inside a transaction the write is not final: keep the entries
        // pending. Under transactionally() they are queued and settled when
        // it commits; under a transaction this service does not own nothing
        // says when (or whether) it ends, so they stay pending.
        if ($this->repository->inTransaction()) {
            if ($this->transactionDepth > 0) {
                foreach ($applied as $entry) {
                    $this->unsettled[] = $entry;
                }
            }

            return;
        }

        foreach ($applied as [$moduleId, $key]) {
            unset($this->pendingSelects[($moduleId ?? '_core_') . '::' . $key]);
            if ($this->journalService === null) {
                continue;
            }

            $subject = ($moduleId ?? 'core') . '::' . $key;
            try {
                $this->journalService->log(
                    'core',
                    'setting_rule_applied',
                    'info',
                    'Le réglage « ' . $subject . ' » suit désormais sa nouvelle liste de choix.',
                    ['setting' => $subject]
                );
            } catch (\Throwable) {
                // The setting is saved; the journal is not a reason to refuse it.
            }
        }
    }

    /**
     * Several internal settings as ONE decision — all of them, or none.
     *
     * `setMany()` with the `editable` guard relaxed, for the same reason
     * `setInternal()` exists: a marker the application maintains is not a
     * field anybody types into. The atomicity is the point rather than a
     * nicety — two `setInternal()` calls in a row let the first commit and
     * the second throw, and a caller that records "this ran" in one row
     * and "when it ran" in another must not be able to keep half of that.
     *
     * @param array<string, string> $values
     *
     * @throws SettingException
     */
    public function setManyInternal(array $values, ?string $moduleId = null): void
    {
        // Validated in full BEFORE the transaction opens, as setMany() is:
        // refusing without having touched the database is cheaper and
        // easier to reason about than rolling back.
        foreach ($values as $key => $value) {
            $setting = $this->repository->findByModuleAndKey($moduleId, $key);
            if ($setting === null) {
                throw new SettingException("Le réglage « {$key} » est introuvable — il a peut-être été "
                    . "supprimé, rechargez la page.");
            }
            if (!$this->validateValue($value, $setting)) {
                throw new SettingException("La valeur saisie pour le réglage « {$key} » est invalide — "
                    . "vérifiez le format attendu.");
            }
        }

        $this->repository->transactionally(function () use ($values, $moduleId): void {
            foreach ($values as $key => $value) {
                $this->repository->updateValue($moduleId, $key, $value);
            }
        });
        $this->clearCache();
    }

    /**
     * Set a setting value programmatically, bypassing the `editable` guard.
     *
     * For settings managed by the application itself (e.g. the active scout year,
     * scheduler bookkeeping) rather than hand-edited through the settings UI. The
     * value is still validated against the setting's type and regex.
     *
     * @throws SettingException
     */
    public function setInternal(string $key, string $value, ?string $moduleId = null): void
    {
        $setting = $this->repository->findByModuleAndKey($moduleId, $key);
        if ($setting === null) {
            throw new SettingException("Le réglage « {$key} » est introuvable — il a peut-être été supprimé, "
                . "rechargez la page.");
        }
        if (!$this->validateValue($value, $setting)) {
            throw new SettingException("La valeur saisie pour le réglage « {$key} » est invalide — vérifiez le "
                . "format attendu.");
        }

        $this->repository->updateValue($moduleId, $key, $value);
        $this->clearCache();
    }

    /**
     * Claim a still-empty setting value atomically, returning whether THIS
     * call is the one that wrote it — see SettingRepository::claimIfEmpty().
     *
     * For write-once values the application generates lazily rather than
     * the admin typing them (Core\Statistics\InstallationIdentityService).
     * Bypasses the `editable` guard like setInternal(), and deliberately
     * skips type/regex validation: the caller generates the value itself,
     * so there is no untrusted input to validate.
     */
    public function claimIfEmpty(string $key, string $value, ?string $moduleId = null): bool
    {
        $claimed = $this->repository->claimIfEmpty($moduleId, $key, $value);
        $this->clearCache();

        return $claimed;
    }

    /**
     * Replace a value only if it still holds $expected, atomically — see
     * SettingRepository::replaceIfUnchanged().
     *
     * For values the application maintains by READING them, changing them
     * and writing them back: a list something appends to, where two
     * concurrent appends would otherwise lose one. The caller re-reads and
     * retries on false. Bypasses the `editable` guard and the type/regex
     * validation like setInternal(), for the same reason: nothing here
     * came from a form.
     */
    public function replaceIfUnchanged(
        string $key,
        string $expected,
        string $value,
        ?string $moduleId = null
    ): bool {
        $replaced = $this->repository->replaceIfUnchanged($moduleId, $key, $expected, $value);
        $this->clearCache();

        return $replaced;
    }

    /**
     * Register a setting if it doesn't exist yet.
     *
     * Decided against the already-loaded settings cache: an existing row
     * whose stored default_value matches the declared default costs zero
     * SQL. The declared default is still self-healed when it differs
     * (including a NULL left by a row that predates the column) — the
     * register() call site stays the single source of truth that
     * Core\Maintenance\Task\ResetSettingsHandler relies on. A value still
     * equal to the default being replaced follows it (issue #355, see
     * SettingRepository::updateDefaultValue()), so **one setting must have
     * one declared default**: two call sites registering the same key with
     * different defaults would drag a never-customised value back and
     * forth. To give a setting a starting value of its own, register it
     * with its declared default and write the value with setInternal(), as
     * the setup wizard does for `statistics_enabled`.
     *
     * @param array<int, string>|null $selectOptions
     */
    public function register(
        string $key,
        string $defaultValue,
        string $type,
        string $label,
        string $description,
        ?string $moduleId = null,
        ?string $validationRegex = null,
        ?array $selectOptions = null,
        bool $editable = true,
        int $sortOrder = 0
    ): void {
        $this->loadCache();
        $cacheKey = ($moduleId ?? '_core_') . '::' . $key;

        if ($this->defaults !== null && array_key_exists($cacheKey, $this->defaults)) {
            $declared = [$label, $description, $sortOrder];
            if (($this->presentation[$cacheKey] ?? null) !== $declared) {
                $this->repository->updatePresentation($moduleId, $key, $label, $description, $sortOrder);
                $this->presentation[$cacheKey] = $declared;
            }
            if ($this->defaults[$cacheKey] !== $defaultValue) {
                // May move the value too, when it was never customised
                // (SettingRepository::updateDefaultValue()) — which the
                // cached value cannot know, so the cache is dropped rather
                // than patched. Costs one SELECT, on the one boot per
                // release that changes a default.
                $this->repository->updateDefaultValue($moduleId, $key, $defaultValue);
                $this->clearCache();
            }
            // AFTER the default, never before: whether a value follows its
            // default depends on the row's type (only `url` does), and a
            // `text` row re-declared as `url` must be judged as the `text`
            // it still was, or the value an administrator saved would be
            // overwritten by the very release that was meant to leave it.
            $this->syncRule($cacheKey, $moduleId, $key, $type, $validationRegex, $selectOptions);
            return;
        }

        try {
            $this->repository->insert(
                $moduleId,
                $key,
                $defaultValue,
                $type,
                $label,
                $description,
                $validationRegex,
                $selectOptions !== null ? json_encode($selectOptions) : null,
                $editable,
                $sortOrder
            );
        } catch (\PDOException $e) {
            // Another request registered the same key between this one's
            // cache load and this INSERT. `settings` has a unique index on
            // (module_id, setting_key) — and, for a core key, whose NULL
            // module_id that one cannot hold, on `core_setting_key` (issue
            // #1808) — so the loser of that race got a
            // 23000 — and, because register() runs from the composition
            // root, an UNCAUGHT one: the whole page 500ed. Seen in
            // production on `fees-fees_federal_scale_url` while two
            // requests booted the module at once.
            //
            // The row now exists with exactly the values this call wanted,
            // so the race has no loser: swallow the duplicate and carry on.
            // Anything else is re-thrown — a real SQL fault must still be
            // loud.
            if (($e->errorInfo[0] ?? '') !== '23000') {
                throw $e;
            }

            // The snapshot this call decided from is provably stale.
            $this->clearCache();

            return;
        }

        $this->cache[$cacheKey] = $defaultValue;
        $this->defaults[$cacheKey] = $defaultValue;
        $this->presentation[$cacheKey] = [$label, $description, $sortOrder];
        $this->rules[$cacheKey] = [$type, (string) $validationRegex, $selectOptions];
    }

    /**
     * Brings an existing row's type, validation and select options to what
     * its register() call site declares now (issue #1593).
     *
     * They used to be frozen at the first installation: a setting made
     * numeric, or given a stricter expression, reached new sites only, and
     * an installed one went on accepting what the new rule refuses.
     *
     * **Only when the value already stored satisfies the new rule.** A
     * value the administrator saved is never rewritten, and never made
     * invalid by a release: where it would not satisfy the rule the row
     * keeps the old one, and the journal says so once, so that the
     * administrator knows what to correct — after which the next boot
     * applies the rule.
     *
     * @param array<int, string>|null $selectOptions
     */
    private function syncRule(
        string $cacheKey,
        ?string $moduleId,
        string $key,
        string $type,
        ?string $validationRegex,
        ?array $selectOptions
    ): void {
        // The default's update above may have dropped the cache.
        $this->loadCache();
        $declared = [$type, (string) $validationRegex, $selectOptions];
        if (($this->rules[$cacheKey] ?? null) === $declared) {
            return;
        }

        $optionsJson = $selectOptions !== null ? json_encode($selectOptions) : null;
        $stored = (string) ($this->cache[$cacheKey] ?? '');
        $accepted = $this->validateValue($stored, [
            'setting_type' => $type,
            'validation_regex' => $validationRegex,
            'select_options' => $optionsJson !== false ? $optionsJson : null,
        ]);

        if (!$accepted) {
            // A list replaced by one the stored value does not offer: the
            // screen offers the new choices before the old ones, and saving
            // one applies the list (#1660). Only a row that already is a
            // `select` has choices to offer.
            $offered = $type === 'select' && $selectOptions !== null
                && ($this->rules[$cacheKey][0] ?? '') === 'select';
            if ($offered) {
                $this->pendingSelects[$cacheKey] = [(string) $validationRegex, array_values($selectOptions)];
            }
            $this->sayRuleNotApplied($moduleId, $key, $type, $offered);

            return;
        }
        unset($this->pendingSelects[$cacheKey]);

        // Conditional on the value still being the one that was checked: an
        // administrator saving in the meantime must not be left with a value
        // the new rule refuses. Not applied then, and the next boot looks
        // again — no journal line, nothing was wrong with the value.
        $applied = $this->repository->updateRule(
            $moduleId,
            $key,
            $type,
            $validationRegex,
            $optionsJson ?: null,
            $stored
        );
        if ($applied) {
            $this->rules[$cacheKey] = $declared;
        } else {
            $this->clearCache();
        }
    }

    /**
     * One journal line per setting that a declared rule cannot reach, not
     * one per request: this runs at every boot, and the journal is its own
     * memory (a retention purge lets the line be written again).
     */
    private function sayRuleNotApplied(?string $moduleId, string $key, string $type, bool $offered): void
    {
        if ($this->journalService === null) {
            return;
        }

        // The setting is named in the description itself, `module::key`: that
        // is what makes a second line for the same setting recognisable
        // (JournalRepository::existsEventWithDescription()).
        $subject = ($moduleId ?? 'core') . '::' . $key;
        $description = 'La valeur enregistrée du réglage « ' . $subject . ' » ne respecte pas sa nouvelle '
            . ($offered
                ? 'liste de choix : les nouveaux choix sont proposés dans les Réglages avant les anciens, '
                    . 'et en choisir un applique la nouvelle liste.'
                : 'règle de saisie : corrigez-la dans les Réglages, la règle s\'appliquera ensuite.');
        try {
            if ($this->journalService->hasEventWithDescription('core', 'setting_rule_not_applied', $description)) {
                return;
            }
            $this->journalService->log(
                'core',
                'setting_rule_not_applied',
                'warning',
                $description,
                ['setting' => $subject, 'declared_type' => $type]
            );
        } catch (\Throwable) {
            // The journal is not a reason for a page to fail at boot; the
            // next boot tries again.
        }
    }

    /**
     * Drops a module's settings rows that its manifest no longer declares
     * (Core\Module\ModuleManager runs this once per module upgrade) —
     * see SettingRepository::deleteUndeclaredEditable() for why only
     * editable rows are ever touched. Returns how many were removed.
     *
     * @param string[] $declaredKeys
     */
    public function pruneUndeclared(string $moduleId, array $declaredKeys): int
    {
        $deleted = $this->repository->deleteUndeclaredEditable($moduleId, $declaredKeys);
        if ($deleted > 0) {
            $this->clearCache();
        }

        return $deleted;
    }

    /**
     * Get all settings grouped by module_id.
     *
     * @return array<
     *     string,
     *     array{label: string, icon: string|null, description: string|null, settings: array<int, array<string, mixed>>}
     * >
     */
    public function getAllGrouped(): array
    {
        $groups = $this->repository->findAllGrouped();
        if ($this->pendingSelects === []) {
            return $groups;
        }

        // A `select` whose declared list the stored value does not offer
        // shows the new choices first, then the old ones (#1660).
        foreach ($groups as &$group) {
            foreach ($group['settings'] as &$row) {
                $rowKey = ($row['module_id'] ?? '_core_') . '::' . $row['setting_key'];
                $pending = $this->pendingSelects[$rowKey] ?? null;
                if ($pending === null) {
                    continue;
                }
                $stored = json_decode((string) ($row['select_options'] ?? '[]'), true);
                $merged = array_values(array_unique(array_merge(
                    $this->acceptedPendingChoices($pending),
                    is_array($stored) ? $stored : []
                )));
                $row['select_options'] = json_encode($merged);
            }
            unset($row);
        }
        unset($group);

        return $groups;
    }

    /**
     * Validate a value against a setting's type and optional regex.
     */
    public function validate(string $key, string $value, ?string $moduleId = null): bool
    {
        $setting = $this->repository->findByModuleAndKey($moduleId, $key);
        if ($setting === null) {
            return false;
        }
        return $this->validateValue($value, $setting);
    }

    /**
     * Clear the in-memory cache.
     */
    public function clearCache(): void
    {
        $this->cache = null;
        $this->defaults = null;
        $this->presentation = null;
        $this->rules = null;
    }

    /**
     * Resets every setting (core + every module) back to its declared
     * default, but the core settings named in $keepCoreKeys — see
     * SettingRepository::resetAllToDefaults().
     *
     * @param list<string> $keepCoreKeys
     */
    public function resetAllToDefaults(array $keepCoreKeys = []): void
    {
        $this->repository->resetAllToDefaults($keepCoreKeys);
        $this->clearCache();
    }

    private function loadCache(): void
    {
        if ($this->cache !== null) {
            return;
        }

        // Built aside and assigned together once the read has succeeded: a
        // cache set to `[]` BEFORE `findAll()` made a failed load stick, and
        // every later read of the process answered « default » without
        // asking the table again.
        $all = $this->repository->findAll();
        $cache = [];
        $defaults = [];
        $presentation = [];
        $rules = [];
        foreach ($all as $row) {
            $cacheKey = ($row['module_id'] ?? '_core_') . '::' . $row['setting_key'];
            $cache[$cacheKey] = $row['setting_value'];
            $defaults[$cacheKey] = $row['default_value'] ?? null;
            $presentation[$cacheKey] = [
                (string) $row['label'],
                (string) $row['description'],
                (int) $row['sort_order'],
            ];
            $options = isset($row['select_options']) ? json_decode((string) $row['select_options'], true) : null;
            $rules[$cacheKey] = [
                (string) ($row['setting_type'] ?? 'text'),
                (string) ($row['validation_regex'] ?? ''),
                is_array($options) ? $options : null,
            ];
        }
        $this->cache = $cache;
        $this->rules = $rules;
        $this->defaults = $defaults;
        $this->presentation = $presentation;
    }

    /**
     * @param array<string, mixed> $setting
     */
    private function validateValue(string $value, array $setting): bool
    {
        $type = $setting['setting_type'] ?? 'text';

        $valid = match ($type) {
            'email' => $value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'url' => $value === '' || filter_var($value, FILTER_VALIDATE_URL) !== false,
            'number' => $value === '' || is_numeric($value),
            'boolean' => in_array($value, ['0', '1'], true),
            'select' => $this->validateSelect($value, $setting['select_options'] ?? null),
            'tel' => $value === '' || (bool) preg_match('/^[+\d\s\-().]+$/', $value),
            'date' => $value === '' || (bool) strtotime($value),
            'color' => $value === '' || (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $value),
            default => true, // text, textarea
        };

        if (!$valid) {
            return false;
        }

        // Additional regex validation if present
        $regex = $setting['validation_regex'] ?? null;
        if ($regex !== null && $regex !== '' && $value !== '') {
            return (bool) preg_match('/' . $regex . '/', $value);
        }

        return true;
    }

    /**
     * The choices of a pending list the pending rule itself accepts — its
     * expression as well as its list, the same judgement assertWritable()
     * makes on a save — so the screen never offers a choice it would refuse.
     *
     * @param array{0: string, 1: array<int, string>} $pending
     * @return array<int, string>
     */
    private function acceptedPendingChoices(array $pending): array
    {
        $rule = [
            'setting_type' => 'select',
            'validation_regex' => $pending[0] !== '' ? $pending[0] : null,
            'select_options' => json_encode($pending[1]),
        ];

        return array_values(array_filter(
            $pending[1],
            fn (string $choice): bool => $this->validateValue($choice, $rule)
        ));
    }

    private function validateSelect(string $value, ?string $optionsJson): bool
    {
        if ($optionsJson === null) {
            return true;
        }
        $options = json_decode($optionsJson, true);
        if (!is_array($options)) {
            return true;
        }
        return in_array($value, $options, true);
    }
}
