<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Controller;

use Core\File\TemporaryDirectory;
use Core\File\TemporaryFile;
use Core\Config\ScoutYearService;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\SectionContactAccess;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\Security\Role;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\Media;
use Modules\Gallery\Repository\MediaRepository;
use Modules\Gallery\Service\AlbumService;
use Modules\Gallery\Service\AlbumVisibility;
use Modules\Gallery\Service\DelegatedAlbumAccessRegistry;
use Modules\Gallery\Service\GalleryLocationService;
use Modules\Gallery\Service\MediaFileName;
use Modules\Gallery\Service\MediaService;
use Modules\Gallery\Service\ZipDownloadLimiter;
use Core\Storage\Location\Backend\RangeReadableBackend;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\Backend\StorageBackendInterface;
use Core\Storage\Location\StorageLocationService;
use Twig\Environment;

class GalleryController extends AbstractController
{
    /**
     * A delegated album's presigned S3 URL is a bearer credential for as
     * long as it stays valid — kept deliberately short, unlike the 1-hour
     * default ObjectStorageBackend::url() uses for an ordinary album's <img
     * src> (module spec: "a few minutes").
     */
    private const DELEGATED_PRESIGN_TTL = '+5 minutes';

    /**
     * Why an album is refused, said in French to the person who
     * followed the link — a shared address, a page bookmarked while
     * the album was public. It deliberately says nothing about who
     * the album IS visible to: the refusal explains itself without
     * describing the audience.
     */
    private const ALBUM_NOT_VISIBLE_MESSAGE = "Cet album n'est pas accessible avec votre compte.";

    /**
     * Largest slice served in one response. A browser opens a video with
     * `Range: bytes=0-`, i.e. "everything" — honouring that literally would
     * pull a whole 1080p transcode into PHP's memory. Answering with a capped
     * 206 instead is exactly what any streaming server does, and the player
     * simply asks for the next slice.
     */
    private const MAX_RANGE_BYTES = 8 * 1024 * 1024;

    /**
     * Ceiling on a whole-album ZIP. The archive has to be materialized as a
     * string to be returned (Core\Http\Response has no streaming body), so an
     * unbounded album is a guaranteed fatal on memory_limit — a clear refusal
     * beats a white page.
     */
    private const MAX_ZIP_BYTES = 512 * 1024 * 1024;

    /** The text file an incomplete archive carries, ASCII so every unzip tool shows it as written. */
    private const INCOMPLETE_NOTICE_NAME = 'ARCHIVE_INCOMPLETE.txt';

    /** Age past which an album archive left in the temporary directory is stale. */
    private const TEMP_LEFTOVER_MAX_AGE = 6 * 3600;

    /**
     * Said when Service\ZipDownloadLimiter refuses the next whole-album
     * ZIP: what happened and when it will work again, nothing about the
     * exact figure.
     */
    private const ZIP_RATE_LIMITED_MESSAGE =
        'Vous avez téléchargé beaucoup d\'albums en peu de temps — réessayez dans une heure.';

    /**
     * @param int[] $linkedMemberIds
     */
    public function __construct(
        protected Environment $twig,
        private AlbumService $albumService,
        private MediaService $mediaService,
        private MediaRepository $mediaRepository,
        private MemberService $memberService,
        private SectionService $sectionService,
        private ScoutYearService $scoutYearService,
        private StorageBackendFactory $storageBackendFactory,
        private StorageLocationService $storageLocationService,
        private GalleryLocationService $galleryLocationService,
        // Required, never defaulted: a controller built without them would
        // hand out ZIPs with no limit and no journal line, and nothing would
        // say so.
        private ZipDownloadLimiter $zipDownloadLimiter,
        private JournalService $journalService,
        // Both last, with safe defaults, so every existing positional
        // construction of this controller (tests included) keeps working
        // unchanged — same "append-only" discipline as
        // Core\Module\ModuleManifest's `requires` addition. An empty
        // registry and an empty linked-member list mean every delegated
        // album is denied, never accidentally allowed, until both are
        // actually wired.
        private DelegatedAlbumAccessRegistry $delegatedAlbumAccessRegistry = new DelegatedAlbumAccessRegistry(),
        private array $linkedMemberIds = [],
        // Where the album ZIP is assembled (issue #1581): `storage/temp`, a
        // directory only this account can read. Null — a test, a degraded
        // wiring — falls back to the system's temporary directory, as
        // before.
        private ?string $temporaryDirectory = null
    ) {
    }

