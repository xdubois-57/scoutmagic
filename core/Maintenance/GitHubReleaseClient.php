<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Http\BoundedHttpClient;

/**
 * Thin, unauthenticated GitHub REST client used by
 * Core\Maintenance\GitHubWebhookService (composerLockChanged(), when a
 * "release published" webhook event arrives) — only the read-only
 * endpoints it needs, over Core\Http\BoundedHttpClient, whose
 * {@see TIMEOUT} bounds each call as a whole and not each read (#1576).
 * The owner/repo are configurable (Core\Config\SettingService
 * keys update_github_owner/update_github_repo) so a fork can point at its
 * own repository — never hardcoded here.
 */
final class GitHubReleaseClient implements GitHubReleaseClientInterface
{
    public const TIMEOUT = 15;

    /** What PHP's HTTP stream, which this used before, followed by default. */
    private const MAX_REDIRECTS = 20;
    private const USER_AGENT = 'ScoutMagic-UpdateChecker';

    public function __construct(
        private string $owner,
        private string $repo,
        private readonly BoundedHttpClient $http = new BoundedHttpClient()
    ) {
    }

    public function getLatestRelease(): ?ReleaseInfo
    {
        return $this->fetchRelease('releases/latest');
    }

    public function getReleaseByTag(string $tag): ?ReleaseInfo
    {
        return $this->fetchRelease('releases/tags/' . rawurlencode($tag));
    }

    /**
     * Only the most recent page (100) of releases: this repository tags
     * one release per shipped version, so a site more than 100 releases
     * behind is not a case worth paginating for — and the selection
     * UpdateTargetSelector makes from this list only ever looks at
     * releases NEWER than the installed one anyway.
     *
     * @return array<int, ReleaseInfo>
     */
    public function listReleases(): array
    {
        [$status, $body] = $this->httpGet(
            "https://api.github.com/repos/{$this->owner}/{$this->repo}/releases?per_page=100"
        );

        if ($status === 404) {
            return [];
        }
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("L'API GitHub a répondu avec le statut {$status} (releases).");
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new UpdateException('Réponse GitHub invalide (releases).');
        }

