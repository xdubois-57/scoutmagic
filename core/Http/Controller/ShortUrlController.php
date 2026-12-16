<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\Request;
use Core\Http\Response;
use Core\Url\ShortUrlFailureThrottle;
use Core\Url\ShortUrlService;
use Twig\Environment;

class ShortUrlController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private ShortUrlService $shortUrlService,
        private ?ShortUrlFailureThrottle $failureThrottle = null
    ) {
    }

    /**
     * GET /s/{code} — 302 redirect to the stored target URL, 404 if unknown.
     *
     * A source that has tried too many unknown codes in the hour is answered
     * 429 for every code, a valid one included (issue #1586): telling it
     * which codes exist is what the limit is there to stop.
     *
     * @param array<string, string> $params
     */
    public function resolve(Request $request, array $params): Response
    {
        $clientIp = (string) $request->getServer('REMOTE_ADDR', '');
        if ($this->failureThrottle !== null && $this->failureThrottle->isRefused($clientIp)) {
            return (new Response(ShortUrlFailureThrottle::REFUSAL_MESSAGE, 429))->setHeader('Retry-After', '3600');
        }

        $code = (string) ($params['code'] ?? '');
        $targetUrl = $code !== '' ? $this->shortUrlService->resolve($code) : null;

        if ($targetUrl === null) {
            $this->failureThrottle?->recordFailure($clientIp);

            return new Response('Not Found', 404);
        }

        return $this->redirect($targetUrl);
    }
}
