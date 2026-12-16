<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Fees\Service;

use Core\Config\SettingService;
use Core\Http\BoundedHttpClient;
use Core\Journal\JournalService;
use Modules\Fees\Service\FederalScaleLookupService;
use PHPUnit\Framework\TestCase;
use Tests\Core\Http\HoldsToTransferBudget;

/**
 * The federation page fetch against a server dripping its headers (#1576):
 * its timeout bounds the whole call, and a page that never came is no page.
 */
final class FederalScaleLookupTransferBudgetTest extends TestCase
{
    use HoldsToTransferBudget;

    public function testTheTimeoutBoundsTheWholeFetch(): void
    {
        $http = $this->slowServer();
        $service = new class ($http, $this->createStub(SettingService::class), $this->createStub(JournalService::class))
            extends FederalScaleLookupService {
            public function __construct(
                private readonly BoundedHttpClient $http,
                SettingService $settings,
                JournalService $journal
            ) {
                parent::__construct(null, $settings, $journal);
            }

            public function page(string $url): ?string
            {
                return $this->requestPage($url);
            }

            protected function httpClient(): BoundedHttpClient
            {
                return $this->http;
            }
        };

        $page = $this->assertHeldToBudget(
            $http,
            (float) FederalScaleLookupService::FETCH_TIMEOUT_SECONDS,
            static fn () => $service->page(FederalScaleLookupService::DEFAULT_URL)
        );

        $this->assertNull($page);
    }
}