    /**
     * GET /gallery — albums for the current/previous scout year, matching
     * the member's own sections or unit-wide (module spec). Chiefs and
     * above see every section's albums here too — same bypass show()
     * already grants via isVisible(), so a chief who can open a
     * section-scoped album by direct link isn't left unable to find it in
     * the listing that leads there.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $visibility = $this->visibility();

        if ($visibility->seesEverything()) {
            // Filtered in SQL — the PHP filter over findAllForManage()
            // read the whole album history to keep two years of it. A chief
            // may OPEN an older album (AlbumVisibility::everything()); the
            // list just doesn't lead there.
            $albums = $this->albumService->findForManageByScoutYears($this->relevantScoutYearIds());
        } else {
            // The same years and sections AlbumVisibility::allows() checks
            // on every direct route, stated in SQL — the two are held
            // together by Tests\Modules\Gallery\Service\AlbumVisibilityTest.
            $albums = $this->albumService->findVisibleForMember(
                $visibility->sectionIds(),
                $visibility->scoutYearIds()
            );
        }

        return $this->render('@gallery/list.html.twig', [
            'albums' => array_map(fn(Album $a) => $this->cardContext($a), $albums),
        ]);
    }

    /**
     * GET /gallery/{id} — local albums show their media grid; external
     * albums are just a link, so we send the browser straight to it
     * (module spec: "External albums are clickable — open the link in a
     * new tab" — the app itself never renders their content).
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || $album->isDelegated()) {
            // A delegated album is reachable only through its owning
            // module — never gallery's own pages, direct id or not. Same
            // 404 (not 403) as an unknown id: this must not confirm the
            // album exists.
            return new Response('Not Found', 404);
        }
        if (!$this->isVisible($album)) {
            return $this->forbidden(self::ALBUM_NOT_VISIBLE_MESSAGE, $request);
        }
        if (!$album->isLocal()) {
            return $this->redirect((string) $album->externalUrl);
        }

        [$unavailable, $unavailableReason] = $this->availability($album);

        $mediaRows = $this->mediaRepository->findByAlbumId($album->id);
        $media = $unavailable ? [] : array_map(
            fn(Media $m) => [
                'media' => $m,
                'thumb_url' => $this->mediaService->resolveUrl($m, $album, 'thumb'),
                'medium_url' => $this->mediaService->resolveUrl($m, $album, 'medium'),
            ],
            $mediaRows
        );

        return $this->render('@gallery/album.html.twig', [
            'album' => $album,
            'breadcrumb_current' => $album->title,
            'media' => $media,
            'has_downloadable_media' => !$unavailable && count(array_filter(
                $mediaRows,
                fn(Media $m) => $m->processingStatus === Media::STATUS_DONE
            )) > 0,
            'storage_unavailable' => $unavailable,
            'storage_unavailable_reason' => $unavailableReason,
        ]);
    }

    /**
     * GET /gallery/{id}/download — streams a ZIP of every successfully
     * processed media in a local album: the "large" rendition for photos,
     * and for videos the best available rendition (kept original, else
     * 1080p, else the always-present 720p transcode). Not offered for
     * external albums, which have no hosted media of their own to bundle.
     *
     * Each rendition is spooled to a temp file and handed to ZipArchive by
     * path rather than as a string: addFromString() keeps every entry in
     * memory until close(), so a large album used to hold the entire
     * uncompressed set at once, on top of the finished archive.
     *
     * @param array<string, string> $params
     */
    public function downloadZip(Request $request, array $params): Response
    {
        $album = $this->albumService->findById((int) $params['id']);
        if ($album === null || !$album->isLocal() || $album->isDelegated()) {
            return new Response('Not Found', 404);
        }
        if (!$this->isVisible($album)) {
            return $this->forbidden(self::ALBUM_NOT_VISIBLE_MESSAGE, $request);
        }
        if ($album->isMigrating()) {
            return new Response('Album en cours de migration.', 503);
        }

        // After the visibility check, so an album the caller may not see
        // never spends their budget; before any archive work, so a refusal
        // costs no storage read (issue #1112).
        $accountId = AuthSession::getUserAccountId();
        if ($accountId === null) {
            return $this->forbidden(self::ALBUM_NOT_VISIBLE_MESSAGE, $request);
        }
        $zipToken = $this->zipDownloadLimiter->acquire($accountId);
        if ($zipToken === null) {
            return $this->forbidden(self::ZIP_RATE_LIMITED_MESSAGE, $request)
                ->setStatusCode(429)
                ->setHeader('Retry-After', '3600');
        }

        $media = array_values(array_filter(
            $this->mediaRepository->findByAlbumId($album->id),
            fn(Media $m) => $m->processingStatus === Media::STATUS_DONE
        ));
        if ($media === []) {
            return new Response('Not Found', 404);
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return new Response('Not Found', 404);
        }

        $storage = $this->storageBackendFactory->create($location);

        // Both are allocated INSIDE the try below: the allocation can throw
        // (TemporaryDirectory / TemporaryFile refuse rather than fall back to
        // a shared directory), and the finally must then still remove
        // whichever of the two was already created.
        $spoolDir = null;
        $tempZipPath = null;

        // A download the client aborted never reached the code that deletes
        // its archive; `storage/temp` is no longer reaped by the system, so
        // what is hours old is swept here (`gallery_zip_` also covers the
        // `gallery_zip_spool_` directories).
        TemporaryDirectory::sweepOlderThan($this->temporaryDirectory(), 'gallery_zip_', self::TEMP_LEFTOVER_MAX_AGE);

        // Set once the finished archive is handed to the Response to stream —
        // it then owns the temp file's deletion, so finally must not remove it
        // first (audit M10). Every error path leaves this false and finally
        // cleans up as before.
        $handedOff = false;

        try {
            try {
                $spoolDir = $this->makeTempDir('gallery_zip_spool_');
                $tempZipPath = TemporaryFile::createIn($this->temporaryDirectory(), 'gallery_zip_');
            } catch (\RuntimeException) {
                return new Response('Archive indisponible.', 500);
            }

            $zip = new \ZipArchive();
            if ($zip->open($tempZipPath, \ZipArchive::OVERWRITE | \ZipArchive::CREATE) !== true) {
                return new Response('Archive indisponible.', 500);
            }

            $spooled = 0;
            $attempts = 0;
            $totalBytes = 0;
            foreach ($media as $m) {
                $path = $this->bestDownloadPath($m);
                if ($path === null) {
                    continue;
                }
                try {
                    $contents = $storage->get($path);
                } catch (\RuntimeException) {
                    // Left out, but counted: the archive says how many
                    // below, and the journal line says it too.
                    continue;
                }

                $totalBytes += strlen($contents);
                if ($totalBytes > self::MAX_ZIP_BYTES) {
                    $zip->close();
                    return new Response(
                        'Cet album est trop volumineux pour être téléchargé en une seule archive — '
                        . 'ouvrez les médias un par un depuis la galerie.',
                        413
                    );
                }

                // The same name this media downloads under on its own
                // (Service\MediaFileName): the id is part of it, so two
                // photos a phone both called IMG_1234 stay two entries
                // here AND two files in the folder somebody saves them
                // into one at a time.
                $added = $this->addSpooledEntry(
                    $zip,
                    $spoolDir . '/' . $attempts++,
                    $contents,
                    MediaFileName::forMedia($m)
                );
                unset($contents);
                // Counted only once the entry is really in the archive: a
                // full disk must read as a missing media, not as a complete
                // archive (issue #1503).
                if ($added) {
                    $spooled++;
                }
            }
            $expected = count($media);
            $missing = $expected - $spooled;

            if ($spooled === 0) {
                // Not a single media could be read: an empty archive with a
                // 200 would read as « this album is empty » and would have
                // spent one of the ten an hour. Said plainly instead, and
                // the attempt given back (issue #1503).
                $zip->close();
                $this->zipDownloadLimiter->release($zipToken);
                $this->journalService->log(
                    'gallery',
                    'gallery_album_zip_unreadable',
                    'warning',
                    'Téléchargement d\'un album (ZIP) impossible : aucun média lisible',
                    ['album_id' => $album->id, 'expected' => $expected, 'included' => 0],
                    $accountId
                );

                return new Response(
                    'Les médias de cet album sont momentanément illisibles : l\'archive n\'a pas pu être créée. '
                    . 'Réessayez dans quelques instants ; ce téléchargement n\'a pas été décompté.',
                    503
                );
            }

            if ($missing > 0) {
                // Appended AFTER the media, so the archive's first entries
                // are still the album's own.
                $zip->addFromString(self::INCOMPLETE_NOTICE_NAME, $this->incompleteNotice($missing, $expected));
            }
            if (!$this->closeArchive($zip)) {
                // The archive could not be written out: nothing was handed
                // over, so the attempt is given back like an unreadable one.
                $this->zipDownloadLimiter->release($zipToken);
                $this->journalService->log(
                    'gallery',
                    'gallery_album_zip_unreadable',
                    'warning',
                    'Téléchargement d\'un album (ZIP) impossible : archive non écrite',
                    ['album_id' => $album->id, 'expected' => $expected, 'included' => 0],
                    $accountId
                );

                return new Response('Archive indisponible.', 500);
            }

            // One line per archive actually handed over: the album's id, how
            // many media it was meant to hold and how many it does, and who
            // asked for it — no title, no name. A gap is a `warning`.
            $this->journalService->log(
                'gallery',
                'gallery_album_zip_downloaded',
                $missing > 0 ? 'warning' : 'info',
                'Téléchargement d\'un album complet (ZIP)',
                ['album_id' => $album->id, 'expected' => $expected, 'included' => $spooled],
                $accountId
            );

            // Stream the finished archive straight off disk rather than
            // reading the whole thing into a PHP string first (audit M10): the
            // renditions were already spooled to disk, so this removes the last
            // whole-archive buffer. The Response deletes the temp file after
            // streaming it.
            $handedOff = true;

            return (new Response())
                ->setBodyFile($tempZipPath, true)
                ->setHeader('Content-Type', 'application/zip')
                ->setHeader('Content-Disposition', 'attachment; filename="' . $this->zipFileName($album) . '"')
                ->setHeader('Content-Length', (string) filesize($tempZipPath));
        } finally {
            // Runs on every exit path above, including the early refusals. The
            // temp zip is left for the Response only on the success path.
            if (!$handedOff && $tempZipPath !== null) {
                @unlink($tempZipPath);
            }
            if ($spoolDir !== null) {
                $this->removeDirectory($spoolDir);
            }
        }
    }

