<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

/**
 * This site's own address (`base_url`): the only one a redirection starts
 * from or leads to.
 */
final class SiteOrigin
{
    public function __construct(private readonly string $baseUrl)
    {
    }

    /** What precedes every path on the screen; empty when `base_url` is not set. */
    public function prefix(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    /**
     * The path and query string of an address of THIS site, given either
     * whole or from its first `/`.
     *
     * The same origin is the same scheme, host and port — nothing looser.
     *
     * @return array{path: string, query: string}
     */
    public function split(string $address, string $field): array
    {
        $address = trim($address);
        $isPath = str_starts_with($address, '/') && !str_starts_with($address, '//');
        $parts = preg_match('/[\x00-\x1f\x7f\\\\]/', $address) === 1 ? false : parse_url($address);
        if ($parts === false) {
            throw new RedirectException($field, 'Cette adresse n\'est pas lisible.');
        }
        if (!$isPath && !$this->isSameOrigin($parts)) {
            throw new RedirectException(
                $field,
                'Cette adresse n\'est pas sur ce site (' . $this->prefix() . ') : une redirection ne mène que '
                . 'd\'une adresse du site à une autre.'
            );
        }

        return ['path' => (string) ($parts['path'] ?? '/'), 'query' => (string) ($parts['query'] ?? '')];
    }

    /** @param array<string, int|string> $parts what parse_url() found */
    private function isSameOrigin(array $parts): bool
    {
        $own = parse_url($this->baseUrl);

        return is_array($own)
            && !isset($parts['user'])
            && self::originOf($own) !== null
            && self::originOf($own) === self::originOf($parts);
    }

    /** @param array<string, int|string> $parts */
    private static function originOf(array $parts): ?string
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $scheme . '://' . $host . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }
}
