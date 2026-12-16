<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Statistics;

use Core\Http\BoundedHttpClient;

/**
 * The real transport, over Core\Http\BoundedHttpClient: its 20 seconds
 * bound the whole POST, answer included, not each read (#1576).
 *
 * A 4xx/5xx comes back as a readable body and a status rather than as a
 * failure: the sender needs the status to decide whether to record one,
 * and a bare failure would flatten every remote answer into "could not
 * contact". No redirect is followed — the request carries a bearer token.
 */
final class StreamStatisticsTransport implements StatisticsTransportInterface
{
    public const CONNECT_TIMEOUT_SECONDS = 10;
    public const TOTAL_TIMEOUT_SECONDS = 20;

    public function __construct(private readonly BoundedHttpClient $http = new BoundedHttpClient())
    {
    }

    public function post(
        string $url,
        string $jsonBody,
        string $bearerToken,
        string $userAgent
    ): StatisticsTransportResponse
    {
        $response = $this->http->request(
            'POST',
            $url,
            [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $bearerToken,
                'User-Agent: ' . $userAgent,
            ],
            $jsonBody,
            timeoutSeconds: self::TOTAL_TIMEOUT_SECONDS,
            connectTimeoutSeconds: self::CONNECT_TIMEOUT_SECONDS
        );
        if ($response->body === null) {
            return StatisticsTransportResponse::transportError('unreachable');
        }

        // No parseable status line is a transport failure, not a status of
        // zero: letting 0 through made StatisticsSender record the failure
        // reason "http_0", which reads like a real HTTP answer and is not
        // one. StatisticsTransportResponse already has the state for "we
        // never got an answer we could read".
        $status = $response->status();
        if ($status === null) {
            return StatisticsTransportResponse::transportError('no_status_line');
        }

        return StatisticsTransportResponse::response($status, $response->body);
    }
}
