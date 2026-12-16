<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Social\Meta;

use Modules\Social\Meta\StreamMetaTransport;
use PHPUnit\Framework\TestCase;
use Tests\Core\Http\HoldsToTransferBudget;

/**
 * The Meta Graph transport against a server dripping its headers (#1576):
 * its timeout bounds the whole call, and a call that ran out is no answer.
 */
final class StreamMetaTransportTransferBudgetTest extends TestCase
{
    use HoldsToTransferBudget;

    public function testTheTimeoutBoundsTheWholeCall(): void
    {
        $http = $this->slowServer();
        $transport = new StreamMetaTransport($http);

        $reply = $this->assertHeldToBudget(
            $http,
            (float) StreamMetaTransport::TIMEOUT_SECONDS,
            static fn () => $transport->postForm('https://graph.facebook.com/v21.0/123/feed', ['message' => 'x'])
        );

        $this->assertNull($reply);
    }
}
