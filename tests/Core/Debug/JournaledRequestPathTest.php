<?php

declare(strict_types=1);

namespace Tests\Core\Debug;

use Core\Debug\JournaledRequestPath;
use Core\Http\Request;
use Core\Http\ResolvedRoute;
use Core\Http\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 3) . '/scripts/authz-support.php';

/**
 * A request timeline names the page it measured by its route pattern, and
 * never by the path the visitor asked for: several paths of this
 * application are capabilities, and the journal is read by every admin and
 * shipped in the support package.
 */
class JournaledRequestPathTest extends TestCase
{
    public function testAResolvedRouteIsNamedByItsPatternNeverByTheRequestedPath(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/calendar/feed/personal/{token}.ics', 'C', 'feed', 'public');

        $route = $router->resolve(self::request('/calendar/feed/personal/s3cr3t-t0ken.ics'));

        $named = JournaledRequestPath::ofRoute($route, '/calendar/feed/personal/s3cr3t-t0ken.ics');
        $this->assertSame('/calendar/feed/personal/{token}.ics', $named);
        $this->assertStringNotContainsString('s3cr3t', $named);
    }

    public function testWithoutARouteOnlyTheFirstSegmentIsKept(): void
    {
        $this->assertSame('/document/…', JournaledRequestPath::ofRoute(null, '/document/s3cr3t-t0ken'));
        $this->assertSame(
            '/document/…',
            JournaledRequestPath::ofRoute(new ResolvedRoute('C', 'a', 'public', []), '/document/s3cr3t-t0ken'),
            'a route that carries no pattern is no better than none'
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function prefixes(): array
    {
        return [
            'the root' => ['/', '/'],
            'an empty path' => ['', '/'],
            'one segment' => ['/contact', '/contact'],
            'a trailing slash' => ['/contact/', '/contact/'],
            'a token' => ['/locations/suivi/12/abcdef0123456789', '/locations/…'],
            'already cut' => ['/calendar/…', '/calendar/…'],
            'doubled slashes' => ['//document//x', '/document/…'],
            'a lone token no route matched' => ['/Zx81secretTokenValue0000.ics', '/…'],
            'a token as the first segment' => ['/abc123def/x', '/…'],
            'a well-known file' => ['/.well-known', '/.well-known'],
        ];
    }

    #[DataProvider('prefixes')]
    public function testPrefixOf(string $path, string $expected): void
    {
        $this->assertSame($expected, JournaledRequestPath::prefixOf($path));
    }

    /**
     * prefixOf() keeps the first segment, so it is safe only while no
     * route takes a placeholder there; and it keeps it only when it reads
     * like a route's, so that rule must hold for every real route. Walks the REAL route table, core
     * and every module, the way Tests\Core\Http\RouterIdentifierParametersTest
     * does.
     */
    public function testNoRouteTakesAPlaceholderAsItsFirstSegment(): void
    {
        $routes = \authzRoutes();
        $this->assertGreaterThan(100, count($routes), 'the real route table, not an empty one');

        foreach ($routes as $route) {
            $first = explode('/', ltrim($route['path'], '/'))[0];
            if ($first !== '') {
                $this->assertMatchesRegularExpression(
                    JournaledRequestPath::FIRST_SEGMENT,
                    $first,
                    $route['path'] . ': prefixOf() would elide this first segment, and the early '
                        . 'debug_request_hit entry would no longer say which page was asked for.'
                );
            }
            $this->assertStringNotContainsString(
                '{',
                $first,
                $route['path'] . ' takes a placeholder as its first segment: '
                    . 'JournaledRequestPath::prefixOf() would journal it.'
            );
        }
    }

    private static function request(string $path): Request
    {
        return new Request('GET', $path, [], [], [], []);
    }
}
