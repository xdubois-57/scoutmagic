<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Http\BoundedHttpClient;

/** The services a superadmin can choose from, the one proposed first in front. */
final class ReputationServices
{
    /** @var non-empty-list<ReputationService> */
    private array $services;

    public function __construct(
        BoundedHttpClient $http,
        private OpinionSettings $settings,
        private CredentialRepository $credentials
    ) {
        $this->services = [new ReportedIpService($http), new AbuseIpDbService($http)];
    }

    /** @return non-empty-list<ReputationService> */
    public function all(): array
    {
        return $this->services;
    }

    public function byId(string $id): ?ReputationService
    {
        foreach ($this->services as $service) {
            if ($service->id() === $id) {
                return $service;
            }
        }

        return null;
    }

    /** Its name on the page, for a source it once confirmed: neither a key nor a setting is read. */
    public static function labelOf(string $id): string
    {
        return match ($id) {
            ReportedIpService::ID => ReportedIpService::LABEL,
            AbuseIpDbService::ID => AbuseIpDbService::LABEL,
            // A service this version no longer has.
            default => 'Service de réputation',
        };
    }

    /** The one that would be asked: chosen, and with a key. */
    public function chosen(): ?ReputationService
    {
        $service = $this->byId($this->settings->service());

        return $service !== null && $this->credentials->has($service->id()) ? $service : null;
    }
}
