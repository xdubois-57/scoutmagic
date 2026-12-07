<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Database\SqlParser;
use Core\Database\TableDefinition;
use PHPUnit\Framework\TestCase;

/**
 * Every module whose schema can hold a person answers the RGPD contract
 * (chantier #1672, IT-03): it names a personal data provider in its
 * `module.json`, or it stands below with the reason it needs none.
 *
 * « Can hold a person » is read from `schema.sql`, not from anybody's
 * memory: an encrypted column (`*_encrypted`, or any BLOB — this
 * codebase's ciphertexts), a foreign key to `members`, `member_years` or
 * `user_accounts`, or a column named like a reference to one of them
 * (`member_id`, `*_member_id`, `*_member_year_id`, `*_account_id`,
 * `created_by`… — several have no foreign key, which is exactly why they
 * were forgotten). A new module, or a new column in an old one, that
 * starts holding people without a provider fails here, in the change that
 * did it.
 *
 * The exceptions are a list of reasons, not of excuses: each says why the
 * person's data is not there, or why the core's own erasure already
 * covers it. One that no longer applies (the module gained a provider, or
 * its schema no longer matches) fails too, so the list cannot rot.
 */
final class ModulesHoldingPersonalDataAnswerTheRgpdContractTest extends TestCase
{
    /** The floor: an empty verdict over no schema would mean nothing. */
    private const AT_LEAST_THIS_MANY_MODULES_HOLD_PEOPLE = 20;

    /**
     * Modules whose schema matches but which need no data provider.
     * One line each: why.
     */
    private const EXCEPTIONS = [
        // Its only references are the authors of the unit's documents —
        // foreign keys to user_accounts ON DELETE SET NULL: the core's
        // deletion of the account detaches them. A document is the unit's.
        'documents' => 'auteurs détachés par la suppression du compte (ON DELETE SET NULL)',
        // The run's author is an ON DELETE SET NULL key; the encrypted
        // parameters are a source's address and token, nobody's data; the
        // deposited archive is purged 24 h after its last move.
        'data_migration' => 'auteur détaché par la clé ; dépôt purgé sous 24 h',
        // Its BLOB is the unit's own provider key. What it hands to the
        // provider is declared (D4), and nothing of it is kept here.
        'llm_connector' => 'clé de fournisseur chiffrée, rien d\'une personne n\'est gardé',
    ];

    /**
     * Modules whose schema holds nobody, said once so a new module has to
     * place itself: in a provider, above, or here. One line each: why.
     */
    private const NO_PERSON_HELD = [
        // Visibility and order of a banner; its text is a core content.
        'banner' => 'visibilité et ordre des bannières, sans personne',
        // Desk training labels mapped to steps, nobody's.
        'leadership' => 'correspondance des libellés de formation, sans personne',
        // No table: computed on read from member_years (D3).
        'member_stats' => 'aucune table, calcul à la lecture',
        // Counters per month, route pattern and audience (declared only).
        'usage_stats' => 'compteurs de pages sans identifiant',
    ];

    /** A column that refers to a member or an account by its name alone. */
    private const REFERENCE_COLUMN = '/^(member_id|member_year_id|user_account_id|created_by|updated_by|uploaded_by'
        . '|.+_member_id|.+_member_year_id|.+_account_id)$/';

    private const PERSON_TABLES = ['members', 'member_years', 'user_accounts'];

    public function testEveryModuleHoldingPeopleHasAProviderOrAReason(): void
    {
        $missing = [];
        $holding = 0;
        foreach ($this->modules() as $id => $module) {
            $evidence = self::evidence($module['tables']);
            if ($evidence === null) {
                continue;
            }
            ++$holding;
            if ($module['data_provider'] === null && !isset(self::EXCEPTIONS[$id])) {
                $missing[] = "{$id} ({$evidence}) has no privacy.data_provider in module.json and no reason here";
            }
        }

        $this->assertGreaterThanOrEqual(
            self::AT_LEAST_THIS_MANY_MODULES_HOLD_PEOPLE,
            $holding,
            'almost no schema matched, so the empty verdict means nothing'
        );
        $this->assertSame([], $missing, "modules hold people outside the RGPD contract:\n  " . implode("\n  ", $missing) . "\n");
    }

