<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Config\ScoutYearService;
use Core\Member\SectionService;
use Core\Security\Role;
use Modules\Gallery\Api\GalleryAlbumProvider;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;

/**
 * The concrete implementation behind Api\GalleryAlbumProvider — a thin
 * wrapper so the public API surface never exposes Repository\
 * AlbumRepository (or PDO) directly to other modules/core. Mirrors
 * Controller\GalleryController's own list-page resolution logic
 * (section codes -> ids, cover URL) but scoped to a single caller-supplied
 * scout year rather than "current or previous" — and only while that year
 * is one the reader may open (AlbumVisibility, issue #1539).
 */
class GalleryMemberQueryService implements GalleryAlbumProvider
{
    public function __construct(
        private AlbumRepository $albumRepository,
        private MediaRepository $mediaRepository,
        private MediaService $mediaService,
        private SectionService $sectionService,
        private ScoutYearService $scoutYearService
    ) {
    }

    public function getAlbumsForMember(array $sectionCodes, string $scoutYearLabel, int $limit, Role $viewerRole): array
    {
        $scoutYearId = $this->resolveScoutYearId($scoutYearLabel);
        if ($scoutYearId === null) {
            return [];
        }

        // The year of the record being opened, crossed with the period the
        // READER may open (issue #1539). The member page of a record two
        // years old used to list that year's albums — title, cover and,
        // for an external album, the link that is its whole access — to a
        // parent the gallery itself refuses them to (AlbumVisibility,
        // issue #1112). Same object as the gallery's own list and routes.
        $sectionIds = $this->resolveSectionIds($sectionCodes);
        $visibility = $viewerRole->hasAccess(Role::CHIEF)
            ? AlbumVisibility::everything()
            : AlbumVisibility::forMember($this->scoutYearService->currentAndPreviousYearIds(), $sectionIds);
        if (!$visibility->seesEverything() && !in_array($scoutYearId, $visibility->scoutYearIds(), true)) {
            return [];
        }

        $albums = array_slice(
            $this->albumRepository->findVisible($sectionIds, [$scoutYearId]),
            0,
            $limit
        );

        return array_map(
            fn(Album $album) => [
                'id' => $album->id,
                'title' => $album->displayTitle(),
                'album_date' => $album->albumDate,
                'cover_url' => $this->coverUrl($album),
                'url' => $album->isLocal() ? '/gallery/' . $album->id : (string) $album->externalUrl,
            ],
            $albums
        );
    }

    private function coverUrl(Album $album): ?string
    {
        if ($album->coverMediaId !== null) {
            $cover = $this->mediaRepository->findById($album->coverMediaId);
            return $cover !== null ? $this->mediaService->resolveUrl($cover, $album, 'thumb') : null;
        }
        return $album->isLocal() || $album->ogImageFileId === null
            ? null
            : \Core\File\FilePublicIds::urlFor($album->ogImageFileId);
    }

    /**
     * @param string[] $sectionCodes
     * @return int[]
     */
    private function resolveSectionIds(array $sectionCodes): array
    {
        if ($sectionCodes === []) {
            return [];
        }
        $ids = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            if (in_array($section['desk_code'], $sectionCodes, true)) {
                $ids[] = (int) $section['id'];
            }
        }
        return $ids;
    }

    private function resolveScoutYearId(string $label): ?int
    {
        foreach ($this->scoutYearService->getAll() as $year) {
            if ($year['label'] === $label) {
                return (int) $year['id'];
            }
        }
        return null;
    }
}
