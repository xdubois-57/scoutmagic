<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http;

class Response
{
    private string $cspNonce = '';
    private ?bool $forceHttps = null;
    private bool $cameraAllowed = false;
    /** @var string[] */
    private array $extraImgSrc = [];
    private ?string $ownCsp = null;
    private ?string $bodyFilePath = null;
    private bool $deleteBodyFileAfterSend = false;
    /** @var (\Closure(Response): ?Response)|null */
    private ?\Closure $acceptance = null;
    private ?\Throwable $acceptanceFailure = null;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private string $body = '',
        private int $statusCode = 200,
        private array $headers = []
    ) {
    }

    public function setCspNonce(string $nonce): self
    {
        $this->cspNonce = $nonce;
        return $this;
    }

    /**
     * Allows an additional origin in the img-src directive — e.g. the
     * gallery module's currently-configured S3-compatible origin, so
     * photos actually load regardless of which provider is configured
     * (Core\Storage\Location\Backend\ObjectStorageBackend::servingOrigin()).
     */
    public function addImgSrcOrigin(string $origin): self
    {
        if ($origin !== '' && !in_array($origin, $this->extraImgSrc, true)) {
            $this->extraImgSrc[] = $origin;
        }
        return $this;
    }

    /**
     * Replaces the page policy with a whole one of the caller's, for a
     * response that is not a page: the script of a Web Worker, whose own
     * policy is the one its response carries (issue #1955). A page never
     * calls this — its policy is buildCsp()'s, nonce included.
     */
    public function setContentSecurityPolicy(string $policy): self
    {
        $this->ownCsp = $policy;
        return $this;
    }

    /**
     * Lets THIS page open the camera (`Permissions-Policy: camera=(self)`).
     *
     * Every other page keeps `camera=()`: the default stays closed and a
     * page that needs the camera says so on its own response (issue #1939,
     * the ticket scanner). Nothing else is ever opened: microphone and
     * geolocation stay denied everywhere.
     */
    public function allowCamera(): self
    {
        $this->cameraAllowed = true;
        return $this;
    }

    public function setHttps(bool $isHttps): self
    {
        $this->forceHttps = $isHttps;
        return $this;
    }

    public function setHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function setStatusCode(int $code): self
    {
        $this->statusCode = $code;
        return $this;
    }

    public function setBody(string $body): self
    {
        $this->body = $body;
        return $this;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getBody(): string
    {
        // A file-backed response's body IS the file's bytes — callers
        // (tests reading an export, an ETag over a whitelisted path) get
        // the same answer send() will stream. Anything on a hot path that
        // must stay constant-memory should keep reading
        // getBodyFilePath() instead of materializing this.
        if ($this->bodyFilePath !== null && is_file($this->bodyFilePath)) {
            return (string) file_get_contents($this->bodyFilePath);
        }

        return $this->body;
    }

    /**
     * Stream the response body from a file on disk (via readfile at send()
     * time) instead of holding it whole in memory. Core\Http\Response has no
     * other streaming path, so a large plain file or a finished ZIP archive
     * would otherwise be buffered entirely into a string (audit M10). Use only
     * for content that already lives in a file — an encrypted file cannot be
     * streamed (its single AES-256-GCM tag authenticates the whole blob at
     * once), so those still go through the in-memory body with a size cap.
     */
    public function setBodyFile(string $path, bool $deleteAfterSend = false): self
    {
        $this->bodyFilePath = $path;
        $this->deleteBodyFileAfterSend = $deleteAfterSend;
        return $this;
    }

    /**
     * The file this response streams at send() time, or null for an ordinary
     * in-memory body.
     */
    public function getBodyFilePath(): ?string
    {
        return $this->bodyFilePath;
    }

    /**
     * Whether send() would delete the body file — a temporary one. A
     * caller that replaces this response instead of sending it
     * (Core\File\Held\InstalledAppFileInterceptor) owes that deletion.
     */
    public function deletesBodyFileAfterSend(): bool
    {
        return $this->deleteBodyFileAfterSend;
    }

    /**
     * Defers what a single-use answer must not do before it is certain to
     * leave (issue #1748): a copy claimed, a token consumed. The hook runs
     * once, at {@see settle()} — when the answer is about to be sent, or
     * when Core\File\Held\InstalledAppFileInterceptor has accepted to put
     * the file aside; never when it refuses, which leaves the thing
     * claimable. It receives this response, which it may complete (the file
     * to stream), and returns null to go on or another response to send
     * instead (the claim was lost to a concurrent request). A hook that
     * throws leaves the response unsendable: every later {@see settle()}
     * throws the same failure.
     *
     * @param \Closure(Response): ?Response $hook
     */
    public function whenAccepted(\Closure $hook): self
    {
        $this->acceptance = $hook;
        return $this;
    }

    /**
     * Runs the hook of {@see whenAccepted()}, once, and answers the
     * response to send: this one, or the hook's replacement. Without a
     * pending hook, this one — so every caller may call it.
     */
    public function settle(): self
    {
        // A hook that failed is a claim that was not made: the answer it
        // guarded must never go out as if it had been. Whoever settles
        // again — the tail of public/index.php, after an interceptor whose
        // failure it logged and swallowed — meets the same failure, and not
        // an answer that looks settled.
        if ($this->acceptanceFailure !== null) {
            throw $this->acceptanceFailure;
        }
        if ($this->acceptance === null) {
            return $this;
        }
        $hook = $this->acceptance;
        // Cleared first: a hook that throws is not run a second time.
        $this->acceptance = null;

        try {
            return $hook($this) ?? $this;
        } catch (\Throwable $failure) {
            $this->acceptanceFailure = $failure;

            throw $failure;
        }
    }

    /**
     * Whether a hook of {@see whenAccepted()} is still waiting.
     */
    public function hasPendingAcceptance(): bool
    {
        return $this->acceptance !== null;
    }

    /**
     * The style half of the policy, split across three directives.
     *
     * CSP treats two very different things as "inline style": a `<style>`
     * ELEMENT (or a `<link rel=stylesheet>`), and a `style="…"`
     * ATTRIBUTE. `style-src` governs both at once, which is why this
     * codebase carried `style-src 'self' 'unsafe-inline'` — roughly 260
     * `style="…"` attributes across ~90 templates set computed geometry
     * (progress-bar widths, section colours) that nothing else can
     * express, and one blanket directive had to permit them.
     *
     * CSP Level 3 splits the two, and they are not equally dangerous. An
     * injected `<style>` ELEMENT restyles the WHOLE page — overlays over
     * arbitrary controls, and attribute-selector rules whose
     * `background: url(…)` leaks what they matched. An injected
     * ATTRIBUTE reaches one element the injection already controls. So:
     *
     *   style-src-elem 'self' 'nonce-…'   elements: no inline at all
     *   style-src-attr 'unsafe-inline'    attributes: still permitted
     *   style-src      'self' 'unsafe-inline'   fallback, see below
     *
     * **The fallback is load-bearing, not belt-and-braces.** A browser
     * that does not know `style-src-attr` ignores it and falls back to
     * `style-src`; without `'unsafe-inline'` there, every inline style
     * attribute on the site would be blocked and the layout would break.
     * `style-src-attr`/`-elem` arrived in Chrome 75, Firefox 108 and
     * Safari 15.4 — and `style-src-elem` only in Safari 26.2 — so the
     * fallback is what an older iPad actually reads. The policy is
     * therefore strictly stronger where the split directives are
     * understood and exactly as strong as before where they are not; it
     * is never weaker anywhere.
     *
     * What this does NOT do is retire the attribute risk itself. That
     * needs the ~260 attributes gone, which is a template rework
     * SECURITY.md § 34 prices and tracks. This is the half that was free.
     */
    private function buildStyleSrc(): string
    {
        $elemSources = $this->cspNonce !== ''
            ? "'self' 'nonce-{$this->cspNonce}'"
            : "'self'";

        return "style-src 'self' 'unsafe-inline'"
            . "; style-src-elem {$elemSources}"
            . "; style-src-attr 'unsafe-inline'";
    }

    private function buildCsp(): string
    {
        $scriptSrc = $this->cspNonce !== ''
            ? "script-src 'self' 'nonce-{$this->cspNonce}'"
            : "script-src 'self'";

        $imgSrc = implode(' ', array_merge(["'self'", 'data:', 'blob:'], $this->extraImgSrc));

        return "default-src 'self'; {$scriptSrc}; {$this->buildStyleSrc()}; img-src {$imgSrc}; font-src 'self'; "
            . "connect-src 'self'; manifest-src 'self'; worker-src 'self'; frame-ancestors 'none'; base-uri 'self'; "
            . "form-action 'self'";
    }

    /**
     * @return array<string, string>
     */
    public function getSecurityHeaders(): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => $this->ownCsp ?? $this->buildCsp(),
            'Permissions-Policy' => ($this->cameraAllowed ? 'camera=(self)' : 'camera=()')
                . ', microphone=(), geolocation=()',
        ];

        // While HTTPS is required (the default, #751) HSTS goes out on
        // every response: what PHP sees behind a TLS terminator must not
        // be able to remove it, and neither can setHttps(false). On an
        // installation that tolerates HTTP, setHttps() still wins: an
        // explicit override is a caller stating the scheme, not a guess
        // to be re-derived.
        $isHttps = RequestScheme::httpsRequired()
            || ($this->forceHttps ?? RequestScheme::isHttps($_SERVER));
        if ($isHttps) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        return $headers;
    }

    public function send(): void
    {
        http_response_code($this->statusCode);

        foreach ($this->getSecurityHeaders() as $name => $value) {
            header("{$name}: {$value}");
        }

        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        if ($this->bodyFilePath !== null && is_file($this->bodyFilePath)) {
            // readfile() streams in chunks under PHP's output buffering rather
            // than materialising the whole file as a PHP string.
            readfile($this->bodyFilePath);
            if ($this->deleteBodyFileAfterSend) {
                @unlink($this->bodyFilePath);
            }
            return;
        }

        echo $this->body;
    }
}
