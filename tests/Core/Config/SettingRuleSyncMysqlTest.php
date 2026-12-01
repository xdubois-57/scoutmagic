<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * A rule declared in code reaches an installed row only while the value
 * stored is the one that was checked (issue #1593), against the REAL engine —
 * because both things that decide it exist only there:
 *
 * - `settings.setting_value` carries a case- and trailing-space-insensitive
 *   collation, so a plain `=` would call « HTTPS://X » the value that was
 *   checked when a save had just turned it into « https://x », and write a
 *   rule next to a value it may refuse. SQLite's `=` is binary and could
 *   never show it;
 * - `rowCount()` counts rows CHANGED on MySQL and MariaDB, MATCHED on SQLite:
 *   whether the conditional write « wrote » is decided from it, and the
 *   connection is the site's (no `FOUND_ROWS`).
 *
 * The table is the one the real migration builds from schema/core.sql
 * (`Tests\UsesProductionEngine`), `select_options JSON` included, so the
 * engine's own re-serialisation of the options is part of what is judged.
 */
#[Group('database')]
class SettingRuleSyncMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private SettingRepository $repository;
    private \PDO $pdo;

    protected function setUp(): void
    {
        // Once per test: every call to productionEngine() empties the tables.
        $this->pdo = $this->productionEngine();
        $this->repository = new SettingRepository($this->pdo);
    }

    /** @return array<string, mixed> */
    private function row(string $key): array
    {
        return $this->repository->findByModuleAndKey(null, $key) ?? [];
    }

    /**
     * The premises the tests below rest on, stated so that a change of
     * collation or of connection attributes fails HERE rather than letting
     * them pass for the wrong reason: a plain `=` over `setting_value` calls
     * case and trailing space equal, and an UPDATE that changes nothing
     * reports zero rows (rows CHANGED, not MATCHED).
     */
    public function testThePremisesOfTheEngineHold(): void
    {
        $this->repository->insert(null, 'k', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->updateValue(null, 'k', 'HTTPS://X ');

        $equal = $this->pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = 'k' AND setting_value = ?");
        $equal->execute(['https://x']);
        $this->assertSame(1, (int) $equal->fetchColumn(), 'the collation calls case and a trailing space equal');

        $unchanged = $this->pdo->prepare("UPDATE settings SET setting_type = 'text' WHERE setting_key = 'k'");
        $unchanged->execute();
        $this->assertSame(0, $unchanged->rowCount(), 'an UPDATE that changes nothing reports zero rows');
    }

    public function testTheRuleIsWrittenWhenTheValueIsTheOneThatWasChecked(): void
    {
        $this->repository->insert(null, 'k', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->updateValue(null, 'k', '7');

        $this->assertTrue($this->repository->updateRule(null, 'k', 'number', '^[1-9]$', null, '7'));
        $this->assertSame('number', $this->row('k')['setting_type']);
        $this->assertSame('^[1-9]$', $this->row('k')['validation_regex']);
    }

    public function testAValueDifferingOnlyByCaseOrTrailingSpaceIsNotTheOneThatWasChecked(): void
    {
        $this->repository->insert(null, 'cased', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->updateValue(null, 'cased', 'HTTPS://X');
        $this->repository->insert(null, 'padded', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->updateValue(null, 'padded', 'abc ');

        $this->assertFalse($this->repository->updateRule(null, 'cased', 'url', null, null, 'https://x'));
        $this->assertFalse($this->repository->updateRule(null, 'padded', 'number', null, null, 'abc'));

        $this->assertSame('text', $this->row('cased')['setting_type']);
        $this->assertSame('text', $this->row('padded')['setting_type']);
    }

    public function testAValueThatChangedSinceIsNotOverwrittenByTheRule(): void
    {
        $this->repository->insert(null, 'k', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->updateValue(null, 'k', 'cinq');

        $this->assertFalse($this->repository->updateRule(null, 'k', 'number', '^[1-9]$', null, '5'));
        $this->assertSame('text', $this->row('k')['setting_type']);
        $this->assertSame('cinq', $this->row('k')['setting_value']);
    }

    public function testANullValueReadsAsEmpty(): void
    {
        $this->repository->insert(null, 'k', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->pdo->exec("UPDATE settings SET setting_value = NULL WHERE setting_key = 'k'");

        $this->assertTrue($this->repository->updateRule(null, 'k', 'number', null, null, ''));
        $this->assertSame('number', $this->row('k')['setting_type']);
    }

    public function testASelectIsNotRewrittenEveryBootWhateverFormattingTheEngineGivesItsOptions(): void
    {
        $service = new SettingService($this->repository);
        $service->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);

        // The JSON column hands the options back in the engine's own layout.
        // Declared the same, a new process must find nothing to write.
        $writes = new class ($this->pdo) extends SettingRepository {
            public int $ruleWrites = 0;

            public function updateRule(
                ?string $moduleId,
                string $key,
                string $type,
                ?string $validationRegex,
                ?string $selectOptionsJson,
                string $expectedValue
            ): bool {
                $this->ruleWrites++;

                return parent::updateRule(
                    $moduleId,
                    $key,
                    $type,
                    $validationRegex,
                    $selectOptionsJson,
                    $expectedValue
                );
            }
        };
        (new SettingService($writes))->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);

        $this->assertSame(0, $writes->ruleWrites);
    }

    public function testARuleChangedInCodeReachesTheRowThroughTheServiceOnTheRealEngine(): void
    {
        $service = new SettingService($this->repository);
        $service->register('retention', '10', 'text', 'L', 'D');
        $this->repository->updateValue(null, 'retention', '7');

        (new SettingService($this->repository))->register('retention', '10', 'number', 'L', 'D', null, '^[1-9]$');

        $this->assertSame('number', $this->row('retention')['setting_type']);
        $this->assertSame('7', $this->row('retention')['setting_value']);
    }
}
