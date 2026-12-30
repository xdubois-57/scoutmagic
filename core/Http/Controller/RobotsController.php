<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\SettingService;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\Firewall\CheckPage;
use Core\Seo\SitemapService;
use Twig\Environment;

/**
 * GET /robots.txt — what search engines are asked to leave alone (#2108).
 *
 * **A request, never a protection.** Whoever ignores it meets the same
 * sign-in as before, and no page may count on being listed here.
 *
 * **Everybody can read it**, so it names a few whole prefixes anybody would
 * guess, and never an address only an account knows: no module, no page of
 * the administration. A private page needs no line: it sends a visitor to
 * the sign-in page, which is closed.
 *
 * **A public page that says `noindex` needs none either**, and must not get
 * one: an engine that may not read the page never sees the `noindex`.
 *
 * **It names the sitemap** (#2191, decision D7), at the address built
 * from `base_url` — never from the request — and only when there is one:
 * without `base_url` there is no sitemap to name.
 *
 * A `robots.txt` the unit puts in the document root is served by the web
 * server instead of this, and is never touched: the administrator's help
 * says which line to add to it.
 */
final class RobotsController extends AbstractController
{
    /** What is closed to search engines; everything else is open. */
    public const CLOSED = [
        '/login',
        '/admin',
        '/config',
        '/api/',
        CheckPage::PATH,
    ];

    public function __construct(Environment $twig, private readonly ?SettingService $settings = null)
    {
        parent::__construct($twig);
    }

    /** @param array<string, string> $params */
    public function index(Request $request, array $params): Response
    {
        $lines = ['User-agent: *'];
        foreach (self::CLOSED as $prefix) {
            $lines[] = 'Disallow: ' . $prefix;
        }
        $origin = SitemapService::origin((string) ($this->settings?->get('base_url') ?? ''));
        if ($origin !== null) {
            $lines[] = '';
            $lines[] = 'Sitemap: ' . $origin . '/sitemap.xml';
        }

        return (new Response(implode("\n", $lines) . "\n"))
            ->setHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->setHeader('Cache-Control', 'public, max-age=86400');
    }
}
