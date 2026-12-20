<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http;

use Core\Security\SsrfUrlValidator;

/**
 * Reads what a web page says about itself — its Open Graph tags and its
 * <title> — from a URL somebody typed (SECURITY.md §17).
 *
 * **The one place in the installation allowed to make that request.**
 * Every feature that needs to know something about a member-supplied URL
 * goes through here: the gallery's external albums, the link previews of
 * the groups and camps modules (through Core\Http\LinkPreviewService),
 * the rich-text editors' « baguette magique » that proposes a link's
 * text (Core\Http\LinkLabelResolver, issue #840), and the data migration
 * module's copy of an ICS calendar (fetchCalendar()). It was born in the
 * gallery as OgScraperService and moved here because a capability every
 * editor offers cannot depend on a module a unit may switch off — the same
 * move the LinkPreviewFetcher contract had already made.
 *
 * The URL is untrusted input this process is about to make an outbound
 * request to, and this class implements SECURITY.md §17's contract: every
 * resolved IP is checked against private/reserved/multicast ranges before
 * connecting (not just the literal host in the URL — a hostname is only
 * as trustworthy as where DNS currently points it, and every redirect hop
 * gets the exact same check before it is followed, closing the classic
 * "public URL that 302s to http://169.254.169.254/" bypass). Failures are
 * never distinguished from each other outward: every rejection reason
 * (private IP, bad port, credentials in the URL, too many redirects, wrong
 * content type, a genuine network error) collapses to the same null a
 * caller already treats as "could not fetch" — nothing here is a signal
 * an attacker could use to probe internal network layout from outside,
 * and nothing here is ever written to JournalService (a resolved-IP log
 * would itself be the kind of internal-network fingerprinting this class
 * exists to prevent).
 */
class UrlMetadataFetcher
{
    /**
     * The budget of a page or an og:image, every hop and every byte of
     * every answer included (issue #1529): the call returns within it,
     * however slowly the far end sends.
     */
    private const TIMEOUT_SECONDS = 8.0;
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    /**
     * An ICS file a unit copies its old calendar from (the data migration
     * module, specifications.md §49). Years of a busy calendar fit well
     * under it; past it the parse would not fit the hosting's 128 MiB.
     */
    public const MAX_CALENDAR_BYTES = 5 * 1024 * 1024;
    /**
     * The budget of a calendar download, every hop and every byte
     * included. Longer than a page's: a few megabytes from a slow server,
     * inside a request that still has to parse them in the 30 s the
     * hosting gives it.
     */
    private const CALENDAR_TIMEOUT_SECONDS = 15.0;
    private const MAX_REDIRECTS = 5;
    private const USER_AGENT = 'Mozilla/5.0 (compatible; ScoutMagicBot/1.0)';

    /**
     * What the page at $url says about itself, or null when it could not
     * be read as an HTML page — whatever the reason, deliberately (see the
     * class docblock). Never downloads the og:image: that is
     * fetchImageBytes(), and only a caller that will store the image asks
     * for it.
     */
    public function fetch(string $url): ?UrlMetadata
    {
        $result = $this->fetchChain($url, self::MAX_BYTES, $this->pageBudgetSeconds());
        if ($result === null || !$this->looksLikeHtml($result['contentType'])) {
            return null;
        }

        return $this->parse($result['body']);
    }

    /**
     * Best-effort binary download of an og:image URL — never throws, since
     * a failed fetch must never block what triggered it (an album save, a
     * post). Returns null on any failure (invalid URL, an SSRF-unsafe
     * target, network error, wrong content type, or over MAX_IMAGE_BYTES).
     */
    public function fetchImageBytes(string $url): ?string
    {
        $result = $this->fetchChain($url, self::MAX_IMAGE_BYTES, $this->pageBudgetSeconds());
        if ($result === null || !$this->looksLikeImage($result['contentType'])) {
            return null;
        }

        return $result['body'];
    }

