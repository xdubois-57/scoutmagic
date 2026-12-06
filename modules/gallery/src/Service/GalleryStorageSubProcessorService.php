<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Module\SubProcessorProvider;
use Core\Module\SubProcessorView;
use Core\Storage\Location\LocationProcessor;
use Core\Storage\Location\StorageLocationRepository;

/**
 * The gallery's external storage as declared sub-processors
 * (Core\Module\SubProcessorProvider, §7.4) — the module's own reading of
 * its own tables, replacing the StorageLocationRepository import core's
 * RgpdContentService used to carry.
 *
 * Dynamic by contract: local storage keeps every byte on the unit's own
 * server and is therefore NO sub-processor at all. Everything else is,
 * one view per distinct destination, in the exact wording the RGPD prompt
 * has always carried.
 *
 * **Every kind of external destination, not only S3.** This read one
 * `instanceof` and skipped the rest, which was right while S3 was the
 * only one there was — and turned into a silent omission the moment a
 * second kind arrived. What flows to these hosts is photographs and films
 * of children, so a destination missing from this list is a disclosure
 * that is wrong rather than merely incomplete, and AGENTS.md § RGPD is
 * explicit that a change adding one without saying so is unfinished.
 *
 * **What guards the next kind is a test, not the language.** PHP has no
 * exhaustiveness to offer over a set of classes — a `match` on the config
 * class without a default arm would raise at RUNTIME, on the « Sous-
 * traitants » page itself, which trades a silent omission for a broken
 * page. So `GalleryStorageSubProcessorServiceTest` walks
 * `StorageLocationType::cases()`, builds each one's config through the
 * enum's own `configFromArray()`, and fails if any type but the local
 * disk comes back unnamed. A case added to the enum arrives in that test
 * on its own.
 */
final class GalleryStorageSubProcessorService implements SubProcessorProvider
{
    public function __construct(private StorageLocationRepository $storageLocations)
    {
    }

    public function getSubProcessors(): array
    {
        /** @var array<string, SubProcessorView> $views */
        $views = [];
        foreach ($this->storageLocations->findAll() as $location) {
            $name = LocationProcessor::nameOf($location->config);
            if ($name !== null && !isset($views[$name])) {
                $views[$name] = new SubProcessorView(
                    SubProcessorView::CATEGORY_MEDIA_STORAGE,
                    $name,
                    'Hébergement des photos et vidéos de la galerie',
                    null,
                    LocationProcessor::transfersOutsideEea($location->config)
                );
            }
        }

        return array_values($views);
    }
}
