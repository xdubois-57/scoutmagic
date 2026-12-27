<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Http\BoundedHttpClient;
use Core\Http\BoundedHttpResponse;

/** Answers what the test says, notes what it was asked, and never opens a connection. */
final class FakeHttpClient extends BoundedHttpClient
{
    /** @var list<array{url: string, headers: list<string>, timeout: float}> */
    public array $requests = [];
    /** Called while the request is out: what another one does meanwhile. */
    public ?\Closure $meanwhile = null;
    private BoundedHttpResponse $response;

    public function __construct()
    {
        $this->response = new BoundedHttpResponse([], null, true);
    }

    /** @param list<string> $headers */
    public function answer(int $status, string $body, array $headers = []): void
    {
        $this->response = new BoundedHttpResponse(['HTTP/1.1 ' . $status . ' X', ...$headers], $body);
    }

    public function timeOut(): void
    {
        $this->response = new BoundedHttpResponse([], null, true, 'Operation timed out');
    }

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
        if ($method !== 'GET' || $body !== null || $maxRedirects !== 0 || $maxBytes === null) {
            throw new \LogicException('Only a bounded GET, with no redirect followed.');
        }
        $this->requests[] = ['url' => $url, 'headers' => array_values($headers), 'timeout' => $timeoutSeconds];
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        return $this->response;
    }
}
