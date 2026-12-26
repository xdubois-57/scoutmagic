<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Database\ConstraintViolation;
use Core\Security\EncryptionService;

/**
 * `firewall_credentials`: the CrowdSec access and the key of each reputation
 * service, encrypted, one row each. Read only to be used; no page shows one.
 */
class CredentialRepository
{
    private const CONTEXT = 'firewall_credentials.secret';

    public function __construct(private \PDO $pdo, private EncryptionService $encryption)
    {
    }

    public function has(string $service): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM firewall_credentials WHERE service = ?');
        $stmt->execute([$service]);

        return $stmt->fetchColumn() !== false;
    }

    public function read(string $service): ?string
    {
        return $this->select($service, '');
    }

    /**
     * Inside a transaction: whoever saves or removes this credential waits
     * for its end, and a change under way is waited for. SQLite has no such
     * clause and serialises its writers.
     */
    public function readLocked(string $service): ?string
    {
        return $this->select(
            $service,
            $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'
        );
    }

    private function select(string $service, string $lock): ?string
    {
        $stmt = $this->pdo->prepare('SELECT secret_encrypted FROM firewall_credentials WHERE service = ?' . $lock);
        $stmt->execute([$service]);
        $stored = $stmt->fetchColumn();

        return $stored === false ? null : $this->encryption->decrypt((string) $stored, self::CONTEXT);
    }

    public function save(string $service, #[\SensitiveParameter] string $secret): void
    {
        $encrypted = $this->encryption->encrypt($secret, self::CONTEXT);
        try {
            $this->pdo->prepare('INSERT INTO firewall_credentials (service, secret_encrypted) VALUES (?, ?)')
                ->execute([$service, $encrypted]);
        } catch (\PDOException $e) {
            if (!ConstraintViolation::isDuplicateKey($e)) {
                throw $e;
            }
            $this->pdo->prepare('UPDATE firewall_credentials SET secret_encrypted = ? WHERE service = ?')
                ->execute([$encrypted, $service]);
        }
    }

    public function delete(string $service): void
    {
        $this->pdo->prepare('DELETE FROM firewall_credentials WHERE service = ?')->execute([$service]);
    }
}
