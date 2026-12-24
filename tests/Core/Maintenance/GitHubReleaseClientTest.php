<?php

declare(strict_types=1);

namespace Tests\Core\Maintenance;

use Core\Maintenance\GitHubReleaseClient;
use PHPUnit\Framework\TestCase;

/**
 * Only selectZipAssetUrl() is covered here — the rest of
 * GitHubReleaseClient makes a real network call with no injectable
 * transport, so it isn't unit-testable without hitting the network. This
 * is the piece that actually had the bug: scripts/release.sh publishes
 * bootstrap.php as a second release asset, and GitHub does not preserve
 * upload order in the assets array (observed: it sorts alphabetically,
 * landing bootstrap.php before the release zip at assets[0]) — picking
 * assets[0] unconditionally silently offered bootstrap.php itself as the
 * "update" download, which every live install's Configuration >
 * Maintenance update check and the auto-update webhook both go through.
 */
class GitHubReleaseClientTest extends TestCase
{
    public function testSelectsZipRegardlessOfPositionInAssetsArray(): void
    {
        $assets = [
            ['name' => 'bootstrap.php', 'browser_download_url' => 'https://example.com/bootstrap.php'],
            ['name' => 'release-v1.0.1.zip', 'browser_download_url' => 'https://example.com/release-v1.0.1.zip'],
        ];

        $this->assertSame(
            'https://example.com/release-v1.0.1.zip',
            GitHubReleaseClient::selectZipAssetUrl($assets)
        );
    }

    public function testFindsZipEvenWhenListedFirst(): void
    {
        $assets = [
            ['name' => 'release-v1.0.1.zip', 'browser_download_url' => 'https://example.com/release-v1.0.1.zip'],
            ['name' => 'bootstrap.php', 'browser_download_url' => 'https://example.com/bootstrap.php'],
        ];

        $this->assertSame(
            'https://example.com/release-v1.0.1.zip',
            GitHubReleaseClient::selectZipAssetUrl($assets)
        );
    }

    public function testReturnsNullWhenNoZipNamedAssetPresent(): void
    {
        $assets = [
            ['name' => 'bootstrap.php', 'browser_download_url' => 'https://example.com/bootstrap.php'],
        ];

        $this->assertNull(GitHubReleaseClient::selectZipAssetUrl($assets));
    }

    public function testReturnsNullForEmptyAssetsArray(): void
    {
        $this->assertNull(GitHubReleaseClient::selectZipAssetUrl([]));
    }

    public function testIgnoresMalformedAssetEntries(): void
    {
        $assets = [
            'not-an-array',
            ['name' => 'release-v1.0.1.zip', 'browser_download_url' => 'https://example.com/release-v1.0.1.zip'],
        ];

        $this->assertSame(
            'https://example.com/release-v1.0.1.zip',
            GitHubReleaseClient::selectZipAssetUrl($assets)
        );
    }

    public function testMatchIsCaseInsensitive(): void
    {
        $assets = [
            ['name' => 'Release-V1.0.1.ZIP', 'browser_download_url' => 'https://example.com/release-v1.0.1.zip'],
        ];

        $this->assertSame(
            'https://example.com/release-v1.0.1.zip',
            GitHubReleaseClient::selectZipAssetUrl($assets)
        );
    }

    /**
     * Issue #2044: the digest an update compares the archive with is the
     * one of the asset named exactly, in `sha256:` form — never another
     * asset's, never a guess.
     */
    public function testTheDigestIsTheNamedAssetsAndOnlyASha256One(): void
    {
        $release = ['assets' => [
            ['name' => 'bootstrap.php', 'digest' => 'sha256:' . str_repeat('b', 64)],
            ['name' => 'release-v1.3.0.zip', 'digest' => 'sha256:' . str_repeat('C', 64)],
            ['name' => 'old.zip'],
            ['name' => 'md5.zip', 'digest' => 'md5:' . str_repeat('d', 32)],
            ['name' => 'short.zip', 'digest' => 'sha256:abc'],
        ]];

        $this->assertSame(str_repeat('c', 64), GitHubReleaseClient::digestOfAsset($release, 'release-v1.3.0.zip'));
        $this->assertNull(GitHubReleaseClient::digestOfAsset($release, 'old.zip'));
        $this->assertNull(GitHubReleaseClient::digestOfAsset($release, 'md5.zip'));
        $this->assertNull(GitHubReleaseClient::digestOfAsset($release, 'short.zip'));
        $this->assertNull(GitHubReleaseClient::digestOfAsset($release, 'Release-v1.3.0.zip'));
        $this->assertNull(GitHubReleaseClient::digestOfAsset([], 'release-v1.3.0.zip'));
    }

