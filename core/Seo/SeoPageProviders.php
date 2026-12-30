<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

/**
 * The providers named by the `seo` entries, by class name (#2191).
 *
 * An entry names its provider in `module.json`, which only holds strings;
 * the instance, with whatever services it needs, is registered here from
 * the composition root, the way Core\Offline\OfflinePageProviders is. One
 * that an entry names but nobody registered contributes nothing, and
 * tests/Architecture/SeoPageProvidersAreWiredTest keeps that from shipping.
 */
final class SeoPageProviders
{
    /** @var array<string, SeoPageProvider> */
    private array $providers = [];

    public function register(SeoPageProvider $provider): void
    {
        $this->providers[$provider::class] = $provider;
    }

    public function get(string $class): ?SeoPageProvider
    {
        return $this->providers[$class] ?? null;
    }
}
