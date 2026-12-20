<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A module whose page loads Leaflet must let the map tiles through the
 * Content-Security-Policy from its own block of the composition root.
 *
 * The calendar's event dialog gained a map (issue #1894) without the line
 * that sets `$mapTileOrigin`: on a site with camps and covoiturage both
 * switched off, the map would have drawn grey squares, the tiles refused by
 * `img-src`. Nothing else notices — the PHP tests never apply a CSP and the
 * end-to-end suite runs with every module enabled.
 */
final class MapPagesLetTheTilesInTest extends TestCase
{
    public function testEveryModuleThatDrawsAMapLetsTheTilesIn(): void
    {
        $root = dirname(__DIR__, 2);
        $index = (string) file_get_contents($root . '/public/index.php');
        $modules = [];
        foreach (glob($root . '/modules/*/views/{,*/,*/*/}*.twig', GLOB_BRACE) ?: [] as $view) {
            if (str_contains((string) file_get_contents($view), 'leaflet')) {
                $modules[explode('/', substr($view, strlen($root . '/modules/')))[0]] = true;
            }
        }
        $this->assertNotEmpty($modules, 'No module view loads Leaflet: the scan is broken.');

        foreach (array_keys($modules) as $module) {
            $opening = "\nif (\$isEnabled('{$module}')) {\n";
            $start = strpos($index, $opening);
            $this->assertNotFalse($start, "No block of its own for {$module} in public/index.php.");
            $end = strpos($index, "\n}\n", $start + strlen($opening));
            $this->assertNotFalse($end, "The {$module} block does not end where expected.");
            $this->assertStringContainsString(
                '$mapTileOrigin = \\Core\\Geo\\MapTiles::ORIGIN;',
                substr($index, $start, $end - $start),
                "Module {$module} draws a map but its block does not let the tiles in."
            );
        }
    }
}
