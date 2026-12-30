<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\SessionlessRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1537: the machine endpoints called without a session cookie get
 * no session, so they leave no empty file behind. Everything else, and any
 * request that carries a session cookie, keeps it.
 */
class SessionlessRequestTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function machineEndpoints(): iterable
    {
        yield 'GitHub webhook' => ['/api/webhook/github'];
        yield 'statistics intake' => ['/api/statistics'];
        yield 'ticket intake' => ['/api/support/tickets'];
        yield 'ticket archive' => ['/api/support/tickets/SUP-123/archive'];
        yield 'ticket triage extract' => ['/api/support/tickets/SUP-123/triage-extract'];
        yield 'mail probes' => ['/api/support/mail-probes'];
        yield 'CardDAV discovery' => ['/.well-known/carddav'];
        yield 'CardDAV root' => ['/carddav/'];
        yield 'CardDAV card' => ['/carddav/staff/12.vcf'];
        yield 'calendar feed' => ['/calendar/feed/abc123.ics'];
        yield 'unit feed' => ['/calendar/feed/unit/abc123.ics'];
        yield 'personal feed' => ['/calendar/feed/personal/abc123.ics'];
        yield 'renter feed' => ['/locations/suivi/42/abcdef/calendrier.ics'];
        yield 'robots.txt' => ['/robots.txt'];
        yield 'sitemap.xml' => ['/sitemap.xml'];
    }

    #[DataProvider('machineEndpoints')]
    public function testAMachineEndpointWithoutACookieGetsNoSession(string $path): void
    {
        $this->assertTrue(SessionlessRequest::applies($path, []));
    }

    #[DataProvider('machineEndpoints')]
    public function testASignedInBrowserKeepsItsSessionEverywhere(string $path): void
    {
        $this->assertFalse(SessionlessRequest::applies($path, [SessionlessRequest::COOKIE_NAME => 'abc']));
    }

    /** @return iterable<string, array{string}> */
    public static function pagesThatKeepTheirSession(): iterable
    {
        yield 'home' => ['/'];
        yield 'login' => ['/login'];
        yield 'renter tracking page' => ['/locations/suivi/42/abcdef'];
        yield 'calendar page' => ['/calendar'];
        yield 'token regeneration' => ['/calendar/feed/personal/regenerate'];
        yield 'push subscription' => ['/api/push-subscription'];
        yield 'support package status' => ['/api/support/package-status/3'];
        yield 'a webhook look-alike' => ['/api/webhook/github/extra'];
    }

    #[DataProvider('pagesThatKeepTheirSession')]
    public function testEveryOtherPathKeepsItsSession(string $path): void
    {
        $this->assertFalse(SessionlessRequest::applies($path, []));
    }
}