    /**
     * Only an asset that exists without a usable digest reads as « no
     * digest », the answer the update refuses. A release or an asset no
     * longer listed is a missing artifact (`dev-latest` is recreated by
     * every build), and a body that is not a release is an unreadable API:
     * neither may be taken for a refusal (review of #2058).
     *
     * @return array<string, array{string, string, ?class-string<\Throwable>, ?string}>
     */
    public static function digestAnswers(): array
    {
        $release = (string) json_encode(['assets' => [
            ['name' => 'scoutmagic.zip', 'digest' => 'sha256:' . str_repeat('c', 64)],
            ['name' => 'unhashed.zip'],
        ]]);

        return [
            'the asset and its digest' => ['HTTP/1.1 200 OK', $release, null, str_repeat('c', 64)],
            'the asset, no digest' => ['HTTP/1.1 200 OK', $release, null, null],
            'no such release' => [
                'HTTP/1.1 404 Not Found', '{}', \Core\Maintenance\ArtifactNotAvailableException::class, null,
            ],
            'the asset no longer listed' => [
                'HTTP/1.1 200 OK', '{"assets":[]}', \Core\Maintenance\ArtifactNotAvailableException::class, null,
            ],
            'a body that is not a release' => [
                'HTTP/1.1 200 OK', '<html>', \Core\Maintenance\UpdateException::class, null,
            ],
            'a release without assets' => [
                'HTTP/1.1 200 OK', '{"tag_name":"v1"}', \Core\Maintenance\UpdateException::class, null,
            ],
        ];
    }

    /** @param ?class-string<\Throwable> $thrown */
    #[\PHPUnit\Framework\Attributes\DataProvider('digestAnswers')]
    public function testThePublishedDigestKeepsMissingAndUnreadableApart(
        string $statusLine,
        string $body,
        ?string $thrown,
        ?string $digest
    ): void {
        $http = new class ($statusLine, $body) extends \Core\Http\BoundedHttpClient {
            public function __construct(private string $statusLine, private string $body)
            {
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
            ): \Core\Http\BoundedHttpResponse {
                return new \Core\Http\BoundedHttpResponse([$this->statusLine], $this->body);
            }
        };
        $asset = $digest === null && $thrown === null ? 'unhashed.zip' : 'scoutmagic.zip';
        if ($thrown !== null) {
            $this->expectException($thrown);
        }

        $read = (new GitHubReleaseClient('owner', 'repo', $http))->publishedAssetDigest('v1.1.0', $asset);

        $this->assertSame($digest, $read);
    }

    /** The digest is the one api.github.com answers itself: the lookup follows no redirect. */
    public function testTheDigestLookupFollowsNoRedirect(): void
    {
        $http = new class extends \Core\Http\BoundedHttpClient {
            public ?int $maxRedirects = null;

            public function __construct()
            {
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
            ): \Core\Http\BoundedHttpResponse {
                $this->maxRedirects = $maxRedirects;

                return new \Core\Http\BoundedHttpResponse(['HTTP/1.1 301 Moved Permanently'], '');
            }
        };

        try {
            (new GitHubReleaseClient('owner', 'repo', $http))->publishedAssetDigest('v1.1.0', 'scoutmagic.zip');
            $this->fail('a redirect answered instead of the release was taken for one');
        } catch (\Core\Maintenance\UpdateException $unreadable) {
            $this->assertNotInstanceOf(\Core\Maintenance\ArtifactNotAvailableException::class, $unreadable);
        }
        $this->assertSame(0, $http->maxRedirects);
    }
}
