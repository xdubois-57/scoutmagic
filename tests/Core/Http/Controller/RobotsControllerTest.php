<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\RobotsController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\Firewall\CheckPage;
use PHPUnit\Framework\TestCase;
use Tests\Architecture\Support\PublicRoutes;
use Tests\TestTwig;

final class RobotsControllerTest extends TestCase
{
    private function answer(): Response
    {
        return (new RobotsController(TestTwig::create()))->index(new Request('GET', '/robots.txt', [], [], [], []), []);
    }

    /** @return list<string> the closed prefixes, as an engine reads them */
    private function closed(): array
    {
        preg_match_all('/^Disallow: (\S+)$/m', $this->answer()->getBody(), $matches);

        return $matches[1];
    }

    private function isClosed(string $path): bool
    {
        foreach ($this->closed() as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function testItIsAPlainTextFileForEveryEngine(): void
    {
        $response = $this->answer();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/plain; charset=UTF-8', $response->getHeaders()['Content-Type']);
        $this->assertStringStartsWith("User-agent: *\nDisallow: ", $response->getBody());
        $this->assertStringEndsWith("\n", $response->getBody());
    }

    public function testThePublicPagesAreOpenAndTheSignInPageIsNot(): void
    {
        $closedPages = [];
        foreach (PublicRoutes::all() as $route) {
            if ($route['isPage'] && $this->isClosed($route['example'])) {
                $closedPages[] = $route['path'];
            }
        }

        $this->assertSame(['/login'], array_values(array_unique($closedPages)));
        $this->assertFalse($this->isClosed('/'));
        $this->assertFalse($this->isClosed('/assets/css/app.css'), 'an engine needs it to render a page');
    }

    public function testTheAdministrationAndTheTechnicalAddressesAreClosed(): void
    {
        foreach (['/admin/members', '/config/maintenance/pare-feu', '/api/version', CheckPage::PATH] as $path) {
            $this->assertTrue($this->isClosed($path), $path);
        }
    }

    /** #2191, decision D7: the sitemap is named, at the address `base_url` gives. */
    public function testItNamesTheSitemapAtTheSitesOwnAddress(): void
    {
        $settings = new class extends \Core\Config\SettingService {
            public function __construct()
            {
            }

            public function get(string $key, ?string $moduleId = null, mixed $default = null): mixed
            {
                return $key === 'base_url' ? 'https://unite.example.be/' : $default;
            }
        };
        $body = (new RobotsController(TestTwig::create(), $settings))
            ->index(new Request('GET', '/robots.txt', [], [], [], ['HTTP_HOST' => 'attacker.example']), [])
            ->getBody();

        $this->assertStringEndsWith("\n\nSitemap: https://unite.example.be/sitemap.xml\n", $body);
        $this->assertStringContainsString("Disallow: /api/\n", $body, 'the exclusions stay');
    }

    /** Without `base_url` there is no sitemap, so no line naming one. */
    public function testWithoutBaseUrlItNamesNoSitemap(): void
    {
        $this->assertStringNotContainsString('Sitemap:', $this->answer()->getBody());
    }

    /**
     * Anybody can read the file: a new line is a decision, never a way to
     * hide a page. No module is named, and nothing below a prefix.
     */
    public function testItNamesNothingOnlyAnAccountKnows(): void
    {
        $this->assertSame(['/login', '/admin', '/config', '/api/', '/verification-rapide'], $this->closed());
    }
}
