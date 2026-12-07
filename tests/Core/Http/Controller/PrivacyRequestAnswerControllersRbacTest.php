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
 * The copy of a person's data and the erasure a request asks for
 * (chantier RGPD, IT-11): every route — the review, the preparation, the
 * status the page polls, the download, the deletion, the erasure's preview
 * and its execution — is a superadmin's, never a « chef d'unité »'s. The
 * floor is read out of public/index.php and fed to the real RbacGuard, as
 * PrivacyRequestControllerRbacTest does for the requests themselves.
 */
final class PrivacyRequestAnswerControllersRbacTest extends TestCase
{
    private const CONTROLLERS = ['PrivacyRequestCopyController', 'PrivacyRequestErasureController'];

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

    /** @return array<string, array{string, string, string, string}> controller, method, path, action */
    public static function routes(): array
    {
        return [
            'the review' => ['PrivacyRequestCopyController', 'GET', '/config/rgpd/demandes/{id}/copie', 'show'],
            'the preparation' => ['PrivacyRequestCopyController', 'POST', '/config/rgpd/demandes/{id}/copie', 'prepare'],
            'the status' => ['PrivacyRequestCopyController', 'GET', '/config/rgpd/demandes/{id}/copie/etat', 'status'],
            'the download' => ['PrivacyRequestCopyController', 'POST', '/config/rgpd/demandes/{id}/copie/telecharger', 'download'],
            'the deletion' => ['PrivacyRequestCopyController', 'POST', '/config/rgpd/demandes/{id}/copie/supprimer', 'discard'],
            'the erasure preview' => ['PrivacyRequestErasureController', 'GET', '/config/rgpd/demandes/{id}/effacement', 'show'],
            'the erasure' => ['PrivacyRequestErasureController', 'POST', '/config/rgpd/demandes/{id}/effacement', 'execute'],
        ];
    }

    /** No route of either controller escapes the list above. */
    public function testTheListAboveIsEveryRouteOfTheControllers(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        preg_match_all(
            '/addRoute\s*\(\s*[\'"](GET|POST)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*,\s*(?:\\\\Core\\\\Http\\\\Controller\\\\)?('
                . implode('|', self::CONTROLLERS) . ')::class/',
            $contents,
            $m,
            PREG_SET_ORDER
        );

        $registered = array_map(static fn (array $route): string => $route[3] . ' ' . $route[1] . ' ' . $route[2], $m);
        $listed = array_map(
            static fn (array $route): string => $route[0] . ' ' . $route[1] . ' ' . $route[2],
            array_values(self::routes())
        );
        sort($registered);
        sort($listed);

        $this->assertSame($listed, $registered);
    }

    #[DataProvider('routes')]
    public function testEveryRouteIsRegisteredAtSuperadminOnItsAction(string $controller, string $method, string $path, string $action): void
    {
        $this->assertSame(['action' => $action, 'role' => 'superadmin'], self::registeredRoute($controller, $method, $path));
    }

    #[DataProvider('routes')]
    public function testASuperadminIsAllowedThrough(string $controller, string $method, string $path, string $action): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $this->assertNull((new RbacGuard())->enforce(Role::fromString(self::registeredRoute($controller, $method, $path)['role'])));
    }

    #[DataProvider('routes')]
    public function testAnAdminIsRefused(string $controller, string $method, string $path, string $action): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');

        $response = (new RbacGuard())->enforce(Role::fromString(self::registeredRoute($controller, $method, $path)['role']));

        $this->assertNotNull($response, "A « chef d'unité » must not reach {$method} {$path}.");
        $this->assertSame(403, $response->getStatusCode());
    }

    /** @return array{action: string, role: string} */
    private static function registeredRoute(string $controller, string $method, string $path): array
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        $matched = preg_match(
            '/addRoute\s*\(\s*[\'"]' . $method . '[\'"]\s*,\s*[\'"]' . preg_quote($path, '/') . '[\'"]\s*,'
                . '\s*(?:\\\\Core\\\\Http\\\\Controller\\\\)?' . $controller . '::class\s*,\s*[\'"]([a-zA-Z]+)[\'"]\s*,'
                . '\s*[\'"]([a-z_]+)[\'"]/',
            $contents,
            $m
        );
        self::assertSame(1, $matched, "No addRoute registration found for {$method} {$path}");

        return ['action' => $m[1], 'role' => $m[2]];
    }
}
