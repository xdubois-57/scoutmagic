<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support\Ticket;

use Core\Http\BoundedHttpClient;
use Core\Statistics\StatisticsTransportResponse;

/**
 * The real archive upload, over Core\Http\BoundedHttpClient, whose
 * budget bounds the whole upload and its answer rather than each read
 * (#1576).
 *
 * **The budget is the difference.** A statistics report is 2 KB with 20
 * seconds to spare; an archive is megabytes leaving a shared host on an
 * upstream link nobody chose, so the total is minutes rather than
 * seconds. The connect timeout stays short — a receiver that does not
 * answer the handshake will not answer the upload either, and failing
 * fast there is what keeps a wrong destination from holding the page for
 * three minutes.
 */
final class StreamArchiveTransport implements ArchiveTransportInterface
{
    public const CONNECT_TIMEOUT_SECONDS = 10;
    public const TOTAL_TIMEOUT_SECONDS = 180;

    public function __construct(private readonly BoundedHttpClient $http = new BoundedHttpClient())
    {
    }

    public function postArchive(
        string $url,
        string $bytes,
        string $bearerToken,
        string $userAgent
    ): StatisticsTransportResponse {
        $response = $this->http->request(
            'POST',
            $url,
            [
                'Content-Type: application/zip',
                'Authorization: Bearer ' . $bearerToken,
                'User-Agent: ' . $userAgent,
            ],
            $bytes,
            timeoutSeconds: self::TOTAL_TIMEOUT_SECONDS,
            connectTimeoutSeconds: self::CONNECT_TIMEOUT_SECONDS
        );
        if ($response->body === null) {
            return StatisticsTransportResponse::transportError('unreachable');
        }

        $status = $response->status();
        if ($status === null) {
            return StatisticsTransportResponse::transportError('no_status_line');
        }

        return StatisticsTransportResponse::response($status, $response->body);
    }
}
