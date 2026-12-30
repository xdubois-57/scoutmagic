<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * What this site offers to search engines, entry by entry (#2191).
 *
 * The aggregator of the `seo` entries, the shape of
 * Core\Offline\OfflineWhitelist: the core's own entries are declared here,
 * a module's are registered by Core\Module\ModuleManager while it loads
 * each ENABLED module, from that module's `module.json`, validated by
 * Core\Module\ModuleManifest. A disabled module never registers anything,
 * so it contributes nothing, and no module is ever named in this class.
 *
 * An entry is either a fixed `path` (`/calendar`) or a `provider`
 * (Core\Seo\SeoPageProvider) with the `prefix` its pages live under.
 *
 * @phpstan-type SeoEntry array{module: string, path: ?string, provider: ?string, prefix: ?string}
 */
final class SeoRegistry
{
    /**
     * The core's pages: the home page and the public free-text pages
     * (Core\Seo\CoreSeoPages). Nothing else of the core is offered: the
     * contact, sections, help or privacy pages stay reachable and
     * indexable, they are just not promoted (#2191, decision D1).
     *
     * @var list<SeoEntry>
     */
    private const CORE_ENTRIES = [
        ['module' => 'core', 'path' => null, 'provider' => CoreSeoPages::class, 'prefix' => '/'],
    ];

    /** @var list<SeoEntry> */
    private array $moduleEntries = [];

    /** @param list<SeoEntry> $coreEntries the core's own; another list only in a test */
    public function __construct(private readonly array $coreEntries = self::CORE_ENTRIES)
    {
    }

    /**
     * @param list<array{path: ?string, provider: ?string, prefix: ?string}> $entries
     */
    public function registerModuleEntries(string $moduleId, array $entries): void
    {
        foreach ($entries as $entry) {
            $this->moduleEntries[] = [
                'module' => $moduleId,
                'path' => $entry['path'],
                'provider' => $entry['provider'],
                'prefix' => $entry['prefix'],
            ];
        }
    }

    /**
     * The core's entries first, then the modules' in the order they loaded.
     *
     * @return list<SeoEntry>
     */
    public function entries(): array
    {
        return [...$this->coreEntries, ...$this->moduleEntries];
    }

    /**
     * A path of plain segments: no query, no fragment, no encoded
     * character, no `.` or `..` — the one shape an entry, a prefix and a
     * provider's answer may take.
     */
    public static function isPlainPath(string $path): bool
    {
        return preg_match('~^/(?:[a-z0-9_-]+(?:/[a-z0-9_-]+)*)?$~', $path) === 1;
    }

    /** Whether $path is $prefix itself or a page under it. */
    public static function isUnder(string $path, string $prefix): bool
    {
        return $prefix === '/' || $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