    /**
     * The body of an iCalendar file (RFC 5545) at $url, or null — for
     * every reason at once, as everywhere in this class: an unsafe target
     * at any hop, a network error, a status other than 200, a content
     * type that is a web page or an image, or a body over MAX_CALENDAR_BYTES.
     *
     * Over the ceiling is refused, never cut: the other two downloads keep
     * the first bytes of an oversized answer, which is harmless for a page
     * whose tags are at the top and fatal for a calendar, whose truncated
     * copy would silently lose every event after the cut. So one byte more
     * than the ceiling is asked for, and getting it means « too large ».
     *
     * Same chain as fetch() and fetchImageBytes() — every hop re-validated,
     * the IP pinned — because SECURITY.md §17 allows no second way out.
     */
    public function fetchCalendar(string $url): ?string
    {
        $result = $this->fetchChain($url, self::MAX_CALENDAR_BYTES + 1, $this->calendarBudgetSeconds());
        if (
            $result === null
            || strlen($result['body']) > self::MAX_CALENDAR_BYTES
            || !$this->looksLikeCalendar($result['contentType'])
        ) {
            return null;
        }

        return $result['body'];
    }

    /**
     * Follows redirects itself (PHP's own follow_location would connect
     * straight through to wherever a 3xx points without this class ever
     * seeing — let alone re-validating — the new target) under a single
     * budget shared by every hop, so a chain of slow redirects cannot add
     * up to an unbounded wait — and each hop gets what is left of it as a
     * deadline for its whole transfer, body included, never as a per-read
     * timeout (performRawRequest(), issue #1529). Each iteration re-resolves and re-validates
     * the URL exactly like the first hop did — a same-host response is no
     * more trusted than any other.
     *
     * @return array{body: string, contentType: string}|null
     */
    private function fetchChain(string $url, int $maxBytes, float $timeoutSeconds): ?array
    {
        $deadline = microtime(true) + $timeoutSeconds;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }

            $target = $this->parseAndValidateUrl($url);
            if ($target === null) {
                return null;
            }

            $ip = $this->resolveValidatedIp($target['host']);
            if ($ip === null) {
                return null;
            }

