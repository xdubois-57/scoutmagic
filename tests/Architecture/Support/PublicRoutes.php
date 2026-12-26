<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

/**
 * Every route, whatever its method, that the application declares: core
 * ones parsed out of public/index.php, module ones out of each module.json.
 * RouteInventory answers for GET alone. Same defence: a call this does not
 * understand is an exception, never a route quietly missing.
 *
 * @phpstan-type Route array{method: string, path: string, example: string, role: string, isPage: bool}
 */
final class PublicRoutes
{
    /** @return list<Route> what a visitor who is not signed in may ask for */
    public static function all(): array
    {
        return array_values(array_filter(
            self::declared(),
            static fn(array $route): bool => $route['role'] === 'public'
        ));
    }

    /** @return list<Route> */
    public static function declared(): array
    {
        $root = dirname(__DIR__, 3);
        $index = (string) file_get_contents($root . '/public/index.php');
        $present = preg_match_all('/->addRoute\(/', $index);
        $parsed = preg_match_all(
            "/->addRoute\(\s*'([A-Z]+)'\s*,\s*'([^']+)'\s*,\s*[^,]+,\s*'[^']*'\s*,\s*'([a-z]+)'\s*(,\s*\[)?/",
            $index,
            $calls,
            PREG_SET_ORDER
        );
        if ($present !== $parsed || $present === 0) {
            throw new \RuntimeException("public/index.php has {$present} addRoute() calls, {$parsed} understood.");
        }

        $routes = [];
        foreach ($calls as $call) {
            $routes[] = self::route($call[1], $call[2], $call[3], isset($call[4]));
        }
        foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($manifest['routes'] ?? [] as $route) {
                $routes[] = self::route(
                    strtoupper((string) ($route['method'] ?? 'GET')),
                    (string) $route['path'],
                    (string) $route['role_min'],
                    !empty($route['breadcrumb'])
                );
            }
        }

        return $routes;
    }

    /** @return Route */
    private static function route(string $method, string $path, string $role, bool $isPage): array
    {
        return [
            'method' => $method,
            'path' => $path,
            'example' => (string) preg_replace('/\{[^}]+\}/', 'a1b2c3', $path),
            'role' => $role,
            'isPage' => $isPage,
        ];
    }
}
