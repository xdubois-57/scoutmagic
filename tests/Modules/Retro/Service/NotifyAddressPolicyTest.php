<?php

declare(strict_types=1);

namespace Tests\Modules\Retro\Service;

use Core\ScoutYear\AuthorizationYears;
use Core\ScoutYear\AuthorizationYearService;
use Core\Security\RoleResolver;
use Modules\Retro\Service\NotifyAddressPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotifyAddressPolicyTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testOnlyOnesOwnAddressOrTheStaffs(string $address, string $role, bool $accepted): void
    {
        $years = $this->createStub(AuthorizationYearService::class);
        $years->method('resolve')->willReturn(new AuthorizationYears(1, [1]));
        $roles = $this->createStub(RoleResolver::class);
        $roles->method('resolveAcrossYears')->willReturn($role);

        self::assertSame($accepted, (new NotifyAddressPolicy($roles, $years))->accepts($address, 'moi@example.org'));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function addresses(): iterable
    {
        yield 'one\'s own' => [' Moi@example.org', 'identified', true];
        yield 'a stranger or a parent' => ['autre@example.org', 'identified', false];
        yield 'an intendant' => ['autre@example.org', 'intendant', true];
        yield 'a chief' => ['autre@example.org', 'chief', true];
    }
}
