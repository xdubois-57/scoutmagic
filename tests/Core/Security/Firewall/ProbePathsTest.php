<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Security\Firewall\ProbePaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Architecture\Support\PublicRoutes;

final class ProbePathsTest extends TestCase
{
    public function testNoAddressOfTheSiteIsAProbe(): void
    {
        $routes = PublicRoutes::declared();
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertNull(ProbePaths::match($route['example']), $route['path']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function probes(): iterable
    {
        foreach ([
            '/wp-login.php', '/blog/wp-login.php', '/wp-admin', '/wp-admin/setup-config.php', '/wp-config.php.bak',
            '/v4/index.php/wp-includes/wlwmanifest.xml',
            '/xmlrpc.php', '//xmlrpc.php', '/.env', '/.env.production', '/api/.env', '/.git/config', '/.git/HEAD',
            '/%2egit/config', '/.aws/credentials', '/.svn/entries', '/phpmyadmin/', '/phpMyAdmin-5.1/index.php',
            '/adminer-4.8.1.php', '/cgi-bin/test', '/phpinfo.php', '/actuator/health', '/server-status',
            '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php', '/backup.sql', '/site.zip', '/db.tar', '/HNAP1/',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('probes')]
    public function testAProbeIsRecognised(string $path): void
    {
        $this->assertNotNull(ProbePaths::match($path));
    }

    /** @return iterable<string, array{string}> */
    public static function ordinary(): iterable
    {
        foreach ([
            '/', '/robots.txt', '/sitemap.xml', '/.well-known/security.txt', '/.well-known/carddav',
            '/apple-touch-icon.png', '/index.php', '/contact.php', '/files/archive.zip',
            '/documents/reglement-interieur', '/news/environnement', '/locations/git-de-la-foret',
            '/wp-content/uploads/2014/05/camp.jpg', '/s/env',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('ordinary')]
    public function testAnAddressAPersonMayFollowIsNot(string $path): void
    {
        $this->assertNull(ProbePaths::match($path));
    }
}
