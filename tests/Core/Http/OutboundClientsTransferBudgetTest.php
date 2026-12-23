<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\ExternalSource\StreamPageFetcher;
use Core\Geo\GeocodingService;
use Core\Geo\GeoPoint;
use Core\Geo\RoutingService;
use Core\Http\BoundedHttpClient;
use Core\Maintenance\GitHubReleaseClient;
use Core\Maintenance\Health\Security\HttpReferenceSource;
use Core\Maintenance\Health\Security\ReferenceSourceUnavailable;
use Core\Maintenance\Task\InstallUpdateHandler;
use Core\Maintenance\UpdateException;
use Core\Statistics\StreamStatisticsTransport;
use Core\Support\Ticket\StreamArchiveTransport;
use PHPUnit\Framework\TestCase;

/**
 * One test per core outbound client (#1576): each one, against a server
 * dripping its headers, returns within a second of the timeout it
 * announces, and reports the failure its own way. The module clients
 * (LLM, Meta, federal fees) have the same test in their module's tree.
 */
final class OutboundClientsTransferBudgetTest extends TestCase
{
    use HoldsToTransferBudget;

    public function testStatisticsTransport(): void
    {
        $http = $this->slowServer();
        $transport = new StreamStatisticsTransport($http);

        $response = $this->assertHeldToBudget(
            $http,
            (float) StreamStatisticsTransport::TOTAL_TIMEOUT_SECONDS,
            static fn () => $transport->post('https://stats.example/api', '{}', 'token', 'ScoutMagic')
        );

        $this->assertSame('unreachable', $response->errorMessage);
        $this->assertFalse($response->isSuccessful());
    }

    public function testSupportArchiveTransport(): void
    {
        $http = $this->slowServer();
        $transport = new StreamArchiveTransport($http);

        $response = $this->assertHeldToBudget(
            $http,
            (float) StreamArchiveTransport::TOTAL_TIMEOUT_SECONDS,
            static fn () => $transport->postArchive('https://support.example/archive', 'PK', 'token', 'ScoutMagic')
        );

        $this->assertSame('unreachable', $response->errorMessage);
    }

    public function testExternalSourcePageFetcher(): void
    {
        $http = $this->slowServer();
        $fetcher = new StreamPageFetcher($http);

        $page = $this->assertHeldToBudget(
            $http,
            (float) StreamPageFetcher::TIMEOUT_SECONDS,
            static fn () => $fetcher->fetch('https://www.lesscouts.be/')
        );

        $this->assertSame(0, $page->status);
        $this->assertNotNull($page->error);
    }

    public function testSecurityReferenceSource(): void
    {
        $http = $this->slowServer();
        $source = new HttpReferenceSource($http);

        $this->assertHeldToBudget(
            $http,
            (float) HttpReferenceSource::TIMEOUT_SECONDS,
            function () use ($source): void {
                try {
                    $source->phpBranches();
                    $this->fail('A source that never answered must be unavailable.');
                } catch (ReferenceSourceUnavailable) {
                }
            }
        );
    }

    public function testGeocodingService(): void
    {
        $http = $this->slowServer();
        $service = new GeocodingService('', $http);

        $result = $this->assertHeldToBudget(
            $http,
            (float) GeocodingService::TIMEOUT,
            static fn () => $service->geocodeLine('Rue de la Loi 16, 1000 Bruxelles')
        );

        $this->assertTrue($result->isUnavailable());
    }

    public function testRoutingService(): void
    {
        $http = $this->slowServer();
        $service = new RoutingService('', null, $http);

        $seconds = $this->assertHeldToBudget(
            $http,
            (float) RoutingService::TIMEOUT,
            static fn () => $service->drivingSeconds(new GeoPoint(50.85, 4.35), new GeoPoint(50.46, 3.95))
        );

        $this->assertNull($seconds);
    }

    public function testGitHubReleaseClient(): void
    {
        $http = $this->slowServer();
        $client = new GitHubReleaseClient('owner', 'repo', $http);

        $this->assertHeldToBudget(
            $http,
            (float) GitHubReleaseClient::TIMEOUT,
            function () use ($client): void {
                try {
                    $client->getLatestRelease();
                    $this->fail('An API that never answered must be an update error.');
                } catch (UpdateException) {
                }
            }
        );
    }

    /**
     * The download and its HEAD probe announce different budgets: a HEAD
     * carries no body, so it gets far less than a real artifact.
     */
    public function testUpdateDownloader(): void
    {
        foreach (
            [
                'HEAD' => InstallUpdateHandler::HEAD_TIMEOUT_SECONDS,
                'GET' => InstallUpdateHandler::DOWNLOAD_TIMEOUT_SECONDS,
            ] as $method => $announced
        ) {
            $http = $this->slowServer();
            $handler = new class ($http) extends InstallUpdateHandler {
                use \Tests\Support\PublishesTheDownloadedDigest;
                public function __construct(private readonly BoundedHttpClient $http)
                {
                }

                /** @return array{0: string|false, 1: array<int, string>} */
                public function request(string $url, string $method): array
                {
                    return $this->performHttpRequest($url, $method);
                }

                protected function httpClient(): BoundedHttpClient
                {
                    return $this->http;
                }
            };

            [$body, $headers] = $this->assertHeldToBudget(
                $http,
                (float) $announced,
                static fn () => $handler->request('https://api.github.com/repos/o/r/zipball/v1', $method)
            );

            $this->assertFalse($body, $method);
            $this->assertSame([], $headers, $method);
        }
    }
}
