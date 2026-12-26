<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Provider\Ovh;

use Modules\SosStaff\Provider\Ovh\OvhApiClient;
use Modules\SosStaff\Provider\Ovh\OvhApiException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OvhApiClientTest extends TestCase
{
    /**
     * A fake transport that answers GET /auth/time with a fixed server
     * time — since the client's signing timestamp is `time() + delta` and
     * delta is computed as `serverTime - time()`, this makes every
     * subsequent signed request's timestamp deterministically "1000000000"
     * regardless of the actual wall-clock time, so the resulting signature
     * can be hand-derived and asserted exactly.
     *
     * @param array<int, array{method: string, url: string, headers: array<string, string>, body: ?string}> $captured
     */
    private function fakeTransport(array &$captured, string $responseBody, int $status = 200): \Closure
    {
        return function (string $method, string $url, array $headers, ?string $body) use (&$captured, $responseBody, $status): array {
            if (str_ends_with($url, '/auth/time')) {
                return ['status' => 200, 'body' => '1000000000'];
            }
            $captured[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            return ['status' => $status, 'body' => $responseBody];
        };
    }

    public function testGetSignsRequestWithExpectedSignature(): void
    {
        $captured = [];
        $client = new OvhApiClient(
            applicationKey: 'testappkey',
            applicationSecret: 'testsecret',
            consumerKey: 'testconsumerkey',
            transport: $this->fakeTransport($captured, '["ba-1"]')
        );

        $result = $client->get('/telephony');

        $this->assertSame(['ba-1'], $result);
        $this->assertCount(1, $captured);
        $this->assertSame('GET', $captured[0]['method']);
        $this->assertSame('https://eu.api.ovh.com/1.0/telephony', $captured[0]['url']);
        $this->assertSame('testappkey', $captured[0]['headers']['X-Ovh-Application']);
        $this->assertSame('testconsumerkey', $captured[0]['headers']['X-Ovh-Consumer']);
        $this->assertSame('1000000000', $captured[0]['headers']['X-Ovh-Timestamp']);
        $this->assertSame(
            '$1$91ca36656ca3a489bec505204190d704ef0a429b',
            $captured[0]['headers']['X-Ovh-Signature']
        );
    }

    public function testPutSignsRequestBodyIntoSignature(): void
    {
        $captured = [];
        $client = new OvhApiClient(
            applicationKey: 'testappkey',
            applicationSecret: 'testsecret',
            consumerKey: 'testconsumerkey',
            transport: $this->fakeTransport($captured, '{}')
        );

        $client->put('/telephony/ba-123/line/0033100000000/options', [
            'forwardUnconditional' => true,
            'forwardUnconditionalNumber' => '+32470000000',
        ]);

        $this->assertCount(1, $captured);
        $this->assertSame('PUT', $captured[0]['method']);
        $this->assertSame(
            '{"forwardUnconditional":true,"forwardUnconditionalNumber":"+32470000000"}',
            $captured[0]['body']
        );
        $this->assertSame(
            '$1$f3fda39382bb53e3ac31e52907dcbefcd100148b',
            $captured[0]['headers']['X-Ovh-Signature']
        );
    }

    public function testGetThrowsWithoutConsumerKey(): void
    {
        $client = new OvhApiClient(
            applicationKey: 'testappkey',
            applicationSecret: 'testsecret',
            consumerKey: null,
            transport: fn() => ['status' => 200, 'body' => '{}']
        );

        $this->expectException(OvhApiException::class);
        $client->get('/telephony');
    }

    /**
     * OVH's own `message` is English ("Invalid signature") and
     * OvhApiException is a Core\Exception\UserFacingException, whose
     * message is shown to the admin verbatim — so the provider's words go
     * on $detail and the status code, which is short and safe, stays in the
     * sentence.
     */
    public function testHttpErrorStatusKeepsOvhsOwnWordsOutOfTheMessage(): void
    {
        $captured = [];
        $client = new OvhApiClient(
            applicationKey: 'testappkey',
            applicationSecret: 'testsecret',
            consumerKey: 'testconsumerkey',
            transport: $this->fakeTransport($captured, '{"message":"Invalid signature"}', 401)
        );

        try {
            $client->get('/telephony');
            self::fail('Expected an OvhApiException.');
        } catch (OvhApiException $e) {
            self::assertSame('Invalid signature', $e->detail);
            self::assertStringNotContainsString('Invalid signature', $e->getMessage());
            self::assertStringContainsString('HTTP 401', $e->getMessage());
        }
    }

    public function testRequestConsumerKeyDoesNotRequireExistingConsumerKey(): void
    {
        $client = new OvhApiClient(
            applicationKey: 'testappkey',
            applicationSecret: 'testsecret',
            consumerKey: null,
            transport: function (string $method, string $url, array $headers, ?string $body): array {
                $this->assertSame('POST', $method);
                $this->assertSame('https://eu.api.ovh.com/1.0/auth/credential', $url);
                $this->assertSame('testappkey', $headers['X-Ovh-Application']);
                $this->assertArrayNotHasKey('X-Ovh-Signature', $headers);
                $decoded = json_decode((string) $body, true);
                $this->assertSame([['method' => 'GET', 'path' => '/telephony*']], $decoded['accessRules']);
                return ['status' => 200, 'body' => '{"consumerKey":"newck","validationUrl":"https://ovh.example/auth/newck"}'];
            }
        );

        $result = $client->requestConsumerKey([['method' => 'GET', 'path' => '/telephony*']]);

        $this->assertSame('newck', $result['consumerKey']);
        $this->assertSame('https://ovh.example/auth/newck', $result['validationUrl']);
    }

    /**
     * Issue #2120: OVH answers 400 « Redirection should be a valid URI » to
     * an empty `redirection`, and 200 to the same request without it. The
     * double below does the same, so the old body would fail here.
     */
    public function testRequestConsumerKeyWithoutAReturnAddressSendsNoRedirectionField(): void
    {
        $sent = [];
        $rules = [['method' => 'GET', 'path' => '/telephony*']];

        $result = $this->clientRefusingAnEmptyRedirection($sent)->requestConsumerKey($rules);

        self::assertSame(['accessRules' => $rules], $sent['body']);
        self::assertSame(
            ['Content-Type' => 'application/json', 'X-Ovh-Application' => 'testappkey'],
            $sent['headers']
        );
        self::assertSame('newck', $result['consumerKey']);
    }

    public function testAnEmptyReturnAddressIsNotSentEither(): void
    {
        $sent = [];

        $this->clientRefusingAnEmptyRedirection($sent)->requestConsumerKey([], '');

        self::assertArrayNotHasKey('redirection', $sent['body']);
    }

    public function testAGivenReturnAddressIsSent(): void
    {
        $sent = [];

        $this->clientRefusingAnEmptyRedirection($sent)->requestConsumerKey([], 'https://unite.example.test/config/sos');

        self::assertSame('https://unite.example.test/config/sos', $sent['body']['redirection']);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function refusedConsumerKeyStatuses(): iterable
    {
        yield 'invalid request' => [400, "jugé la demande d'autorisation invalide (erreur HTTP 400)"];
        yield 'unauthorised' => [401, "n'a pas accepté l'Application Key (erreur HTTP 401)"];
        yield 'forbidden' => [403, "n'a pas accepté l'Application Key (erreur HTTP 403)"];
        yield 'throttled' => [429, 'limite temporairement les demandes (erreur HTTP 429)'];
        yield 'OVH down' => [503, 'rencontre une panne (erreur HTTP 503)'];
        yield 'anything else' => [418, "L'API OVH a refusé la requête (erreur HTTP 418)"];
    }

    #[DataProvider('refusedConsumerKeyStatuses')]
    public function testARefusedConsumerKeyIsExplainedForThatStep(int $status, string $expected): void
    {
        $captured = [];
        $client = new OvhApiClient(
            'testappkey',
            'testsecret',
            transport: $this->fakeTransport(
                $captured,
                '{"class":"Client::BadRequest","message":"Rejected for someone@example.test"}',
                $status
            )
        );

        try {
            $client->requestConsumerKey([]);
            self::fail('Expected an OvhApiException.');
        } catch (OvhApiException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertStringNotContainsString('someone@example.test', $e->getMessage());
            self::assertSame($status, $e->httpStatus);
            self::assertSame('Client::BadRequest', $e->errorCode);
            self::assertSame('Rejected for someone@example.test', $e->detail);
        }
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function refusalCodes(): iterable
    {
        yield 'errorCode first' => ['{"errorCode":"INVALID_KEY","class":"Client::Forbidden"}', 'INVALID_KEY'];
        yield 'a key is not a code' => ['{"errorCode":"a1B2c3D4e5F6g7H8"}', null];
        yield 'an address is not a code' => ['{"errorCode":"someone@example.test"}', null];
        yield 'a link is not a code' => ['{"class":"https://ovh.example.test/auth/x"}', null];
        yield 'too long' => ['{"errorCode":"' . str_repeat('A', 65) . '"}', null];
        yield 'not a string' => ['{"errorCode":["INVALID_KEY"]}', null];
        yield 'not JSON' => ['<html>Bad gateway</html>', null];
    }

    #[DataProvider('refusalCodes')]
    public function testOnlySomethingShapedLikeACodeIsKeptAsTheErrorCode(string $body, ?string $expected): void
    {
        $captured = [];
        $client = new OvhApiClient('testappkey', 'testsecret', transport: $this->fakeTransport($captured, $body, 400));

        try {
            $client->requestConsumerKey([]);
            self::fail('Expected an OvhApiException.');
        } catch (OvhApiException $e) {
            self::assertSame($expected, $e->errorCode);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incompleteAnswers(): iterable
    {
        yield 'no key' => ['{"validationUrl":"https://ovh.example.test/auth/x"}'];
        yield 'no link' => ['{"consumerKey":"newck"}'];
        yield 'empty' => [''];
    }

    #[DataProvider('incompleteAnswers')]
    public function testASuccessWithoutBothTheKeyAndTheLinkIsAFailure(string $body): void
    {
        $captured = [];
        $client = new OvhApiClient('testappkey', 'testsecret', transport: $this->fakeTransport($captured, $body));

        $this->expectException(OvhApiException::class);
        $this->expectExceptionMessage("La réponse d'OVH est incomplète");

        $client->requestConsumerKey([]);
    }

    /**
     * @param array<string, mixed> $sent what the client put on the wire
     */
    private function clientRefusingAnEmptyRedirection(array &$sent): OvhApiClient
    {
        return new OvhApiClient(
            'testappkey',
            'testsecret',
            transport: function (string $method, string $url, array $headers, ?string $body) use (&$sent): array {
                $sent = ['headers' => $headers, 'body' => json_decode((string) $body, true)];
                if (($sent['body']['redirection'] ?? null) === '') {
                    return ['status' => 400, 'body' => '{"message":"Redirection should be a valid URI"}'];
                }

                return [
                    'status' => 200,
                    'body' => '{"consumerKey":"newck","validationUrl":"https://ovh.example.test/auth/newck"}',
                ];
            }
        );
    }

    public function testGetPropagatesEmptyBodyIntoSignature(): void
    {
        $captured = [];
        $client = new OvhApiClient(
            applicationKey: 'a',
            applicationSecret: 'b',
            consumerKey: 'c',
            transport: $this->fakeTransport($captured, '{}')
        );

        $client->get('/telephony');

        $this->assertNull($captured[0]['body']);
    }
}
