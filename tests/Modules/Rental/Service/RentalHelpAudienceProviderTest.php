<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalHelpAudienceProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `rental.asset_manager` tip audience (#1813): the same question as
 * the « Gérer mes locations » menu entry, asked for an account id.
 */
class RentalHelpAudienceProviderTest extends TestCase
{
    private const YEAR = 7;

    /**
     * @param array<int, string> $emails accountId => address
     * @param string[] $managers addresses that manage at least one asset
     */
    private function provider(array $emails, array $managers): RentalHelpAudienceProvider
    {
        $accounts = $this->createStub(UserAccountRepository::class);
        $accounts->method('findById')->willReturnCallback(
            static fn (int $id): ?UserAccount => isset($emails[$id])
                ? new UserAccount($id, $emails[$id], null, null, null, false, null)
                : null
        );

        $authorization = $this->createStub(RentalAuthorizationService::class);
        $authorization->method('managesAnyAsset')->willReturnCallback(
            static fn (?string $email, int $year): bool => $year === self::YEAR && in_array($email, $managers, true)
        );

        return new RentalHelpAudienceProvider($authorization, $accounts, self::YEAR);
    }

    public function testAnAccountThatManagesAnAssetBelongs(): void
    {
        $provider = $this->provider([3 => 'gestion@test.be'], ['gestion@test.be']);

        $this->assertTrue($provider->includes(RentalHelpAudienceProvider::ASSET_MANAGER, 3));
    }

    public function testAnAccountThatManagesNothingDoesNot(): void
    {
        $provider = $this->provider([4 => 'parent@test.be'], ['gestion@test.be']);

        $this->assertFalse($provider->includes(RentalHelpAudienceProvider::ASSET_MANAGER, 4));
    }

    public function testAnUnknownAccountDoesNot(): void
    {
        $this->assertFalse($this->provider([], [])->includes(RentalHelpAudienceProvider::ASSET_MANAGER, 99));
    }

    public function testANameTheModuleDoesNotDeclareIsANoNeverAGuess(): void
    {
        $provider = $this->provider([3 => 'gestion@test.be'], ['gestion@test.be']);

        $this->assertFalse($provider->includes('manager', 3));
    }

    public function testTheManifestDeclaresExactlyTheAudienceThisProviderAnswers(): void
    {
        $manifest = \Core\Module\ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/rental/module.json');

        $this->assertSame([RentalHelpAudienceProvider::ASSET_MANAGER], $manifest->helpAudiences);
    }
}
