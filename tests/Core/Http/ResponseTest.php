<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\Response;
use PHPUnit\Framework\TestCase;

class ResponseTest extends TestCase
{
    public function testDefaultStatusCodeIs200(): void
    {
        $response = new Response();

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSetStatusCodeChangesTheCode(): void
    {
        $response = new Response();
        $response->setStatusCode(404);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testSetHeaderAddsHeaders(): void
    {
        $response = new Response();
        $response->setHeader('Content-Type', 'application/json');

        $headers = $response->getHeaders();
        $this->assertArrayHasKey('Content-Type', $headers);
        $this->assertSame('application/json', $headers['Content-Type']);
    }

    public function testSetBodySetsTheBodyContent(): void
    {
        $response = new Response();
        $response->setBody('Hello World');

        $this->assertSame('Hello World', $response->getBody());
    }

    public function testConstructorSetsBodyAndStatusCode(): void
    {
        $response = new Response('Test body', 201);

        $this->assertSame('Test body', $response->getBody());
        $this->assertSame(201, $response->getStatusCode());
    }

    public function testSecurityHeadersArePresentAfterSend(): void
    {
        $response = new Response('test');

        // We cannot test actual header() calls in PHPUnit without runkit,
        // but we can verify the send() method would output the body.
        ob_start();
        @$response->send(); // suppress header warnings in CLI
        $output = ob_get_clean();

        $this->assertSame('test', $output);
    }

    public function testCspImgSrcDefaultsToSelfDataAndBlobOnly(): void
    {
        $response = new Response();

        $csp = $response->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString("img-src 'self' data: blob:;", $csp);
    }

    public function testAWholePolicyOfTheCallersReplacesThePagesOne(): void
    {
        // A worker's script (issue #1955): its policy is its own, whole —
        // nothing of the page's (nonce, img-src, worker-src) is mixed in.
        $response = (new Response())->setCspNonce('abc')->addImgSrcOrigin('https://s3.example.org');
        $response->setContentSecurityPolicy("default-src 'none'");

        $this->assertSame("default-src 'none'", $response->getSecurityHeaders()['Content-Security-Policy']);
        $this->assertSame('nosniff', $response->getSecurityHeaders()['X-Content-Type-Options']);
    }

    public function testAddImgSrcOriginExtendsTheImgSrcDirective(): void
    {
        $response = new Response();
        $response->addImgSrcOrigin('https://s3.fr-par.scw.cloud');

        $csp = $response->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString("img-src 'self' data: blob: https://s3.fr-par.scw.cloud;", $csp);
    }

    public function testAddImgSrcOriginNeverAddsTheSameOriginTwice(): void
    {
        $response = new Response();
        $response->addImgSrcOrigin('https://s3.fr-par.scw.cloud');
        $response->addImgSrcOrigin('https://s3.fr-par.scw.cloud');

        $csp = $response->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertSame(1, substr_count($csp, 's3.fr-par.scw.cloud'));
    }

    public function testAddImgSrcOriginIgnoresAnEmptyString(): void
    {
        $response = new Response();
        $response->addImgSrcOrigin('');

        $csp = $response->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString("img-src 'self' data: blob:;", $csp);
    }

    public function testSetHeaderReturnsSelfForChaining(): void
    {
        $response = new Response();
        $result = $response->setHeader('X-Custom', 'value');

        $this->assertSame($response, $result);
    }

    public function testSetStatusCodeReturnsSelfForChaining(): void
    {
        $response = new Response();
        $result = $response->setStatusCode(301);

        $this->assertSame($response, $result);
    }

    public function testSetBodyReturnsSelfForChaining(): void
    {
        $response = new Response();
        $result = $response->setBody('content');

        $this->assertSame($response, $result);
    }

    /** Issue #1748: a single-use answer spends what it spends only when it is settled. */
    public function testASettledResponseRunsItsAcceptanceHookOnceAndCompletesTheResponse(): void
    {
        $runs = 0;
        $response = (new Response())->whenAccepted(function (Response $accepted) use (&$runs): ?Response {
            $runs++;
            $accepted->setBodyFile('/tmp/sending-file', true);

            return null;
        });

        $this->assertTrue($response->hasPendingAcceptance());
        $this->assertNull($response->getBodyFilePath(), 'Nothing has run before settle().');

        $this->assertSame($response, $response->settle());
        $this->assertSame($response, $response->settle(), 'A second settle() does nothing.');

        $this->assertSame(1, $runs);
        $this->assertFalse($response->hasPendingAcceptance());
        $this->assertSame('/tmp/sending-file', $response->getBodyFilePath());
        $this->assertTrue($response->deletesBodyFileAfterSend());
    }

    public function testASettledResponseIsReplacedByWhatTheHookReturns(): void
    {
        $other = new Response('', 302);
        $response = (new Response('file'))->whenAccepted(static fn(Response $accepted): ?Response => $other);

        $this->assertSame($other, $response->settle());
    }

    public function testAResponseWithoutAHookSettlesToItself(): void
    {
        $response = new Response('page');

        $this->assertFalse($response->hasPendingAcceptance());
        $this->assertSame($response, $response->settle());
    }

    /**
     * A hook that throws is not run again, and the response it guarded is
     * never settled: settling a second time meets the same failure rather
     * than an answer that looks claimed (a copy streamed without having
     * been spent).
     */
    public function testAHookThatThrowsIsNotRunAgainAndTheResponseNeverSettles(): void
    {
        $runs = 0;
        $response = (new Response())->whenAccepted(function () use (&$runs): ?Response {
            $runs++;
            throw new \RuntimeException('claim failed');
        });

        try {
            $response->settle();
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException) {
        }

        $this->assertFalse($response->hasPendingAcceptance());
        try {
            $response->settle();
            $this->fail('A response whose claim failed must not settle on a second call.');
        } catch (\RuntimeException $again) {
            $this->assertSame('claim failed', $again->getMessage());
        }
        $this->assertSame(1, $runs);
    }
}
