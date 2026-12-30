<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Module;

use Core\View\MenuBuilder;

class ModuleManifest
{
    /**
     * The shelves the Modules page sorts modules onto, in the order it
     * draws them — the closed vocabulary of `module.json`'s `category`.
     *
     * **Named for what a chef d'unité is looking for**, not for how the
     * code is organised: somebody who wants to stop the photo albums
     * looks under « Activités », not under « Media ». That is the whole
     * reason the list is short and this comment exists.
     *
     * Ordered, because the page draws the shelves in this order and a
     * hash map would leave that order to chance.
     *
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'communication' => 'Communication',
        'activites' => 'Activités',
        'membres' => 'Membres et effectifs',
        'argent' => 'Argent',
        'services' => "Services de l'unité",
        'site' => 'Le site',
        'technique' => 'Technique',
    ];

    /**
     * Where a module lands when its manifest names no category.
     *
     * **Absent is a legitimate default; unknown is a mistake.** A module
     * that does not say where it belongs is a tool, and « Technique » is
     * the honest shelf for one. But a module declaring `"argnet"` has a
     * typo, and filing that silently under « Technique » would hide it
     * for good — so an unknown value throws at load time, exactly as an
     * unknown `menu` does.
     */
    private const DEFAULT_CATEGORY = 'technique';

    private const VALID_MENUS = [
        'notre_unite',
        'espace_animes',
        'espace_chefs',
        'espace_admin',
        'configuration',
    ];

    private const MENU_MIN_ROLES = [
        'notre_unite' => 'public',
        'espace_animes' => 'identified',
        'espace_chefs' => 'intendant',
        'espace_admin' => 'admin',
        'configuration' => 'superadmin',
    ];

    private const VALID_ROLES = ['public', 'identified', 'intendant', 'chief', 'admin', 'superadmin'];

    private const ROLE_LEVELS = [
        'public' => 0,
        'identified' => 1,
        'intendant' => 2,
        'chief' => 3,
        'admin' => 4,
        'superadmin' => 5,
    ];

    private const VALID_COOKIE_CATEGORIES = ['necessary', 'functional', 'analytics'];

    private const VALID_CHANNEL_VALUES = ['on', 'off', 'default_on', 'default_off'];

    /**
     * @param array<
     *     int,
     *     array{
     *         path: string,
     *         method: string,
     *         controller: string,
     *         action: string,
     *         menu: string,
     *         role_min: string,
     *         label: string,
     *         menu_order: int,
     *         menu_order_explicit: bool,
     *         menu_icon: ?string,
     *         menu_group: ?string,
     *         breadcrumb: ?array{
     *             label: string,
     *             parents: array<string>,
     *             ancestors: array<int, array{label: string, path: string}>
     *         }
     *     }
     * > $routes
     * @param array<
     *     int,
     *     array{
     *         key: string,
     *         default_value: string,
     *         type: string,
     *         label: string,
     *         description: string,
     *         validation_regex: ?string,
     *         editable: bool
     *     }
     * > $settings
     * @param array<int, array{name: string, category: string, purpose: string, duration: string}> $cookies
     * @param array<int, array{key: string, handler: string}> $scheduledTasks
     * @param array<string, array{role_min: string}> $storage
     * @param array<
     *     int,
     *     array{
     *         id: string,
     *         label: string,
     *         description: string,
     *         group: string,
     *         role_min: string,
     *         channels: array{in_app: string, push: string, email: string},
     *         default_on_role_min: ?string
     *     }
     * > $notifications
     * @param array<int, array{
     *     path: ?string,
     *     provider: ?string,
     *     prefix: ?string,
     *     label: string,
     *     role_min: string,
     *     last: bool
     * }> $offline
     * @param array<int, string> $requires
     * @param array<int, string> $visibleWhen
     * @param array<
     *     int,
     *     array{
     *         id: string,
     *         label: string,
     *         description: string,
     *         default_subject: string,
     *         template: string,
     *         editable: bool,
     *         variables: array<int, array{name: string, label: string, example: string, required: bool}>
     *     }
     * > $emails
     * @param string[] $helpAudiences
     * @param list<string> $restoreKeeps
     * @param list<array{path: ?string, provider: ?string, prefix: ?string}> $seo
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $version,
        public readonly array $routes,
        public readonly array $settings,
        public readonly array $cookies,
        public readonly array $scheduledTasks,
        public readonly array $storage,
        public readonly bool $enabledByDefault = false,
        public readonly string $description = '',
        public readonly array $notifications = [],
        public readonly array $offline = [],
        // Hard dependencies: module ids this module cannot function
        // without (Core\Module\ModuleManager resolves them). Deliberately
        // the LAST parameter with a default — ModuleManager::discoverModules()
        // builds placeholder manifests positionally (new ModuleManifest($dir,
        // $dir, '0.0.0', [], [], [], [], [])), so inserting a parameter
        // anywhere earlier would silently shift those arguments.
        public readonly array $requires = [],
        // Installation flags (Core\Module\InstallationProfile) gating this
        // module's visibility (ARCHITECTURE.md §8.49). Empty means "always
        // visible", which is every module's default.
        //
        // **Semantics are OR**: the module is visible as soon as ANY listed
        // flag holds for this installation, never only when all of them do.
        // A module listing ["reference_installation", "local_installation"]
        // is visible on the reference installation AND on a developer's
        // machine — that is the whole point of a list.
        //
        // A module whose flags do not hold is filtered out of
        // discoverModules(), so it never appears in the module registry
        // page, a menu, a route table or the scheduler. Same "last
        // parameter with a default" rule as $requires above, and for the
        // same reason.
        public readonly array $visibleWhen = [],
        // Optional override of the module's help-topics directory name
        // (module.json's `help.dir`, ARCHITECTURE.md §8.64). Null means
        // the default: ModuleManager scans `help/` when it exists. Same
        // "last parameter with a default" rule as the two above.
        public readonly ?string $helpDirectory = null,
        // The automatic e-mails this module sends (module.json's `emails`
        // section, aggregated by ModuleManager into
        // Core\Mail\Template\EmailTemplateRegistry). Empty means the
        // module sends none, which is most of them. Same "last parameter
        // with a default" rule as the three above, and for the same
        // reason: discoverModules() builds placeholder manifests
        // positionally.
        public readonly array $emails = [],
        // Which shelf the Modules page sorts this module onto
        // (module.json's `category`, self::CATEGORIES). Defaults to
        // « Technique » for a module that names none. Same "last
        // parameter with a default" rule as the four above, and for the
        // same reason: discoverModules() builds placeholder manifests
        // positionally.
        public readonly string $category = self::DEFAULT_CATEGORY,
        // What of this module's own rows stays on the absorbed identity
        // when two member records are merged (module.json's
        // `member_merge_stays`, issue #1462), in one French sentence the
        // merge screen shows. Null for a module that holds no member
        // reference, or whose MemberMergeListener brings everything
        // along. Same "last parameter with a default" rule as above.
        public readonly ?string $memberMergeStays = null,
        // The module's RGPD providers (module.json's `privacy` section,
        // chantier #1672 IT-02, Core\Privacy): the class that DESCRIBES its
        // processing (Core\Privacy\ProcessingDeclarationProvider) and the
        // class that hands over and erases a person's data
        // (Core\Privacy\PersonalDataProvider). Instantiated by the core in
        // every composition root, never wired by hand. Null when the module
        // declares none. Same "last parameter with a default" rule as above.
        public readonly ?string $privacyDeclarations = null,
        public readonly ?string $privacyDataProvider = null,
        // The tip audiences this module answers for (module.json's
        // `help.audiences`, ARCHITECTURE.md §8.95, #1813): short names,
        // which a help topic writes qualified as `<module>.<name>` on its
        // `audience:` line. Declared here so that Core\Help\HelpRegistry
        // knows, without building anything, which audiences exist on this
        // installation — the answer itself comes from a
        // Core\Help\Discovery\HelpAudienceProvider the module's block of
        // the composition root registers. Same "last parameter with a
        // default" rule as above.
        public readonly array $helpAudiences = [],
        // The tables of this module whose rows a restore must not lose
        // (module.json's `restore_keeps`, issue #2201): what this server
        // promised since the restored date, not the unit's data. Read by
        // Core\Maintenance\Restore\RestoreStateSnapshot. Same "last
        // parameter with a default" rule as above.
        public readonly array $restoreKeeps = [],
        // The pages this module offers to search engines (module.json's
        // `seo`, #2191), aggregated by Core\Module\ModuleManager into
        // Core\Seo\SeoRegistry. Same "last parameter with a default" rule.
        public readonly array $seo = []
    ) {
    }

    /**
     * A module names its own tables only, each once: the name ends up in a
     * statement, and a restore must not be told to keep somebody else's rows.
     *
     * @return list<string>
     * @throws ModuleException
     */
    private static function validateRestoreKeeps(string $id, mixed $tables): array
    {
        if (!is_array($tables) || !array_is_list($tables)) {
            throw new ModuleException("Module '{$id}' restore_keeps must be a list of table names");
        }
        $kept = [];
        foreach ($tables as $i => $table) {
            if (!is_string($table) || preg_match('/^[a-z][a-z0-9_]*$/D', $table) !== 1
                || !str_starts_with($table, $id . '_')
            ) {
                throw new ModuleException(
                    "Module '{$id}' restore_keeps[{$i}] must be one of its own tables, prefixed '{$id}_'"
                );
            }
            if (in_array($table, $kept, true)) {
                throw new ModuleException("Module '{$id}' restore_keeps[{$i}] duplicates '{$table}'");
            }
            $kept[] = $table;
        }

        return $kept;
    }

