<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Service\IntegerInput;
use Modules\Gallery\Api\DelegatedMedia;
use Modules\Rental\Gallery\RentalAssetAlbum;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Service\RentalAuthorizationService;
use Modules\Rental\Service\RentalException;
use Twig\Environment;

/**
 * The photo album of a rental asset (issue #1891): its management page in
 * the asset's managed space, its public page, and the one route its photos
 * are served on.
 *
 * **One decision, made here, on the asset the URL resolves to.** Managing
 * is RentalAuthorizationService::canManageAsset() — a manager who is not a
 * chief included, no chief role lent to anybody. Seeing is the asset's own
 * page's rule: published and not archived (RentalAsset::isPubliclyVisible()),
 * or managed by the visitor, who may preview an unpublished asset. Anything
 * else — an unknown slug, an asset the visitor may not see, a media of
 * another asset's album, the gallery module off — is the same 404, so
 * nothing can be enumerated.
 *
 * **The gallery's own routes stay closed to this album.** No access
 * checker is registered for its owner type, so `/gallery/media/…`, the
 * download and the photo picker refuse it; the bytes go out only through
 * {@see media()}, which asks the gallery for a processed rendition of THIS
 * asset's album — never an original, never a video
 * (Api\DelegatedRenditionServer).
 */
class RentalGalleryController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private RentalAssetRepository $assetRepository,
        private RentalAuthorizationService $authorizationService,
        private ScoutYearResolver $scoutYearResolver,
        private RentalAssetAlbum $album
    ) {
    }

    /**
     * GET /mes-locations/{slug}/galerie — the asset's photos, for its
     * managers: add, delete, reorder, choose the cover.
     *
     * @param array<string, string> $params
     */
    public function manage(Request $request, array $params): Response
    {
        $asset = $this->manageableAsset($params);
        if ($asset === null || !$this->album->isAvailable()) {
            return $this->notFound();
        }

        $album = $this->album->find($asset);
        $chosenCover = $album?->coverMediaId;

        return $this->render('@rental/management/gallery.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Galerie photo',
            'breadcrumb_trail' => [
                ['label' => 'Gérer mes locations', 'url' => '/mes-locations'],
                ['label' => $asset->name, 'url' => '/mes-locations/' . $asset->slug],
            ],
            'rows' => $this->rows($asset, $this->album->media($asset)),
            'cover_media_id' => $this->album->coverMediaId($asset),
            'chosen_cover_media_id' => $chosenCover,
            'nav_page' => 'gallery',
        ]);
    }

    /**
     * POST /mes-locations/{slug}/galerie/photos — one photo, sent by the
     * gallery's own upload script (one request per file, field `file`).
     *
     * @param array<string, string> $params
     */
    public function upload(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrfJson($request, (string) $request->getBody('_csrf_token', ''))) !== null) {
            return $guard;
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null || !$this->album->isAvailable()) {
            return $this->json(['success' => false, 'error' => 'Page introuvable.'], 404);
        }

        $file = $request->getFile('file');
        if ($file === null) {
            return $this->json(['success' => false, 'error' => 'Aucun fichier reçu.'], 400);
        }

        try {
            $media = $this->album->addPhoto($asset, $file, AuthSession::getUserAccountId() ?? 0);
        } catch (RentalException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true, 'media_id' => $media->id]);
    }

    /**
     * POST /mes-locations/{slug}/galerie/photos/{media_id}/supprimer —
     * the photo, its renditions and its original go (gallery's own
     * removal). A media of another album is refused by the gallery.
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        return $this->albumAction($request, $params, function (RentalAsset $asset, array $data) use ($params): void {
            $this->album->deleteMedia($asset, (int) ($params['media_id'] ?? 0));
        });
    }

    /**
     * POST /mes-locations/{slug}/galerie/couverture — `{media_id}`.
     *
     * @param array<string, string> $params
     */
    public function cover(Request $request, array $params): Response
    {
        return $this->albumAction($request, $params, function (RentalAsset $asset, array $data): void {
            $mediaId = IntegerInput::id($data['media_id'] ?? null);
            if ($mediaId === null) {
                throw new RentalException('Photo introuvable.');
            }
            $this->album->setCover($asset, $mediaId);
        });
    }

    /**
     * POST /mes-locations/{slug}/galerie/ordre — `{ordered_ids}`, every
     * photo of the album exactly once.
     *
     * @param array<string, string> $params
     */
    public function reorder(Request $request, array $params): Response
    {
        return $this->albumAction($request, $params, function (RentalAsset $asset, array $data): void {
            $ids = IntegerInput::idList($data['ordered_ids'] ?? []);
            if ($ids === null) {
                throw new RentalException('Identifiant invalide.');
            }
            $this->album->reorder($asset, $ids);
        });
    }

    /**
     * GET /locations/{slug}/galerie — the asset's photos, for anybody who
     * may see the asset's page. Never creates an album.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $asset = $this->visibleAsset($params);
        if ($asset === null || !$this->album->isAvailable()) {
            return $this->notFound();
        }

        $photos = $this->album->readyPhotos($asset);

        return $this->render('@rental/public/gallery.html.twig', [
            'asset' => $asset,
            'breadcrumb_current' => 'Galerie photo',
            'breadcrumb_trail' => [
                ['label' => 'Locations', 'url' => '/locations'],
                ['label' => $asset->name, 'url' => '/locations/' . $asset->slug],
            ],
            // No download control: the route below serves renditions to
            // look at, and an original is nobody's to fetch from here.
            'rows' => array_map(
                fn(array $row): array => $row + ['download_url' => ''],
                $this->rows($asset, $photos)
            ),
        ]);
    }

    /**
     * GET /locations/{slug}/galerie/media/{media_id}/{size} — one processed
     * rendition (thumb, medium or large) of one photo of THIS asset's
     * album, to anybody who may see the asset. The management page's
     * thumbnails use it too, so a manager sees exactly what is published.
     *
     * @param array<string, string> $params
     */
    public function media(Request $request, array $params): Response
    {
        $asset = $this->visibleAsset($params);
        if ($asset === null) {
            return new Response('Not Found', 404);
        }

        return $this->album->serve(
            $asset,
            (int) ($params['media_id'] ?? 0),
            (string) ($params['size'] ?? '')
        );
    }

    /**
     * The JSON management actions, behind one gate: CSRF from the JSON
     * body, then the managed asset, then the action, whose refusal is a
     * French sentence.
     *
     * @param array<string, string> $params
     * @param callable(RentalAsset, array<string, mixed>): void $action
     */
    private function albumAction(Request $request, array $params, callable $action): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $asset = $this->manageableAsset($params);
        if ($asset === null || !$this->album->isAvailable()) {
            return $this->json(['success' => false, 'error' => 'Page introuvable.'], 404);
        }

        try {
            $action($asset, $data);
        } catch (RentalException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true]);
    }

    /**
     * The grid rows the gallery's own partials expect, with this module's
     * URLs.
     *
     * @param DelegatedMedia[] $media
     * @return array<int, array{media: DelegatedMedia, thumb_url: string, medium_url: string}>
     */
    private function rows(RentalAsset $asset, array $media): array
    {
        $base = '/locations/' . rawurlencode($asset->slug) . '/galerie/media/';

        return array_map(
            static fn(DelegatedMedia $m): array => [
                'media' => $m,
                'thumb_url' => $base . $m->id . '/thumb',
                'medium_url' => $base . $m->id . '/medium',
            ],
            $media
        );
    }

    /** @param array<string, string> $params */
    private function manageableAsset(array $params): ?RentalAsset
    {
        $asset = $this->assetRepository->findBySlug((string) ($params['slug'] ?? ''));

        return $asset !== null && $this->mayManage($asset) ? $asset : null;
    }

    /**
     * The asset, when the visitor may see its page: published and not
     * archived, or managed by them.
     *
     * @param array<string, string> $params
     */
    private function visibleAsset(array $params): ?RentalAsset
    {
        $asset = $this->assetRepository->findBySlug((string) ($params['slug'] ?? ''));
        if ($asset === null) {
            return null;
        }

        return $asset->isPubliclyVisible() || $this->mayManage($asset) ? $asset : null;
    }

    private function mayManage(RentalAsset $asset): bool
    {
        return $this->authorizationService->canManageAsset(
            AuthSession::getEmail(),
            $this->scoutYearResolver->getAuthorizationYear()->id,
            $asset
        );
    }
}
