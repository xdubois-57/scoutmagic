<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Where the RGPD providers are declared: the manifests on disk.
 * `Core\Module\ModuleManager` is the implementation; a test hands a list.
 */
interface ModulePrivacySource
{
    /**
     * Every module present on disk — enabled or not, shown on this
     * installation or not — with what its manifest declares.
     *
     * @return list<ModulePrivacyEntry>
     */
    public function modulePrivacyEntries(): array;
}
