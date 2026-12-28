<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Controller;

use Core\Config\SettingService;
use Core\Creation\CreationClaim;
use Core\Creation\CreationGuard;
use Core\Creation\CreationOwner;
use Core\Creation\CreationToken;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\Role;
use Core\Service\IntegerInput;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationService;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\AlbumService;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Service\GalleryLocationService;
use Modules\Gallery\Service\MediaService;
use Twig\Environment;

class GalleryChiefController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private AlbumService $albumService,
        private MediaService $mediaService,
        private MediaRepository $mediaRepository,
        private GalleryAccessService $accessService,
        private SectionService $sectionService,
        private SettingService $settingService,
        private StorageLocationRepository $storageLocationRepository,
        private StorageLocationService $storageLocationService,
        private GalleryLocationService $galleryLocationService,
        // Trailing/nullable so existing constructions keep working; without it
        // the chunked-upload protocol below simply reports unavailable.
        private ?\Core\File\ChunkedUploadStore $chunkedUploadStore = null,
        // Trailing/nullable for the same reason: with it, the manage list
        // defaults to the current + previous scout years (?all=1 shows
        // everything); without it, the full unfiltered list as before.
        private ?\Core\Config\ScoutYearService $scoutYearService = null,
        /**
         * Trailing/nullable for the same reason: with it, a new album is
         * filed in the year the chief is actually working in when its own
         * date names no known year; without it, in the public one.
         */
        private ?\Core\ScoutYear\ScoutYearResolver $scoutYearResolver = null,
        /**
         * The buttons other modules add to an album's page (ARCHITECTURE.md
         * §7.6) — the object, not a snapshot: a module registering after
         * this controller was built still reaches it. Null: no buttons.
         */
        private ?\Modules\Gallery\Service\AlbumActionRegistry $albumActions = null,
        /**
         * Who created, changed or deleted an album, or added or removed media
         * (#1459). Trailing/nullable like the rest: without it the gestures
         * work and leave no line.
         */
        private ?\Core\Journal\JournalService $journal = null,
        private CreationGuard $creations = new CreationGuard()
    ) {
    }

    /**
     * One info line for an album or media gesture, written once it has
     * succeeded: who did it and the album's id — never a title or a file name
     * (ARCHITECTURE.md §8.6) — plus the counts that answer « how many photos
     * were lost ? ».
     *
     * @param array<string, mixed> $context
     */
    private function recordGesture(string $type, string $description, array $context): void
    {
        // The gesture has already happened: a journal that cannot be written
        // must not turn a saved album into an error page (a second submit
        // would create a second album). The line goes to the PHP error log.
        try {
            $this->journal?->log('gallery', $type, 'info', $description, $context, AuthSession::getUserAccountId());
        } catch (\Throwable $e) {
            error_log(sprintf(
                'ScoutMagic gallery: could not journal %s %s (%s: %s)',
                $type,
                json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}',
                $e::class,
                \Core\Journal\JournalService::fit($e->getMessage(), 300)
            ));
        }
    }

    /**
     * The year this chief is working in — their preview, their staff year,
     * or the public one. Null when the resolver was not wired.
     */
    private function effectiveScoutYearId(Role $role): ?int
    {
        return $this->scoutYearResolver?->getEffectiveYear(
            \Core\ScoutYear\ScoutYearSession::getPreviewId(),
            $role
        )->id;
    }

    /**
     * GET /gallery/manage
     *
     * @param array<string, string> $params
     */
    public function manage(Request $request, array $params): Response
    {
        [$role, $email] = $this->currentIdentity();

        $sectionLabels = $this->sectionLabels();

        // Recent scout years by default (same two-year window as the
        // chief-facing /gallery list), with ?all=1 as the escape into the
        // whole history — an installation's every album ever has no
        // business being read to manage this season's.
        $showAll = $request->getQuery('all') === '1' || $this->scoutYearService === null;
        $albumRows = $showAll
            ? $this->albumService->findAllForManage()
            : $this->albumService->findForManageByScoutYears($this->recentScoutYearIds());

        $albums = array_map(
            fn(Album $a) => [
                'album' => $a,
                'can_edit' => $this->accessService->canManageAlbum($role, $a->sectionId, $email),
                // The list used to render a hardcoded "Section spécifique" for
                // every scoped album, so it never told a chief WHICH section.
                'section_label' => $a->sectionId !== null
                    ? ($sectionLabels[$a->sectionId] ?? 'Section inconnue')
                    : null,
            ],
            $albumRows
        );

        $this->storageLocationService->ensureDefaultExists();

        return $this->render('@gallery/manage.html.twig', [
            'albums' => $albums,
            'show_all_years' => $showAll,
            'allow_local' => $this->storageLocationRepository->findAll() !== [],
            'allow_external' => (bool) $this->settingService->get('gallery_allow_external', 'gallery', true),
        ]);
    }

    /**
     * GET /gallery/create
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        return $this->render('@gallery/album_form.html.twig', $this->formContext(null));
    }

    /**
     * POST /gallery
     *
     * @param array<string, string> $params
     */
    public function store(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/gallery/create')) !== null) {
            return $guard;
        }

        $created = fn (int $albumId): Response => $this->redirect('/gallery/' . $albumId . '/edit');

        // A double tap is one album, announced once (#2144).
        return $this->creations->once(
            'gallery.album',
            CreationOwner::account(AuthSession::getUserAccountId()),
            $request->getBody(CreationToken::FIELD),
            fn (CreationClaim $claim): Response => $this->createAlbum($request, $claim, $created),
            $created,
            fn (): Response => $this->creationStillRunning('/gallery')
        );
    }

    /**
     * @param callable(int): Response $created
     */
    private function createAlbum(Request $request, CreationClaim $claim, callable $created): Response
    {
        [$role, $email] = $this->currentIdentity();
        $accountId = (int) AuthSession::getUserAccountId();

        try {
            $album = $this->albumService->create(
                (string) $request->getBody('type', Album::TYPE_LOCAL),
                (string) $request->getBody('title', ''),
                $this->nullableString($request->getBody('subtitle')),
                (string) $request->getBody('album_date', date('Y-m-d')),
                $this->nullableInt($request->getBody('section_id')),
                $this->nullableString($request->getBody('external_url')),
                $accountId,
                $role,
                $email,
                $this->effectiveScoutYearId($role),
                $claim->created(...)
            );
        } catch (GalleryException $e) {
            $context = $this->formContext(null);
            $context['submit_error'] = $e->getMessage();
            return $this->render('@gallery/album_form.html.twig', $context)->setStatusCode(422);
        }

        $this->recordGesture('album_created', 'Album créé', ['album_id' => $album->id]);

        return $created($album->id);
    }

    /**
     * GET /gallery/{id}/edit
     *
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || $album->isDelegated()) {
            // A delegated album never appears in this chief-facing surface
            // — reachable only through its owning module.
            return new Response('Not Found', 404);
        }
        // module.json's role_min only says "a chief"; which SECTIONS that
        // chief manages is this module's own rule (Service\
        // GalleryAccessService), and every write path already enforces it.
        // Without it here, the form rendered another section's whole media
        // grid to a chief who cannot touch any of it — and contradicted the
        // can_edit flag manage() computes for the very link that leads here.
        [$role, $email] = $this->currentIdentity();
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            return $this->forbidden(
                "Cet album appartient à une section que vous n'animez pas.",
                $request
            );
        }

        return $this->render('@gallery/album_form.html.twig', $this->formContext($album));
    }

    /**
     * POST /gallery/{id}
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/gallery/' . (int) ($params['id'] ?? 0) . '/edit')) !== null) {
            return $guard;
        }

        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || $album->isDelegated()) {
            return new Response('Not Found', 404);
        }
        [$role, $email] = $this->currentIdentity();

        try {
            $this->albumService->update(
                $album->id,
                (string) $request->getBody('title', ''),
                $this->nullableString($request->getBody('subtitle')),
                (string) $request->getBody('album_date', $album->albumDate),
                $this->nullableInt($request->getBody('section_id')),
                $this->nullableString($request->getBody('external_url')),
                $role,
                $email
            );
        } catch (GalleryException $e) {
            $context = $this->formContext($album);
            $context['submit_error'] = $e->getMessage();
            return $this->render('@gallery/album_form.html.twig', $context)->setStatusCode(422);
        }

        $changed = $this->changedFields($album, $this->albumService->findById($album->id));
        if ($changed !== []) {
            $this->recordGesture('album_updated', 'Album modifié', ['album_id' => $album->id, 'changed' => $changed]);
        }

        return $this->redirect('/gallery/' . $album->id . '/edit');
    }

    /**
     * The names — never the values — of the album fields a save changed.
     *
     * @return list<string>
     */
    private function changedFields(Album $before, ?Album $after): array
    {
        if ($after === null) {
            return [];
        }

        $changed = [];
        $pairs = [
            'title' => [$before->title, $after->title],
            'subtitle' => [$before->subtitle, $after->subtitle],
            'album_date' => [$before->albumDate, $after->albumDate],
            'section_id' => [$before->sectionId, $after->sectionId],
            'external_url' => [$before->externalUrl, $after->externalUrl],
        ];
        foreach ($pairs as $field => [$old, $new]) {
            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * POST /gallery/{id}/delete
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        [$role, $email] = $this->currentIdentity();
        $albumId = (int) $params['id'];
        // Counted before the delete takes the rows with it: the number of
        // photos lost is the whole point of the line.
        $mediaCount = count($this->mediaRepository->findByAlbumId($albumId));

        try {
            $this->albumService->delete($albumId, $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        $this->recordGesture('album_deleted', 'Album supprimé', ['album_id' => $albumId, 'media_count' => $mediaCount]);

        return $this->json(['success' => true]);
    }

    /**
     * POST /gallery/{id}/media — one file per request (module spec: JS
     * uploads in parallel batches of 5 XHR requests).
     *
     * @param array<string, string> $params
     */
    public function uploadMedia(Request $request, array $params): Response
    {
        $csrf = (string) $request->getBody('_csrf_token', '');
        if (($guard = $this->guardCsrfJson($request, $csrf)) !== null) {
            return $guard;
        }

        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || $album->isDelegated()) {
            return $this->json(['success' => false, 'error' => 'Album introuvable.'], 404);
        }

        [$role, $email] = $this->currentIdentity();

        // A large file arrives as a sequence of small chunks through this
        // same route (same RBAC/CSRF), reassembled server-side — what lets
        // the document-root-wide post_max_size stay small (audit M2).
        $uploadId = (string) $request->getBody('upload_id', '');
        if ($uploadId !== '') {
            return $this->uploadMediaChunk($request, $album, $role, $email, $uploadId);
        }

        $uploadedFile = $request->getFile('file');
        if ($uploadedFile === null) {
            return $this->json(['success' => false, 'error' => 'Aucun fichier envoyé.'], 400);
        }

        $accountId = AuthSession::getUserAccountId();

        try {
            $media = $this->mediaService->upload($album, $uploadedFile, $role, $email, $accountId);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true, 'media_id' => $media->id]);
    }

    /**
     * One ~8 MB chunk of a large media upload. Authorisation is re-checked on
     * EVERY chunk (not only when the last one creates the media), so an
     * unauthorised caller can never consume temp disk chunk by chunk; the
     * assembled size is capped by the store while it grows. On the last
     * chunk the assembled file goes through the exact same
     * MediaService::upload() validation (real-MIME allowlist, per-type size
     * ceiling) as a single-POST upload.
     */
    private function uploadMediaChunk(
        Request $request,
        Album $album,
        Role $role,
        string $email,
        string $uploadId
    ): Response
    {
        if ($this->chunkedUploadStore === null) {
            return $this->json(['success' => false, 'error' => 'Envoi fragmenté indisponible.'], 500);
        }

        try {
            $this->mediaService->assertCanUpload($album, $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        $chunk = $request->getFile('file');
        if ($chunk === null || empty($chunk['tmp_name'])) {
            return $this->json(['success' => false, 'error' => 'Aucun fragment envoyé.'], 400);
        }

        $offset = (int) $request->getBody('chunk_offset', '0');
        $isLast = (string) $request->getBody('last', '0') === '1';

        // Assembly ceiling: the larger of the two media limits — the exact
        // per-type ceiling is enforced by MediaService on the finished file.
        $maxMb = max(
            (int) $this->settingService->get('gallery_max_photo_upload_mb', 'gallery', 30),
            (int) $this->settingService->get('gallery_max_video_upload_mb', 'gallery', 2048)
        );

        try {
            $assembled = $this->chunkedUploadStore->appendChunk(
                $uploadId,
                session_id(),
                $offset,
                (string) $chunk['tmp_name'],
                $isLast,
                $maxMb * 1024 * 1024
            );
        } catch (\Core\File\UploadException $e) {
            try {
                $received = $this->chunkedUploadStore->receivedBytes($uploadId, session_id());
            } catch (\Core\File\UploadException) {
                $received = 0;
            }
            return $this->json(['success' => false, 'error' => $e->getMessage(), 'received' => $received], 409);
        }

        if ($assembled === null) {
            return $this->json([
                'success' => true,
                'received' => $this->chunkedUploadStore->receivedBytes($uploadId, session_id())
            ]);
        }

        $syntheticFile = [
            'tmp_name' => $assembled,
            'name' => (string) $request->getBody('name', 'media'),
            'size' => (int) (filesize($assembled) ?: 0),
            'error' => UPLOAD_ERR_OK,
        ];

        try {
            $media = $this->mediaService->upload(
                $album,
                $syntheticFile,
                $role,
                $email,
                AuthSession::getUserAccountId()
            );
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        } finally {
            $this->chunkedUploadStore->discard($uploadId, session_id());
        }

        return $this->json(['success' => true, 'media_id' => $media->id]);
    }

    /**
     * POST /gallery/{id}/media/reorder
     *
     * @param array<string, string> $params
     */
    public function reorderMedia(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || $album->isDelegated()) {
            return $this->json(['success' => false, 'error' => 'Album introuvable.'], 404);
        }

        [$role, $email] = $this->currentIdentity();
        $orderedIds = IntegerInput::idList($data['ordered_ids'] ?? []);
        if ($orderedIds === null) {
            return $this->json(['success' => false, 'error' => 'Identifiant invalide.'], 400);
        }

        try {
            $this->mediaService->reorder($album, $orderedIds, $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true]);
    }

    /**
     * The CSRF check and the album/media pair a per-media action works on:
     * the album exists and is not delegated, and the media belongs to it.
     *
     * @param array<string, string> $params
     * @return array{0: Album, 1: Media, 2: null}|array{0: null, 1: null, 2: Response}
     */
    private function albumMediaFromRequest(Request $request, array $params): array
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return [null, null, $this->json(['success' => false, 'error' => 'Requête invalide.'], 400)];
        }

        $album = $this->albumService->findById((int) $params['id']);
        $media = $album !== null ? $this->mediaRepository->findById((int) $params['media_id']) : null;
        if ($album === null || $album->isDelegated() || $media === null || $media->albumId !== $album->id) {
            return [null, null, $this->json(['success' => false, 'error' => 'Média introuvable.'], 404)];
        }

        return [$album, $media, null];
    }

    /**
     * POST /gallery/{id}/media/{media_id}/delete
     *
     * @param array<string, string> $params
     */
    public function deleteMedia(Request $request, array $params): Response
    {
        [$album, $media, $refusal] = $this->albumMediaFromRequest($request, $params);
        if ($refusal !== null) {
            return $refusal;
        }

        [$role, $email] = $this->currentIdentity();

        try {
            $this->mediaService->delete($media, $album, $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        // One line per gesture, and a gesture removes one media.
        $this->recordGesture('media_deleted', 'Média supprimé', ['album_id' => $album->id, 'count' => 1]);

        return $this->json(['success' => true]);
    }

    /**
     * POST /gallery/{id}/media/{media_id}/retry — « Réessayer » on a failed
     * media (#2148). Same checks as a deletion: CSRF, the media belongs to
     * the album, and MediaService::retry() decides who may.
     *
     * @param array<string, string> $params
     */
    public function retryMedia(Request $request, array $params): Response
    {
        [$album, $media, $refusal] = $this->albumMediaFromRequest($request, $params);
        if ($refusal !== null) {
            return $refusal;
        }

        [$role, $email] = $this->currentIdentity();

        try {
            $queued = $this->mediaService->retry($media, $album, $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        // Not failed any more — a stale page, a second press: the page reloads
        // to show where it stands, and the journal records no retry.
        if ($queued) {
            $this->recordGesture(
                'media_retried',
                'Traitement d\'un média relancé',
                ['album_id' => $album->id, 'count' => 1]
            );
        }

        return $this->json(['success' => true]);
    }

    /**
     * POST /gallery/{id}/media/uploaded — the browser's « this batch is
     * finished » call, so a batch of forty photos leaves ONE journal line
     * and not forty (each file travels in a request of its own).
     *
     * The count is not taken on the browser's word: only the ids that really
     * belong to this album are counted.
     *
     * @param array<string, string> $params
     */
    public function recordUploadedMedia(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || $album->isDelegated()) {
            return $this->json(['success' => false, 'error' => 'Album introuvable.'], 404);
        }
        [$role, $email] = $this->currentIdentity();
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            return $this->json(['success' => false, 'error' => 'Vous ne gérez pas cette section.'], 403);
        }

        $ids = IntegerInput::idList($data['media_ids'] ?? []);
        if ($ids === null) {
            return $this->json(['success' => false, 'error' => 'Identifiant invalide.'], 400);
        }

        $own = [];
        foreach ($this->mediaRepository->findByAlbumId($album->id) as $row) {
            $own[$row->id] = true;
        }
        // Each id once: [7, 7] is one photo.
        $count = count(array_filter(array_unique($ids), static fn (int $id): bool => isset($own[$id])));
        if ($count > 0) {
            $this->recordGesture(
                'media_uploaded',
                'Médias ajoutés à un album',
                ['album_id' => $album->id, 'count' => $count]
            );
        }

        return $this->json(['success' => true, 'count' => $count]);
    }

    /**
     * POST /gallery/{id}/cover
     *
     * @param array<string, string> $params
     */
    public function setCover(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        [$role, $email] = $this->currentIdentity();

        try {
            $this->albumService->setCover((int) $params['id'], (int) ($data['media_id'] ?? 0), $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json(['success' => true]);
    }

    /**
     * POST /gallery/{id}/refresh-og
     *
     * @param array<string, string> $params
     */
    public function refreshOg(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        [$role, $email] = $this->currentIdentity();

        try {
            $album = $this->albumService->refreshOg((int) $params['id'], $role, $email);
        } catch (GalleryException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return $this->json([
            'success' => true,
            'og_title' => $album->ogTitle,
            'og_description' => $album->ogDescription,
            'og_image_url' => $album->ogImageFileId !== null
                ? \Core\File\FilePublicIds::urlFor($album->ogImageFileId)
                : null,
        ]);
    }

    /**
     * @return array<int, string> section id => display name
     */
    private function sectionLabels(): array
    {
        $labels = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            // desk_code is non-nullable in SectionService's own return
            // shape, so it is already the terminal fallback — a further
            // ?? '' after it is unreachable, which PHPStan reports.
            $labels[(int) $section['id']] = (string) ($section['name'] ?? $section['desk_code']);
        }

        return $labels;
    }

    /**
     * @return array{0: Role, 1: string}
     */
    private function currentIdentity(): array
    {
        return [Role::fromString(AuthSession::getRole()), AuthSession::getEmail() ?? ''];
    }

    /**
     * @return array<string, mixed>
     */
    private function formContext(?Album $album): array
    {
        [$role, $email] = $this->currentIdentity();
        $managedSectionIds = $this->accessService->getManagedSectionIds($email);
        $isAdmin = $role->hasAccess(Role::ADMIN);

        $sections = array_values(array_filter(
            $this->sectionService->getAllWithBranches(),
            fn(array $s) => $isAdmin || in_array((int) $s['id'], $managedSectionIds, true)
        ));

        // Media is hidden while a migration is in flight — a partially
        // copied set could otherwise render inconsistently (module spec:
        // "the gallery is not available" during migration).
        $media = $album !== null && !$album->isMigrating() ? $this->mediaRepository->findByAlbumId($album->id) : [];

        $this->storageLocationService->ensureDefaultExists();
        $locations = $this->storageLocationRepository->findAll();
        $defaultLocation = $this->storageLocationRepository->findDefault();

        return [
            'album' => $album,
            'album_actions' => $album !== null ? ($this->albumActions?->collect($album->id) ?? []) : [],
            // And why a contributor is offering nothing, when it has
            // something to say about that (Api\AlbumNote).
            'album_notes' => $album !== null ? ($this->albumActions?->notes($album->id) ?? []) : [],
            // The location the album's files are ACTUALLY on, resolved
            // rather than read. A null `location_id` means « not written
            // down yet », not « nowhere »: the raw column had this page
            // announce « Non défini » about an album plainly sitting on
            // the default. Read-only — an edit form must not pin a row
            // just by being opened.
            'effective_location_id' => $album !== null
                ? $this->galleryLocationService->effectiveLocationId($album)
                : null,
            // Only meaningful for edit/update (a real album, whose title
            // is worth showing in the trail) — create/store pass $album as
            // null, so this falls back to the route's static
            // breadcrumb.label ("Nouvel album") via Twig's default()
            // filter, same as News's editorContext() pattern.
            'breadcrumb_current' => $album?->title,
            'sections' => $sections,
            'allow_local' => $locations !== [],
            'allow_external' => (bool) $this->settingService->get('gallery_allow_external', 'gallery', true),
            'video_upload_allowed' => $this->mediaService->videoUploadAllowed(),
            'max_media_per_album' => (int) $this->settingService->get('gallery_max_media_per_album', 'gallery', 200),
            'locations' => $locations,
            'default_location_id' => $defaultLocation?->id,
            'media' => $album !== null ? array_map(
                fn(Media $m) => [
                    'media' => $m,
                    'thumb_url' => $this->mediaService->resolveUrl($m, $album, 'thumb'),
                    // « Réessayer » only while there is an original to process again (#2148).
                    'original_available' => $m->processingStatus === Media::STATUS_FAILED
                        && $this->mediaService->originalAvailable($m),
                    // … and at most Media::MAX_RETRIES times.
                    'retries_left' => $m->hasRetriesLeft(),
                ],
                $media
            ) : [],
            'csrf_token' => CsrfGuard::generateToken(),
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        $value = (string) ($value ?? '');
        return trim($value) === '' ? null : $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Current + previous scout year ids — the same window
     * GalleryController applies to the family-facing list.
     *
     * @return int[]
     */
    private function recentScoutYearIds(): array
    {
        \assert($this->scoutYearService !== null);

        return $this->scoutYearService->currentAndPreviousYearIds();
    }
}
