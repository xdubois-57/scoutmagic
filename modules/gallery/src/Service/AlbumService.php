<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\File\UploadHandler;
use Core\Http\UrlMetadataFetcher;
use Core\Member\SectionAccountRepository;
use Core\Notification\NotificationService;
use Core\Scheduler\SchedulerService;
use Core\Security\Role;
use Core\ScoutYear\AuthorizationYearService;
use Core\Security\UserAccountRepository;
use Core\Service\DateInput;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageLocation;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationService;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;

class AlbumService
{
    /**
     * Mirror gallery_albums' own column widths (schema.sql): the forms cap
     * these client-side, but a direct POST didn't, and an over-long value
     * reached MySQL in strict mode as a PDOException — a 500 where the user
     * should simply be told the field is too long.
     */
    private const MAX_TITLE_LENGTH = 255;
    private const MAX_SUBTITLE_LENGTH = 255;
    private const MAX_EXTERNAL_URL_LENGTH = 500;
    private const MAX_OG_TITLE_LENGTH = 255;
    private const MAX_OG_IMAGE_URL_LENGTH = 500;

    public function __construct(
        private AlbumRepository $albumRepository,
        private MediaRepository $mediaRepository,
        private GalleryAccessService $accessService,
        private UrlMetadataFetcher $urlMetadataFetcher,
        private StorageBackendFactory $storageBackendFactory,
        private StorageLocationRepository $storageLocationRepository,
        private StorageLocationService $storageLocationService,
        private GalleryLocationService $galleryLocationService,
        private ScoutYearService $scoutYearService,
        private SettingService $settingService,
        private SchedulerService $schedulerService,
        private UploadHandler $uploadHandler,
        private ?NotificationService $notificationService = null,
        private ?UserAccountRepository $userAccountRepository = null,
        private ?StoredFileCleaner $storedFileCleaner = null,
        /**
         * The album folder's `LISEZMOI.txt` (#474). Last and optional so
         * that adding it moved no existing argument; null writes none.
         */
        private ?AlbumReadme $readme = null,
        /**
         * Who a SECTION album is announced to (issue #1348): the accounts
         * personally linked to the section. Optional like the other
         * collaborators; without it a section album tells nobody — never a
         * wider audience than the page allows.
         */
        private ?SectionAccountRepository $sectionAccounts = null,
        /**
         * The years a role may be held in to count today
         * (Core\ScoutYear\AuthorizationYearService): what decides who may
         * still open an old album, and so who is told of it. Optional; without
         * it, the cadres of the date-computed current year.
         */
        private ?AuthorizationYearService $authorizationYears = null
    ) {
    }

    public function findById(int $id): ?Album
    {
        return $this->albumRepository->findById($id);
    }

    /**
     * @return Album[]
     */
    public function findAllForManage(): array
    {
        return $this->albumRepository->findAll();
    }

    /**
     * The manage/chief list scoped to a set of scout years, filtered in
     * SQL instead of loading every album ever created.
     *
     * @param int[] $scoutYearIds
     * @return Album[]
     */
    public function findForManageByScoutYears(array $scoutYearIds): array
    {
        return $this->albumRepository->findByScoutYearIds($scoutYearIds);
    }

    /**
     * Every album another module owns — for the storage administration
     * page, and nothing else. See Repository\AlbumRepository::findDelegated().
     *
     * @return Album[]
     */
    public function findDelegatedForAdministration(): array
    {
        return $this->albumRepository->findDelegated();
    }

    /**
     * @param int[] $sectionIds
     * @param int[] $scoutYearIds
     * @return Album[]
     */
    public function findVisibleForMember(array $sectionIds, array $scoutYearIds): array
    {
        return $this->albumRepository->findVisible($sectionIds, $scoutYearIds);
    }

