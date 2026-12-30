<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Http\Controller\RobotsController;
use Core\Http\Request;
use Core\Seo\PrivateLinks;
use PHPUnit\Framework\TestCase;
use Tests\Architecture\Support\PublicRoutes;
use Tests\TestTwig;

/**
 * Every public route an engine could reach through a leaked address is
 * classified (#2191, decision D9): a private link — answered `noindex` by
 * Core\Http\FrontController — or one of the addresses below, each with
 * why it is not one. A new public GET route with a parameter turns this
 * red until somebody says which it is.
 */
final class PrivateLinksCarryNoindexTest extends TestCase
{
    /** Public GET routes with a parameter that are NOT a private link. */
    private const NOT_PRIVATE = [
        // Content the public site links to; its own indexing rule applies.
        '/aide/{topic}' => 'a help topic',
        '/news/{id}' => 'an article: Article::isEffectivelyIndexed() decides',
        '/news/{id}/form/confirmation' => 'the page after a form, already noindex in its template',
        '/locations/{slug}' => 'a rental asset of the public site',
        '/locations/{slug}/apercu' => 'its preview image',
        '/locations/{slug}/conditions' => 'its conditions',
        '/locations/{slug}/conditions/{version}' => 'its conditions, as they were',
        '/locations/{slug}/demande' => 'its request form',
        '/locations/{slug}/demande/envoyee' => 'the page after the request',
        '/locations/{slug}/galerie' => 'its gallery',
        '/locations/{slug}/galerie/media/{media_id}/{size}' => 'an image of the gallery',
        '/rgpd/{version}' => 'a version of the privacy notice',
        '/pwa/icon-{size}.png' => 'the application icon',
        // Their own indexing rule is already applied by the controller.
        '/documents/{slug}' => 'DocumentsPublicController: noindex unless the document is public',
        '/files/{file}' => 'FileController: noindex by owner type (#516)',
        '/files/{file}/thumbnail' => 'FileController',
        '/files/{file}/{variant}' => 'FileController',
        // Answered only with an account's own credentials.
        '/carddav/staff/{member_id}.vcf' => 'CardDAV, behind HTTP authentication',
    ];

    public function testEveryPublicRouteWithAParameterIsClassified(): void
    {
        $unclassified = [];
        $used = [];
        foreach (PublicRoutes::all() as $route) {
            if ($route['method'] !== 'GET' || !str_contains($route['path'], '{')) {
                continue;
            }
            $isPrivate = PrivateLinks::isPrivateLink($route['path']);
            if (array_key_exists($route['path'], self::NOT_PRIVATE)) {
                $used[] = $route['path'];
                $this->assertFalse($isPrivate, $route['path'] . ' is on both sides');
            } elseif (!$isPrivate) {
                $unclassified[] = $route['path'];
            }
        }

        $this->assertSame(
            [],
            array_values(array_unique($unclassified)),
            'A link handed to one person? Then Core\Seo\PrivateLinks::ROUTES; otherwise NOT_PRIVATE, with why.'
        );
        $this->assertSame([], array_values(array_diff(array_keys(self::NOT_PRIVATE), $used)), 'no longer declared');
    }

    /** The lot 0 inventory of #2191, every one of them answered noindex. */
    public function testTheKnownPrivateLinksAreCovered(): void
    {
        $declared = array_column(PublicRoutes::all(), 'path');
        foreach ([
            '/inscriptions/suivi/{id}/{token}',
            '/inscriptions/suivi/emails/confirm/{id}',
            '/r/{token}',
            '/r/{token}/qr',
            '/locations/suivi/{id}/{token}',
            '/locations/suivi/{id}/{token}/messages',
            '/locations/suivi/{id}/{token}/informations',
            '/locations/suivi/{id}/{token}/coordonnees',
            '/locations/suivi/{id}/{token}/calendrier.ics',
            '/calendar/feed/{token}.ics',
            '/calendar/feed/unit/{token}.ics',
            '/calendar/feed/personal/{token}.ics',
            '/mass-mail/unsubscribe/{id}',
            '/news/qr/{reference}/{token}',
            '/news/{id}/form/responses/{response_id}/edit',
            '/finance/qr/{id}/{token}',
            '/finance/paiement/{id}/{token}',
            '/auth/verify',
            '/password-reset/{id}',
            '/members/emails/confirm/{id}',
            '/s/{code}',
        ] as $path) {
            $this->assertContains($path, $declared, $path . ' is no longer declared');
            $this->assertTrue(PrivateLinks::isPrivateLink($path), $path);
        }
        foreach (PrivateLinks::ROUTES as $path) {
            $this->assertContains($path, $declared, 'PrivateLinks::ROUTES names a route nobody declares: ' . $path);
        }
    }

    /**
     * An engine that may not fetch a page never reads its noindex, and
     * keeps the address it found elsewhere: robots.txt must leave every
     * private link open.
     */
    public function testRobotsTxtLetsAnEngineReadTheirNoindex(): void
    {
        $body = (new RobotsController(TestTwig::create()))
            ->index(new Request('GET', '/robots.txt', [], [], [], []), [])
            ->getBody();
        preg_match_all('/^Disallow: (\S+)$/m', $body, $closed);

        foreach (PublicRoutes::all() as $route) {
            if (!PrivateLinks::isPrivateLink($route['path'])) {
                continue;
            }
            foreach ($closed[1] as $prefix) {
                $this->assertStringStartsNotWith($prefix, $route['example'], $route['path']);
            }
        }
    }
}
