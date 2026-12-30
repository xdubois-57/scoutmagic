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
use Core\Seo\SitemapService;
use Twig\Environment;

/**
 * GET /sitemap.xml — the pages this site offers to search engines (#2191).
 *
 * A plain 404 without `base_url`: there is no address to give them.
 *
 * Cached by shared caches for five minutes, never longer: the document is
 * computed from what is online NOW, and an article whose indexing deadline
 * passes must leave it without anybody touching anything. The ETag spares
 * the bytes of an unchanged answer, not the computation.
 */
final class SitemapController extends AbstractController
{
    public function __construct(
        Environment $twig,
        private readonly SettingService $settings,
        private readonly SitemapService $sitemap,
    ) {
        parent::__construct($twig);
    }

    /** @param array<string, string> $params */
    public function index(Request $request, array $params): Response
    {
        $xml = $this->sitemap->render((string) ($this->settings->get('base_url') ?? ''));
        if ($xml === null) {
            return (new Response('Not Found', 404))
                ->setHeader('Content-Type', 'text/plain; charset=UTF-8');
        }

        $etag = '"' . hash('sha256', $xml) . '"';
        $headers = [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
            'ETag' => $etag,
        ];
        // mod_deflate rewrites a compressed answer's ETag to `…-gzip"`, and
        // that is what comes back (Core\Http\FrontController::applyEtagIfEligible()).
        $ifNoneMatch = str_replace('-gzip"', '"', trim((string) $request->getServer('HTTP_IF_NONE_MATCH', '')));
        $response = $ifNoneMatch === $etag ? new Response('', 304) : new Response($xml);
        foreach ($headers as $name => $value) {
            $response->setHeader($name, $value);
        }

        return $response;
    }
}
