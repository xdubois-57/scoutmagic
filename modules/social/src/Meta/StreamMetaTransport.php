<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Social\Meta;

use Core\Http\BoundedHttpClient;

/**
 * Over Core\Http\BoundedHttpClient, whose 20 seconds bound the whole call
 * rather than each read (#1576).
 *
 * The body of a 4xx is kept: Meta explains its refusals
 * there, and {@see MetaClient} reads the explanation. The URL, which can
 * carry a token in its query, is never part of anything this class
 * returns or raises — a failure is reported as « no answer », full stop.
 */
final class StreamMetaTransport implements MetaTransport
{
    public const TIMEOUT_SECONDS = 20;

    /** What PHP's HTTP stream, which this used before, followed by default. */
    private const MAX_REDIRECTS = 20;

    public function __construct(private readonly BoundedHttpClient $http = new BoundedHttpClient())
    {
    }

    public function get(string $url): ?array
    {
        return $this->request('GET', $url);
    }

    public function postForm(string $url, array $fields): ?array
    {
        $body = http_build_query($fields);

        return $this->request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $body);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}|null
     */
    private function request(string $method, string $url, array $headers = [], ?string $body = null): ?array
    {
        $response = $this->http->request(
            $method,
            $url,
            [...$headers, 'User-Agent: ScoutMagic'],
            $body,
            timeoutSeconds: self::TIMEOUT_SECONDS,
            maxRedirects: self::MAX_REDIRECTS
        );
        if ($response->body === null) {
            return null;
        }

        return ['status' => $response->status() ?? 0, 'body' => $response->body];
    }
}
