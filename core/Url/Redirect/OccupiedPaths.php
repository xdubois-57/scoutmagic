<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

use Core\Http\Router;
use Core\Page\TextPageRepository;

/**
 * « Does this site already have something at this address? » — the one
 * question behind the rule that a page always wins over a redirection.
 *
 * Asked twice, by the same code: when a rule is written, which is refused,
 * and when a visitor arrives, in case the page came later or the row was put
 * in the database by hand.
 *
 * Whatever the METHOD: a path that only answers a POST is not free for
 * reading either. And whatever the STATE: the routes of a module that is
 * switched off are read from its manifest, a hidden free-text page keeps its
 * address — both can come back tomorrow, over a link somebody relies on.
 */
final class OccupiedPaths
{
    /**
     * First segments that belong to the application whether or not a route
     * answers today: a typo under one of them is a broken call, never an old
     * page of the unit.
     */
    private const TECHNICAL_SEGMENTS = ['api', 'assets', 'files', 'index.php', 'pwa', 's', 'setup'];

    /**
     * @param \Closure(): iterable<array{module: string, path: string}> $moduleRoutes
     *        the routes of every module on disk, enabled or not
     *        (Core\Module\ModuleManager::declaredRoutes())
     * @param list<string> $publicDirectories what the web server serves by itself
     */
    public function __construct(
        private readonly Router $router,
        private readonly \Closure $moduleRoutes,
        private readonly TextPageRepository $textPages,
        private readonly array $publicDirectories,
    ) {
    }

    /** @param string $path a path AddressParts::path() accepted */
    public function occupantOf(string $path): ?PathOccupant
    {
        // The web server decodes an address before looking for a file, and
        // `/%6Eews` is `/news` to the person who reads it: both spellings
        // are asked about.
        foreach (array_unique([$path, rawurldecode($path)]) as $spelling) {
            $occupant = $this->technical($spelling)
                ?? $this->moduleRoute($spelling)
                ?? $this->declaredRoute($spelling)
                ?? $this->textPage($spelling)
                ?? $this->file($spelling);
            if ($occupant !== null) {
                return $occupant;
            }
        }

        return null;
    }

    private function technical(string $path): ?PathOccupant
    {
        $segments = explode('/', ltrim($path, '/'));
        if (in_array($segments[0], self::TECHNICAL_SEGMENTS, true)) {
            return new PathOccupant(PathOccupant::TECHNICAL, '/' . $segments[0]);
        }
        // The web server refuses every dotfile itself, and `.well-known` is
        // a namespace other services write to.
        foreach ($segments as $segment) {
            if (str_starts_with($segment, '.')) {
                return new PathOccupant(PathOccupant::TECHNICAL, $path);
            }
        }

        return null;
    }

    private function moduleRoute(string $path): ?PathOccupant
    {
        foreach (($this->moduleRoutes)() as $route) {
            if (Router::patternMatches($route['path'], $path)) {
                return new PathOccupant(PathOccupant::PAGE, $route['path'], $route['module']);
            }
        }

        return null;
    }

    private function declaredRoute(string $path): ?PathOccupant
    {
        $declared = $this->router->declaredPathFor($path);

        return $declared === null ? null : new PathOccupant(PathOccupant::PAGE, $declared);
    }

    private function textPage(string $path): ?PathOccupant
    {
        foreach ($this->textPages->findAll() as $page) {
            if ($page->path() === $path) {
                return new PathOccupant(PathOccupant::PAGE, $path);
            }
        }

        return null;
    }

    private function file(string $path): ?PathOccupant
    {
        foreach ($this->publicDirectories as $directory) {
            if ($directory !== '' && file_exists(rtrim($directory, '/') . $path)) {
                return new PathOccupant(PathOccupant::FILE, $path);
            }
        }

        return null;
    }
}
