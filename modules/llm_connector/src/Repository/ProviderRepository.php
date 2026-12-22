<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Repository;

use Core\Security\EncryptionService;

class ProviderRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * @return array<
     *     int,
     *     array{
     *         id: int,
     *         name: string,
     *         driver: string,
     *         api_endpoint: string,
     *         is_active: bool,
     *         created_at: string,
     *         updated_at: string
     *     }
     * >
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT id, name, driver, api_endpoint, is_active, created_at, updated_at FROM '
            . 'llm_providers ORDER BY name');
        if ($stmt === false) {
            return [];
        }

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'driver' => (string) $row['driver'],
                'api_endpoint' => (string) $row['api_endpoint'],
                'is_active' => (bool) $row['is_active'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }
        return $rows;
    }

    /**
     * Find a provider by ID, including decrypted API key.
     *
     * @return array{
     *     id: int,
     *     name: string,
     *     driver: string,
     *     api_endpoint: string,
     *     api_key: string,
     *     configuration_token: string,
     *     is_active: bool,
     *     created_at: string,
     *     updated_at: string
     * }|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM llm_providers WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'driver' => (string) $row['driver'],
            'api_endpoint' => (string) $row['api_endpoint'],
            'api_key' => $this->encryption->decrypt($row['api_key'], 'llm_providers.api_key'),
            'configuration_token' => ProviderModelRepository::configurationToken($row),
            'is_active' => (bool) $row['is_active'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Find the first active provider (with decrypted API key).
     *
     * @return array{id: int, name: string, driver: string, api_endpoint: string, api_key: string}|null
     */
    public function findFirstActive(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM llm_providers WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'driver' => (string) $row['driver'],
            'api_endpoint' => (string) $row['api_endpoint'],
            'api_key' => $this->encryption->decrypt($row['api_key'], 'llm_providers.api_key'),
        ];
    }

    /**
     * @return array<
     *     int,
     *     array{
     *         id: int, name: string, driver: string, api_endpoint: string, api_key: string,
     *         is_active: bool, configuration_token: string
     *     }
     * >
     */
    public function findAllActive(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM llm_providers WHERE is_active = 1 ORDER BY id ASC');
        $stmt->execute();
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'driver' => (string) $row['driver'],
                'api_endpoint' => (string) $row['api_endpoint'],
                'api_key' => $this->encryption->decrypt($row['api_key'], 'llm_providers.api_key'),
                'configuration_token' => ProviderModelRepository::configurationToken($row),
                'is_active' => true,
            ];
        }
        return $rows;
    }

    public function create(
        string $name,
        string $driver,
        string $apiEndpoint,
        string $apiKey,
        bool $isActive = true
    ): int
    {
        $now = date('Y-m-d H:i:s');
        $encryptedKey = $this->encryption->encrypt($apiKey, 'llm_providers.api_key');

        $stmt = $this->pdo->prepare(
            'INSERT INTO llm_providers (name, driver, api_endpoint, api_key, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$name, $driver, $apiEndpoint, $encryptedKey, $isActive ? 1 : 0, $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(
        int $id,
        string $name,
        string $driver,
        string $apiEndpoint,
        ?string $apiKey,
        bool $isActive,
        ?string $keptForDriver = null,
        ?string $keptForEndpoint = null
    ): bool
    {
        $now = date('Y-m-d H:i:s');

        if ($apiKey !== null) {
            $encryptedKey = $this->encryption->encrypt($apiKey, 'llm_providers.api_key');
            $stmt = $this->pdo->prepare(
                'UPDATE llm_providers SET name = ?, driver = ?, api_endpoint = ?, api_key = ?, is_active = ?, '
                    . 'updated_at = ? WHERE id = ?'
            );
            $stmt->execute([$name, $driver, $apiEndpoint, $encryptedKey, $isActive ? 1 : 0, $now, $id]);

            return true;
        }
        if ($keptForDriver === null || $keptForEndpoint === null) {
            $stmt = $this->pdo->prepare(
                'UPDATE llm_providers SET name = ?, driver = ?, api_endpoint = ?, is_active = ?, updated_at = ? WHERE '
                    . 'id = ?'
            );
            $stmt->execute([$name, $driver, $apiEndpoint, $isActive ? 1 : 0, $now, $id]);

            return true;
        }

        // The stored key stays: only while the row still names the
        // destination it was checked against (#1935), so two saves at once
        // cannot leave one's address beside the other's key.
        $stmt = $this->pdo->prepare(
            'UPDATE llm_providers SET name = ?, driver = ?, api_endpoint = ?, is_active = ?, updated_at = ? '
                . 'WHERE id = ? AND driver = ? AND api_endpoint = ?'
        );
        $stmt->execute([$name, $driver, $apiEndpoint, $isActive ? 1 : 0, $now, $id, $keptForDriver, $keptForEndpoint]);

        return $stmt->rowCount() === 1;
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM llm_providers WHERE id = ?');
        $stmt->execute([$id]);
    }

    public function deactivateAll(): void
    {
        $this->pdo->exec('UPDATE llm_providers SET is_active = 0');
    }

    /**
     * Run $work inside a transaction. Used for the deactivate-then-activate
     * pair that maintains "exactly one active provider": those two writes
     * must not be separable, or a failure between them leaves the site with
     * no active provider at all.
     *
     * Tolerates an outer transaction already being open (the caller then owns
     * the commit) rather than failing on a nested begin.
     *
     * @param callable(): void $work
     */
    public function transactional(callable $work): void
    {
        if ($this->pdo->inTransaction()) {
            $work();
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $work();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The single provider row for a driver, if any.
     *
     * The configuration page is one-provider-per-driver by construction, but
     * nothing in the schema enforced it: a second row for the same driver
     * became invisible in the UI (the page keys providers by driver, so the
     * later row overwrote the earlier one) while findFirstActive() orders by
     * id ASC and could still pick it. Callers use this to reuse the existing
     * row for a driver instead of silently creating a rival one.
     *
     * @return array{id: int, name: string, driver: string, api_endpoint: string, is_active: bool}|null
     */
    public function findByDriver(string $driver): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, driver, api_endpoint, is_active FROM llm_providers WHERE driver = ? ORDER BY id ASC '
                . 'LIMIT 1'
        );
        $stmt->execute([$driver]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'driver' => (string) $row['driver'],
            'api_endpoint' => (string) $row['api_endpoint'],
            'is_active' => (bool) $row['is_active'],
        ];
    }
}