        $releases = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || empty($entry['tag_name'])) {
                continue;
            }
            // getLatestRelease()'s endpoint excludes these on GitHub's
            // side; the list endpoint does not, and a prerelease must
            // never be proposed as an update.
            if (!empty($entry['draft']) || !empty($entry['prerelease'])) {
                continue;
            }
            $releases[] = self::toReleaseInfo($entry);
        }

        return $releases;
    }

    private function fetchRelease(string $path): ?ReleaseInfo
    {
        [$status, $body] = $this->httpGet(
            "https://api.github.com/repos/{$this->owner}/{$this->repo}/{$path}"
        );

        if ($status === 404) {
            return null;
        }
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("L'API GitHub a répondu avec le statut {$status}.");
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !isset($decoded['tag_name'])) {
            throw new UpdateException('Réponse GitHub invalide (' . $path . ').');
        }

        return self::toReleaseInfo($decoded);
    }

    /**
     * @param array<string, mixed> $decoded a single release object from the API
     */
    private static function toReleaseInfo(array $decoded): ReleaseInfo
    {
        $assets = is_array($decoded['assets'] ?? null) ? $decoded['assets'] : [];
        $downloadUrl = self::selectZipAssetUrl($assets)
            ?? (!empty($decoded['zipball_url']) ? (string) $decoded['zipball_url'] : null);

        return new ReleaseInfo(
            tagName: (string) $decoded['tag_name'],
            body: (string) ($decoded['body'] ?? ''),
            htmlUrl: (string) ($decoded['html_url'] ?? ''),
            downloadUrl: $downloadUrl
        );
    }

    /**
     * Selected by filename (.zip suffix), never by array position: GitHub
     * does not preserve upload order in the assets array (a release built
     * by scripts/release.sh also ships bootstrap.php as a second asset —
     * observed ordering puts it before the zip at assets[0]), so picking
     * assets[0] unconditionally can resolve to the wrong file entirely.
     * Extracted as a pure static method so it's testable without a real
     * network call — the rest of this class has no such seam.
     *
     * @param array<int, mixed> $assets
     */
    public static function selectZipAssetUrl(array $assets): ?string
    {
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = strtolower((string) ($asset['name'] ?? ''));
            if (str_ends_with($name, '.zip') && !empty($asset['browser_download_url'])) {
                return (string) $asset['browser_download_url'];
            }
        }

        return null;
    }

    /**
     * The SHA-256 GitHub publishes for one asset of one release, as
     * lowercase hex — the digest an update compares the downloaded archive
     * with (issue #2044). It comes from the API, not from the archive, so
     * replacing the file does not replace it. Null only for an asset that
     * exists and carries no usable digest: that is the one answer that says
     * something about the archive, and the caller refuses it.
     *
     * The other answers say nothing about the archive and are kept apart:
     * a release or an asset GitHub no longer lists is a missing artifact
     * (the development channel deletes and recreates `dev-latest` on every
     * build, so its asset can vanish between the download and this read),
     * and a body that does not read as a release is an unreadable API.
     *
     * @throws ArtifactNotAvailableException when the release or the asset is not listed
     * @throws UpdateException when the API cannot be read
     */
    public function publishedAssetDigest(string $tag, string $assetName): ?string
    {
        // No redirect followed: the digest is the one api.github.com itself
        // answers, as the archive's download checks every hop it takes. A
        // renamed repository's 301 fails the install like an unreadable API.
        [$status, $body] = $this->httpGet(
            "https://api.github.com/repos/{$this->owner}/{$this->repo}/releases/tags/" . rawurlencode($tag),
            0
        );
        if ($status === 404) {
            throw new ArtifactNotAvailableException("GitHub ne publie plus la version {$tag}.");
        }
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("L'API GitHub a répondu avec le statut {$status}.");
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !is_array($decoded['assets'] ?? null)) {
            throw new UpdateException("L'API GitHub a renvoyé une réponse illisible pour la version {$tag}.");
        }
        $listed = array_filter(
            $decoded['assets'],
            static fn (mixed $asset): bool => is_array($asset) && ($asset['name'] ?? null) === $assetName
        );
        if ($listed === []) {
            throw new ArtifactNotAvailableException("La version {$tag} ne contient plus l'archive téléchargée.");
        }

        return self::digestOfAsset($decoded, $assetName);
    }

    /**
     * The `sha256:` digest of the asset named exactly $assetName in a
     * release object, as lowercase hex; null for any other shape, never a
     * guess.
     *
     * @param array<string, mixed> $release
     */
    public static function digestOfAsset(array $release, string $assetName): ?string
    {
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        foreach ($assets as $asset) {
            if (!is_array($asset) || ($asset['name'] ?? null) !== $assetName) {
                continue;
            }
            $digest = $asset['digest'] ?? null;
            if (is_string($digest) && preg_match('/^sha256:([0-9a-fA-F]{64})$/', $digest, $m) === 1) {
                return strtolower($m[1]);
            }

            return null;
        }

        return null;
    }

    public function getLatestCommit(string $branch): ?CommitInfo
    {
        return $this->fetchCommit($branch);
    }

    public function getCommit(string $sha): ?CommitInfo
    {
        return $this->fetchCommit($sha);
    }

    /**
     * GitHub's commits endpoint accepts any git ref — a branch name or a
     * sha — as the same {ref} path segment, so getLatestCommit(branch) and
     * getCommit(sha) are really the same request shape.
     */
    private function fetchCommit(string $ref): ?CommitInfo
    {
        [$status, $body] = $this->httpGet(
            "https://api.github.com/repos/{$this->owner}/{$this->repo}/commits/" . rawurlencode($ref)
        );

        if ($status === 404) {
            return null;
        }
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("L'API GitHub a répondu avec le statut {$status} (commits).");
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !isset($decoded['sha'])) {
            throw new UpdateException('Réponse GitHub invalide (commits).');
        }

        return new CommitInfo(
            sha: (string) $decoded['sha'],
            message: (string) ($decoded['commit']['message'] ?? ''),
            htmlUrl: (string) ($decoded['html_url'] ?? '')
        );
    }

    public function composerLockChanged(string $base, string $head): bool
    {
        [$status, $body] = $this->httpGet(
            "https://api.github.com/repos/{$this->owner}/{$this->repo}/compare/{$base}...{$head}"
        );

        if ($status < 200 || $status >= 300) {
            throw new UpdateException("L'API GitHub a répondu avec le statut {$status} (compare).");
        }

        $decoded = json_decode($body, true);
        $files = is_array($decoded['files'] ?? null) ? $decoded['files'] : [];
        foreach ($files as $file) {
            if (($file['filename'] ?? '') === 'composer.lock') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function httpGet(string $url, int $maxRedirects = self::MAX_REDIRECTS): array
    {
        $response = $this->http->request(
            'GET',
            $url,
            ['User-Agent: ' . self::USER_AGENT, 'Accept: application/vnd.github+json'],
            timeoutSeconds: self::TIMEOUT,
            maxRedirects: $maxRedirects
        );
        if ($response->body === null) {
            throw new UpdateException("Impossible de contacter l'API GitHub.");
        }

        return [$response->status() ?? 0, $response->body];
    }
}
