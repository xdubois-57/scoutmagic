<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

/** What this site already has at an address — see {@see OccupiedPaths}. */
final class PathOccupant
{
    public const PAGE = 'page';
    public const FILE = 'file';
    public const TECHNICAL = 'technical';

    /**
     * @param string $path what occupies it: a declared route, a file, a prefix
     * @param ?string $moduleName the module it belongs to, as its manifest names it
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $path,
        public readonly ?string $moduleName = null,
    ) {
    }

    /** « une page du site (`/news`, module Actualités) », for a sentence. */
    public function describe(): string
    {
        $what = match ($this->kind) {
            self::FILE => 'un fichier du site',
            self::TECHNICAL => 'un espace technique du site',
            default => 'une page du site',
        };

        return $what . ' (' . $this->path
            . ($this->moduleName === null ? '' : ', module ' . $this->moduleName) . ')';
    }
}
