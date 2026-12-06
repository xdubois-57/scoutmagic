<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Security\AuthSession;
use Core\Security\RbacGuard;
use Core\Security\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Configuration > RGPD > « Effacement des anciens membres » (RGPD
 * chantier, IT-04): the preview counts what the site holds on every former
 * member, and the confirmation lets the purge erase them. A superadmin's
 * pages, never a « chef d'unité »'s. The floor is read out of
 * public/index.php and fed to the real RbacGuard, as
 * Tests\Core\Http\Controller\EmailTemplateControllerTest does.
 */
final class PrivacyRetentionControllerRbacTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** @return array<string, array{string, string, string}> method, path, action */
    public static function routes(): array
    {
        return [
            'the preview' => ['GET', '/config/rgpd/purge', 'index'],
            'the confirmation' => ['POST', '/config/rgpd/purge/confirm', 'confirm'],
        ];
    }

    #[DataProvider('routes')]
    public function testEveryRouteIsRegisteredAtSuperadminOnItsAction(string $method, string $path, string $action): void
    {
        $this->assertSame(['action' => $action, 'role' => 'superadmin'], self::registeredRoute($method, $path));
    }

    #[DataProvider('routes')]
    public function testASuperadminIsAllowedThrough(string $method, string $path, string $action): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $this->assertNull((new RbacGuard())->enforce(Role::fromString(self::registeredRoleMin($method, $path))));
    }

    #[DataProvider('routes')]
    public function testAnAdminIsRefused(string $method, string $path, string $action): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');

        $response = (new RbacGuard())->enforce(Role::fromString(self::registeredRoleMin($method, $path)));

        $this->assertNotNull($response, "A « chef d'unité » must not reach {$method} {$path}.");
        $this->assertSame(403, $response->getStatusCode());
    }

    /** The role public/index.php registers $method $path at, for the routed tests too. */
    public static function registeredRoleMin(string $method, string $path): string
    {
        return self::registeredRoute($method, $path)['role'];
    }

    /**
     * The action and the role public/index.php registers $method $path at.
     *
     * @return array{action: string, role: string}
     */
    public static function registeredRoute(string $method, string $path): array
    {
        $contents = file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        self::assertNotFalse($contents);
        $matched = preg_match(
            '/addRoute\s*\(\s*[\'"]' . $method . '[\'"]\s*,\s*[\'"]' . preg_quote($path, '/') . '[\'"]\s*,'
                . '\s*\\\\Core\\\\Http\\\\Controller\\\\PrivacyRetentionController::class\s*,\s*[\'"]([a-zA-Z]+)[\'"]\s*,'
                . '\s*[\'"]([a-z_]+)[\'"]/',
            $contents,
            $m
        );
        self::assertSame(1, $matched, "No addRoute registration found for {$method} {$path}");

        return ['action' => $m[1], 'role' => $m[2]];
    }
}
