<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http;

/**
 * The one way the site calls a configured or well-known service over HTTP
 * — an AI provider, GitHub, the geocoder, the statistics receiver — with a
 * deadline on the whole transfer (#1576).
 *
 * PHP's stream wrapper, which every one of those clients used, applies its
 * `timeout` to each read on the socket: a server sending one byte a second
 * held the process for as long as it cared to, a scheduled task past its
 * budget or an administrator's page that never answered. The wrapper reads
 * the response headers inside `fopen()` itself, so no read loop around it
 * could have bounded that phase either — #1529 measured it and moved the
 * link previews to cURL. This class is that move, shared.
 *
 * - `$timeoutSeconds` is CURLOPT_TIMEOUT_MS: connecting, TLS, the status
 *   line, every header and every body byte, redirects included. A
 *   transfer it cuts short is a failure, never a truncated success.
 * - `$maxBytes` keeps the first bytes and stops the transfer, the answer
 *   `file_get_contents()`'s length argument gave.
 * - `$maxRedirects` is 0 unless the caller asks: a client that sends a key
 *   in a header must never have it resent to wherever `Location` points.
 * - No proxy from the environment is used, as the stream wrapper used
 *   none, and only http and https are spoken, redirects included.
 * - `Expect:` is sent empty, so a POST body is never held back a second
 *   waiting for a `100 Continue` the stream wrapper never asked for.
 *
 * A 4xx or 5xx is a response like any other — status, headers and body —
 * exactly as with `ignore_errors`, which every former caller set.
 */
class BoundedHttpClient
{
    /**
     * @param list<string> $headers request header lines, `Name: value`
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        float $timeoutSeconds = 10.0,
        ?float $connectTimeoutSeconds = null,
        ?int $maxBytes = null,
        int $maxRedirects = 0
    ): BoundedHttpResponse {
        $handle = curl_init();
        if ($handle === false) {
            return new BoundedHttpResponse([], null, false, 'cURL could not be initialised');
        }

        $budget = $this->budget($timeoutSeconds);
        $totalMilliseconds = max(1, (int) ceil($budget * 1000));
        $connectMilliseconds = $connectTimeoutSeconds === null
            ? $totalMilliseconds
            : min($totalMilliseconds, max(1, (int) ceil($connectTimeoutSeconds * 1000)));

        $received = '';
        $capped = false;
        /** @var list<string> $responses every completed non-1xx header block, in order */
        $responses = [];
        /** @var list<string> $block the header block being read */
        $block = [];

        $options = [
            CURLOPT_URL => $this->destination($url),
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => $maxRedirects > 0,
            CURLOPT_MAXREDIRS => max(0, $maxRedirects),
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_TIMEOUT_MS => $totalMilliseconds,
            CURLOPT_CONNECTTIMEOUT_MS => $connectMilliseconds,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responses, &$block): int {
                $trimmed = rtrim($line, "\r\n");
                if ($trimmed !== '') {
                    $block[] = $trimmed;

                    return strlen($line);
                }
                // The blank line ends a response's headers. An interim 1xx
                // answer is dropped: only real responses are reported.
                if ($block !== [] && preg_match('#^HTTP/\S+\s+1\d\d#', $block[0]) !== 1) {
                    array_push($responses, ...$block);
                }
                $block = [];

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$received, &$capped, $maxBytes): int {
                if ($maxBytes === null) {
                    $received .= $chunk;

                    return strlen($chunk);
                }
                $room = $maxBytes - strlen($received);
                if (strlen($chunk) < $room) {
                    $received .= $chunk;

                    return strlen($chunk);
                }
                // The cap is reached: keep what fits and stop — answering
                // fewer bytes than offered is how a write callback aborts.
                $received .= substr($chunk, 0, max(0, $room));
                $capped = true;

                return 0;
            },
        ];

        $upper = strtoupper($method);
        if ($upper === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } elseif ($upper === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } elseif ($upper === 'POST') {
            // A real POST, not a custom verb: a 301/302/303 then turns it
            // into a GET for the next hop, as the stream wrapper did, and
            // only a 307/308 resends the body.
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        } else {
            $options[CURLOPT_CUSTOMREQUEST] = $upper;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($handle, $options);
        $completed = curl_exec($handle) !== false;
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        unset($handle);

        if ($completed || ($capped && $errno === CURLE_WRITE_ERROR)) {
            return new BoundedHttpResponse($responses, $received);
        }

        // A chain stopped for its length keeps the responses it read, as
        // the stream wrapper did — the caller may want the last redirect.
        // Any other failure reports none: a status line read before the
        // deadline is not an answer, and must never pass for a 200.
        return new BoundedHttpResponse(
            $errno === CURLE_TOO_MANY_REDIRECTS ? $responses : [],
            null,
            $errno === CURLE_OPERATION_TIMEDOUT,
            $error !== '' ? $error : 'cURL error ' . $errno
        );
    }

    /**
     * The address actually connected to. A seam for the tests alone, which
     * send a client's real request to a local slow server.
     */
    protected function destination(string $url): string
    {
        return $url;
    }

    /**
     * The deadline actually applied. A seam for the tests alone, which keep
     * a client's announced budget of minutes down to a second or two.
     */
    protected function budget(float $timeoutSeconds): float
    {
        return $timeoutSeconds;
    }
}
