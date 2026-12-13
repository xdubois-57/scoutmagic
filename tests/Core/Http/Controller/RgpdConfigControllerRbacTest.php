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
 * Configuration › RGPD › Politique (chantier RGPD, IT-07): every route of
 * the sub-page publishes, replaces or drafts the text the whole unit is
 * informed by — a superadmin's page, never a « chef d'unité »'s. The floor
 * is read out of public/index.php and fed to the real RbacGuard, as
 * PrivacyRetentionControllerRbacTest does for the purge.
 */
final class RgpdConfigControllerRbacTest extends TestCase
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
            'the page' => ['GET', '/config/rgpd', 'index'],
            'saving the text' => ['POST', '/config/rgpd/save', 'save'],
            'resetting to the notice' => ['POST', '/config/rgpd/reset', 'reset'],
            'confirming the review' => ['POST', '/config/rgpd/review', 'review'],
            'asking for a draft' => ['POST', '/config/rgpd/generate', 'generate'],
            'following the draft' => ['GET', '/config/rgpd/generate/status', 'generateStatus'],
            'publishing the draft' => ['POST', '/config/rgpd/draft/publish', 'publishDraft'],
            'discarding the draft' => ['POST', '/config/rgpd/draft/discard', 'discardDraft'],
            'the DPO' => ['POST', '/config/rgpd/dpo', 'saveDpo'],
        ];
    }

    /** No route of the controller escapes the list above. */
    public function testTheListAboveIsEveryRouteOfTheController(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        preg_match_all('/addRoute\s*\(\s*[\'"](GET|POST)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*,\s*RgpdConfigController::class/', $contents, $m, PREG_SET_ORDER);

        $registered = array_map(static fn (array $route): string => $route[1] . ' ' . $route[2], $m);
        $listed = array_map(static fn (array $route): string => $route[0] . ' ' . $route[1], array_values(self::routes()));
        sort($registered);
        sort($listed);

        $this->assertSame($listed, $registered);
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

        $this->assertNull((new RbacGuard())->enforce(Role::fromString(self::registeredRoute($method, $path)['role'])));
    }

    #[DataProvider('routes')]
    public function testAnAdminIsRefused(string $method, string $path, string $action): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');

        $response = (new RbacGuard())->enforce(Role::fromString(self::registeredRoute($method, $path)['role']));

        $this->assertNotNull($response, "A « chef d'unité » must not reach {$method} {$path}.");
        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * @return array{action: string, role: string}
     */
    private static function registeredRoute(string $method, string $path): array
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        $matched = preg_match(
            '/addRoute\s*\(\s*[\'"]' . $method . '[\'"]\s*,\s*[\'"]' . preg_quote($path, '/') . '[\'"]\s*,'
                . '\s*RgpdConfigController::class\s*,\s*[\'"]([a-zA-Z]+)[\'"]\s*,\s*[\'"]([a-z_]+)[\'"]/',
            $contents,
            $m
        );
        self::assertSame(1, $matched, "No addRoute registration found for {$method} {$path}");

        return ['action' => $m[1], 'role' => $m[2]];
    }
}