    /**
     * Writes one media's bytes to $spoolPath and adds that file to the
     * archive as $entryName. True only when the whole file was written AND
     * the archive took it: a short write (full disk) or a refused entry
     * leaves the media out, and the caller counts it as missing.
     */
    protected function addSpooledEntry(\ZipArchive $zip, string $spoolPath, string $contents, string $entryName): bool
    {
        $written = @file_put_contents($spoolPath, $contents);
        if ($written !== strlen($contents)) {
            return false;
        }

        return $zip->addFile($spoolPath, $entryName);
    }

    /**
     * Finalises the archive: ZipArchive only writes it out on close(), and
     * that is where a full disk shows.
     */
    protected function closeArchive(\ZipArchive $zip): bool
    {
        return $zip->close();
    }

    /**
     * GET /gallery/media/{media_id}/download — saves ONE media, at the
     * best quality this site keeps of it, under the name the album's own
     * zip gives it (Service\MediaFileName).
     *
     * Its own route rather than a `download` attribute on the rendition's
     * URL, for two reasons the lightbox used to live with:
     *
     * - `download` is ignored cross-origin, and with S3 storage the
     *   rendition URL IS cross-origin — so on those installations the
     *   button opened a tab instead of saving anything, which is why it
     *   had to be labelled vaguely and paired with a second button;
     * - the browser then names the file after the storage key, which is
     *   an internal path, and two photos saved from the same album could
     *   land on the same name and overwrite each other.
     *
     * Here the bytes always travel through the application, which costs
     * one stream on an S3 install and buys a `Content-Disposition` the
     * browser has to honour, with a name that is unique per media.
     *
     * Same visibility rules as serveMedia() below, delegated albums
     * included — the one difference being that a delegated album streams
     * rather than redirecting to a presigned URL, since a redirect would
     * lose the filename.
     *
     * @param array<string, string> $params
     */
    public function downloadMedia(Request $request, array $params): Response
    {
        $media = $this->mediaRepository->findById((int) ($params['media_id'] ?? 0));
        if ($media === null) {
            return new Response('Not Found', 404);
        }

        $album = $this->albumService->findById($media->albumId);
        if ($album === null) {
            return new Response('Not Found', 404);
        }

        if ($album->isDelegated()) {
            \assert($album->ownerType !== null && $album->ownerId !== null);
            $role = Role::fromString(AuthSession::getRole());
            if (!$this->delegatedAlbumAccessRegistry->isMediaAllowed(
                $album->ownerType,
                $album->ownerId,
                $media->id,
                $role,
                $this->linkedMemberIds,
                AuthSession::getUserAccountId()
            )) {
                return new Response('Not Found', 404);
            }
        } elseif (!$this->isVisible($album)) {
            return $this->forbidden(self::ALBUM_NOT_VISIBLE_MESSAGE, $request);
        }

        if ($album->isMigrating()) {
            return new Response('Album en cours de migration.', 503);
        }

        // The best rendition this site actually kept — the same choice
        // the album's zip makes for the same media, so the file somebody
        // saves one at a time is byte-for-byte the one they would have
        // got in the archive.
        $path = $this->bestDownloadPath($media);
        if ($path === null) {
            return new Response('Not Found', 404);
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return new Response('Not Found', 404);
        }

        $backend = $this->storageBackendFactory->create($location);
        $mimeType = $media->isVideo() ? 'video/mp4' : 'image/jpeg';
        $disposition = 'attachment; filename="' . MediaFileName::forMedia($media) . '"';

        $localPath = $backend->localPath($path);
        if ($localPath !== null) {
            return (new Response())
                ->setBodyFile($localPath)
                ->setHeader('Content-Type', $mimeType)
                ->setHeader('Content-Length', (string) (filesize($localPath) ?: 0))
                ->setHeader('Content-Disposition', $disposition)
                ->setHeader('Cache-Control', 'private, no-store');
        }

        try {
            $contents = $backend->get($path);
        } catch (\RuntimeException) {
            return new Response('Not Found', 404);
        }

        return (new Response($contents))
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Content-Length', (string) strlen($contents))
            ->setHeader('Content-Disposition', $disposition)
            ->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /gallery/media/{media_id}/{size} — streams a local-storage
     * rendition. Only reached for the local backend: Service\MediaService
     * ::resolveUrl() gives a direct S3/CDN URL instead when S3 is active,
     * so this route is never linked to in that case (still role-gated by
     * module.json's role_min: identified either way).
     *
     * module.json's role_min only establishes that the caller is an
     * identified member — it says nothing about WHICH albums they may see,
     * so this applies the same isVisible() scoping — section AND scout
     * year — show() and downloadZip() do. Without it, sequential media ids
     * made every section-scoped album's photos readable by any logged-in
     * member, and every past year's album too until issue #1112.
     * (A delegated album takes its own branch below, where
     * Service\DelegatedAlbumAccessRegistry decides instead.)
     *
     * A rendition's storage key never changes once processed (a re-upload
     * gets a new media id, never a rewritten key), so it doubles as a
     * stable ETag computed with no I/O — letting a conditional GET (every
     * plain page reload sends one) short-circuit to an empty 304 without
     * ever touching the storage backend, instead of re-reading/re-sending
     * the full file every single time.
     *
     * @param array<string, string> $params
     */
    public function serveMedia(Request $request, array $params): Response
    {
        $mediaId = (int) ($params['media_id'] ?? 0);
        $size = (string) ($params['size'] ?? '');

        $media = $this->mediaRepository->findById($mediaId);
        if ($media === null) {
            return new Response('Not Found', 404);
        }

        $album = $this->albumService->findById($media->albumId);
        if ($album === null) {
            return new Response('Not Found', 404);
        }

        if ($album->isDelegated()) {
            return $this->serveDelegatedMedia($album, $media, $size);
        }

        if (!$this->isVisible($album)) {
            return $this->forbidden(self::ALBUM_NOT_VISIBLE_MESSAGE, $request);
        }
        if ($album->isMigrating()) {
            return new Response('Album en cours de migration.', 503);
        }

        $path = $this->pathForSize($media, $size);
        if ($path === null) {
            return new Response('Not Found', 404);
        }

        $etag = '"' . md5($path) . '"';
        $ifNoneMatch = trim((string) $request->getServer('HTTP_IF_NONE_MATCH', ''));
        if ($ifNoneMatch === $etag || $ifNoneMatch === '*') {
            return (new Response('', 304))
                ->setHeader('ETag', $etag)
                ->setHeader('Accept-Ranges', 'bytes')
                ->setHeader('Cache-Control', 'private, max-age=31536000');
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return new Response('Not Found', 404);
        }

        $backend = $this->storageBackendFactory->create($location);
        $mimeType = $this->mimeTypeFor($media, $size);

        $ranged = $this->serveRange($request, $backend, $path, $etag, $mimeType);
        if ($ranged !== null) {
            return $ranged;
        }

        // No Range header: stream a local object straight off disk rather than
        // reading a whole (up to 2 GB) video into a PHP string (audit M10).
        $localPath = $backend->localPath($path);
        if ($localPath !== null) {
            return (new Response())
                ->setBodyFile($localPath)
                ->setHeader('Content-Type', $mimeType)
                ->setHeader('Content-Length', (string) (filesize($localPath) ?: 0))
                ->setHeader('Accept-Ranges', 'bytes')
                ->setHeader('Cache-Control', 'private, max-age=31536000')
                ->setHeader('ETag', $etag);
        }

        try {
            $contents = $backend->get($path);
        } catch (\RuntimeException) {
            return new Response('Not Found', 404);
        }

        return (new Response($contents))
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Content-Length', (string) strlen($contents))
            ->setHeader('Accept-Ranges', 'bytes')
            ->setHeader('Cache-Control', 'private, max-age=31536000')
            ->setHeader('ETag', $etag);
    }

    /**
     * A 206/416 answer to a `Range:` request, or null to fall through to the
     * ordinary full response (no Range header, an unusable one, a backend
     * that cannot read a slice at all, or one that can't report the object's
     * size — RFC 9110 lets a server ignore Range, so falling through is
     * always a valid outcome).
     *
     * Without this a video was only ever served whole, which meant the whole
     * transcode in memory per request AND no seeking in the player: every
     * scrub restarted the download from byte zero.
     *
     * A backend WITHOUT the range capability falls through rather than
     * being refused, and the difference matters: an image served from such
     * a destination is perfectly fine whole, so the honest answer is to
     * ignore the header. What is genuinely broken there is video, and that
     * is refused where a video is uploaded, not where one is read.
     */
    private function serveRange(
        Request $request,
        StorageBackendInterface $backend,
        string $path,
        string $etag,
        string $mimeType
    ): ?Response {
        $header = trim((string) $request->getServer('HTTP_RANGE', ''));
        if ($header === '' || !$backend instanceof RangeReadableBackend) {
            return null;
        }

        $total = $backend->size($path);
        if ($total === null || $total <= 0) {
            return null;
        }

        $range = self::parseByteRange($header, $total);
        if ($range === false) {
            return (new Response('', 416))
                ->setHeader('Content-Range', 'bytes */' . $total)
                ->setHeader('Accept-Ranges', 'bytes');
        }
        if ($range === null) {
            return null;
        }

        [$start, $end] = $range;
        $end = min($end, $start + self::MAX_RANGE_BYTES - 1, $total - 1);
        $length = $end - $start + 1;

        try {
            $bytes = $backend->getRange($path, $start, $length);
        } catch (\RuntimeException) {
            return new Response('Not Found', 404);
        }

        // **The range announced describes the bytes in hand, never the
        // bytes asked for.** A backend may answer short — a size read
        // from a listing that has since changed, a share that truncates
        // mid-transfer, a server-side chunk ceiling — and the range read
        // itself tolerates that on purpose, because `ProtectedCopier`
        // walks a file in fixed slices and its last one always overruns
        // the end. Here there is no such tail to allow: `$end` was
        // already clamped to `$total - 1` above, so a short body is the
        // backend falling short. Announcing the requested `$end` beside a
        // `Content-Length` taken from the shorter body would hand the
        // player a 206 that contradicts itself, which is the one thing a
        // range response must never do.
        $served = strlen($bytes);
        if ($served === 0) {
            return new Response('Not Found', 404);
        }
        $end = $start + $served - 1;

        return (new Response($bytes, 206))
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Content-Length', (string) $served)
            ->setHeader('Content-Range', "bytes {$start}-{$end}/{$total}")
            ->setHeader('Accept-Ranges', 'bytes')
            ->setHeader('Cache-Control', 'private, max-age=31536000')
            ->setHeader('ETag', $etag);
    }

    /**
     * Parses a single-range `bytes=` header against a known object size.
     *
     * @return array{0: int, 1: int}|false|null [start, end] inclusive;
     *         false when the range is well-formed but entirely outside the
     *         object (a 416 is the useful answer); null when the header is
     *         something this endpoint does not implement (multi-range, other
     *         units, malformed) and the caller should just serve the whole
     *         thing.
     */
    private static function parseByteRange(string $header, int $total): array|false|null
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/', $header, $matches) !== 1) {
            return null;
        }

