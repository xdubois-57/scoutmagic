<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * SettingRepository::replaceIfUnchanged() on the real engine (review of
 * #1715): a compare-and-swap swaps only the exact bytes the caller read.
 * `settings.setting_value` carries a case-, accent- and
 * trailing-space-insensitive collation, so a plain `=` took a value written
 * meanwhile that differs only that way for the one read, and overwrote it
 * — the AI draft of the RGPD page, consumed in place of a newer one, among
 * others. SQLite's `=` is binary and could never show it.
 */
#[Group('database')]
final class SettingReplaceIfUnchangedMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private SettingRepository $repository;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->repository = new SettingRepository($this->pdo);
        $this->repository->insert(null, 'k', '', 'text', 'L', 'D', null, null, false, 0);
    }

    /** The premise: a plain `=` over `setting_value` calls them equal. */
    public function testThePremiseOfTheEngineHolds(): void
    {
        $this->repository->updateValue(null, 'k', '{"content":"Été"}');

        $equal = $this->pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = 'k' AND setting_value = ?");
        $equal->execute(['{"CONTENT":"ete"} ']);
        $this->assertSame(1, (int) $equal->fetchColumn(), 'the collation calls case, accents and a trailing space equal');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function valuesWrittenMeanwhile(): array
    {
        return [
            'case' => ['{"content":"Été"}', '{"content":"ÉTÉ"}'],
            'accents' => ['{"content":"Été"}', '{"content":"Ete"}'],
            'a trailing space' => ['{"content":"Été"}', '{"content":"Été"} '],
            'blank against empty' => ['', '   '],
        ];
    }

    #[DataProvider('valuesWrittenMeanwhile')]
    public function testAValueDifferingOnlyThatWayIsNotTheOneRead(string $read, string $meanwhile): void
    {
        $this->repository->updateValue(null, 'k', $meanwhile);

        $this->assertFalse($this->repository->replaceIfUnchanged(null, 'k', $read, 'next'));
        $this->assertSame($meanwhile, $this->repository->findByModuleAndKey(null, 'k')['setting_value'] ?? null);
    }

    public function testTheExactValueReadIsSwapped(): void
    {
        $this->repository->updateValue(null, 'k', '{"content":"Été"}');

        $this->assertTrue($this->repository->replaceIfUnchanged(null, 'k', '{"content":"Été"}', 'next'));
        $this->assertSame('next', $this->repository->findByModuleAndKey(null, 'k')['setting_value'] ?? null);
    }

    public function testAnEmptyValueReadIsSwapped(): void
    {
        $this->assertTrue($this->repository->replaceIfUnchanged(null, 'k', '', 'next'));
        $this->assertSame('next', $this->repository->findByModuleAndKey(null, 'k')['setting_value'] ?? null);
    }
}