    /**
     * The final rule of the chantier (IT-12, AGENTS.md § RGPD): the
     * declaration is the one mandatory piece. A module that holds a person
     * — it answers for their data — also says why it holds it: purpose,
     * data, legal basis, recipients, retention. Without it the person is
     * copied and erased, but the notice and the register never mention the
     * processing.
     */
    public function testEveryModuleWithADataProviderDeclaresItsProcessings(): void
    {
        $undeclared = [];
        foreach ($this->modules() as $id => $module) {
            if ($module['data_provider'] !== null && $module['declarations'] === null) {
                $undeclared[] = "{$id} has a privacy.data_provider but no privacy.declarations in module.json";
            }
        }

        $this->assertSame([], $undeclared, "modules hold people without declaring why:\n  " . implode("\n  ", $undeclared) . "\n");
    }

    public function testEveryExceptionStillApplies(): void
    {
        $modules = $this->modules();
        $stale = [];
        foreach (array_keys(self::EXCEPTIONS) as $id) {
            if (!isset($modules[$id])) {
                $stale[] = "{$id}: no such module any more";
            } elseif ($modules[$id]['data_provider'] !== null) {
                $stale[] = "{$id}: it has a data provider now — remove its exception";
            } elseif (self::evidence($modules[$id]['tables']) === null) {
                $stale[] = "{$id}: its schema no longer holds a person — remove its exception";
            }
        }

        $this->assertSame([], $stale, "stale RGPD exceptions:\n  " . implode("\n  ", $stale) . "\n");
    }

    public function testEveryOtherModuleIsSaidToHoldNobody(): void
    {
        $modules = $this->modules();
        $unplaced = [];
        foreach ($modules as $id => $module) {
            if (self::evidence($module['tables']) === null && $module['data_provider'] === null && !isset(self::NO_PERSON_HELD[$id])) {
                $unplaced[] = "{$id}: holds nobody by its schema — say why in NO_PERSON_HELD, or give it a provider";
            }
        }
        foreach (array_keys(self::NO_PERSON_HELD) as $id) {
            if (!isset($modules[$id])) {
                $unplaced[] = "{$id}: no such module any more";
            } elseif (self::evidence($modules[$id]['tables']) !== null) {
                $unplaced[] = "{$id}: its schema holds a person now — it needs a provider";
            } elseif ($modules[$id]['data_provider'] !== null) {
                $unplaced[] = "{$id}: it has a data provider — remove it from NO_PERSON_HELD";
            }
        }

        $this->assertSame([], $unplaced, implode("\n  ", $unplaced));
    }

    public function testTheDetectionSeesWhatItIsMeantTo(): void
    {
        // Columns without a foreign key are the whole reason for the name
        // rule: rental's managers and social's authors were found by it.
        $modules = $this->modules();
        $this->assertNotNull(self::evidence($modules['social']['tables']));
        $this->assertNotNull(self::evidence($modules['rental']['tables']));
        $this->assertNull(self::evidence($modules['usage_stats']['tables']), 'Counters name nobody.');
    }

    /**
     * What in $tables makes the module hold a person, or null.
     *
     * @param array<TableDefinition> $tables
     */
    private static function evidence(array $tables): ?string
    {
        foreach ($tables as $table) {
            foreach ($table->foreignKeys as $key) {
                if (in_array($key->referencedTable, self::PERSON_TABLES, true)) {
                    return "{$table->name}.{$key->column} → {$key->referencedTable}";
                }
            }
            foreach ($table->columns as $column) {
                if (str_ends_with($column->name, '_encrypted') || str_contains(strtolower($column->type), 'blob')) {
                    return "{$table->name}.{$column->name} encrypted";
                }
                if (preg_match(self::REFERENCE_COLUMN, $column->name) === 1) {
                    return "{$table->name}.{$column->name}";
                }
            }
        }

        return null;
    }

    /** @return array<string, array{tables: array<TableDefinition>, data_provider: ?string, declarations: ?string}> */
    private function modules(): array
    {
        $root = dirname(__DIR__, 2) . '/modules';
        $parser = new SqlParser();
        $modules = [];
        foreach (glob($root . '/*/module.json') ?: [] as $manifestPath) {
            $directory = dirname($manifestPath);
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($manifest);
            $schema = $directory . '/schema.sql';
            $provider = $manifest['privacy']['data_provider'] ?? null;
            $declarations = $manifest['privacy']['declarations'] ?? null;
            $modules[basename($directory)] = [
                'tables' => is_file($schema) ? $parser->parseFile($schema) : [],
                'data_provider' => is_string($provider) ? $provider : null,
                'declarations' => is_string($declarations) ? $declarations : null,
            ];
        }

        return $modules;
    }
}
