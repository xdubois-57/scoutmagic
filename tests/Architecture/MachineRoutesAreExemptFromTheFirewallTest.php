<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Security\Firewall\FirewallExemptions;
use PHPUnit\Framework\TestCase;
use Tests\Architecture\Support\PublicRoutes;

/**
 * The firewall never looks at a route a program calls (#2108, D6): a check
 * page would be an error to it. Every public route is therefore read here
 * from its declaration, and is one of three things: a page (it declares a
 * breadcrumb), a program's (FirewallExemptions), or on the list below.
 *
 * A new public route turns this red until somebody says which it is.
 */
final class MachineRoutesAreExemptFromTheFirewallTest extends TestCase
{
    /** Called by a person's own browser, from a page of the site: the check applies. */
    private const FROM_A_BROWSER = [
        '/api/connexion-non-securisee',
        '/api/offline/manifest',
        '/api/version',
        '/auth/poll/{id}',
        '/auth/verify',
        '/cookies/accept-all',
        '/cookies/reject-all',
        '/cookies/save',
        '/document/telecharger/{token}',
        '/document/{token}',
        '/documents/{slug}',
        '/favicon.ico',
        '/files/{file}',
        '/files/{file}/thumbnail',
        '/files/{file}/{variant}',
        '/inscriptions',
        '/inscriptions/code',
        '/inscriptions/suivi/emails/confirm/{id}',
        '/locations/suivi/{id}/{token}/contrat-signe.pdf',
        '/locations/suivi/{id}/{token}/contrat.pdf',
        '/locations/{slug}/apercu',
        '/locations/{slug}/demande',
        '/locations/{slug}/galerie/media/{media_id}/{size}',
        '/login/magic-link',
        '/login/passkey/options',
        '/login/passkey/verify',
        '/login/password',
        '/login/password/code',
        '/manifest.webmanifest',
        '/members/emails/confirm/{id}',
        '/offline',
        '/password-reset/request',
        '/password-reset/{id}',
        '/password-reset/{id}/check',
        '/pwa/icon-{size}.png',
        '/r/{token}/comments',
        '/r/{token}/comments/{comment_id}/vote',
        '/r/{token}/comments/{comment_id}/vote/add',
        '/r/{token}/comments/{comment_id}/vote/remove',
        '/r/{token}/poll',
        '/r/{token}/qr',
        '/r/{token}/shorten',
        '/rgpd/{version}',
        '/s/{code}',
    ];

    public function testEveryPublicRouteIsClassified(): void
    {
        $unclassified = [];
        $used = [];
        foreach (PublicRoutes::all() as $route) {
            $isMachine = FirewallExemptions::isMachinePath($route['example']);
            if (in_array($route['path'], self::FROM_A_BROWSER, true)) {
                $used[] = $route['path'];
                $this->assertFalse($isMachine, $route['path'] . ' is on both lists');
            } elseif (!$isMachine && !$route['isPage']) {
                $unclassified[] = $route['method'] . ' ' . $route['path'];
            }
        }

        $this->assertSame([], $unclassified, 'Is it called by a program? Then FirewallExemptions::MACHINE_PATTERNS.');
        $this->assertSame([], array_values(array_diff(self::FROM_A_BROWSER, $used)), 'no longer declared');
    }

    public function testTheProgramsOfTheSpecificationAreExempt(): void
    {
        $exempt = [];
        foreach (PublicRoutes::all() as $route) {
            if (FirewallExemptions::isMachinePath($route['example'])) {
                $exempt[] = $route['path'];
            }
        }
        foreach ([
            '/api/webhook/github',
            '/api/support/tickets',
            '/api/support/mail-probes',
            '/api/statistics',
            '/.well-known/carddav',
            '/carddav/',
            '/carddav/staff/{member_id}.vcf',
            '/calendar/feed/{token}.ics',
            '/calendar/feed/unit/{token}.ics',
            '/calendar/feed/personal/{token}.ics',
            '/locations/suivi/{id}/{token}/calendrier.ics',
            '/mass-mail/unsubscribe/{id}',
            '/robots.txt',
            '/sitemap.xml',
        ] as $path) {
            $this->assertContains($path, $exempt);
        }
    }

    /** The scheduler is not a route at all: it runs from the command line and never meets the guard. */
    public function testTheSchedulerNeverMeetsTheFirewall(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringNotContainsString('Firewall', (string) file_get_contents($root . '/public/cron.php'));
        foreach (PublicRoutes::all() as $route) {
            $this->assertStringNotContainsString('scheduler', $route['path']);
        }
    }

    /**
     * Before the session of a visitor without a cookie and before the
     * router; after the settings that hold its mode. In a composition root
     * nothing else would notice the block had moved.
     */
    public function testTheGuardStandsWhereItCostsLeast(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $places = array_map(static fn(string $needle): int => (int) strpos($index, $needle), [
            '$settingService->register(',
            '$firewall->intercept(',
            'if ($sessionAwaitsFirewall)',
            '$router->addRoute(',
            '$frontController->handle(',
            '$firewall->recordOutcome(',
        ]);
        $this->assertNotContains(0, $places);
        $sorted = $places;
        sort($sorted);
        $this->assertSame($sorted, $places);
        // Its pages get an environment of their own: rendering freezes one.
        $this->assertMatchesRegularExpression(
            '/static function \(\) use \(\$config, \$settingService\)[^}]+TwigFactory::create\(/',
            $index
        );
    }
}
