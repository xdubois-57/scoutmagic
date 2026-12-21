<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Controller;

use Core\Http\Request;
use Modules\Rental\Controller\RentalFlattenWorkerController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The PDF flattening worker's script and its own policy (issue #1955):
 * what GET /mes-locations/aplatissement-pdf.js answers, header by header.
 * Whether a browser obeys that policy — MuPDF.js loads, nothing else is
 * reachable — is tests/e2e/specs/rental-review-copy.spec.js's question.
 */
final class RentalFlattenWorkerControllerTest extends TestCase
{
    public function testTheScriptComesWithAPolicyNamingOnlyMuPdfsPaths(): void
    {
        $response = $this->get(['HTTP_HOST' => 'unite.example.org', 'HTTPS' => 'on']);
        $headers = $response->getSecurityHeaders() + $response->getHeaders();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/javascript; charset=utf-8', $headers['Content-Type']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame(
            "default-src 'none'; script-src https://unite.example.org/assets/vendor/mupdf/ 'wasm-unsafe-eval'; "
            . "connect-src https://unite.example.org/assets/vendor/mupdf/mupdf-wasm.wasm; "
            . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            $headers['Content-Security-Policy']
        );
        $this->assertStringNotContainsString("'unsafe-eval'", $headers['Content-Security-Policy']);
        $this->assertSame(file_get_contents(RentalFlattenWorkerController::SCRIPT), $response->getBody());
    }

    public function testTheScriptLoadsMuPdfFromTheDirectoryItsPolicyAllows(): void
    {
        $script = (string) file_get_contents(RentalFlattenWorkerController::SCRIPT);

        $this->assertStringContainsString(
            "export const MUPDF_URL = '" . RentalFlattenWorkerController::MUPDF_DIRECTORY . "mupdf.js';",
            $script
        );
        $this->assertStringContainsString('import(MUPDF_URL)', $script);
        // The page's message no longer names a library to load.
        $this->assertStringNotContainsString('mupdfUrl', $script);
    }

    public function testTheScriptIsNoLongerAStaticFile(): void
    {
        $this->assertFileDoesNotExist(dirname(__DIR__, 4) . '/public/assets/js/pdf-flatten-worker.js');
        $this->assertStringStartsWith(
            dirname(__DIR__, 4) . '/modules/rental/assets/js/',
            (string) realpath(RentalFlattenWorkerController::SCRIPT)
        );
    }

    public function testASiteReachedOverHttpIsNamedWithTheSchemeItWasReachedThrough(): void
    {
        $response = $this->get(['HTTP_HOST' => 'localhost:8080'], 'https://localhost:8080/');

        $this->assertStringContainsString(
            'script-src http://localhost:8080/assets/vendor/mupdf/ ',
            $response->getSecurityHeaders()['Content-Security-Policy']
        );
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function hostsNotTrusted(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'a directive smuggled in' => ["unite.example.org; script-src *"];
        yield 'a space' => ['unite.example.org *'];
        yield 'a path' => ['unite.example.org/evil'];
        yield 'another site\'s name' => ['attacker.example'];
        yield 'the configured host on another port' => ['unite.example.org:8443'];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function baseUrlsNotNamed(): iterable
    {
        yield 'empty' => [''];
        yield 'no host' => ['unite'];
        yield 'an IPv6 address' => ['https://[::1]:8443/'];
    }

    /**
     * The policy never names a host because the request said so: with no
     * usable `base_url`, even a request for the configured-looking name
     * gets `'self'`.
     */
    #[DataProvider('baseUrlsNotNamed')]
    public function testABaseUrlThisCannotNameFallsBackToTheSiteItself(string $baseUrl): void
    {
        $policy = $this->get(['HTTP_HOST' => 'unite.example.org', 'HTTPS' => 'on'], $baseUrl)
            ->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval'; connect-src 'self';", $policy);
    }

    public function testTheHostIsMatchedWithoutRegardToCaseAndNamedInLowerCase(): void
    {
        $policy = $this->get(['HTTP_HOST' => 'Unite.Example.ORG', 'HTTPS' => 'on'])
            ->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString('script-src https://unite.example.org/assets/vendor/mupdf/ ', $policy);
    }

    #[DataProvider('hostsNotTrusted')]
    public function testAHostThisCannotTrustFallsBackToTheSiteItself(mixed $host): void
    {
        $server = $host === null ? [] : ['HTTP_HOST' => $host];
        $policy = $this->get($server)->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertSame(
            "default-src 'none'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'; "
            . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            $policy
        );
    }

    /**
     * CSP's host-source grammar has no IPv6 literal: a policy naming
     * `https://[::1]:8443/…` is not a source a browser matches, and would
     * block MuPDF.js on a site reached by its address.
     */
    public function testABracketedAddressGetsTheSelfPolicyRatherThanAnUnmatchableSource(): void
    {
        $policy = $this->get(['HTTP_HOST' => '[::1]:8443', 'HTTPS' => 'on'], 'https://[::1]:8443/')
            ->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval'; connect-src 'self';", $policy);
        $this->assertStringNotContainsString('[', $policy);
    }

    public function testTheRouteIsAGetForAnIdentifiedAccount(): void
    {
        $module = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/modules/rental/module.json'), true);
        $routes = array_values(array_filter(
            $module['routes'],
            static fn (array $route): bool => $route['path'] === '/mes-locations/aplatissement-pdf.js'
        ));

        $this->assertCount(1, $routes);
        $this->assertSame('GET', $routes[0]['method']);
        $this->assertSame(RentalFlattenWorkerController::class, $routes[0]['controller']);
        $this->assertSame('script', $routes[0]['action']);
        $this->assertSame('identified', $routes[0]['role_min']);
    }

    /**
     * @param array<string, mixed> $server
     */
    private function get(array $server, string $baseUrl = 'https://unite.example.org'): \Core\Http\Response
    {
        $controller = new RentalFlattenWorkerController(new Environment(new ArrayLoader()), $baseUrl);

        return $controller->script(new Request('GET', '/mes-locations/aplatissement-pdf.js', [], [], [], $server), []);
    }
}
