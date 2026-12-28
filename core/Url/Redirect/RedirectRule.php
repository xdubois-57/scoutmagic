<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

/**
 * One redirection: an old address of this site, and the page it leads to.
 *
 * `$params` are the query parameters the old address must carry, each with
 * the value it must have, sorted by name. Everything else in the query
 * string is ignored and never passed on.
 */
final class RedirectRule
{
    /** @param array<string, string> $params */
    public function __construct(
        public readonly int $id,
        public readonly string $sourcePath,
        public readonly array $params,
        public readonly string $destination,
        public readonly bool $isActive,
        public readonly int $useCount = 0,
        public readonly ?string $lastUsedOn = null,
    ) {
    }

    /**
     * Whether an address carrying this query string is the one described.
     *
     * A required parameter given twice is not « present and equal »: which
     * of the two values counts is a guess, and no guess is made.
     *
     * @param array<string, list<?string>> $query see AddressParts::query()
     */
    public function matchesQuery(array $query): bool
    {
        foreach ($this->params as $name => $value) {
            if (($query[$name] ?? []) !== [$value]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether one address could satisfy both rules.
     *
     * Two rules of one path are told apart by a parameter they BOTH
     * require, with different values. Anything less leaves an address that
     * answers to both: `?a=1` and `?b=2` both match `?a=1&b=2`.
     */
    public function overlaps(self $other): bool
    {
        if ($this->sourcePath !== $other->sourcePath) {
            return false;
        }
        foreach ($this->params as $name => $value) {
            if (isset($other->params[$name]) && $other->params[$name] !== $value) {
                return false;
            }
        }

        return true;
    }

    /** The old address as a person would read it. */
    public function sourceLabel(): string
    {
        return $this->sourcePath . $this->queryLabel();
    }

    public function queryLabel(): string
    {
        return $this->params === [] ? '' : '?' . http_build_query($this->params, '', '&', PHP_QUERY_RFC3986);
    }

    public function destinationPath(): string
    {
        return explode('?', $this->destination, 2)[0];
    }
}