    /**
     * @throws GalleryException on an invalid type, a disabled type, or a
     *                           section the current chief doesn't manage
     */
    public function create(
        string $type,
        string $title,
        ?string $subtitle,
        string $albumDate,
        ?int $sectionId,
        ?string $externalUrl,
        int $createdBy,
        Role $role,
        string $email,
        /**
         * The year the chief is actually working in — their preview, or
         * their staff year, or the public one
         * (Core\ScoutYear\ScoutYearResolver). Passed in rather than
         * resolved here, because resolving it reads the session and a
         * Service does not (ARCHITECTURE.md, layering). Null keeps the
         * previous behaviour for a caller that has none.
         */
        ?int $effectiveScoutYearId = null,
        /**
         * Told the album's id as soon as it exists, before anything that
         * can still fail and before the notification (Core\Creation, #2144).
         */
        ?\Closure $onCreated = null
    ): Album {
        $this->assertValidType($type);
        $this->assertTypeAllowed($type);
        $this->assertValidDate($albumDate);
        if (!$this->accessService->canManageAlbum($role, $sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        if ($type === Album::TYPE_EXTERNAL) {
            $externalUrl = $this->normalizeExternalUrl($externalUrl);
        } else {
            // A local album has no link of its own; never let one be smuggled
            // in on the side.
            $externalUrl = null;
        }
        $this->assertValidLength($subtitle, self::MAX_SUBTITLE_LENGTH, 'Le sous-titre');
        // The storage location is never chosen by the caller. It comes
        // from the gallery's « emplacement des nouveaux albums » setting,
        // falling back on the site's default — and once written here it
        // does not move: changing the setting later affects the albums
        // created after it, which is exactly what its label promises.
        // Moving an existing album is a superadmin-triggered migration
        // (Configuration > Galerie, onglet « Albums »), never a
        // per-creation choice.
        if ($type === Album::TYPE_LOCAL) {
            $location = $this->galleryLocationService->locationForNewAlbums();
            if ($location === null) {
                throw new GalleryException('Aucun emplacement de stockage par défaut n\'est configuré.');
            }
            $locationId = $location->id;
        } else {
            $locationId = null;
        }

        // External albums: the link is what the chief actually has in
        // hand, the title is fetched from the link's own og:title — never
        // block on it upfront the way a local album (no such source to
        // fall back on) still must.
        $ogTags = null;
        if ($type === Album::TYPE_EXTERNAL && $externalUrl !== null) {
            $ogTags = $this->fetchOgTagsBestEffort($externalUrl);
        }

        if (trim($title) === '') {
            $ogTitle = $ogTags['title'] ?? '';
            if ($type === Album::TYPE_EXTERNAL && trim($ogTitle) !== '') {
                // The scraped title is third-party text of unbounded length —
                // truncate rather than reject, the chief never typed it.
                $title = (string) $this->clamp(trim($ogTitle), self::MAX_TITLE_LENGTH);
            } else {
                $this->assertValidTitle($title);
            }
        }
        $this->assertValidLength($title, self::MAX_TITLE_LENGTH, 'Le titre');

        $scoutYearId = $this->resolveScoutYearId($albumDate, $effectiveScoutYearId);
        $id = $this->albumRepository->create(
            $type,
            $title,
            $subtitle,
            $albumDate,
            $sectionId,
            $scoutYearId,
            $externalUrl,
            $locationId,
            $createdBy
        );
        if ($onCreated !== null) {
            $onCreated($id);
        }

        if ($ogTags !== null) {
            $ogImageFileId = $this->cacheOgImage($id, $ogTags['image'], $createdBy);
            $this->persistOgMetadata($id, $ogTags, $ogImageFileId);
        }

        $created = $this->albumRepository->findById($id);
        \assert($created !== null);
        $this->writeReadme($created);
        $this->dispatchAlbumPublished($created, $createdBy);

        return $created;
    }

    /**
     * Which scout year an album belongs to.
     *
     * The album's OWN date decides, when that year exists in this
     * installation: an album of the November 2024 camp belongs to
     * 2024-2025 whatever today is, and a chief filing photographs months
     * later would otherwise file them under this year. Failing that, the
     * year the chief is working in — their preview or their staff year.
     * `getCurrentYear()`, the date-computed public year, was neither: it
     * ignored the preview, the staff year, the `current_scout_year_id`
     * setting AND the album's date, so an album created « in » 2024-2025
     * and dated November 2024 landed in 2026-2027.
     */
    private function resolveScoutYearId(string $albumDate, ?int $effectiveScoutYearId): int
    {
        $date = DateInput::iso($albumDate);
        if ($date !== null) {
            $year = $this->scoutYearService->findByLabel(ScoutYearService::labelForDate($date));
            if ($year !== null) {
                return (int) $year['id'];
            }
        }

        return $effectiveScoutYearId ?? (int) $this->scoutYearService->getCurrentYear()['id'];
    }

    /**
     * The album folder's `LISEZMOI.txt`, on whichever location the album
     * lives — best effort, see {@see AlbumReadme}. A local album only: an
     * external one has no folder, and a delegated one is never created or
     * renamed through here.
     */
    private function writeReadme(Album $album): void
    {
        if ($this->readme === null || !$album->isLocal() || $album->isDelegated()) {
            return;
        }

        try {
            $location = $this->galleryLocationService->resolveLocationForAlbum($album);
            if ($location === null) {
                return;
            }
            $backend = $this->storageBackendFactory->create($location);
        } catch (\Throwable) {
            // A location that cannot even be opened is reported by its
            // own health check; the album itself was saved.
            return;
        }

        $this->readme->write($album, $backend);
    }

    /**
     * Notification centre + push: "a new album was published".
     *
     * The audience is the album's own. A unit-wide album goes to every
     * identified member. A SECTION album goes to the accounts **personally
     * linked to that section** — to a member who holds a function in it, by
     * the member's Desk address or a confirmed secondary address
     * (Core\Member\SectionAccountRepository). A role alone adds nobody: it used
     * to add every chef, admin and super-administrator to every section, so an
     * administrator who is the parent of children elsewhere was told about
     * albums of sections none of their children is in (issue #1348).
     *
     * The gallery's access rule still applies on top (AlbumVisibility, #1112):
     * below `chief`, a member opens only the albums of the current and the
     * previous scout year, so an older album is announced to the linked cadres
     * who see every year and not to parents, who would only get the 403.
     *
     * An earlier version told everybody (#223): 159 accounts received
     * « Nouvel album — Weekend Waingunga » and a 403 on the link. A
     * notification carries the title and the body, which is precisely what
     * the page was refusing them.
     *
     * dispatch() still re-checks role_min per recipient and never pushes
     * to the chief who created the album.
     */
    private function dispatchAlbumPublished(Album $album, int $createdBy): void
    {
        if ($this->notificationService === null || $this->userAccountRepository === null) {
            return;
        }

        if ($album->sectionId === null) {
            $recipientIds = $this->userAccountRepository->findAllIds();
        } elseif ($this->sectionAccounts === null) {
            return;
        } else {
            $recipientIds = $this->sectionAccounts->accountIdsLinkedToSections(
                [$album->sectionId],
                [$album->scoutYearId]
            );
        }

        // The age rule is the gallery's, and it does not depend on the section:
        // an album outside the current and the previous scout year is refused
        // to a parent whether it is the unit's or their own child's section's
        // (AlbumVisibility). So the rule narrows the audience of BOTH kinds.
        $periodYears = $this->scoutYearService->currentAndPreviousYearIds();
        if (!in_array($album->scoutYearId, $periodYears, true)) {
            if ($this->sectionAccounts === null) {
                // The cadres cannot be named: tell nobody, never everybody.
                return;
            }
            // The age window decides WHICH albums are old; who may still open
            // them is the role the person holds NOW, resolved over the
            // authorization years — the set the page resolves it over. A chef
            // of the previous year only is a parent today and would get the
            // title and a 403; neither is a chef of the date-computed year when
            // the public year was advanced early (review of #1379).
            $recipientIds = array_values(array_intersect(
                $recipientIds,
                $this->sectionAccounts->cadreAccountIds($this->cadreYearIds())
            ));
        }

        $recipients = array_map(
            static fn(int $id): array => ['userAccountId' => $id, 'memberId' => null],
            $recipientIds
        );
        if ($recipients === []) {
            return;
        }

        $this->notificationService->dispatch('gallery.album_published', $recipients, [
            'title' => 'Nouvel album',
            'body' => $album->title,
            'url' => '/gallery',
        ], $createdBy);
    }

    /**
     * The scout years in which holding a chef or administrator function counts
     * for opening any album today.
     *
     * @return int[]
     */
    private function cadreYearIds(): array
    {
        if ($this->authorizationYears !== null) {
            return $this->authorizationYears->resolve()->ids();
        }

        return [(int) $this->scoutYearService->getCurrentYear()['id']];
    }

    /**
     * @throws GalleryException when the current chief doesn't manage the
     *                           album's (old or new) section
     */
    public function update(
        int $id,
        string $title,
        ?string $subtitle,
        string $albumDate,
        ?int $sectionId,
        ?string $externalUrl,
        Role $role,
        string $email
    ): Album {
        $existing = $this->albumRepository->findById($id);
        if ($existing === null || $existing->isDelegated()) {
            // A delegated album is reachable only through its owning
            // module — indistinguishable here from a nonexistent one.
            throw new GalleryException('Album introuvable.');
        }
        $this->assertValidTitle($title);
        $this->assertValidLength($title, self::MAX_TITLE_LENGTH, 'Le titre');
        $this->assertValidLength($subtitle, self::MAX_SUBTITLE_LENGTH, 'Le sous-titre');
        $this->assertValidDate($albumDate);
        if (!$this->accessService->canManageAlbum($role, $existing->sectionId, $email)
            || !$this->accessService->canManageAlbum($role, $sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        $externalUrl = $existing->type === Album::TYPE_EXTERNAL
            ? $this->normalizeExternalUrl($externalUrl)
            : null;

        $this->albumRepository->update($id, $title, $subtitle, $albumDate, $sectionId, $externalUrl);

        if (
            $existing->type === Album::TYPE_EXTERNAL
            && $externalUrl !== null
            && $externalUrl !== $existing->externalUrl
        ) {
            $tags = $this->fetchOgTagsBestEffort($externalUrl);
            if ($tags !== null) {
                $ogImageFileId = $this->cacheOgImage($id, $tags['image'], $existing->createdBy);
                $this->persistOgMetadata($id, $tags, $ogImageFileId);
                $this->discardSupersededOgImage($existing->ogImageFileId, $ogImageFileId);
            }
        }

        $updated = $this->albumRepository->findById($id);
        \assert($updated !== null);

        // Rewritten when what it says changed, and only then: the file
        // names the album and its date, and a save that changed neither
        // has nothing new to tell the folder.
        if ($updated->title !== $existing->title || $updated->albumDate !== $existing->albumDate) {
            $this->writeReadme($updated);
        }

        return $updated;
    }

    /**
     * Deletes the album row (cascades to gallery_media in the DB) and
     * every stored file for it — DB cascade never touches the storage
     * backend, so that cleanup is explicit here (module spec).
     *
     * @throws GalleryException when the current chief doesn't manage this album
     */
    public function delete(int $id, Role $role, string $email): void
    {
        $album = $this->albumRepository->findById($id);
        if ($album === null || $album->isDelegated()) {
            throw new GalleryException('Album introuvable.');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        if ($album->migrationStatus === Album::MIGRATION_IN_PROGRESS) {
            throw new GalleryException('Une migration est en cours pour cet album — réessayez une fois celle-ci '
                . 'terminée.');
        }

        // Read the media rows before anything is removed — their file_ids are
        // the only handle on the staging originals still on disk.
        $media = $this->mediaRepository->findByAlbumId($id);

        if ($album->isLocal()) {
            $location = $this->galleryLocationService->resolveLocationForAlbum($album);
            if ($location !== null) {
                $this->storageBackendFactory->create($location)->deletePrefix((string) $id);
            }
        }

        // Explicit rather than relying on gallery_media's ON DELETE CASCADE:
        // files(id) is referenced by gallery_media.file_id with no ON DELETE
        // clause, so every child row has to be gone before the originals can
        // be reclaimed below — and doing it here makes the outcome identical
        // whether or not the engine actually enforces the cascade.
        foreach ($media as $row) {
            $this->mediaRepository->delete($row->id);
        }

        $this->albumRepository->delete($id);

        foreach ($media as $row) {
            $this->storedFileCleaner?->delete($row->fileId);
        }
        $this->storedFileCleaner?->delete($album->ogImageFileId);
    }

    /**
     * @throws GalleryException when $mediaId doesn't belong to this album,
     *                           or the current chief doesn't manage it
     */
    public function setCover(int $albumId, int $mediaId, Role $role, string $email): void
    {
        $album = $this->albumRepository->findById($albumId);
        if ($album === null || $album->isDelegated()) {
            throw new GalleryException('Album introuvable.');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        if ($album->isMigrating()) {
            throw new GalleryException('Une migration de stockage est en cours pour cet album — réessayez une fois '
                . 'celle-ci terminée.');
        }

        $media = $this->mediaRepository->findById($mediaId);
        if ($media === null || $media->albumId !== $albumId) {
            throw new GalleryException('Ce média n\'appartient pas à cet album.');
        }

        $this->albumRepository->setCoverMediaId($albumId, $mediaId);
    }

    /**
     * @throws GalleryException when the album isn't external, or the fetch fails
     */
    public function refreshOg(int $albumId, Role $role, string $email): Album
    {
        $album = $this->albumRepository->findById($albumId);
        if ($album === null || $album->isDelegated()) {
            throw new GalleryException('Album introuvable.');
        }
        if (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }
        if ($album->isLocal() || $album->externalUrl === null) {
            throw new GalleryException('Cet album n\'est pas un album externe.');
        }

        $tags = $this->ogTags($album->externalUrl);
        if ($tags === null) {
            throw new GalleryException("Impossible de récupérer le lien : {$album->externalUrl}");
        }
        $ogImageFileId = $this->cacheOgImage($albumId, $tags['image'], $album->createdBy);
        $this->persistOgMetadata($albumId, $tags, $ogImageFileId);
        $this->discardSupersededOgImage($album->ogImageFileId, $ogImageFileId);

        $refreshed = $this->albumRepository->findById($albumId);
        \assert($refreshed !== null);

        return $refreshed;
    }

    /**
     * Starts (or retries, after a 'failed' attempt) a background storage
     * migration to a different location — the actual file copy runs out of
     * band via Task\MigrateAlbumStorageHandler, scheduled to run right
     * away (module spec: "in background").
     *
     * @throws GalleryException on an invalid album/target, a migration
     *                           already in progress, or an unhealthy target
     */
    public function startMigration(int $albumId, int $targetLocationId, Role $role, string $email): void
    {
        $album = $this->albumRepository->findById($albumId);
        if ($album === null) {
            throw new GalleryException('Album introuvable.');
        }

        if ($album->isDelegated()) {
            // A delegated album belongs to another module: gallery neither
            // browses it nor edits it, and section management says nothing
            // about who may touch it. Moving it between storage locations is
            // the one thing gallery still owns, and it is an administrator's
            // job — the route is superadmin-only, and this repeats the rule
            // where it is testable rather than trusting the router alone.
            if ($role->level() < Role::ADMIN->level()) {
                throw new GalleryException(
                    'Seul un administrateur peut déplacer un album appartenant à un autre module.'
                );
            }
        } elseif (!$this->accessService->canManageAlbum($role, $album->sectionId, $email)) {
            throw new GalleryException('Vous ne gérez pas cette section.');
        }

        if (!$album->isLocal()) {
            throw new GalleryException('Seuls les albums locaux peuvent être migrés.');
        }
        if ($album->migrationStatus === Album::MIGRATION_IN_PROGRESS) {
            throw new GalleryException('Une migration est déjà en cours pour cet album.');
        }
        // Resolved, not read: an album whose location_id is still null is
        // not an album that lives nowhere — it is one that lives on the
        // default and has not been told so yet. Comparing against the raw
        // null let « migrer vers le défaut » pass as a move to a DIFFERENT
        // location, and the pass that followed had no source to read from.
        $currentLocation = $this->galleryLocationService->resolveLocationForAlbum($album);
        if ($currentLocation === null) {
            throw new GalleryException(
                'Cet album n\'a pas encore d\'emplacement de stockage utilisable — testez vos emplacements avant '
                . 'de le déplacer.'
            );
        }
        if ($targetLocationId === $currentLocation->id) {
            throw new GalleryException('L\'emplacement cible doit être différent de l\'emplacement actuel.');
        }

        $target = $this->storageLocationRepository->findById($targetLocationId);
        if ($target === null) {
            throw new GalleryException('Emplacement cible introuvable.');
        }
        // The invariant Service\DelegatedAlbumService::ensureAlbum() enforces
        // at creation, enforced again at every move: a delegated album must
        // live where gallery can serve it through a genuinely
        // access-controlled path. Migrating one onto a public-prefix
        // location would publish somebody's group photos to anyone holding
        // the URL, silently and for ever.
        if ($album->isDelegated() && $target->servesPubliclyWithoutExpiry()) {
            throw new GalleryException(
                'Cet album appartient à un autre module et ne peut pas être déplacé vers un '
                . 'emplacement à URL publique : ses médias doivent rester servis par ScoutMagic.'
            );
        }

        // The obvious case of two locations that are one place (#2148): the
        // same type, the same target, reached with the same account — one
        // WebDAV address or one S3 endpoint can hold a separate space per
        // account. The task checks again with the storages themselves, for
        // what no configuration shows: a symbolic link, two addresses of
        // one share.
        if (
            $target->type === $currentLocation->type
            && $target->config->target() === $currentLocation->config->target()
            && StorageLocationService::sameCredentialDestination($currentLocation->config, $target->config)
        ) {
            throw new GalleryException(
                'Ces deux emplacements désignent le même endroit : il n\'y a rien à déplacer.'
            );
        }

        $target = $this->storageLocationService->checkFresh($target);
        if ($target->lastCheckOk !== true) {
            throw new GalleryException('Cet emplacement n\'est pas disponible actuellement — testez-le avant de '
                . 'migrer.');
        }

        $this->albumRepository->startMigration($albumId, $target->id);
        $this->schedulerService->scheduleAfter(
            'gallery',
            'migrate_album_storage',
            0,
            ['album_id' => $albumId],
            'album_migration_' . $albumId
        );
    }

    /**
     * @return array{title: ?string, description: ?string, image: ?string}|null null on any fetch failure
     */
    private function fetchOgTagsBestEffort(string $url): ?array
    {
        // Best-effort — module spec: a failed fetch never blocks saving
        // the album, the "Rafraîchir" button lets the chief retry.
        return $this->ogTags($url);
    }

    /**
     * The album's three Open Graph fields, as this module stores them, or
     * null when the page could not be read. An external album shows what
     * the page says to a sharer — its og: tags — and never falls back to
     * the page's <title>, which is what a browser tab says.
     *
     * @return array{title: ?string, description: ?string, image: ?string}|null
     */
    private function ogTags(string $url): ?array
    {
        $metadata = $this->urlMetadataFetcher->fetch($url);
        if ($metadata === null) {
            return null;
        }

        return ['title' => $metadata->ogTitle, 'description' => $metadata->description, 'image' => $metadata->imageUrl];
    }

    /**
     * Best-effort local cache of an og:image (Core\Http\UrlMetadataFetcher::
     * fetchImageBytes()) — never blocks album creation/refresh, exactly
     * like fetchOgTagsBestEffort() above. The image is downloaded once,
     * EXIF-stripped like any other upload (Core\File\UploadHandler), and
     * served the normal way afterward (`/files/{id}`) rather than
     * hotlinked directly from the external site: the CSP img-src is
     * deliberately narrow and can't whitelist an arbitrary third-party
     * domain per album, and hotlinking would leak the viewer's IP/user
     * agent to that third party without consent.
     */
    private function cacheOgImage(int $albumId, ?string $imageUrl, ?int $createdBy): ?int
    {
        if ($imageUrl === null || trim($imageUrl) === '') {
            return null;
        }

        $bytes = $this->urlMetadataFetcher->fetchImageBytes($imageUrl);
        if ($bytes === null || $bytes === '') {
            return null;
        }

        // Best-effort — an unsupported/oversized image just leaves the
        // album without a cached preview, exactly like a failed metadata
        // scrape leaves the title/description null.
        return (new OgImageStore($this->uploadHandler))->store($albumId, $bytes, $createdBy);
    }

    /**
     * Caches the scraped OG metadata, clipped to the widths of the columns
     * holding it (og_title VARCHAR(255), og_image_url VARCHAR(500);
     * og_description is TEXT and needs no cap). Third-party pages can put
     * anything in those tags, and truncating is right here where rejecting
     * would not be: nobody on this side typed these values, and a clipped
     * preview beats a PDOException on album save.
     *
     * Clipping happens at persistence, never before cacheOgImage() — that one
     * has to fetch the FULL og:image URL, and a truncated one fetches nothing.
     *
     * @param array{title: ?string, description: ?string, image: ?string} $tags
     */
    private function persistOgMetadata(int $albumId, array $tags, ?int $ogImageFileId): void
    {
        $this->albumRepository->updateOgMetadata(
            $albumId,
            $this->clamp($tags['title'], self::MAX_OG_TITLE_LENGTH),
            $tags['description'],
            $this->clamp($tags['image'], self::MAX_OG_IMAGE_URL_LENGTH),
            $ogImageFileId
        );
    }

    private function clamp(?string $value, int $max): ?string
    {
        return $value !== null ? mb_substr($value, 0, $max) : null;
    }

    /**
     * Frees the `files` row a previous og:image lived in once a newer one has
     * replaced it on the album — otherwise every "Rafraîchir l'aperçu" click
     * and every URL change left another orphaned image behind.
     */
    private function discardSupersededOgImage(?int $previousFileId, ?int $currentFileId): void
    {
        if ($previousFileId === null || $previousFileId === $currentFileId) {
            return;
        }

        $this->storedFileCleaner?->delete($previousFileId);
    }

    /**
     * An external album's link is rendered as an ordinary href on the member
     * gallery (views/list.html.twig) and the member page, so the scheme is an
     * allowlist, not a formality: FILTER_VALIDATE_URL happily accepts
     * "javascript:alert(1)", which would be stored XSS against every
     * identified member from a chief-level account. http(s) only — the same
     * set Core\Http\UrlMetadataFetcher will actually fetch.
     *
     * @throws GalleryException on a missing, over-long or non-http(s) URL
     */
    private function normalizeExternalUrl(?string $externalUrl): string
    {
        $externalUrl = trim((string) $externalUrl);
        if ($externalUrl === '') {
            throw new GalleryException('Un lien est obligatoire pour un album externe.');
        }
        $this->assertValidLength($externalUrl, self::MAX_EXTERNAL_URL_LENGTH, 'Le lien');

        $scheme = parse_url($externalUrl, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new GalleryException('Le lien doit commencer par http:// ou https://.');
        }
        if (parse_url($externalUrl, PHP_URL_HOST) === null) {
            throw new GalleryException('Ce lien n\'est pas une adresse web valide.');
        }

        return $externalUrl;
    }

    /**
     * @throws GalleryException when $value is longer than the column holding it
     */
    private function assertValidLength(?string $value, int $max, string $label): void
    {
        if ($value !== null && mb_strlen($value) > $max) {
            throw new GalleryException("{$label} ne peut pas dépasser {$max} caractères.");
        }
    }

    private function assertValidType(string $type): void
    {
        if (!in_array($type, Album::TYPES, true)) {
            throw new GalleryException('Type d\'album invalide.');
        }
    }

    /**
     * `album_date` is a DATE column, and what the form posts went into it
     * unread. A dynamic scan put a path-traversal payload there, which
     * MySQL refused as an uncaught PDOException and a 500 — the value was
     * never dangerous, the absence of a check was (SECURITY.md § 35).
     *
     * @throws GalleryException when $value is not a calendar date
     */
    private function assertValidDate(string $value): void
    {
        if (!DateInput::isIso(trim($value))) {
            throw new GalleryException('La date de l\'album n\'est pas une date valide.');
        }
    }

    private function assertValidTitle(string $title): void
    {
        if (trim($title) === '') {
            throw new GalleryException('Le titre est obligatoire.');
        }
    }

    /**
     * Whether a hosted (local) album is allowed to be created is derived
     * from "does at least one storage location currently exist" rather
     * than a separate setting an admin has to remember to keep in sync —
     * Core\Storage\Location\StorageLocationService::ensureDefaultExists()
     * already guarantees one exists on a fresh install, and the "can't
     * delete a location something still stands on" guard already prevents
     * deleting the way into a state where existing hosted albums have
     * none.
     */
    private function assertTypeAllowed(string $type): void
    {
        if ($type === Album::TYPE_LOCAL) {
            if ($this->storageLocationService->ensureDefaultExists() === null) {
                throw new GalleryException('Aucun emplacement de stockage configuré — impossible de créer un album '
                    . 'local.');
            }
            return;
        }

        if (!(bool) $this->settingService->get('gallery_allow_external', 'gallery', true)) {
            throw new GalleryException('Ce type d\'album est désactivé.');
        }
    }
}
