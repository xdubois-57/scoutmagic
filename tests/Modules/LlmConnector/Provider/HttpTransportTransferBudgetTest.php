<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\LlmConnector\Provider;

use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Provider\HttpTransport;
use PHPUnit\Framework\TestCase;
use Tests\Core\Http\HoldsToTransferBudget;

/**
 * The provider transport against a server dripping its headers (#1576):
 * the provider's own timeout bounds the whole call, and running out of it
 * is the "did not answer in time" error, not "unreachable".
 */
final class HttpTransportTransferBudgetTest extends TestCase
{
    use HoldsToTransferBudget;

    public function testTheProviderTimeoutBoundsTheWholeCall(): void
    {
        $http = $this->slowServer();
        $transport = new HttpTransport($http);

        $this->assertHeldToBudget(
            $http,
            30.0,
            function () use ($transport): void {
                try {
                    $transport->getJson('https://api.provider.example/v1/models', [], 30);
                    $this->fail('A provider that never answered must time out.');
                } catch (LlmException $e) {
                    $this->assertSame(LlmException::TIMEOUT, $e->getCode());
                }
            }
        );
    }
}
