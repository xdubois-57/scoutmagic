<?php

declare(strict_types=1);

namespace Tests\Core\Journal;

use Core\Journal\JournalTextRedaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JournalTextRedactionTest extends TestCase
{
    public function testAPdoErrorKeepsItsCodesAndLosesTheValue(): void
    {
        $message = "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Dupont-Jean-2014' "
            . "for key 'members.uniq_name'";

        $this->assertSame(
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[valeur]' "
            . "for key 'members.uniq_name'",
            JournalTextRedaction::redact($message)
        );
    }

    public function testAPdoErrorQuotingAnAddressLosesIt(): void
    {
        $redacted = JournalTextRedaction::redact(
            "SQLSTATE[HY000]: General error: 1366 Incorrect string value: 'jean.dupont@example.be' for column "
            . '`app`.`members`.`email` at row 1'
        );

        $this->assertStringNotContainsString('dupont', $redacted);
        $this->assertStringContainsString('SQLSTATE[HY000]: General error: 1366', $redacted);
        $this->assertStringContainsString('`app`.`members`.`email`', $redacted);
    }

    public function testAnAccessDeniedKeepsWhetherAPasswordWasUsed(): void
    {
        $message = "SQLSTATE[HY000] [1045] Access denied for user 'scout'@'localhost' (using password: YES)";

        $this->assertSame($message, JournalTextRedaction::redact($message));
    }

    public function testACurlErrorKeepsTheHostAndTheParameterNameButNotTheKey(): void
    {
        $redacted = JournalTextRedaction::redact(
            'cURL error 28: Operation timed out after 30001 milliseconds (see '
            . 'https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://generativelanguage.googleapis.com'
            . '/v1beta/models/gemini:generateContent?key=AIzaSyA1b2C3d4E5f6G7h8I9j0KlMnOpQrStUv&alt=sse'
        );

        $this->assertStringNotContainsString('AIzaSy', $redacted);
        $this->assertStringContainsString('cURL error 28', $redacted);
        $this->assertStringContainsString(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini:generateContent?key=…&alt=…',
            $redacted
        );
    }

    public function testAUrlLosesItsCredentialsTokenSegmentAndFragment(): void
    {
        $this->assertSame(
            'Could not fetch https://[identifiants]@example.com/calendar/feed/personal/….',
            JournalTextRedaction::redact(
                'Could not fetch https://admin:hunter2@example.com/calendar/feed/personal/'
                . '9f8e7d6c5b4a39281706f5e4d3c2b1a0.ics#top.'
            )
        );
    }

    public function testAUrlEscapedInsideAJsonBodyLosesItsCredentialsAndStaysValidJson(): void
    {
        $body = '{"url":"https:\\/\\/user:pa55!@api.example.be\\/v1\\/chat?key=abc","code":"x"}';

        $redacted = JournalTextRedaction::redact($body);

        $this->assertSame(
            '{"url":"https:\\/\\/[identifiants]@api.example.be\\/v1\\/chat?key=…","code":"x"}',
            $redacted
        );
        $this->assertNotNull(json_decode($redacted));
    }

    public function testAQueryValueLosesWhatFollowsASemicolonButAnAmpersandStillSeparates(): void
    {
        $this->assertSame('https://example.be/?key=…', JournalTextRedaction::redact('https://example.be/?key=abc;def'));
        $this->assertSame(
            'https://example.be/?key=…&alt=…',
            JournalTextRedaction::redact('https://example.be/?key=abc&alt=sse')
        );
    }

    public function testAQuotedSecretIsMaskedWholeWithItsSpacesCommasAndEscapedQuotes(): void
    {
        $this->assertSame(
            '{"client_secret":"[secret]","code":"invalid_client"}',
            JournalTextRedaction::redact('{"client_secret":"my old, pass phrase \\" here","code":"invalid_client"}')
        );
        $this->assertSame("password: '[secret]' refused", JournalTextRedaction::redact("password: 'two words' refused"));
        $this->assertSame('token="[secret]"', JournalTextRedaction::redact('token="cut short, inside'));
    }

    public function testAnObjectUnderAFreeTextKeyIsRedactedAsJsonWouldEncodeIt(): void
    {
        $serializable = new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return 'refused for jean@example.be';
            }
        };
        $throwing = new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('jean@example.be');
            }
        };

        $this->assertSame(
            [
                'error' => ['message' => '[adresse]', 'code' => 7],
                'reason' => 'refused for [adresse]',
                'detail' => JournalTextRedaction::MARKER,
                'nested' => ['failure' => ['inner' => '[adresse]']],
            ],
            JournalTextRedaction::redactContext([
                'error' => (object) ['message' => 'jean@example.be', 'code' => 7],
                'reason' => $serializable,
                'detail' => $throwing,
                'nested' => ['failure' => (object) ['inner' => 'jean@example.be']],
            ])
        );
    }

    public function testAProviderBodyLosesTheEchoedKeyAndTheAddressButKeepsItsCode(): void
    {
        $body = 'HTTP 401: {"error":{"message":"Incorrect API key provided: sk-proj-abc1****************xyz9. '
            . 'Account owner marie.durand@gmail.com.","type":"invalid_request_error","param":null,'
            . '"code":"invalid_api_key"},"api_key":"mst-7hQ2kLp9XzT4vB8nR1sW6yU3"}';

        $redacted = JournalTextRedaction::redact($body);

        $this->assertStringNotContainsString('sk-proj', $redacted);
        $this->assertStringNotContainsString('xyz9', $redacted);
        $this->assertStringNotContainsString('marie', $redacted);
        $this->assertStringNotContainsString('7hQ2kLp9', $redacted);
        $this->assertStringContainsString('HTTP 401', $redacted);
        $this->assertStringContainsString('"code":"invalid_api_key"', $redacted);
        $this->assertStringContainsString('"api_key":"[secret]"', $redacted);
        $this->assertStringContainsString('[adresse]', $redacted);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function secrets(): iterable
    {
        yield 'bearer' => ['Authorization: Bearer ya29.a0AfH6SMBx3k9Lq-Zp7Rt2Vw5Yb8Nc', 'ya29'];
        yield 'named value' => ['refused: client_secret=Zx9Qw8Er7Ty6 for client', 'Zx9Qw8'];
        yield 'quoted named value' => ["password: 'hunter2-long'", 'hunter2'];
        yield 'quoted value with a space' => ['{"client_secret":"abc def"}', 'def'];
        yield 'quoted value with a comma' => ['{"password":"abc,def"}', 'def'];
        yield 'long hex' => ['session 3f2a1b9c8d7e6f5a4b3c2d1e0f9a8b7c expired', '3f2a1b9c'];
        yield 'base64' => ['Data: dGhpcyBpcyBhIHNlY3JldCBrZXkgdmFsdWUgMTIzNDU2Nzg5MA== end', 'dGhpcy'];
        yield 'random key' => ['provider key 7hQ2kLp9XzT4vB8nR1sW6yU3aB5cD7eF refused', '7hQ2kLp9'];
        yield 'random key in a path' => ['/v1/keys/7hQ2kLp9XzT4vB8nR1sW6yU3aB5cD7eF/revoke', '7hQ2kLp9'];
        yield 'github token' => ['token ghp_abcdefghijklmnopqrstuvwxyz0123456789 refused', 'ghp_'];
        yield 'jwt' => ['jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig refused', 'eyJhbG'];
        yield 'query value' => ['GET /reset?token=abc&email=x%40y.be failed', 'abc'];
        yield 'address' => ['SMTP Error: 550 5.1.1 <famille@exämple.be>: Recipient address rejected', 'famille'];
    }

    #[DataProvider('secrets')]
    public function testASecretIsMasked(string $text, string $secretPart): void
    {
        $this->assertStringNotContainsString($secretPart, JournalTextRedaction::redact($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function diagnostics(): iterable
    {
        yield 'path' => ['Failed at /var/www/scoutmagic/modules/finance/src/Service/ReceiptMatchingService.php:120'];
        yield 'event type' => ['storage_location_folder_attach_failed'];
        yield 'class' => ['Modules\LlmConnector\Api\LlmException: HTTP 503 Service Unavailable'];
        yield 'oauth error' => ['Google API: invalid_grant (Token has been expired or revoked.)'];
        yield 'smtp' => ['SMTP connect() failed. 535 5.7.8 Username and Password not accepted'];
        yield 'host' => ['Could not resolve host: smtp.example.be (see https://curl.se/libcurl/c/libcurl-errors.html)'];
        yield 'backup name' => ['backup_20261206_123456_full_site.zip could not be written'];
    }

    #[DataProvider('diagnostics')]
    public function testADiagnosticWithoutSecretIsLeftAsItIs(string $text): void
    {
        $this->assertSame($text, JournalTextRedaction::redact($text));
    }

    public function testTheLengthIsBoundedByCharacters(): void
    {
        $this->assertSame('ééééééééé…', JournalTextRedaction::redact(str_repeat('é', 2000), 10));
        $this->assertSame(JournalTextRedaction::MAX_LENGTH, mb_strlen(JournalTextRedaction::redact(str_repeat('a ', 5000))));
    }

    public function testInvalidUtf8IsMadeValidAndStillRedacted(): void
    {
        $redacted = JournalTextRedaction::redact("Relay said \xff\xfe to jean@example.be");

        $this->assertTrue(mb_check_encoding($redacted, 'UTF-8'));
        $this->assertStringContainsString('Relay said', $redacted);
        $this->assertStringNotContainsString('jean', $redacted);
        $this->assertNotFalse(json_encode(['error' => $redacted]));
    }

    public function testAHugeSubjectNeverThrowsAndNeverComesBackUnredacted(): void
    {
        $text = str_repeat('a@', 200000) . 'b.be ' . str_repeat('x', 300000);

        $redacted = JournalTextRedaction::redact($text);

        $this->assertLessThanOrEqual(JournalTextRedaction::MAX_LENGTH, mb_strlen($redacted));
    }

    public function testFreeTextKeys(): void
    {
        foreach (['error', 'errors', 'reason', 'detail', 'message', 'cause', 'exception', 'body', 'rollback_error',
            'error_detail', 'refusal_reason', 'first_failure', 'response_body', 'sdk_error', 'Error'] as $key) {
            $this->assertTrue(JournalTextRedaction::isFreeTextKey($key), $key);
        }
        foreach (['error_code', 'error_class', 'message_id', 'mailbox_address', 'sha256', 'board_id', 0, 1] as $key) {
            $this->assertFalse(JournalTextRedaction::isFreeTextKey($key), (string) $key);
        }
    }

    public function testRedactContextDescendsUnderAFreeTextKeyOnly(): void
    {
        $context = [
            'board_id' => 3,
            'mailbox_address' => 'boite@unite.be',
            'sha256' => str_repeat('ab', 32),
            'error' => 'refused for jean@example.be',
            'errors' => ['first' => 'jean@example.be', 'count' => 2],
            'nested' => ['reason' => 'token=abcdef'],
            'exception' => new \RuntimeException('Duplicate entry \'Dupont\' for key \'x\''),
        ];

        $this->assertEquals(
            [
                'board_id' => 3,
                'mailbox_address' => 'boite@unite.be',
                'sha256' => str_repeat('ab', 32),
                'error' => 'refused for [adresse]',
                'errors' => ['first' => '[adresse]', 'count' => 2],
                'nested' => ['reason' => 'token=[secret]'],
                'exception' => 'RuntimeException: Duplicate entry \'[valeur]\' for key \'x\'',
            ],
            JournalTextRedaction::redactContext($context)
        );
    }

    public function testKeysBeneathAFreeTextKeyAreRedactedButTheContextsOwnKeysAreNot(): void
    {
        $redacted = JournalTextRedaction::redactContext([
            'jean@example.be' => 'kept: a developer-chosen key',
            'error' => (object) ['jean@example.be' => 'refus', 'marie@example.be' => 'refus'],
            'details' => ['paul@example.be' => ['luc@example.be' => 1]],
        ]);

        $encoded = (string) json_encode($redacted);
        $this->assertArrayHasKey('jean@example.be', $redacted);
        $this->assertIsArray($redacted['error']);
        $this->assertCount(2, $redacted['error']);
        $this->assertStringNotContainsString('marie@example.be', $encoded);
        $this->assertStringNotContainsString('paul@example.be', $encoded);
        $this->assertStringNotContainsString('luc@example.be', $encoded);
        $this->assertSame(1, substr_count($encoded, 'jean@example.be'));
    }

    public function testASecretNamePrefixedWithAnUnderscoreIsStillASecretName(): void
    {
        $redacted = JournalTextRedaction::redact('DB_PASSWORD=hunter2 MAILGUN_API_KEY=key-3a9f2b mypassword=visible');

        $this->assertStringNotContainsString('hunter2', $redacted);
        $this->assertStringNotContainsString('key-3a9f2b', $redacted);
        $this->assertStringContainsString('DB_PASSWORD=', $redacted);
        $this->assertStringContainsString('mypassword=visible', $redacted);
    }
}
