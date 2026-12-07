<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * « Paramètres par défaut » against the REAL `settings` table (chantier
 * RGPD, IT-12): `editable` is a BOOLEAN there — a TINYINT(1) the reset
 * filters on —, where SQLite has an INTEGER of its own. An internal
 * setting keeps its value, core or module; an editable one goes back to
 * its default, unless the caller named it.
 */
#[Group('database')]
final class SettingResetMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private SettingRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new SettingRepository($this->productionEngine());
    }

    public function testOnlyTheEditableSettingsThatWereNotNamedGoBackToTheirDefault(): void
    {
        $this->repository->insert(null, 'editable_core', 'default', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert(null, 'internal_core', '0', 'number', 'L', 'D', null, null, false, 0);
        $this->repository->insert(null, 'named_core', '', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert('calendar', 'editable_module', 'default', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert('calendar', 'internal_module', '', 'text', 'L', 'D', null, null, false, 0);
        // The same key in a module is not the core's: naming a core key keeps only the core's row.
        $this->repository->insert('calendar', 'named_core', 'default', 'text', 'L', 'D', null, null, true, 0);
        foreach ([
            [null, 'editable_core', 'changed'],
            [null, 'internal_core', '42'],
            [null, 'named_core', 'recorded'],
            ['calendar', 'editable_module', 'changed'],
            ['calendar', 'internal_module', 'kept'],
            ['calendar', 'named_core', 'changed'],
        ] as [$moduleId, $key, $value]) {
            $this->repository->updateValue($moduleId, $key, $value);
        }

        $this->repository->resetAllToDefaults(['named_core']);

        $this->assertSame('default', $this->valueOf(null, 'editable_core'));
        $this->assertSame('42', $this->valueOf(null, 'internal_core'));
        $this->assertSame('recorded', $this->valueOf(null, 'named_core'));
        $this->assertSame('default', $this->valueOf('calendar', 'editable_module'));
        $this->assertSame('kept', $this->valueOf('calendar', 'internal_module'));
        $this->assertSame('default', $this->valueOf('calendar', 'named_core'));

        $this->repository->updateValue(null, 'named_core', 'recorded again');
        $this->repository->resetAllToDefaults();

        $this->assertSame('42', $this->valueOf(null, 'internal_core'), 'Without a list, internal settings stay all the same.');
        $this->assertSame('', $this->valueOf(null, 'named_core'), 'An editable key nobody names is reset.');
    }

    private function valueOf(?string $moduleId, string $key): mixed
    {
        return $this->repository->findByModuleAndKey($moduleId, $key)['setting_value'] ?? null;
    }
}
