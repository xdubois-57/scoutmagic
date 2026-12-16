<?php

declare(strict_types=1);

namespace Tests\Core\Storage\Location\Diagnostics;

use Core\Storage\Location\Diagnostics\ObjectStorageErrorExplainer;
use Core\Storage\Location\StorageLocationException;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmResponse;
use PHPUnit\Framework\TestCase;

class ObjectStorageErrorExplainerTest extends TestCase
{
    public function testIsAvailableIsFalseWithoutAConnector(): void
    {
        $service = new ObjectStorageErrorExplainer();

        $this->assertFalse($service->isAvailable());
    }

    public function testIsAvailableReflectsTheConnectorsOwnAvailability(): void
    {
        $llmConnector = $this->createStub(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(false);
        $service = new ObjectStorageErrorExplainer($llmConnector);

        $this->assertFalse($service->isAvailable());
    }

    public function testExplainThrowsWhenUnavailable(): void
    {
        $service = new ObjectStorageErrorExplainer();

        $this->expectException(StorageLocationException::class);
        $service->explain('scaleway', 'https://s3.fr-par.scw.cloud', 'fr-par', 'bucket', 'AK123', 18, '403 Forbidden');
    }

    public function testExplainPassesTheSecretKeyLengthOnlyNeverASecretValue(): void
    {
        // explain()'s signature has no $secretKey parameter at all — only
        // $secretKeyLength — so there is no code path through which the
        // actual secret could reach the prompt; this asserts the length
        // note is what the model actually receives in its place.
        $llmConnector = $this->createMock(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->expects($this->once())->method('complete')->with($this->callback(function ($request) {
            $this->assertStringContainsString('longueur : 15', $request->prompt);
            $this->assertStringContainsString('scaleway', $request->prompt);
            return true;
        }))->willReturn(new LlmResponse('Diagnostic.', null, 5, 5));
        $service = new ObjectStorageErrorExplainer($llmConnector);

        $result = $service->explain(
            'scaleway', 'https://scoutmagic.s3.fr-par.scw.cloud', 'fr-par', 'scoutmagic', 'AK123', 15, '403 Forbidden'
        );

        $this->assertSame('Diagnostic.', $result);
    }

    public function testExplainWrapsAnLlmFailureAsAStorageLocationException(): void
    {
        $llmConnector = $this->createStub(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('complete')->willThrowException(new LlmException('Provider timeout.'));
        $service = new ObjectStorageErrorExplainer($llmConnector);

        $this->expectException(StorageLocationException::class);
        $service->explain('custom', 'https://example.com', '', 'bucket', 'AK', 10, 'error');
    }

    /**
     * One third party's error text explaining another's: this used to append
     * the AI provider's own HTTP body onto the gallery configuration page.
     */
    public function testTheLlmFailuresTextNeverReachesTheStorageLocationExceptionsOwnMessage(): void
    {
        $technical = new LlmException('HTTP 429 — {"error":{"message":"rate_limit_exceeded for org-abc"}}');
        $llmConnector = $this->createStub(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->method('complete')->willThrowException($technical);
        $service = new ObjectStorageErrorExplainer($llmConnector);

        try {
            $service->explain('custom', 'https://example.com', '', 'bucket', 'AK', 10, 'error');
            self::fail('Expected a StorageLocationException.');
        } catch (StorageLocationException $e) {
            self::assertStringNotContainsString('rate_limit_exceeded', $e->getMessage());
            self::assertStringNotContainsString('HTTP 429', $e->getMessage());
            self::assertSame($technical, $e->getPrevious());
        }
    }

    /**
     * Issue #1586: the access key ID is half a credential and names the
     * account at the storage provider. Its first four characters and its
     * length go to the model; the ID itself never does, not even inside
     * the provider's own message.
     */
    public function testThePromptCarriesAPrefixOfTheAccessKeyIdAndNeverTheWholeId(): void
    {
        $accessKey = 'SCWQ7ZK2M4XN8B5R1TPA';
        $prompt = $this->promptFor(
            $accessKey,
            'Identifiants refusés pour ' . $accessKey . '.',
            'InvalidAccessKeyId: Credential=' . strtolower($accessKey) . '/20261216/fr-par/s3/aws4_request'
        );

        $this->assertStringContainsString('Access key : SCWQ… (20 caractères)', $prompt);
        $this->assertStringNotContainsStringIgnoringCase($accessKey, $prompt);
        $this->assertStringContainsString('Credential=[identifiant de clé masqué]/20261216', $prompt);
        $this->assertStringContainsString('Identifiants refusés pour [identifiant de clé masqué].', $prompt);
    }

    public function testAShortAccessKeyIdSendsItsLengthAlone(): void
    {
        $prompt = $this->promptFor('AK12345', '403 Forbidden', null);

        $this->assertStringContainsString('Access key : (non transmis — longueur : 7 caractères)', $prompt);
        $this->assertStringNotContainsString('AK12', $prompt);
    }

    public function testAnEmptyAccessKeyIdIsSaidToBeEmpty(): void
    {
        $this->assertSame('(vide)', ObjectStorageErrorExplainer::describeAccessKey('  '));
    }

    private function promptFor(string $accessKey, string $summary, ?string $technical): string
    {
        $prompt = '';
        $llmConnector = $this->createMock(LlmConnectorInterface::class);
        $llmConnector->method('isAvailable')->willReturn(true);
        $llmConnector->expects($this->once())->method('complete')->with($this->callback(
            static function ($request) use (&$prompt): bool {
                $prompt = $request->prompt;
                return true;
            }
        ))->willReturn(new LlmResponse('Diagnostic.', null, 5, 5));

        (new ObjectStorageErrorExplainer($llmConnector))->explain(
            'scaleway', 'https://s3.fr-par.scw.cloud', 'fr-par', 'bucket', $accessKey, 40, $summary, $technical
        );

        return $prompt;
    }
}