        [, $firstRaw, $lastRaw] = $matches;
        if ($firstRaw === '' && $lastRaw === '') {
            return null;
        }

        if ($firstRaw === '') {
            // Suffix form: the last N bytes.
            $suffix = (int) $lastRaw;
            if ($suffix <= 0) {
                return false;
            }
            $start = max(0, $total - $suffix);
            return [$start, $total - 1];
        }

        $start = (int) $firstRaw;
        if ($start >= $total) {
            return false;
        }
        $end = $lastRaw === '' ? $total - 1 : min((int) $lastRaw, $total - 1);
        if ($end < $start) {
            return false;
        }

        return [$start, $end];
    }

    /**
     * The delegated-album path of serveMedia() above: the ownership
     * checker registry is consulted before anything else — before the
     * migration check, before resolving a size to a stored path, before
     * touching the storage backend at all — so a denial never depends on
     * (and never leaks through timing on) any of that. Fail-closed: an
     * owner_type with no registered checker is denied exactly like a
     * checker that actively refuses (Service\DelegatedAlbumAccessRegistry).
     *
     * No ETag/max-age caching here, unlike the ordinary path above — every
     * response, including the S3 redirect, carries
     * `Cache-Control: private, no-store` (module spec) so no shared cache
     * or service worker ever retains a delegated media response or the
     * presigned URL it points to.
     */
    private function serveDelegatedMedia(Album $album, Media $media, string $size): Response
    {
        \assert($album->ownerType !== null && $album->ownerId !== null);

        // Per media, not only per album: an owner can withhold one media
        // of an album its reader may otherwise open — a group, the images
        // of a post moderation hid (issue #1119).
        $role = Role::fromString(AuthSession::getRole());
        if (!$this->delegatedAlbumAccessRegistry->isMediaAllowed(
            $album->ownerType,
            $album->ownerId,
            $media->id,
            $role,
            $this->linkedMemberIds,
            AuthSession::getUserAccountId()
        )) {
            return new Response('Not Found', 404);
        }

        if ($album->isMigrating()) {
            return new Response('Album en cours de migration.', 503);
        }

        // Covers both an unknown $size and a still-pending/failed media
        // (Repository\Media's derived paths are null until processing
        // marks it done) — never a 500 either way.
        $path = $this->pathForSize($media, $size);
        if ($path === null) {
            return new Response('Not Found', 404);
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return new Response('Not Found', 404);
        }

        // Service\DelegatedAlbumService::ensureAlbum() refuses to create a
        // delegated album on a location that serves permanent public URLs,
        // because such a URL is world-readable and defeats the access
        // control entirely. That invariant was only enforced at creation
        // time: a superadmin adding a public URL to a location later would
        // silently turn the short presign below into a permanent,
        // unauthenticated link. Re-assert it here, where the bytes are
        // actually handed out (SECURITY.md § Gallery).
        //
        // Asked of the LOCATION, never of one backend's own fields. The
        // question lives on Config\LocationConfig so that every kind of
        // storage has to answer it — a check written as « is this an S3
        // config with a public prefix » answers « no » for every kind that
        // did not exist when it was written, which is the one way this
        // guard can fail and publish somebody's private photographs.
        if ($location->servesPubliclyWithoutExpiry()) {
            return new Response('Not Found', 404);
        }

        $backend = $this->storageBackendFactory->create($location);

        // Minted fresh for this one request, never stored or logged — a
        // presigned URL is a bearer credential for as long as it stays
        // valid, hence the short TTL (self::DELEGATED_PRESIGN_TTL) instead
        // of the 1-hour default an ordinary album's own <img src> uses.
        // Null means this destination cannot hand the visitor anything, so
        // the bytes go out through here instead — which is the ordinary
        // case for the local disk, and for every destination without
        // signed URLs.
        $url = $backend->directUrl($path, self::DELEGATED_PRESIGN_TTL);
        if ($url !== null) {
            return (new Response('', 302))
                ->setHeader('Location', $url)
                ->setHeader('Cache-Control', 'private, no-store');
        }

        try {
            $contents = $backend->get($path);
        } catch (\RuntimeException) {
            return new Response('Not Found', 404);
        }

        return (new Response($contents))
            ->setHeader('Content-Type', $this->mimeTypeFor($media, $size))
            ->setHeader('Content-Length', (string) strlen($contents))
            ->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The stored rendition path for a given size — null for an unknown
     * $size or one that hasn't finished processing yet
     * (Repository\Media's thumb/medium/large/original paths stay null
     * until Task\ProcessPhotoHandler/ProcessVideoHandler mark it done).
     * Shared by both the ordinary and the delegated serving path above.
     */
    private function pathForSize(Media $media, string $size): ?string
    {
        // Delegates rather than duplicating the mapping: Service\MediaService
        // ::resolveUrl() decides which sizes exist for the <img src> side, and
        // the two must never disagree on it.
        return MediaService::pathForSize($media, $size);
    }

    /**
     * Thumbs are always a JPEG (even for a video, whose thumb is an
     * extracted frame) — every other rendition follows the media's own
     * type. Shared by both the ordinary and the delegated serving path.
     */
    private function mimeTypeFor(Media $media, string $size): string
    {
        return $media->isVideo() && $size !== 'thumb' ? 'video/mp4' : 'image/jpeg';
    }

    /**
     * @return int[]
     */
    private function linkedSectionIds(string $email): array
    {
        $ids = [];
        $allSections = $this->sectionService->getAllWithBranches();
        foreach ($this->relevantScoutYearIds() as $scoutYearId) {
            // The one reading of « which sections concern this account » —
            // shared with the calendar's personal scope and the staffs page
            // (issue #1348) instead of a third hand-written loop.
            $codes = SectionContactAccess::linkedSectionCodes(
                $this->memberService->getLinkedMembers($email, $scoutYearId)
            );
            foreach ($allSections as $section) {
                if (in_array($section['desk_code'], $codes, true)) {
                    $ids[] = (int) $section['id'];
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * @return int[]
     */
    private function relevantScoutYearIds(): array
    {
        return $this->scoutYearService->currentAndPreviousYearIds();
    }

    /**
     * Every direct route (show, downloadZip, downloadMedia, serveMedia) asks
     * this, and index() lists from the same AlbumVisibility — one rule for
     * the year AND the section (issue #1112).
     */
    private function isVisible(Album $album): bool
    {
        return $this->visibility()->allows($album);
    }

    /**
     * The caller's album visibility. A chief is decided before the linked
     * sections are looked up, so a chief's request reads no roster.
     */
    private function visibility(): AlbumVisibility
    {
        if (Role::fromString(AuthSession::getRole())->hasAccess(Role::CHIEF)) {
            return AlbumVisibility::everything();
        }

        return AlbumVisibility::forMember(
            $this->relevantScoutYearIds(),
            $this->linkedSectionIds(AuthSession::getEmail() ?? '')
        );
    }

    /**
     * Whether an album's media can be shown right now, and why not when they
     * can't — a migration in flight, or a storage location failing its
     * (TTL-cached) health check.
     *
     * @return array{0: bool, 1: ?string}
     */
    private function availability(Album $album): array
    {
        if (!$album->isLocal()) {
            return [false, null];
        }
        if ($album->isMigrating()) {
            return [true, 'Cet album est en cours de migration vers un autre emplacement de stockage.'];
        }

        $location = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($location === null) {
            return [false, null];
        }

        $location = $this->storageLocationService->checkFresh($location);
        return $location->lastCheckOk === false
            ? [true, $location->lastCheckError]
            : [false, null];
    }

    /**
     * What the archive says about itself when media are missing: how many,
     * out of how many, and that a later attempt may be complete. French, as
     * it is read by a parent; no file name, no title.
     */
    private function incompleteNotice(int $missing, int $expected): string
    {
        return "Cette archive est incomplète.\r\n\r\n"
            . $missing . ' média' . ($missing > 1 ? 's' : '') . ' sur ' . $expected
            . ($missing > 1 ? ' n\'ont' : ' n\'a') . " pas pu être lu" . ($missing > 1 ? 's' : '')
            . " au moment du téléchargement (stockage momentanément indisponible).\r\n"
            . "Réessayez dans quelques instants pour obtenir l'album complet.\r\n";
    }

    /**
     * A safe, non-empty download filename. A title made entirely of
     * non-ASCII characters (or punctuation) slugified to the empty string,
     * which produced a bare ".zip" the browser had nothing to do with.
     */
    private function zipFileName(Album $album): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($album->title)), '-');

        return ($slug !== '' ? $slug : 'album-' . $album->id) . '.zip';
    }

    /** Where the album ZIP is assembled: `storage/temp` when it was wired (issue #1581). */
    private function temporaryDirectory(): string
    {
        return $this->temporaryDirectory ?? sys_get_temp_dir();
    }

    private function makeTempDir(string $prefix): string
    {
        return TemporaryDirectory::createIn($this->temporaryDirectory(), $prefix);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }

    private function bestDownloadPath(Media $m): ?string
    {
        if ($m->isVideo()) {
            return $m->originalPath ?? $m->largePath ?? $m->mediumPath;
        }
        return $m->largePath ?? $m->mediumPath ?? $m->thumbPath;
    }


    /**
     * @return array<string, mixed>
     */
    private function cardContext(Album $album): array
    {
        [$unavailable, $unavailableReason] = $this->availability($album);

        $coverUrl = null;
        if (!$unavailable && $album->coverMediaId !== null) {
            $cover = $this->mediaRepository->findById($album->coverMediaId);
            $coverUrl = $cover !== null ? $this->mediaService->resolveUrl($cover, $album, 'thumb') : null;
        } elseif (!$album->isLocal()) {
            $coverUrl = $album->ogImageFileId !== null ? \Core\File\FilePublicIds::urlFor($album->ogImageFileId) : null;
        }

        return [
            'album' => $album,
            'cover_url' => $coverUrl,
            'display_title' => $album->displayTitle(),
            'storage_unavailable' => $unavailable,
            'storage_unavailable_reason' => $unavailableReason,
        ];
    }
}
