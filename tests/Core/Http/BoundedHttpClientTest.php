<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\BoundedHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared outbound client against a real slow server (#1576): its
 * deadline bounds the whole transfer, headers included, and a normal
 * exchange reads as the stream wrapper's did.
 */
class BoundedHttpClientTest extends TestCase
{
    private const BUDGET = 1.0;

    private static ?SlowHttpServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SlowHttpServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function slowPaths(): array
    {
        return [
            'a body sent one byte at a time' => ['/drip-body'],
            'headers sent one byte at a time' => ['/drip-headers'],
        ];
    }

    #[DataProvider('slowPaths')]
    public function testASlowServerIsLeftWithinTheDeadline(string $path): void
    {
        $started = microtime(true);
        $response = (new BoundedHttpClient())->request('GET', $this->url($path), timeoutSeconds: self::BUDGET);
        $elapsed = microtime(true) - $started;

        $this->assertNull($response->body, 'A transfer the deadline cut short is a failure.');
        $this->assertSame([], $response->headers, 'A status line read before the deadline is no answer.');
        $this->assertTrue($response->timedOut);
        $this->assertLessThan(self::BUDGET + 1.0, $elapsed);
        $this->assertGreaterThan(self::BUDGET * 0.8, $elapsed, 'The server must really have held the call.');
    }

    public function testANormalResponseKeepsTheStreamWrapperShape(): void
    {
        $response = (new BoundedHttpClient())->request('GET', $this->url('/page'), ['X-Test: 1']);

        $this->assertSame(200, $response->status());
        $this->assertSame('HTTP/1.1 200 OK', $response->headers[0]);
        $this->assertContains('Content-Type: text/html; charset=utf-8', $response->headers);
        $this->assertStringContainsString('<title>Page</title>', (string) $response->body);
        $this->assertFalse($response->timedOut);
    }

    public function testAnErrorStatusIsAResponseWithItsBody(): void
    {
        $response = (new BoundedHttpClient())->request('GET', $this->url('/status?code=503'));

        $this->assertSame(503, $response->status());
        $this->assertSame('{"error":"status 503"}', $response->body);
    }

    public function testAPostSendsItsMethodAndBody(): void
    {
        $body = str_repeat('é', 3000);
        $response = (new BoundedHttpClient())->request(
            'POST',
            $this->url('/echo'),
            ['Content-Type: text/plain'],
            $body
        );

        $this->assertSame("POST\n" . $body, $response->body);
    }

    public function testARedirectIsNotFollowedUnlessAsked(): void
    {
        $response = (new BoundedHttpClient())->request('GET', $this->url('/redirect'));

        $this->assertSame(302, $response->status());
        $this->assertContains('Location: /page', $response->headers);
    }

    public function testAFollowedRedirectReportsEveryResponseInOrder(): void
    {
        $response = (new BoundedHttpClient())->request('GET', $this->url('/redirect'), maxRedirects: 3);

        $this->assertSame(200, $response->status());
        $this->assertSame('HTTP/1.1 302 Found', $response->headers[0]);
        $this->assertStringContainsString('<title>Page</title>', (string) $response->body);
    }

    public function testAChainLongerThanAllowedKeepsItsResponsesButNoBody(): void
    {
        $response = (new BoundedHttpClient())->request(
            'GET',
            $this->url('/redirect?to=/redirect%3Fto%3D/page'),
            maxRedirects: 1
        );

        $this->assertNull($response->body);
        $this->assertSame(302, $response->status());
        $this->assertFalse($response->timedOut);
    }

    public function testABodyPastTheCapIsReadFromItsFirstBytes(): void
    {
        $response = (new BoundedHttpClient())->request('GET', $this->url('/large'), maxBytes: 1000);

        $this->assertSame(1000, strlen((string) $response->body));
        $this->assertStringStartsWith(
            '<html><head><meta property="og:title" content="Grande page">',
            (string) $response->body
        );
    }

    /**
     * A followed 302 turns a POST into a GET, body dropped, as PHP's stream
     * wrapper did: a custom verb would have resent POST to the new address.
     */
    public function testAFollowedRedirectTurnsAPostIntoAGet(): void
    {
        $response = (new BoundedHttpClient())->request(
            'POST',
            $this->url('/redirect?to=/echo'),
            body: 'payload',
            maxRedirects: 1
        );

        $this->assertSame(200, $response->status());
        $this->assertSame("GET\n", $response->body);
    }

    public function testARefusedConnectionIsNoResponseAndNoTimeout(): void
    {
        $response = (new BoundedHttpClient())->request('GET', 'http://127.0.0.1:19/x', timeoutSeconds: 5);

        $this->assertNull($response->body);
        $this->assertSame([], $response->headers);
        $this->assertFalse($response->timedOut);
        $this->assertNotSame('', $response->error);
    }

    public function testOnlyHttpIsSpoken(): void
    {
        $response = (new BoundedHttpClient())->request('GET', 'file://' . __FILE__);

        $this->assertNull($response->body);
    }

    private function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$server?->port . $path;
    }
}
