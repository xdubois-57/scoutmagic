<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Banner\Service;

use Core\Module\HomeBannerProvider;
use Core\Security\Role;
use Core\View\EditableContentService;
use Modules\Banner\Repository\Banner;
use Modules\Banner\Repository\BannerRepository;

/**
 * Homepage banner (module spec: Configuration > Bannière) — a random
 * active banner matching the current viewer's role is shown on every
 * homepage load. Each banner's formatted text is stored via the core
 * EditableContentService (same rich-text engine and sanitization as the
 * rest of the site), keyed "banner_content_{id}"; this service only owns
 * the banners table itself (order + active flag + minimum viewer role).
 */
class BannerService implements HomeBannerProvider
{
    public function __construct(
        private BannerRepository $bannerRepository,
        private EditableContentService $editableContentService
    ) {
    }

    /**
     * @return array<int, array{id: int, is_active: bool, role_min: string, content: string}>
     */
    public function getAllForConfig(): array
    {
        return array_map(
            fn(Banner $banner) => [
                'id' => $banner->id,
                'is_active' => $banner->isActive,
                'role_min' => $banner->roleMin,
                'content' => $this->editableContentService->get($this->contentKeyFor($banner->id), '') ?? '',
            ],
            $this->bannerRepository->findAllOrdered()
        );
    }

    public function create(): Banner
    {
        $id = $this->bannerRepository->create();
        $banner = $this->bannerRepository->findById($id);
        \assert($banner !== null);
        return $banner;
    }

    /**
     * @throws BannerException when the banner doesn't exist
     */
    public function setActive(int $id, bool $active): void
    {
        if ($this->bannerRepository->findById($id) === null) {
            throw new BannerException('Bannière introuvable.');
        }
        $this->bannerRepository->setActive($id, $active);
    }

    /**
     * @throws BannerException when the banner doesn't exist or $roleMin
     *                          isn't one of Banner::ROLE_MINS
     */
    public function setRoleMin(int $id, string $roleMin): void
    {
        if ($this->bannerRepository->findById($id) === null) {
            throw new BannerException('Bannière introuvable.');
        }
        if (!in_array($roleMin, Banner::ROLE_MINS, true)) {
            throw new BannerException('Visibilité invalide.');
        }
        $this->bannerRepository->setRoleMin($id, $roleMin);
    }

    /**
     * @throws BannerException when the banner doesn't exist
     */
    public function delete(int $id): void
    {
        if ($this->bannerRepository->findById($id) === null) {
            throw new BannerException('Bannière introuvable.');
        }
        $this->bannerRepository->delete($id);
        $this->editableContentService->delete($this->contentKeyFor($id));
    }

    /**
     * @param int[] $orderedIds
     */
    public function reorder(array $orderedIds): void
    {
        $this->bannerRepository->reorder($orderedIds);
    }

    /**
     * The content of one banner drawn among those the viewer may see **and
     * that have something to show**; null when there is none.
     *
     * A banner just created is active and empty until somebody writes it
     * (issue #1485). The draw used to be made among the active ones and
     * only then found the chosen one empty — so with an unwritten banner
     * among three written ones the home page showed nothing on one visit
     * in four, while others were ready. Creating a banner is unchanged:
     * what is filtered is the draw, not what a chief may add.
     */
    public function getRandomBannerHtml(string $viewerRole): ?string
    {
        $viewer = Role::fromString($viewerRole);

        $candidates = [];
        foreach ($this->bannerRepository->findActiveOrdered() as $banner) {
            if (!$viewer->hasAccess(Role::fromString($banner->roleMin))) {
                continue;
            }
            $html = $this->editableContentService->get($this->contentKeyFor($banner->id));
            if ($html !== null && self::hasSomethingToShow($html)) {
                $candidates[] = $html;
            }
        }
        if ($candidates === []) {
            return null;
        }

        return $candidates[array_rand($candidates)];
    }

    /**
     * Whether a stored banner shows anything: an image, or text.
     *
     * Not `$html !== ''`: the editor saves an empty line as `<p><br></p>`,
     * and a text cleared in it can leave exactly that — markup, so not an
     * empty string, with nothing to see. And not a bare `strip_tags()`
     * either, which would erase a banner made of one image alone: an image
     * is content (the same rule `Modules\Rental\Document\AssetConditions::
     * isBlank()` follows for the same reason, kept here because a module
     * does not call another's classes).
     */
    private static function hasSomethingToShow(string $html): bool
    {
        if (preg_match('/<img\b/i', $html) === 1) {
            return true;
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // U+00A0 explicitly: trim() does not remove it, and it is exactly
        // what `&nbsp;` just became.
        return preg_replace('/[\s\x{00A0}]+/u', '', $text) !== '';
    }

    private function contentKeyFor(int $id): string
    {
        return 'banner_content_' . $id;
    }
}