            // Measured again once the name is resolved: a slow lookup on a
            // redirect hop is spent from the same budget, so the transfer
            // only gets what is left after it, and none at all once the
            // lookup alone outlasted it (review of #1577). The lookup
            // itself cannot be cut short — getaddrinfo() takes no timeout
            // — so a resolver slower than the whole budget still delays
            // the null by its own duration; it no longer adds a transfer.
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }

            $response = $this->performRawRequest(
                $target['scheme'],
                $target['host'],
                $ip,
                $target['pathAndQuery'],
                $maxBytes,
                $remaining
            );

            if ($response['status'] === null) {
                return null;
            }

            if (in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                $location = $response['headers']['location'] ?? null;
                if ($location === null || $location === '') {
                    return null;
                }
                $next = $this->resolveRedirectUrl($url, $location);
                if ($next === null) {
                    return null;
                }
                $url = $next;
                continue;
            }

            if ($response['status'] !== 200 || $response['body'] === null) {
                return null;
            }

            return ['body' => $response['body'], 'contentType' => $response['headers']['content-type'] ?? ''];
        }

        // Exhausted MAX_REDIRECTS hops without a final 200/failure — same
        // outcome as any other unreachable target.
        return null;
    }

    /**
     * The only method that actually opens a connection — isolated so
     * tests can substitute a fake chain of responses (redirects, content
     * types, statuses) and exercise fetchChain()'s own validation and
     * hop-cap logic without a real network call. $ip is the
     * already-validated address to connect to; $host is the original,
     * still-untouched hostname, which stays in the URL cURL is given and
     * is therefore what goes out as the Host header, as the TLS SNI and as
     * the name the certificate is verified against. CURLOPT_CONNECT_TO
     * sends the connection itself to the pinned $ip: cURL never resolves
     * $host on its own, so a second, attacker-controlled DNS answer cannot
     * substitute a different address between the validation above and the
     * actual connection (DNS rebinding).
     *
     * **The pin only holds when cURL reads $host exactly as PHP did**
     * (issue #1900): cURL decodes a host (`%61` is `a`, `ⓐ` is `a`) and
     * applies a CONNECT_TO entry only to an equal one, so a host that is
     * not in the plain form ({@see SsrfUrlValidator::isCanonicalHost()},
     * checked before this is reached) would be resolved by cURL itself,
     * unchecked. As a second line, the answer is dropped unless the address
     * cURL really connected to is the validated one.
     *
     * **$timeoutSeconds bounds the whole transfer** (issue #1529):
     * connecting, the TLS handshake, the status line, every header and
     * every byte of the body. PHP's stream wrapper, which this used
     * before, applies its `timeout` to each read on the socket — a server
     * sending one byte a second held the process for as long as it cared
     * to, and since the wrapper reads the headers inside fopen(), no read
     * loop around fread() could have bounded those. CURLOPT_TIMEOUT_MS is
     * a deadline for the transfer as a whole; a transfer it cuts short is
     * a failure, never a truncated success.
     *
     * The byte cap is the write callback's: once $maxBytes are held it
     * stops the transfer, and what was read until then is the body — the
     * same « first $maxBytes bytes » file_get_contents()'s length argument
     * used to return. No proxy is ever used (an environment proxy would
     * resolve the name itself and undo the pinning), no redirect is
     * followed by cURL (fetchChain() follows them, re-validating each),
     * and nothing asks for a compressed answer, so the cap counts the
     * bytes of the body itself.
     *
     * @return array{status: ?int, headers: array<string, string>, body: ?string}
     */
    protected function performRawRequest(
        string $scheme,
        string $host,
        string $ip,
        string $pathAndQuery,
        int $maxBytes,
        float $timeoutSeconds
    ): array {
        $failure = ['status' => null, 'headers' => [], 'body' => null];
        $handle = curl_init();
        if ($handle === false) {
            return $failure;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $connectHost = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $budgetMilliseconds = max(1, (int) ceil($timeoutSeconds * 1000));
        $body = '';
        $capped = false;
        /** @var list<string> $rawHeaders */
        $rawHeaders = [];

        curl_setopt_array($handle, [
            CURLOPT_URL => $scheme . '://' . $host . $pathAndQuery,
            CURLOPT_CONNECT_TO => [
                $host . ':' . $defaultPort . ':' . $connectHost . ':' . $this->connectPort($defaultPort),
            ],
            CURLOPT_PROXY => '',
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_TIMEOUT_MS => $budgetMilliseconds,
            CURLOPT_CONNECTTIMEOUT_MS => $budgetMilliseconds,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$rawHeaders): int {
                $trimmed = rtrim($line, "\r\n");
                if (str_starts_with($trimmed, 'HTTP/')) {
                    // A new status line starts a new header block (an
                    // interim 1xx answer); only the last block describes
                    // the response whose body follows.
                    $rawHeaders = [];
                }
                if ($trimmed !== '') {
                    $rawHeaders[] = $trimmed;
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$capped, $maxBytes): int {
                $room = $maxBytes - strlen($body);
                if (strlen($chunk) < $room) {
                    $body .= $chunk;

                    return strlen($chunk);
                }
                // The cap is reached: keep what fits and stop the transfer
                // — answering fewer bytes than offered is how a write
                // callback tells cURL to abort.
                $body .= substr($chunk, 0, $room);
                $capped = true;

                return 0;
            },
        ]);

        $completed = curl_exec($handle) !== false;
        $stoppedAtTheCap = $capped && curl_errno($handle) === CURLE_WRITE_ERROR;
        // Where cURL actually connected, read before the handle goes.
        $connectedTo = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        unset($handle);

        if ((!$completed && !$stoppedAtTheCap) || $rawHeaders === []) {
            return $failure;
        }

        // The belt to the host-spelling check above (issue #1900): the
        // answer is kept only when it came from the address that was
        // validated. A pin cURL did not honour — it read the host another
        // way — sends the connection to an address nobody checked, and
        // what came back from there is thrown away, not looked at.
        if (
            $connectedTo === ''
            || SsrfUrlValidator::canonicalIp($connectedTo) !== SsrfUrlValidator::canonicalIp($ip)
        ) {
            return $failure;
        }

        [$status, $headers] = $this->parseResponseHeaders($rawHeaders);

        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    /**
     * The port the pinned address is connected on: always the scheme's
     * default, the only one parseAndValidateUrl() lets through. A seam for
     * the tests alone, which serve slow answers from an unprivileged
     * local port (Tests\Core\Http\SlowHttpServer) — the URL, the Host
     * header and every validation stay exactly those of the default port.
     */
    protected function connectPort(int $defaultPort): int
    {
        return $defaultPort;
    }

    /**
     * The budget of a page or an image, every hop and every byte included.
     * A method rather than the constant alone so a test can shorten it.
     */
    protected function pageBudgetSeconds(): float
    {
        return self::TIMEOUT_SECONDS;
    }

    /**
     * The budget of a calendar copy, every hop and every byte included.
     */
    protected function calendarBudgetSeconds(): float
    {
        return self::CALENDAR_TIMEOUT_SECONDS;
    }

    /**
     * @param string[] $rawHeaders as the stream wrapper reports them:
     *        the status line, then one "Name: value" entry per header
     * @return array{0: ?int, 1: array<string, string>}
     */
    private function parseResponseHeaders(array $rawHeaders): array
    {
        $statusLine = array_shift($rawHeaders);
        if ($statusLine === null || !preg_match('#^HTTP/\S+\s+(\d{3})#', $statusLine, $m)) {
            return [null, []];
        }

        $headers = [];
        foreach ($rawHeaders as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            // A redirect (or any multi-header response) legitimately
            // repeats header names in the raw list — last one
            // wins, matching how a real HTTP client would present a
            // single merged header map.
            $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }

        return [(int) $m[1], $headers];
    }

    /**
     * Resolves a Location header against the URL that produced it — a
     * redirect target is very often relative (module spec's real-world
     * example: link shorteners and share pages routinely 302 to a
     * path-only Location).
     */
    private function resolveRedirectUrl(string $baseUrl, string $location): ?string
    {
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if ($base === false || !isset($base['scheme'], $base['host'])) {
            return null;
        }

        $port = isset($base['port']) ? ':' . $base['port'] : '';
        $origin = $base['scheme'] . '://' . $base['host'] . $port;

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $basePath = $base['path'] ?? '/';
        $lastSlash = strrpos($basePath, '/');
        $dir = $lastSlash !== false ? substr($basePath, 0, $lastSlash + 1) : '/';

        return $origin . $dir . $location;
    }

    /**
     * Rejects everything that is not a plain "http(s)://host/path"
     * request to the default port with no embedded credentials, before
     * any DNS lookup or connection is attempted.
     *
     * @return array{scheme: string, host: string, pathAndQuery: string}|null
     */
    private function parseAndValidateUrl(string $url): ?array
    {
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        // Credentials embedded in the URL (http://user:pass@host/...) are
        // refused outright rather than stripped and silently ignored — a
        // link that only means what it says with Basic-Auth credentials
        // attached is not one this best-effort scraper should be
        // fetching, and passing them through would let a crafted URL
        // target internal services that treat the userinfo component as
        // an auth bypass or SSRF-oriented trick.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = $parts['host'] ?? null;
        if (!is_string($host) || $host === '') {
            return null;
        }

        // Only a host in the one spelling cURL reads as PHP does (issue
        // #1900): `%61.evil.test` and `ⓐ.evil.test` are `a.evil.test` to
        // cURL, which then ignores the pin written for the name as PHP
        // read it and resolves its own. Applies to every hop — a redirect
        // target and an og:image address are the page's author's words.
        if (!SsrfUrlValidator::isCanonicalHost($host)) {
            return null;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;
        if ($port !== $defaultPort) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $pathAndQuery = ($path === '' ? '/' : $path) . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return ['scheme' => $scheme, 'host' => $host, 'pathAndQuery' => $pathAndQuery];
    }

    /**
     * protected (like performRawRequest()) so a test double can override
     * just the DNS half — a hostname a test wants treated as "resolves to
     * a public IP" without an actual, possibly network-unavailable-in-CI
     * lookup — while still delegating IP-literal hosts back to this real
     * implementation, which performs no DNS lookup for those anyway.
     *
     * Resolves every A/AAAA record for $host (or validates it directly
     * when it is already an IP literal) and returns one address to
     * connect to — but only when EVERY resolved record is a public
     * address. A hostname that resolves to a mix of public and private
     * addresses is refused entirely rather than picking the "safe" one:
     * which record the network stack actually uses on a subsequent
     * connection is not something this check controls, so a partially
     * private result is treated as fully unsafe.
     */
    protected function resolveValidatedIp(string $host): ?string
    {
        // Shared with the SSRF endpoint guard (Core\Security\SsrfUrlValidator,
        // SECURITY.md §17/§20) so the private-range logic never drifts between
        // the scraper and the M4/M5/M6 endpoint checks. Kept as a protected
        // method (not an inline static call) so tests can still override just
        // the DNS half.
        return SsrfUrlValidator::resolveHostToPublicIp($host);
    }

    private function looksLikeHtml(string $contentType): bool
    {
        if ($contentType === '') {
            // Some real-world pages omit the header entirely — refusing
            // them outright would be a behaviour change for legitimate
            // URLs, not a security improvement (the body still has to
            // parse as HTML to yield anything).
            return true;
        }

        $normalized = strtolower(trim(explode(';', $contentType)[0]));

        return in_array($normalized, ['text/html', 'application/xhtml+xml'], true);
    }

    private function looksLikeImage(string $contentType): bool
    {
        if ($contentType === '') {
            return true;
        }

        $normalized = strtolower(trim(explode(';', $contentType)[0]));

        return str_starts_with($normalized, 'image/');
    }

    /**
     * Anything but a type that is clearly not a calendar: a web page or an
     * image. Servers label ICS files loosely — a raw file host answers
     * `text/plain`, some CMS plugins `application/octet-stream` or nothing
     * at all — and the form takes nothing but an address, so refusing on
     * the header would leave such a calendar with no way in. The body is
     * what proves a calendar: IcsEventReader refuses a file whose first
     * line is not `BEGIN:VCALENDAR`, so an error page or a login form
     * served under a vague type is still turned away, with its reason.
     */
    private function looksLikeCalendar(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return $type !== 'text/html' && $type !== 'application/xhtml+xml' && !str_starts_with($type, 'image/');
    }

    /**
     * Pure HTML → metadata parsing, no network involved — public so it can
     * be unit-tested directly against a fixed HTML string (real page
     * content is not something a test can depend on network access for).
     */
    public function parse(string $html): UrlMetadata
    {
        if ($html === '') {
            return new UrlMetadata(null, null, null, null);
        }
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        $tags = ['title' => null, 'description' => null, 'image' => null];
        foreach ($doc->getElementsByTagName('meta') as $meta) {
            // Some sites (and every WordPress SEO plugin) emit the OG tags
            // with name= instead of the spec's property=. property wins on
            // an element carrying both — name is a fallback for a missing
            // property, never an override of it.
            $property = ($meta->getAttribute('property') ?? '') !== ''
                ? $meta->getAttribute('property')
                : $meta->getAttribute('name');
            $content = trim($meta->getAttribute('content') ?? '');
            if ($content === '') {
                continue;
            }

            match (strtolower($property ?? '')) {
                'og:title' => $tags['title'] = $content,
                'og:description' => $tags['description'] = $content,
                'og:image' => $tags['image'] = $content,
                default => null,
            };
        }

        return new UrlMetadata($tags['title'], $this->documentTitle($doc), $tags['description'], $tags['image']);
    }

    /**
     * The page's own <title>, whitespace collapsed — the one in <head>,
     * never an SVG's <title> further down, which names a drawing rather
     * than the page.
     */
    private function documentTitle(\Dom\HTMLDocument $doc): ?string
    {
        foreach ($doc->getElementsByTagName('title') as $title) {
            if (strtolower($title->parentNode->nodeName ?? '') !== 'head') {
                continue;
            }
            $text = trim((string) preg_replace('/\s+/u', ' ', $title->textContent));

            return $text !== '' ? $text : null;
        }

        return null;
    }
}
