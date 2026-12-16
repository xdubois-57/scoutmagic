<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\LlmConnector\Provider;

use Core\Http\BoundedHttpClient;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Service\DailyCallBudget;

/**
 * The JSON-over-HTTP transport shared by every provider driver — the three
 * drivers only ever differed in their auth headers, and each carried its own
 * copy of this logic.
 *
 * It exists as one class because the two failure modes it guards against were
 * silently wrong in all three copies at once:
 *
 * 1. A 4xx/5xx body is read (it carries the provider's own error
 *    description), which means a failed call returns a body like any other. Every driver
 *    then only recognised errors shaped exactly as `{"error": {...}}`, so a
 *    401/429/502 shaped any other way — a bare `{"message": "..."}`, a
 *    gateway's error page — parsed as a successful response with no choices,
 *    i.e. an empty completion reported as success. The HTTP status is checked
 *    here first, before any caller gets to interpret the body.
 * 2. json_encode() returns false for a payload containing invalid UTF-8 (a
 *    bank statement imported from a Latin-1 export reaches the prompt as raw
 *    bytes — the label columns are encrypted BLOBs, so nothing validates
 *    their encoding on the way in). Passing that false to strlen() under
 *    strict_types raises a TypeError, which is not an LlmException and so
 *    escapes every consumer's catch block, aborting a whole categorization
 *    batch over one bad row.
 *
 * It is also where the call is kept on the address it was configured for
 * (#1269, SECURITY.md §17). Every request carries the provider's API key in
 * a header, and a followed redirect would resend those headers to wherever
 * a `Location` points. So a redirect is never followed: it is a failure,
 * reported with a fixed sentence that does not name the target. And a
 * response is read up to a ceiling, not to the end, so a provider (or
 * anything answering in its place) cannot make the server buffer an
 * unbounded body.
 *
 * The timeout bounds the whole call — connection, headers and body — not
 * each read (#1576): a provider answering one byte at a time no longer
 * holds an administrator's page for as long as it likes.
 */
final class HttpTransport
{
    public function __construct(
        private readonly BoundedHttpClient $http = new BoundedHttpClient(),
        /**
         * Spent once per POST, before it leaves (#1835). A POST is the only
         * thing this transport sends that asks a model to infer — the GETs
         * read a catalogue and are free. Null only for a test with no
         * database; see Tests\Architecture\LlmCallsAreBudgetedTest.
         */
        private readonly ?DailyCallBudget $budget = null
    ) {
    }

    /**
     * Longest provider error body kept in an exception's `detail` — enough
     * to carry the provider's own explanation to the journal, short enough
     * not to dump a full HTML error page into it. It is never part of the
     * exception's own message (see Api\LlmException).
     */
    private const MAX_ERROR_BODY_CHARS = 500;

    /**
     * Largest response body read from a provider, in bytes. A completion of
     * the longest output this module ever asks for is a few hundred
     * kilobytes of JSON, and a model catalogue far less: 8 MiB leaves every
     * genuine answer whole and still stops a body that never ends.
     */
    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /**
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    public function getJson(string $url, array $headers, int $timeout): array
    {
        return $this->request('GET', $url, $headers, null, $timeout);
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed> $body
     * @param string $budgetCategory one of DailyCallBudget::CATEGORIES, for the statistics only
     * @return array<string, mixed>
     *
     * @throws LlmException DAILY_BUDGET_REACHED / BUDGET_UNAVAILABLE before
     *         any byte is sent
     */
    public function postJson(
        string $url,
        array $headers,
        array $body,
        int $timeout,
        string $budgetCategory = DailyCallBudget::CATEGORY_OTHER
    ): array {
        $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE);
        if ($jsonBody === false) {
            throw LlmException::invalidRequest(
                'json_encode() failed: ' . json_last_error_msg()
            );
        }

        // After the body is built — a request that cannot be encoded never
        // leaves and costs nothing — and before the network, so a refusal is
        // always « no traffic ». No transaction or lock is held across the call.
        $this->budget?->reserve($budgetCategory);

        return $this->request('POST', $url, $headers, $jsonBody, $timeout);
    }

    /**
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        // One byte past the ceiling, so « exactly at it » and « beyond it »
        // stay two different answers.
        $response = $this->http->request(
            $method,
            $url,
            array_values($headers),
            $body,
            timeoutSeconds: (float) $timeout,
            maxBytes: self::MAX_RESPONSE_BYTES + 1
        );

        if ($response->body === null) {
            // No response at all. A call the deadline cut short did time
            // out; one that failed on its own — refused, an unresolved
            // name, a rejected certificate — never waited for anything,
            // and the page says so rather than « délai dépassé » for both.
            if ($response->timedOut) {
                throw LlmException::timeout();
            }

            throw LlmException::unreachable(
                $response->error !== ''
                    ? mb_substr($response->error, 0, self::MAX_ERROR_BODY_CHARS)
                    : 'Aucune réponse du serveur.'
            );
        }
        $body = $response->body;

        $status = $response->status() ?? 0;

        if ($status >= 300 && $status < 400) {
            // Not followed (no redirect is ever asked for), and not described
            // either: the target is wherever the response pointed, which
            // is precisely the address the key must not reach.
            throw LlmException::redirected($status);
        }

        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw LlmException::responseTooLarge(self::MAX_RESPONSE_BYTES);
        }

        if ($status === 429) {
            throw LlmException::rateLimited($this->shorten($body));
        }

        if ($status < 200 || $status >= 300) {
            // The body is the provider's own English prose (often a whole
            // HTML error page) — it goes to the journal via
            // LlmException::$detail, never into the sentence a chief reads.
            throw LlmException::apiError($this->shorten($body), $status);
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw LlmException::apiError('Invalid JSON response from provider: ' . $this->shorten($body));
        }

        return $decoded;
    }

    private function shorten(string $body): string
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return '(réponse vide)';
        }

        return mb_strimwidth($trimmed, 0, self::MAX_ERROR_BODY_CHARS, '…');
    }
}
