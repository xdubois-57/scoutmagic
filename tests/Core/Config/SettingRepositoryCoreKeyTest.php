<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * A core setting (`module_id IS NULL`) is held single by the database
 * (issue #1808): `(module_id, setting_key)` could not, NULL being different
 * from every NULL in a unique index, so two first registrations of one core
 * key both landed and `replaceIfUnchanged()` then failed for ever.
 */
#[Group('database')]
final class SettingRepositoryCoreKeyTest extends TestCase
{
    private \PDO $pdo;
    private SettingRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repository = new SettingRepository($this->pdo);
    }

    public function testASecondFirstRegistrationOfACoreKeyIsRefused(): void
    {
        $this->repository->insert(null, 'privacy_policy_draft', '', 'text', 'L', 'D', null, null, false, 0);

        try {
            $this->repository->insert(null, 'privacy_policy_draft', '', 'text', 'L', 'D', null, null, false, 0);
            $this->fail('The second row of a core key must be refused.');
        } catch (\PDOException $e) {
            // 23000: what SettingService::register() already reads as "somebody else registered it".
            $this->assertSame('23000', $e->errorInfo[0] ?? '');
        }

        $this->assertSame(1, $this->rowsOf('privacy_policy_draft'));
    }

    public function testACoreRowCarriesItsKeyAndAModuleRowDoesNot(): void
    {
        $this->repository->insert(null, 'site_name', 'x', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert('fees', 'site_name', 'y', 'text', 'L', 'D', null, null, true, 0);

        $keys = $this->pdo->query('SELECT module_id, core_setting_key FROM settings ORDER BY id')
            ->fetchAll(\PDO::FETCH_NUM);

        $this->assertSame([[null, 'site_name'], ['fees', null]], $keys);
    }

    public function testTheSameKeyStaysFreeForEveryModule(): void
    {
        $this->repository->insert('fees', 'enabled', '1', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert('camps', 'enabled', '1', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert(null, 'enabled', '1', 'text', 'L', 'D', null, null, true, 0);

        $this->assertSame(3, $this->rowsOf('enabled', false));
    }

    /**
     * The state an installation that registered a key twice is still in
     * until the migration settles it: two rows, no key on either.
     */
    public function testACompareAndSwapOverDuplicateRowsSucceedsAndWritesTheFirstOne(): void
    {
        $this->pdo->exec('DROP INDEX uq_settings_core_key');
        $this->pdo->exec('DROP INDEX idx_module_key');
        foreach ([1, 2] as $ignored) {
            $this->pdo->exec(
                "INSERT INTO settings (module_id, setting_key, setting_value, label, description)
                 VALUES (NULL, 'privacy_policy_draft', 'a', 'L', 'D')"
            );
        }

        $this->assertTrue($this->repository->replaceIfUnchanged(null, 'privacy_policy_draft', 'a', 'b'));

        $this->assertSame(
            [['1', 'b'], ['2', 'a']],
            array_map(
                static fn (array $row): array => [(string) $row[0], (string) $row[1]],
                $this->pdo->query('SELECT id, setting_value FROM settings ORDER BY id')->fetchAll(\PDO::FETCH_NUM)
            )
        );
        // The row every read answers from is the one that moved.
        $this->assertSame('b', $this->repository->findByModuleAndKey(null, 'privacy_policy_draft')['setting_value']);
        // And the next swap, from what was just written, still succeeds.
        $this->assertTrue($this->repository->replaceIfUnchanged(null, 'privacy_policy_draft', 'b', 'c'));
    }

    public function testACompareAndSwapOverAMissingCoreRowIsFalse(): void
    {
        $this->assertFalse($this->repository->replaceIfUnchanged(null, 'unknown', 'a', 'b'));
    }

    public function testACompareAndSwapOverAModuleRowStillMatchesByModuleAndKey(): void
    {
        $this->repository->insert('fees', 'k', 'a', 'text', 'L', 'D', null, null, true, 0);
        $this->repository->insert(null, 'k', 'a', 'text', 'L', 'D', null, null, true, 0);

        $this->assertTrue($this->repository->replaceIfUnchanged('fees', 'k', 'a', 'b'));

        $this->assertSame('b', $this->repository->findByModuleAndKey('fees', 'k')['setting_value']);
        $this->assertSame('a', $this->repository->findByModuleAndKey(null, 'k')['setting_value']);
    }

    private function rowsOf(string $key, bool $coreOnly = true): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM settings WHERE setting_key = ?' . ($coreOnly ? ' AND module_id IS NULL' : '')
        );
        $stmt->execute([$key]);

        return (int) $stmt->fetchColumn();
    }
}