    /**
     * The tables a manifest names in `restore_keeps`, read even when the
     * rest of it is refused: a restore must keep what the module promised,
     * whatever else is wrong with the file (issue #2201).
     *
     * @return list<string>
     * @throws ModuleException when the file, its id or that list cannot be read
     */
    public static function restoreKeepsOf(string $path): array
    {
        $data = self::decode($path);

        return array_key_exists('restore_keeps', $data)
            ? self::validateRestoreKeeps(self::idOf($data, $path), $data['restore_keeps'])
            : [];
    }

    /**
     * Parse and validate a module.json file.
     *
     * @throws ModuleException on validation failure
     */
    public static function fromFile(string $path): self
    {
        return self::fromArray(self::decode($path), $path);
    }

    /**
     * @return array<string, mixed>
     * @throws ModuleException
     */
    private static function decode(string $path): array
    {
        if (!file_exists($path)) {
            throw new ModuleException("Module manifest not found: {$path}");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new ModuleException("Cannot read module manifest: {$path}");
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new ModuleException("Invalid JSON in module manifest: {$path}");
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @throws ModuleException
     */
    private static function idOf(array $data, string $sourcePath): string
    {
        if (empty($data['id']) || !is_string($data['id'])) {
            throw new ModuleException(
                "Module manifest missing or invalid 'id'" . ($sourcePath ? " in {$sourcePath}" : '')
            );
        }

        return $data['id'];
    }

    /**
     * Parse and validate from an already-decoded array.
     *
     * @param array<string, mixed> $data
     * @throws ModuleException on validation failure
     */
    public static function fromArray(array $data, string $sourcePath = ''): self
    {
        $id = self::idOf($data, $sourcePath);

        // Validate name
        if (empty($data['name']) || !is_string($data['name'])) {
            throw new ModuleException("Module '{$id}' manifest missing or invalid 'name'");
        }

        // Validate version (semver-like)
        if (empty($data['version']) || !is_string($data['version'])) {
            throw new ModuleException("Module '{$id}' manifest missing or invalid 'version'");
        }
        if (!preg_match('/^\d+\.\d+\.\d+$/', $data['version'])) {
            throw new ModuleException("Module '{$id}' version must be semver format (x.y.z)");
        }

        // Validate routes
        $routes = [];
        if (array_key_exists('routes', $data)) {
            if (!is_array($data['routes'])) {
                throw new ModuleException("Module '{$id}' routes must be an array");
            }
            foreach ($data['routes'] as $i => $route) {
                $routes[] = self::validateRoute($id, $route, $i);
            }
            self::validateNoShadowedRoutes($id, $routes);
        }

        // Validate settings
        $settings = [];
        if (array_key_exists('settings', $data)) {
            if (!is_array($data['settings'])) {
                throw new ModuleException("Module '{$id}' settings must be an array");
            }
            foreach ($data['settings'] as $i => $setting) {
                $settings[] = self::validateSetting($id, $setting, $i);
            }
        }

        // Validate cookies
        $cookies = [];
        if (array_key_exists('cookies', $data)) {
            if (!is_array($data['cookies'])) {
                throw new ModuleException("Module '{$id}' cookies must be an array");
            }
            foreach ($data['cookies'] as $i => $cookie) {
                $cookies[] = self::validateCookie($id, $cookie, $i);
            }
        }

        // Validate scheduled_tasks
        $scheduledTasks = [];
        if (array_key_exists('scheduled_tasks', $data)) {
            if (!is_array($data['scheduled_tasks'])) {
                throw new ModuleException("Module '{$id}' scheduled_tasks must be an array");
            }
            foreach ($data['scheduled_tasks'] as $i => $task) {
                $scheduledTasks[] = self::validateScheduledTask($id, $task, $i);
            }
        }

        // Validate storage
        $storage = [];
        if (array_key_exists('storage', $data)) {
            if (!is_array($data['storage'])) {
                throw new ModuleException("Module '{$id}' storage must be an object");
            }
            foreach ($data['storage'] as $dir => $config) {
                if (!is_string($dir) || !is_array($config) || empty($config['role_min'])) {
                    throw new ModuleException("Module '{$id}' storage entry '{$dir}' must have 'role_min'");
                }
                if (!in_array($config['role_min'], self::VALID_ROLES, true)) {
                    throw new ModuleException("Module '{$id}' storage entry '{$dir}' has invalid role_min");
                }
                $storage[$dir] = ['role_min' => $config['role_min']];
            }
        }

        // Validate notifications
        $notifications = [];
        if (array_key_exists('notifications', $data)) {
            if (!is_array($data['notifications'])) {
                throw new ModuleException("Module '{$id}' notifications must be an array");
            }
            foreach ($data['notifications'] as $i => $notification) {
                $notifications[] = self::validateNotification($id, $notification, $i);
            }
        }

        // Validate offline (Core\Offline\OfflineWhitelist aggregation)
        $offline = [];
        if (array_key_exists('offline', $data)) {
            if (!is_array($data['offline'])) {
                throw new ModuleException("Module '{$id}' offline must be an array");
            }
            foreach ($data['offline'] as $i => $entry) {
                $offline[] = self::validateOfflineEntry($id, $entry, $i);
            }
        }

        // Validate seo (Core\Seo\SeoRegistry aggregation, #2191)
        $seo = [];
        if (array_key_exists('seo', $data)) {
            if (!is_array($data['seo']) || !array_is_list($data['seo'])) {
                throw new ModuleException("Module '{$id}' seo must be an array");
            }
            foreach ($data['seo'] as $i => $entry) {
                $seo[] = self::validateSeoEntry($id, $entry, $i);
            }
        }

        // Validate requires (hard dependencies, Core\Module\ModuleManager)
        $requires = [];
        if (array_key_exists('requires', $data)) {
            if (!is_array($data['requires'])) {
                throw new ModuleException("Module '{$id}' requires must be an array");
            }
            foreach (array_values($data['requires']) as $i => $requiredId) {
                if (!is_string($requiredId) || $requiredId === '') {
                    throw new ModuleException("Module '{$id}' requires[{$i}] must be a non-empty string");
                }
                if ($requiredId === $id) {
                    throw new ModuleException("Module '{$id}' requires itself");
                }
                if (in_array($requiredId, $requires, true)) {
                    throw new ModuleException("Module '{$id}' requires[{$i}] duplicates module '{$requiredId}'");
                }
                $requires[] = $requiredId;
            }
        }

        // The last two fields that were read by cast rather than checked,
        // and the cast is what made them dangerous rather than merely lax.
        //
        // `(bool) "non"` is TRUE, and so is `(bool) "false"`, `(bool) 0.1`
        // and `(bool) [0]` — so a manifest saying no in any shape but a JSON
        // boolean said yes, and the module activated itself on first
        // discovery, which is the one thing its author was trying to
        // prevent. `(bool) null` said no, silently, which is a different
        // wrong answer to a field somebody wrote on purpose.
        //
        // `(string) ["…"]` is the literal "Array", with a PHP warning, and
        // that string is what the Modules page then shows. `(string) 42` is
        // "42". Neither is a value anybody meant.
        //
        // `array_key_exists()` rather than `isset()`, like the twelve
        // optional sections above: an explicit `null` is a value somebody
        // typed, and refusing it is how they learn it means nothing here.
        $enabledByDefault = false;
        if (array_key_exists('enabled_by_default', $data)) {
            if (!is_bool($data['enabled_by_default'])) {
                throw new ModuleException("Module '{$id}' enabled_by_default must be a boolean");
            }
            $enabledByDefault = $data['enabled_by_default'];
        }

        $memberMergeStays = null;
        if (array_key_exists('member_merge_stays', $data)) {
            if (!is_string($data['member_merge_stays']) || trim($data['member_merge_stays']) === '') {
                throw new ModuleException("Module '{$id}' member_merge_stays must be a non-empty string");
            }
            $memberMergeStays = trim($data['member_merge_stays']);
        }

        [$privacyDeclarations, $privacyDataProvider] = array_key_exists('privacy', $data)
            ? self::validatePrivacy($id, $data['privacy'])
            : [null, null];

        $description = '';
        if (array_key_exists('description', $data)) {
            if (!is_string($data['description'])) {
                throw new ModuleException("Module '{$id}' description must be a string");
            }
            $description = $data['description'];
        }

        // Validate visible_when (Core\Module\InstallationProfile flags).
        //
        // Strict on purpose, and this is the whole reason the field replaced
        // a plain boolean: the failure mode of getting it wrong is a module
        // that silently does not exist anywhere, which ARCHITECTURE.md §8.49
        // itself calls close to undebuggable. So a non-list, a non-string
        // element and an unknown flag name are all load-time errors, and the
        // message names both the offending value and the known set rather
        // than leaving the author to guess the spelling.
        $visibleWhen = [];
        if (array_key_exists('visible_when', $data)) {
            if (!is_array($data['visible_when']) || !array_is_list($data['visible_when'])) {
                throw new ModuleException("Module '{$id}' visible_when must be a list of flag names");
            }
            foreach ($data['visible_when'] as $i => $flag) {
                if (!is_string($flag)) {
                    throw new ModuleException("Module '{$id}' visible_when[{$i}] must be a string");
                }
                if (!in_array($flag, InstallationProfile::KNOWN_FLAGS, true)) {
                    $known = implode(', ', InstallationProfile::KNOWN_FLAGS);
                    throw new ModuleException("Module '{$id}' visible_when[{$i}] is not a known installation flag: "
                        . "'{$flag}' (known: {$known})");
                }
                if (in_array($flag, $visibleWhen, true)) {
                    throw new ModuleException("Module '{$id}' visible_when[{$i}] duplicates flag '{$flag}'");
                }
                $visibleWhen[] = $flag;
            }
        }

        // Validate help (Core\Help\HelpRegistry aggregation, ARCHITECTURE.md
        // §8.64). The section is OPTIONAL and only ever overrides the topics
        // directory name — a module that simply ships a help/ directory needs
        // no manifest section at all (ModuleManager scans the default name),
        // so adding a topic never requires touching code or JSON.
        $helpDirectory = null;
        $helpAudiences = [];
        if (array_key_exists('help', $data)) {
            // json_decode turns an empty JSON object into an empty PHP
            // array, which array_is_list() reports as a list — accept it
            // (it just selects the default directory name).
            if (!is_array($data['help']) || ($data['help'] !== [] && array_is_list($data['help']))) {
                throw new ModuleException("Module '{$id}' help must be an object");
            }
            foreach (array_keys($data['help']) as $key) {
                if ($key !== 'dir' && $key !== 'audiences') {
                    throw new ModuleException("Module '{$id}' help declares an unknown key '{$key}' (known: dir, "
                        . "audiences)");
                }
            }
            // Absent means none; present — `null` included — is validated,
            // so a malformed declaration names the manifest instead of
            // surfacing later as a topic whose audience nobody declares.
            if (array_key_exists('audiences', $data['help'])) {
                $helpAudiences = self::validateHelpAudiences($id, $data['help']['audiences']);
            }
            $dir = $data['help']['dir'] ?? 'help';
            // A bare directory name, never a path: the topics always live
            // inside the module's own tree.
            if (!is_string($dir) || $dir === '' || preg_match('#^[A-Za-z0-9_-]+$#', $dir) !== 1) {
                throw new ModuleException("Module '{$id}' help.dir must be a plain directory name");
            }
            $helpDirectory = $dir;
        }

        // Validate emails (Core\Mail\Template\EmailTemplateRegistry
        // aggregation). Same posture as `notifications` above: a malformed
        // section is a load-time ModuleException naming the offending
        // entry, never a silently skipped declaration — an e-mail that
        // quietly fails to appear in the inventory is exactly the kind of
        // omission nobody notices.
        $emails = [];
        if (array_key_exists('emails', $data)) {
            if (!is_array($data['emails'])) {
                throw new ModuleException("Module '{$id}' emails must be an array");
            }
            foreach ($data['emails'] as $i => $email) {
                $emails[] = self::validateEmail($id, $email, $i);
            }
        }

        $category = self::DEFAULT_CATEGORY;
        if (array_key_exists('category', $data)) {
            if (!is_string($data['category']) || !isset(self::CATEGORIES[$data['category']])) {
                $known = implode(', ', array_keys(self::CATEGORIES));
                throw new ModuleException(
                    "Module '{$id}' invalid category value '"
                        . (is_string($data['category']) ? $data['category'] : gettype($data['category']))
                        . "' (known: {$known})"
                );
            }
            $category = $data['category'];
        }

        return new self(
            $id,
            $data['name'],
            $data['version'],
            $routes,
            $settings,
            $cookies,
            $scheduledTasks,
            $storage,
            $enabledByDefault,
            $description,
            $notifications,
            $offline,
            $requires,
            $visibleWhen,
            $helpDirectory,
            $emails,
            $category,
            $memberMergeStays,
            $privacyDeclarations,
            $privacyDataProvider,
            $helpAudiences,
            array_key_exists('restore_keeps', $data) ? self::validateRestoreKeeps($id, $data['restore_keeps']) : [],
            $seo
        );
    }

    /**
     * `help.audiences`: a list of short names, each the second half of an
     * `audience: <module>.<name>` line a help topic may carry (§8.95).
     *
     * The same shape as an id anywhere else in a manifest — lowercase,
     * digits and underscores — because it is code, not a label: the
     * reader never sees it. A duplicate is refused rather than collapsed,
     * like every other repeated declaration of this file.
     *
     * @return string[]
     * @throws ModuleException
     */
    private static function validateHelpAudiences(string $moduleId, mixed $audiences): array
    {
        if (!is_array($audiences) || !array_is_list($audiences)) {
            throw new ModuleException("Module '{$moduleId}' help.audiences must be a list of names");
        }

        $names = [];
        foreach ($audiences as $name) {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                throw new ModuleException("Module '{$moduleId}' help.audiences holds an invalid name (lowercase "
                    . 'letters, digits and underscores, starting with a letter)');
            }
            if (in_array($name, $names, true)) {
                throw new ModuleException("Module '{$moduleId}' help.audiences declares '{$name}' twice");
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * The `privacy` section (Core\Privacy, chantier #1672 IT-02):
     *
     *     "privacy": {
     *         "declarations": "Modules\\X\\Privacy\\XProcessingDeclarations",
     *         "data_provider": "Modules\\X\\Privacy\\XPersonalDataProvider"
     *     }
     *
     * Either key may be left out, not both. Each names a class in the
     * module's OWN namespace — the core instantiates it whether or not the
     * module is enabled, so a class of another module would be read through
     * that module's internals (§7.5). Whether the class exists and
     * implements its interface is checked where it is instantiated
     * (Core\Privacy\PrivacyProviderRegistry, loudly) and by
     * Tests\Core\Privacy\PrivacyCompositionParityTest, not here:
     * a manifest is validated on every request and must not autoload.
     *
     * @return array{?string, ?string}
     */
    private static function validatePrivacy(string $moduleId, mixed $privacy): array
    {
        if (!is_array($privacy) || ($privacy !== [] && array_is_list($privacy))) {
            throw new ModuleException("Module '{$moduleId}' privacy must be an object");
        }
        foreach (array_keys($privacy) as $key) {
            if ($key !== 'declarations' && $key !== 'data_provider') {
                throw new ModuleException("Module '{$moduleId}' privacy declares an unknown key '{$key}' (known: "
                    . 'declarations, data_provider)');
            }
        }
        if ($privacy === []) {
            throw new ModuleException("Module '{$moduleId}' privacy declares no provider");
        }

        $namespace = 'Modules\\' . str_replace(' ', '', ucwords(str_replace('_', ' ', $moduleId))) . '\\';
        $classes = [];
        foreach (['declarations', 'data_provider'] as $key) {
            // An absent key declares no provider; a key that is present must
            // name one. `"declarations": null` would otherwise pass as a
            // section that declares nothing at all.
            if (!array_key_exists($key, $privacy)) {
                $classes[] = null;
                continue;
            }
            $class = $privacy[$key];
            if (!is_string($class)
                || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $class) !== 1
            ) {
                throw new ModuleException("Module '{$moduleId}' privacy.{$key} must be a class name");
            }
            if (!str_starts_with($class, $namespace)) {
                throw new ModuleException("Module '{$moduleId}' privacy.{$key} must name a class of its own "
                    . "namespace ({$namespace})");
            }
            $classes[] = $class;
        }

        return [$classes[0], $classes[1]];
    }

    /**
     * @param array<string, mixed>|mixed $route
     * @return array{
     *     path: string,
     *     method: string,
     *     controller: string,
     *     action: string,
     *     menu: string,
     *     role_min: string,
     *     label: string,
     *     menu_order: int,
     *     menu_order_explicit: bool,
     *     menu_icon: ?string,
     *     menu_group: ?string,
     *     breadcrumb: ?array{
     *         label: string,
     *         parents: array<string>,
     *         ancestors: array<int, array{label: string, path: string}>
     *     }
     * }
     */
    private static function validateRoute(string $moduleId, mixed $route, int $index): array
    {
        if (!is_array($route)) {
            throw new ModuleException("Module '{$moduleId}' route[{$index}] must be an object");
        }

        $required = ['path', 'controller', 'action', 'menu', 'role_min'];
        foreach ($required as $field) {
            if (empty($route[$field]) || !is_string($route[$field])) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] missing or invalid '{$field}'");
            }
        }

        if (!in_array($route['menu'], self::VALID_MENUS, true)) {
            throw new ModuleException("Module '{$moduleId}' route[{$index}] invalid menu value '{$route['menu']}'");
        }

        if (!in_array($route['role_min'], self::VALID_ROLES, true)) {
            throw new ModuleException("Module '{$moduleId}' route[{$index}] invalid role_min '{$route['role_min']}'");
        }

        // Check role_min is not more permissive than menu minimum
        $menuMinRole = self::MENU_MIN_ROLES[$route['menu']];
        $menuLevel = self::ROLE_LEVELS[$menuMinRole];
        $routeLevel = self::ROLE_LEVELS[$route['role_min']];

        if ($routeLevel < $menuLevel) {
            throw new ModuleException(
                "Module '{$moduleId}' route[{$index}] role_min '{$route['role_min']}' is more permissive than menu "
                    . "'{$route['menu']}' minimum '{$menuMinRole}'"
            );
        }

        $method = strtoupper((string) ($route['method'] ?? 'GET'));
        $label = (string) ($route['label'] ?? '');

        // Optional: where this route's menu entry sorts relative to other
        // pages in its menu (lower = earlier). Defaults to 100, after core
        // pages and dynamic entries (e.g. Espace membres member pages,
        // which use order 10+). A module can set a lower value to appear
        // before those, e.g. the trombinoscope page before per-member pages.
        $menuOrder = 100;
        $menuOrderExplicit = isset($route['menu_order']);
        if ($menuOrderExplicit) {
            if (!is_int($route['menu_order'])) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] 'menu_order' must be an integer");
            }
            $menuOrder = $route['menu_order'];
        }

        // Optional: the Bootstrap Icons class shown in front of this
        // entry in the mobile menu, so a module's page lines its label up
        // with the per-member entries' avatars instead of starting
        // further left (partials/nav.html.twig). Declared rather than
        // derived: only the module knows what its page is about, and a
        // core-side map keyed on paths would be exactly the kind of
        // module knowledge that does not belong in core. An entry that
        // declares none gets a neutral fallback at render time.
        $menuIcon = null;
        if (isset($route['menu_icon'])) {
            if (!is_string($route['menu_icon'])) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] 'menu_icon' must be a string");
            }
            // A class name, never markup: it is interpolated into a
            // class attribute, so anything outside the Bootstrap Icons
            // vocabulary's own shape is refused rather than escaped.
            if ($route['menu_icon'] !== '' && preg_match('/^bi-[a-z0-9-]+$/', $route['menu_icon']) !== 1) {
                throw new ModuleException(
                    "Module '{$moduleId}' route[{$index}] 'menu_icon' must be a Bootstrap Icons class, e.g. "
                        . "'bi-calendar3'"
                );
            }
            $menuIcon = $route['menu_icon'] !== '' ? $route['menu_icon'] : null;
        }

        // Optional: which named column of the menu this entry is drawn in
        // on the desktop mega-menu (Core\View\MenuBuilder::MENU_GROUPS).
        // A closed vocabulary per menu, exactly like `menu` itself above,
        // and for the same reason: a free string would let two modules
        // write "Gestion" and "gestion" and produce two columns meaning
        // the same thing. Absent is fine — the entry then lands in that
        // menu's last declared group (see MenuBuilder::addPage()).
        $menuGroup = null;
        if (isset($route['menu_group'])) {
            if (!is_string($route['menu_group'])) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] 'menu_group' must be a string");
            }

            $validGroups = MenuBuilder::groupIdsFor($route['menu']);
            if (!in_array($route['menu_group'], $validGroups, true)) {
                throw new ModuleException(
                    "Module '{$moduleId}' route[{$index}] invalid menu_group value '{$route['menu_group']}' for "
                        . "menu '{$route['menu']}'"
                );
            }

            $menuGroup = $route['menu_group'];
        }

        $breadcrumb = self::validateBreadcrumb($moduleId, $route['breadcrumb'] ?? null, $index);

        return [
            'menu_icon' => $menuIcon,
            'menu_group' => $menuGroup,
            'path' => $route['path'],
            'method' => $method,
            'controller' => $route['controller'],
            'action' => $route['action'],
            'menu' => $route['menu'],
            'role_min' => $route['role_min'],
            'label' => $label,
            'menu_order' => $menuOrder,
            // An explicit menu_order (e.g. gallery/trombinoscope sorting
            // their espace_animes page before dynamically-injected
            // per-member pages) is a deliberate placement the module author
            // chose relative to specific other entries in that menu, and is
            // left completely untouched by module reordering below — only
            // routes using the plain default get shifted by the module's
            // position on the general configuration page (see
            // ModuleManager::loadModule()).
            'menu_order_explicit' => $menuOrderExplicit,
            'breadcrumb' => $breadcrumb,
        ];
    }

    /**
     * Core\Http\Router::resolve() matches routes in registration order and
     * stops at the first pattern match — a `{param}` segment matches ANY
     * literal, including one that a later, differently-shaped route
     * declares as a fixed word at that same position. This only rejects a
     * genuine, always-triggered shadow: the earlier route's pattern must
     * fully SUBSUME the later one's — wildcard (or an identical literal)
     * at every single position, with a wildcard specifically where the
     * later route has a fixed word — so that literally every real request
     * meant for the later route matches the earlier one too, no matter
     * what real value the later route's own wildcard segments carry (e.g.
     * "/x/{id}/{token}" registered before "/x/demande/{id}" swallows
     * "/x/demande/42" as id="demande", token="42" for ANY id — the real
     * showLinked() route is never reached, the id cast to int becomes 0,
     * and the visitor sees a plain 404 with no clue why).
     *
     * Deliberately NOT flagged: the earlier route having its OWN literal
     * where the later route has a wildcard (e.g. "/mass-mail/unsubscribe/
     * {id}" vs "/mass-mail/{id}/status" — colliding only for the
     * essentially impossible case of a mass-mail id that is literally the
     * string "unsubscribe", never a real auto-increment id) — that's a
     * coincidental overlap for one contrived value, not a real one always
     * hit by genuine traffic, and reordering can't remove it anyway (the
     * same coincidental overlap just swaps which of the two routes it
     * would hit). The reverse-shaped case is also fine and common on
     * purpose (e.g. "/news/manage" declared before "/news/{id}" so the
     * literal action isn't itself swallowed as an id). Different literals
     * at the same position (e.g. "/a/edit/{id}" vs "/a/view/{id}") can
     * never both match the same request path and are never flagged.
     *
     * @param array<int, array{path: string, method: string}> $routes
     * @throws ModuleException
     */
    private static function validateNoShadowedRoutes(string $moduleId, array $routes): void
    {
        $count = count($routes);
        for ($earlier = 0; $earlier < $count; $earlier++) {
            for ($later = $earlier + 1; $later < $count; $later++) {
                if ($routes[$earlier]['method'] !== $routes[$later]['method']) {
                    continue;
                }

                $earlierSegments = explode('/', trim($routes[$earlier]['path'], '/'));
                $laterSegments = explode('/', trim($routes[$later]['path'], '/'));
                if (count($earlierSegments) !== count($laterSegments)) {
                    continue;
                }

                $earlierSubsumesLater = true;
                $hasAWildcardWhereLaterIsLiteral = false;
                foreach ($earlierSegments as $index => $earlierSegment) {
                    $laterSegment = $laterSegments[$index];
                    $earlierIsWildcard = str_starts_with($earlierSegment, '{');
                    $laterIsWildcard = str_starts_with($laterSegment, '{');

                    if ($earlierIsWildcard) {
                        if (!$laterIsWildcard) {
                            $hasAWildcardWhereLaterIsLiteral = true;
                        }
                        continue;
                    }
                    // Earlier is literal here: only a genuine subsumption
                    // if the later route has that exact same literal too —
                    // a later wildcard, or a different literal, both mean
                    // the earlier route does NOT match every real request
                    // the later one would receive.
                    if ($laterIsWildcard || $earlierSegment !== $laterSegment) {
                        $earlierSubsumesLater = false;
                        break;
                    }
                }

                if ($earlierSubsumesLater && $hasAWildcardWhereLaterIsLiteral) {
                    throw new ModuleException(
                        "Module '{$moduleId}' route '{$routes[$earlier]['path']}' ({$routes[$earlier]['method']}, "
                        . "declared first) shadows '{$routes[$later]['path']}' — a wildcard segment in the earlier "
                        . "route matches anywhere the later route has a fixed word, so the later route can never "
                        . "be reached. Declare the more specific (literal-segment) route first."
                    );
                }
            }
        }
    }

    /**
     * Optional per-route breadcrumb declaration (partials/breadcrumb_bar.html.twig).
     * Absent entirely → the breadcrumb simply stops at the home icon for this page,
     * which is not an error.
     *
     * Two natures of intermediate step, and they are not interchangeable:
     * `parents` names a MENU, which the step opens on click; `ancestors`
     * names real ancestor PAGES by their own route path, and each renders
     * as an actual link. A detail page declares the second one — a request
     * under « Inscriptions », an article under « Actualités » — since the
     * site has no back button by convention and a menu category cannot
     * lead anywhere in particular. See Core\Http\Router::ancestorTrailFor().
     *
     * @param mixed $breadcrumb
     * @return ?array{label: string, parents: array<string>, ancestors: array<int, array{label: string, path: string}>}
     */
    private static function validateBreadcrumb(string $moduleId, mixed $breadcrumb, int $index): ?array
    {
        if ($breadcrumb === null) {
            return null;
        }

        if (!is_array($breadcrumb)) {
            throw new ModuleException("Module '{$moduleId}' route[{$index}] 'breadcrumb' must be an object");
        }

        if (empty($breadcrumb['label']) || !is_string($breadcrumb['label'])) {
            throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb missing or invalid 'label'");
        }

        $parents = [];
        if (isset($breadcrumb['parents'])) {
            if (!is_array($breadcrumb['parents'])) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb 'parents' must be an array");
            }
            foreach ($breadcrumb['parents'] as $parent) {
                if (!is_string($parent) || $parent === '') {
                    throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb 'parents' must be an "
                        . "array of non-empty strings");
                }
                $parents[] = $parent;
            }
        }

        return [
            'label' => $breadcrumb['label'],
            'parents' => $parents,
            'ancestors' => self::validateBreadcrumbAncestors($moduleId, $breadcrumb['ancestors'] ?? null, $index),
        ];
    }

    /**
     * `breadcrumb.ancestors`: an ordered, outermost-first list of
     * `{label, path}` naming real ancestor PAGES.
     *
     * The path must be a concrete one — an ancestor is a list page, never
     * a pattern, and « the link points at the bare list » is the rule the
     * whole feature rests on. A `{placeholder}` here would have nothing
     * to be resolved against and is refused at load time rather than
     * rendering a literal `{id}` in somebody's breadcrumb.
     *
     * A path that matches no declared route is NOT an error: the step
     * simply disappears at render time (Core\Http\Router::
     * ancestorTrailFor()), which is what makes an ancestor living in a
     * module the visitor has disabled degrade quietly.
     *
     * @param mixed $ancestors
     * @return array<int, array{label: string, path: string}>
     */
    private static function validateBreadcrumbAncestors(string $moduleId, mixed $ancestors, int $index): array
    {
        if ($ancestors === null) {
            return [];
        }

        if (!is_array($ancestors)) {
            throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb 'ancestors' must be an array");
        }

        $validated = [];
        foreach ($ancestors as $ancestor) {
            if (!is_array($ancestor) || !isset($ancestor['label'], $ancestor['path'])) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb 'ancestors' entries must "
                    . "be objects with 'label' and 'path'");
            }
            if (!is_string($ancestor['label']) || $ancestor['label'] === '') {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb ancestor 'label' must be "
                    . "a non-empty string");
            }
            if (!is_string($ancestor['path']) || !str_starts_with($ancestor['path'], '/')) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb ancestor 'path' must be "
                    . "an absolute path");
            }
            if (str_contains($ancestor['path'], '{')) {
                throw new ModuleException("Module '{$moduleId}' route[{$index}] breadcrumb ancestor 'path' must be "
                    . "a concrete page, not a pattern");
            }
            $validated[] = ['label' => $ancestor['label'], 'path' => $ancestor['path']];
        }

        return $validated;
    }

    /**
     * @param array<string, mixed>|mixed $setting
     * @return array{
     *     key: string,
     *     default_value: string,
     *     type: string,
     *     label: string,
     *     description: string,
     *     validation_regex: ?string,
     *     editable: bool
     * }
     */
    private static function validateSetting(string $moduleId, mixed $setting, int $index): array
    {
        if (!is_array($setting)) {
            throw new ModuleException("Module '{$moduleId}' settings[{$index}] must be an object");
        }

        $required = ['key', 'type', 'label', 'description'];
        foreach ($required as $field) {
            if (!isset($setting[$field]) || !is_string($setting[$field]) || $setting[$field] === '') {
                throw new ModuleException("Module '{$moduleId}' settings[{$index}] missing or invalid '{$field}'");
            }
        }

        // Optional `editable` (bool, default true). A false setting is
        // still registered, still readable and still writable in code — it
        // simply never renders as an editable row on Configuration >
        // Paramètres (core/View/templates/config/settings.html.twig), so a
        // switch with its own dedicated UI and its own consequences is
        // toggled there and only there. Typed strictly for the same reason
        // visible_when is: a truthy "false" would quietly publish a switch
        // that was meant to stay off that page.
        if (isset($setting['editable']) && !is_bool($setting['editable'])) {
            throw new ModuleException("Module '{$moduleId}' settings[{$index}] editable must be a boolean");
        }

        return [
            'key' => $setting['key'],
            'default_value' => (string) ($setting['default_value'] ?? ''),
            'type' => $setting['type'],
            'label' => $setting['label'],
            'description' => $setting['description'],
            'validation_regex' => isset($setting['validation_regex'])
                && is_string($setting['validation_regex'])
                && $setting['validation_regex'] !== ''
                ? $setting['validation_regex'] : null,
            // "editable": false declares a setting the Paramètres page does
            // not render at all (core/View/templates/config/settings.html.twig
            // gates the whole row on it) and SettingService::set() refuses —
            // e.g. mass_mail's merge_retention_months, or test_tools' mail
            // capture switch, which is toggled only from its own page.
            'editable' => $setting['editable'] ?? true,
        ];
    }

    /**
     * @param array<string, mixed>|mixed $cookie
     * @return array{name: string, category: string, purpose: string, duration: string}
     */
    private static function validateCookie(string $moduleId, mixed $cookie, int $index): array
    {
        if (!is_array($cookie)) {
            throw new ModuleException("Module '{$moduleId}' cookies[{$index}] must be an object");
        }

        $required = ['name', 'category', 'purpose', 'duration'];
        foreach ($required as $field) {
            if (empty($cookie[$field]) || !is_string($cookie[$field])) {
                throw new ModuleException("Module '{$moduleId}' cookies[{$index}] missing or invalid '{$field}'");
            }
        }

        if (!in_array($cookie['category'], self::VALID_COOKIE_CATEGORIES, true)) {
            throw new ModuleException("Module '{$moduleId}' cookies[{$index}] invalid category "
                . "'{$cookie['category']}'");
        }

        return [
            'name' => $cookie['name'],
            'category' => $cookie['category'],
            'purpose' => $cookie['purpose'],
            'duration' => $cookie['duration'],
        ];
    }

    /**
     * @param array<string, mixed>|mixed $notification
     * @return array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     group: string,
     *     role_min: string,
     *     channels: array{in_app: string, push: string, email: string},
     *     default_on_role_min: ?string
     * }
     */
    private static function validateNotification(string $moduleId, mixed $notification, int $index): array
    {
        if (!is_array($notification)) {
            throw new ModuleException("Module '{$moduleId}' notifications[{$index}] must be an object");
        }

        $required = ['id', 'label', 'description', 'group', 'role_min'];
        foreach ($required as $field) {
            if (empty($notification[$field]) || !is_string($notification[$field])) {
                throw new ModuleException("Module '{$moduleId}' notifications[{$index}] missing or invalid '{$field}'");
            }
        }

        if (!in_array($notification['role_min'], self::VALID_ROLES, true)) {
            throw new ModuleException("Module '{$moduleId}' notifications[{$index}] invalid role_min "
                . "'{$notification['role_min']}'");
        }

        if (!str_starts_with($notification['id'], $moduleId . '.')) {
            throw new ModuleException("Module '{$moduleId}' notifications[{$index}] id '{$notification['id']}' must "
                . "be prefixed '{$moduleId}.'");
        }

        if (!isset($notification['channels']) || !is_array($notification['channels'])) {
            throw new ModuleException("Module '{$moduleId}' notifications[{$index}] missing 'channels'");
        }

        $channels = [];
        foreach (['in_app', 'push', 'email'] as $channel) {
            $value = $notification['channels'][$channel] ?? null;
            if (!is_string($value) || !in_array($value, self::VALID_CHANNEL_VALUES, true)) {
                throw new ModuleException("Module '{$moduleId}' notifications[{$index}] channels.{$channel} must be "
                    . "one of: " . implode(', ', self::VALID_CHANNEL_VALUES));
            }
            $channels[$channel] = $value;
        }

        // Optional: the role at or above which this type's "default_on"
        // channels actually start on (Core\Notification\NotificationType::
        // defaultsOnForRole()) — a type offered to a wide role_min but
        // only switched on for a narrower one. Absent means "on for
        // everybody the type is offered to", which is every existing type.
        $defaultOnRoleMin = $notification['default_on_role_min'] ?? null;
        if ($defaultOnRoleMin !== null) {
            if (!is_string($defaultOnRoleMin) || !in_array($defaultOnRoleMin, self::VALID_ROLES, true)) {
                throw new ModuleException("Module '{$moduleId}' notifications[{$index}] invalid default_on_role_min");
            }
            if (!self::roleAtLeast($defaultOnRoleMin, $notification['role_min'])) {
                throw new ModuleException(
                    "Module '{$moduleId}' notifications[{$index}] default_on_role_min '{$defaultOnRoleMin}' must be "
                        . "at or above role_min '{$notification['role_min']}'"
                );
            }
        }

        return [
            'id' => $notification['id'],
            'label' => $notification['label'],
            'description' => $notification['description'],
            'group' => $notification['group'],
            'role_min' => $notification['role_min'],
            'channels' => $channels,
            'default_on_role_min' => $defaultOnRoleMin,
        ];
    }

    /**
     * One entry of a module's `emails` section — an automatic e-mail the
     * module sends, declared so it appears in the inventory and can be
     * customised (Core\Mail\Template\EmailTemplate).
     *
     * The rules mirror validateNotification()'s: every text field is
     * required and non-empty, and the id must be prefixed with the module
     * id so two modules can never collide and so the page can group by
     * module without parsing anything else.
     *
     * `editable` is optional and defaults to TRUE, because most e-mails
     * are; an authentication e-mail declares `false` explicitly, which is
     * the reading anybody scanning a manifest should get.
     *
     * A variable's `name` is what goes between the braces, so it is held
     * to an identifier shape: anything else could not be written as
     * `{{ … }}` and substituted back reliably.
     *
     * @param array<string, mixed>|mixed $email
     * @return array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     default_subject: string,
     *     template: string,
     *     editable: bool,
     *     variables: array<int, array{name: string, label: string, example: string, required: bool}>
     * }
     */
    private static function validateEmail(string $moduleId, mixed $email, int $index): array
    {
        if (!is_array($email)) {
            throw new ModuleException("Module '{$moduleId}' emails[{$index}] must be an object");
        }

        $required = ['id', 'label', 'description', 'default_subject', 'template'];
        foreach ($required as $field) {
            if (empty($email[$field]) || !is_string($email[$field])) {
                throw new ModuleException("Module '{$moduleId}' emails[{$index}] missing or invalid '{$field}'");
            }
        }

        if (!str_starts_with($email['id'], $moduleId . '.')) {
            throw new ModuleException("Module '{$moduleId}' emails[{$index}] id '{$email['id']}' must be prefixed "
                . "'{$moduleId}.'");
        }

        if (isset($email['editable']) && !is_bool($email['editable'])) {
            throw new ModuleException("Module '{$moduleId}' emails[{$index}] 'editable' must be a boolean");
        }

        $variables = [];
        if (isset($email['variables'])) {
            if (!is_array($email['variables']) || !array_is_list($email['variables'])) {
                throw new ModuleException("Module '{$moduleId}' emails[{$index}] variables must be a list");
            }

            foreach ($email['variables'] as $j => $variable) {
                if (!is_array($variable)) {
                    throw new ModuleException("Module '{$moduleId}' emails[{$index}] variables[{$j}] must be an "
                        . "object");
                }
                foreach (['name', 'label', 'example'] as $field) {
                    if (!isset($variable[$field]) || !is_string($variable[$field]) || $variable[$field] === '') {
                        throw new ModuleException("Module '{$moduleId}' emails[{$index}] variables[{$j}] missing or "
                            . "invalid '{$field}'");
                    }
                }
                if (preg_match('/^[a-z][a-z0-9_]*$/', $variable['name']) !== 1) {
                    throw new ModuleException(
                        "Module '{$moduleId}' emails[{$index}] variables[{$j}] name '{$variable['name']}' must be a "
                            . "lowercase identifier"
                    );
                }
                if (isset($variable['required']) && !is_bool($variable['required'])) {
                    throw new ModuleException("Module '{$moduleId}' emails[{$index}] variables[{$j}] 'required' must "
                        . "be a boolean");
                }
                foreach ($variables as $existing) {
                    if ($existing['name'] === $variable['name']) {
                        throw new ModuleException("Module '{$moduleId}' emails[{$index}] declares variable "
                            . "'{$variable['name']}' twice");
                    }
                }

                $variables[] = [
                    'name' => $variable['name'],
                    'label' => $variable['label'],
                    'example' => $variable['example'],
                    'required' => (bool) ($variable['required'] ?? false),
                ];
            }
        }

        return [
            'id' => $email['id'],
            'label' => $email['label'],
            'description' => $email['description'],
            'default_subject' => $email['default_subject'],
            'template' => $email['template'],
            'editable' => (bool) ($email['editable'] ?? true),
            'variables' => $variables,
        ];
    }

    /**
     * Whether $role is at least $minimum in the role hierarchy — reading
     * this class's own ROLE_LEVELS rather than reaching for
     * Core\Security\Role, because a manifest is validated before
     * anything is instantiated: one bad string must produce a
     * ModuleException, never a ValueError out of an enum.
     */
    private static function roleAtLeast(string $role, string $minimum): bool
    {
        return (self::ROLE_LEVELS[$role] ?? -1) >= (self::ROLE_LEVELS[$minimum] ?? -1);
    }

    /**
     * A module's own offline page(s) — aggregated by Core\Module\ModuleManager
     * into Core\Offline\OfflineWhitelist. See docs/module-development.md for
     * the module-author-facing contract.
     *
     * An entry is EITHER a fixed `path`, OR a `provider` (a class
     * implementing Core\Offline\OfflinePageProvider) with the `prefix` its
     * pages live under (#883). `match` and `prefetch` belonged to the
     * pattern list this replaced and are refused by name, so a module still
     * declaring them fails loudly rather than being read as something else.
     *
     * @param array<string, mixed>|mixed $entry
     * @return array{path: ?string, provider: ?string, prefix: ?string, label: string, role_min: string, last: bool}
     */
    private static function validateOfflineEntry(string $moduleId, mixed $entry, int $index): array
    {
        $where = "Module '{$moduleId}' offline[{$index}]";
        if (!is_array($entry)) {
            throw new ModuleException("{$where} must be an object");
        }

        foreach (['label', 'role_min'] as $field) {
            if (empty($entry[$field]) || !is_string($entry[$field])) {
                throw new ModuleException("{$where} missing or invalid '{$field}'");
            }
        }
        if (!in_array($entry['role_min'], self::VALID_ROLES, true)) {
            throw new ModuleException("{$where} invalid role_min '{$entry['role_min']}'");
        }
        foreach (['match', 'prefetch'] as $retired) {
            if (array_key_exists($retired, $entry)) {
                throw new ModuleException("{$where} '{$retired}' no longer exists: an entry is a fixed 'path', or a "
                    . "'provider' with its 'prefix' (docs/module-development.md, Offline pages)");
            }
        }
        if (isset($entry['last']) && !is_bool($entry['last'])) {
            throw new ModuleException("{$where} last must be a boolean");
        }

        $hasPath = array_key_exists('path', $entry);
        $hasProvider = array_key_exists('provider', $entry);
        if ($hasPath === $hasProvider) {
            throw new ModuleException("{$where} must declare either a 'path' or a 'provider', and not both");
        }

        if ($hasPath) {
            $path = $entry['path'];
            // Plain segments, as a provider's prefix: the list holds exact
            // addresses, never a '..', an encoded character nor a query.
            if (!is_string($path) || preg_match('~^(/[a-z0-9_-]+)+$~', $path) !== 1) {
                throw new ModuleException("{$where} path must be a string starting with a single '/', "
                    . "of plain segments such as '/calendar'");
            }
            if (array_key_exists('prefix', $entry)) {
                throw new ModuleException("{$where} a fixed path takes no 'prefix'");
            }

            return [
                'path' => $entry['path'],
                'provider' => null,
                'prefix' => null,
                'label' => $entry['label'],
                'role_min' => $entry['role_min'],
                'last' => $entry['last'] ?? false,
            ];
        }

        if (empty($entry['provider']) || !is_string($entry['provider'])) {
            throw new ModuleException("{$where} invalid 'provider'");
        }
        $prefix = $entry['prefix'] ?? null;
        if (!is_string($prefix) || preg_match('~^(/[a-z0-9_-]+)+$~', $prefix) !== 1) {
            throw new ModuleException("{$where} a provider needs a 'prefix' such as '/news' — a path of plain "
                . "segments, without a trailing slash");
        }

        return [
            'path' => null,
            'provider' => $entry['provider'],
            'prefix' => $prefix,
            'label' => $entry['label'],
            'role_min' => $entry['role_min'],
            'last' => $entry['last'] ?? false,
        ];
    }

    /**
     * A module's pages offered to search engines (#2191) — aggregated by
     * Core\Module\ModuleManager into Core\Seo\SeoRegistry, and only for an
     * enabled module. See docs/module-development.md, Search engines.
     *
     * The shape of an `offline` entry, for the same reasons: EITHER a
     * fixed `path`, OR a `provider` (a class implementing
     * Core\Seo\SeoPageProvider) with the `prefix` its pages live under.
     * Unlike `offline`, the provider class is checked here, at load: a
     * name that is no class, or a class that is not a provider, is a
     * mistake in the manifest and must not wait for a search engine to
     * find out.
     *
     * @param array<string, mixed>|mixed $entry
     * @return array{path: ?string, provider: ?string, prefix: ?string}
     */
    private static function validateSeoEntry(string $moduleId, mixed $entry, int $index): array
    {
        $where = "Module '{$moduleId}' seo[{$index}]";
        if (!is_array($entry)) {
            throw new ModuleException("{$where} must be an object");
        }
        $unknown = array_diff(array_keys($entry), ['path', 'provider', 'prefix']);
        if ($unknown !== []) {
            throw new ModuleException("{$where} unknown field '" . implode("', '", $unknown) . "'");
        }
        $hasPath = array_key_exists('path', $entry);
        if ($hasPath === array_key_exists('provider', $entry)) {
            throw new ModuleException("{$where} must declare either a 'path' or a 'provider', and not both");
        }

        if ($hasPath) {
            // Never `/`: the home page is the core's (Core\Seo\CoreSeoPages).
            if (
                !is_string($entry['path']) || $entry['path'] === '/'
                || !\Core\Seo\SeoRegistry::isPlainPath($entry['path'])
            ) {
                throw new ModuleException("{$where} path must be a path of plain segments such as '/calendar'");
            }
            if (array_key_exists('prefix', $entry)) {
                throw new ModuleException("{$where} a fixed path takes no 'prefix'");
            }

            return ['path' => $entry['path'], 'provider' => null, 'prefix' => null];
        }

        $provider = $entry['provider'];
        if (!is_string($provider) || $provider === '' || !class_exists($provider)) {
            throw new ModuleException("{$where} provider must name an existing class");
        }
        if (!is_subclass_of($provider, \Core\Seo\SeoPageProvider::class)) {
            throw new ModuleException("{$where} provider {$provider} does not implement Core\\Seo\\SeoPageProvider");
        }
        $prefix = $entry['prefix'] ?? null;
        if (!is_string($prefix) || $prefix === '/' || !\Core\Seo\SeoRegistry::isPlainPath($prefix)) {
            throw new ModuleException("{$where} a provider needs a 'prefix' such as '/news' — a path of plain "
                . "segments, without a trailing slash");
        }

        return ['path' => null, 'provider' => $provider, 'prefix' => $prefix];
    }

    /**
     * @param array<string, mixed>|mixed $task
     * @return array{key: string, handler: string}
     */
    private static function validateScheduledTask(string $moduleId, mixed $task, int $index): array
    {
        if (!is_array($task)) {
            throw new ModuleException("Module '{$moduleId}' scheduled_tasks[{$index}] must be an object");
        }

        if (empty($task['key']) || !is_string($task['key'])) {
            throw new ModuleException("Module '{$moduleId}' scheduled_tasks[{$index}] missing or invalid 'key'");
        }

        if (empty($task['handler']) || !is_string($task['handler'])) {
            throw new ModuleException("Module '{$moduleId}' scheduled_tasks[{$index}] missing or invalid 'handler'");
        }

        return [
            'key' => $task['key'],
            'handler' => $task['handler'],
        ];
    }
}
