<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http;

/**
 * What {@see BoundedHttpClient::request()} got back.
 *
 * `headers` keeps the shape the stream wrapper's response headers had —
 * each response's status line, then its `Name: value` lines, one entry
 * each, every followed redirect in order — so the clients that parsed
 * those parse these unchanged. An interim 1xx answer is not in it.
 *
 * `body` is null when the transfer did not complete: nothing answered,
 * the deadline cut it short, too many redirects. A response whose body is
 * empty has `''`. A body stopped at the byte cap is a completed transfer
 * holding its first bytes, as `file_get_contents()`'s length argument did.
 */
final readonly class BoundedHttpResponse
{
    /**
     * @param list<string> $headers
     */
    public function __construct(
        public array $headers,
        public ?string $body,
        public bool $timedOut = false,
        public string $error = ''
    ) {
    }

    /**
     * The status of the last response in {@see $headers}, or null when no
     * status line arrived at all.
     */
    public function status(): ?int
    {
        $status = null;
        foreach ($this->headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }

    public function completed(): bool
    {
        return $this->body !== null;
    }
}
