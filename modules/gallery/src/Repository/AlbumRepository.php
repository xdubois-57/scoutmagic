<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Repository;

use Core\Database\LikePattern;
use Core\Security\EncryptionService;

class AlbumRepository
{
    /** The context of `title_encrypted`: the clear column's own name. */
    public const TITLE_CONTEXT = 'gallery_albums.title';

    /**
     * $encryption is optional so that a reader which never shows a title (a
     * photo-processing task) need not carry it; without it, a delegated
     * album's title reads as '' and is never written in clear (create()
     * refuses rather than store it).
     */
    public function __construct(private \PDO $pdo, private ?EncryptionService $encryption = null)
    {
    }

    public function findById(int $id): ?Album
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gallery_albums WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * All albums, newest activity date first — the chief "manage" list
     * (unfiltered; Service\GalleryAccessService applies section scoping).
     * Delegated albums (owner_type IS NOT NULL) are always excluded: they
     * are reachable only through their owning module, never through
     * gallery's own management pages.
     *
     * @return Album[]
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM gallery_albums WHERE owner_type IS NULL ORDER BY album_date DESC, id '
            . 'DESC');
        return $stmt !== false ? array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC)) : [];
    }

    /**
     * findAll() narrowed to a set of scout years, in SQL — the chief
     * list and the management page both default to the recent years, and
     * an installation's whole album history has no business being read
     * to show them (idx_gallery_albums_scout_year backs the filter).
     *
     * @param int[] $scoutYearIds
     * @return Album[]
     */
    public function findByScoutYearIds(array $scoutYearIds): array
    {
        if ($scoutYearIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($scoutYearIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM gallery_albums WHERE owner_type IS NULL AND scout_year_id IN ({$placeholders}) ORDER BY "
                . "album_date DESC, id DESC"
        );
        $stmt->execute(array_values($scoutYearIds));

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every delegated album (owner_type IS NOT NULL) — the complement of
     * findAll() above.
     *
     * Deliberately NOT for browsing or editing: what a delegated album
     * holds and who may see it belong to the module that owns it. It exists
     * for the one thing an administrator legitimately does with such an
     * album from gallery's side — see where it lives and move it — which
     * was impossible while gallery's own configuration page could not so
     * much as list it. An album nobody can see is an album whose storage
     * bill nobody can explain.
     *
     * @return Album[]
     */
    public function findDelegated(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM gallery_albums WHERE owner_type IS NOT NULL ORDER BY owner_type ASC, owner_id ASC'
        );

        return $stmt !== false ? array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC)) : [];
    }

    /**
     * Albums visible to an identified member: matching one of the given
     * section ids, or unit-wide (section_id IS NULL), for one of the
     * given scout years — the public gallery list (module spec: "current
     * or previous year"). $sectionIds may be empty (member linked to no
     * section) — unit-wide albums still show.
     *
     * Delegated albums (owner_type IS NOT NULL) are always excluded — same
     * reasoning as findAll() above; a delegated album is never section/
     * scout-year visible in gallery's own sense, since a member's access
     * to it is decided entirely by its owning module's own rule.
     *
     * @param int[] $sectionIds
     * @param int[] $scoutYearIds
     * @return Album[]
     */
    public function findVisible(array $sectionIds, array $scoutYearIds): array
    {
        if ($scoutYearIds === []) {
            return [];
        }

        $yearPlaceholders = implode(',', array_fill(0, count($scoutYearIds), '?'));
        $params = $scoutYearIds;

        $sectionClause = 'section_id IS NULL';
        if ($sectionIds !== []) {
            $sectionPlaceholders = implode(',', array_fill(0, count($sectionIds), '?'));
            $sectionClause = "(section_id IS NULL OR section_id IN ({$sectionPlaceholders}))";
            $params = array_merge($params, $sectionIds);
        }

        $stmt = $this->pdo->prepare(
            "SELECT * FROM gallery_albums WHERE owner_type IS NULL AND scout_year_id IN ({$yearPlaceholders}) AND "
                . "{$sectionClause} ORDER BY album_date DESC, id DESC"
        );
        $stmt->execute($params);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Local albums whose media can be read right now — delegated ones
     * included, their access being the caller's to check — newest album
     * date first: the photo picker other modules offer
     * (Service\PhotoPickerService). An external album hosts nothing, and
     * a migrating one is gated like everywhere else.
     *
     * @return Album[]
     */
    public function findPickable(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM gallery_albums WHERE type = ? AND migration_status <> ? ORDER BY album_date DESC, id DESC'
        );
        $stmt->execute([Album::TYPE_LOCAL, Album::MIGRATION_IN_PROGRESS]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The delegated album already owned by (ownerType, ownerId), or null
     * when none exists yet — Service\DelegatedAlbumService::ensureAlbum()'s
     * "find" half, called both before attempting create() (the common
     * case) and after a UNIQUE constraint violation from it (the losing
     * side of a race — see gallery_albums.owner_type's schema.sql
     * comment). LIMIT 1 is defensive, not load-bearing: the index this
     * queries is UNIQUE, so at most one row can ever match.
     */
    public function findByOwner(string $ownerType, int $ownerId): ?Album
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM gallery_albums WHERE owner_type = ? AND owner_id = ? ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([$ownerType, $ownerId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * The external albums whose address starts with `$prefix`, compared
     * the way the column's collation compares (case-insensitively on
     * MySQL/MariaDB). A coarse filter, never a decision: the caller
     * compares each candidate exactly (`Service\ExternalAlbumUrl`). It exists
     * so that the comparison reads a handful of rows rather than every
     * external album there is — the stored addresses are kept as typed,
     * so an exact `=` on the normalised form would miss
     * `HTTPS://Example.org/a#x`, and a prefix catches it.
     *
     * Delegated albums are included: an address is known to this site
     * whoever owns the album.
     *
     * @return list<array{id: int, external_url: string}>
     */
    public function findExternalByUrlPrefix(string $prefix): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, external_url FROM gallery_albums
             WHERE type = 'external' AND external_url LIKE ?" . LikePattern::ESCAPE . "
             ORDER BY id"
        );
        $stmt->execute([LikePattern::startsWith($prefix)]);

        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = ['id' => (int) $row['id'], 'external_url' => (string) $row['external_url']];
        }

        return $rows;
    }

    public function create(
        string $type,
        string $title,
        ?string $subtitle,
        string $albumDate,
        ?int $sectionId,
        int $scoutYearId,
        ?string $externalUrl,
        ?int $locationId,
        int $createdBy,
        // Last, both null: an ordinary album never sets these — only
        // Service\DelegatedAlbumService::ensureAlbum() ever passes a
        // non-null pair.
        ?string $ownerType = null,
        ?int $ownerId = null
    ): int {
        // A delegated album's title is composed by its owning module and may
        // carry a family's name (the camps module puts the place in it): it
        // is stored encrypted, and `title` stays empty (issue #1751).
        $titleEncrypted = null;
        if ($ownerType !== null) {
            if ($this->encryption === null) {
                throw new \LogicException(
                    'A delegated album title is encrypted: the repository needs the encryption service.'
                );
            }
            $titleEncrypted = $this->encryption->encrypt($title, self::TITLE_CONTEXT);
            $title = '';
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO gallery_albums (type, title, title_encrypted, subtitle, album_date, section_id, '
                . 'scout_year_id, external_url, location_id, created_by, created_at, owner_type, owner_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$type, $title, $titleEncrypted, $subtitle, $albumDate, $sectionId, $scoutYearId,
            $externalUrl, $locationId, $createdBy, date('Y-m-d H:i:s'), $ownerType, $ownerId]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Every storage location at least one album stands on — its own, or
     * the one a migration is moving it towards.
     *
     * The migration target counts, and that is the whole subtlety: while a
     * move is in flight, files are already being written to the target,
     * and a location deleted at that moment would take a half-copied album
     * with it. Delegated albums count too: nobody sees them in the
     * gallery's own listings, but their photos occupy a real destination.
     *
     * @return list<int>
     */
    public function distinctLocationIds(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT location_id AS id FROM gallery_albums WHERE location_id IS NOT NULL
             UNION
             SELECT DISTINCT migration_target_id AS id FROM gallery_albums WHERE migration_target_id IS NOT NULL'
        );
        $stmt->execute();

        return array_values(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * Whether any DELEGATED album stands on this location — counting the
     * ones that have not been pinned to it yet.
     *
     * Asked before a location is edited into serving publicly, which is
     * the one change that can strand an album that was legitimately
     * created on it: `DelegatedAlbumService::ensureAlbum()` refuses such a
     * location at creation and `GalleryController::serveDelegatedMedia()`
     * re-asserts it when handing out bytes, so an album already there
     * would simply stop being served, for ever and without a word.
     *
     * `$isDefault` is what makes the null case answerable from here: a
     * delegated album whose `location_id` is null is not on *no* location,
     * it is on the default and nobody has written that down yet — the same
     * reading `GalleryStorageConsumer` applies.
     *
     * **The migration target counts, for the same reason it counts in
     * {@see distinctLocationIds()} and one worse.** While a move is in
     * flight `location_id` still names the SOURCE; the destination lives
     * in `migration_target_id` until `completeMigration()` flips it. An
     * answer that read only `location_id` would say « nobody is heading
     * there » about an album whose files are being written there right
     * now — and the caller would let an administrator give that location a
     * permanent public URL. The album lands on it a minute later, and the
     * serve-time guard then refuses to serve bytes that are already
     * fetchable straight from the provider, which is the disclosure this
     * whole mechanism exists to prevent rather than an inconvenience.
     */
    public function hasDelegatedAlbumsOn(int $locationId, bool $isDefault): bool
    {
        $sql = 'SELECT 1 FROM gallery_albums WHERE owner_type IS NOT NULL AND type = ? '
            . 'AND (location_id = ? OR migration_target_id = ?) LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([Album::TYPE_LOCAL, $locationId, $locationId]);
        if ($stmt->fetchColumn() !== false) {
            return true;
        }

        if (!$isDefault) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM gallery_albums WHERE owner_type IS NOT NULL AND type = ? AND location_id IS NULL LIMIT 1'
        );
        $stmt->execute([Album::TYPE_LOCAL]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Whether any album that HOLDS files still has no location recorded.
     *
     * A null `location_id` does not mean « this album uses no storage » —
     * it means « nobody has written down which one yet », and
     * Service\GalleryLocationService::resolveLocationForAlbum() answers
     * that question with the site's DEFAULT location the next time the
     * album is touched. So such an album depends on the default exactly as
     * much as one that names it, and the storage page has to know, or it
     * offers to delete a location whose files it is about to orphan.
     */
    public function hasAlbumsWithoutLocation(): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM gallery_albums WHERE type = ? AND location_id IS NULL LIMIT 1'
        );
        $stmt->execute([Album::TYPE_LOCAL]);

        return $stmt->fetchColumn() !== false;
    }

    public function setLocationId(int $id, int $locationId): void
    {
        $stmt = $this->pdo->prepare('UPDATE gallery_albums SET location_id = ? WHERE id = ?');
        $stmt->execute([$locationId, $id]);
    }

    /**
     * Starts a background storage migration — set together so a reader
     * never observes 'in_progress' without a target.
     */
    public function startMigration(int $id, int $targetLocationId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE gallery_albums SET migration_status = 'in_progress', migration_target_id = ?, "
                . "migration_error = NULL WHERE id = ?"
        );
        $stmt->execute([$targetLocationId, $id]);
    }

    /**
     * Every file for every media row was copied to and verified at the
     * target — flips the album onto it and clears the migration state in
     * one statement (Task\MigrateAlbumStorageHandler calls this only after
     * every single file has succeeded).
     */
    public function completeMigration(int $id, int $newStorageLocationId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE gallery_albums SET location_id = ?, migration_status = 'none', "
                . "migration_target_id = NULL, migration_error = NULL WHERE id = ?"
        );
        $stmt->execute([$newStorageLocationId, $id]);
    }

    /**
     * Aborts a migration on any failure — location_id is
     * deliberately left untouched by this statement, still pointing at the
     * (fully intact) source.
     */
    /**
     * Every album a move is in progress for (#2148, `Service\StuckMediaRepair`).
     *
     * @return Album[]
     */
    public function findMigrating(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gallery_albums WHERE migration_status = ? ORDER BY id');
        $stmt->execute([Album::MIGRATION_IN_PROGRESS]);

        return array_map([$this, 'hydrate'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Fails a move only if it is still in progress.
     *
     * @return bool whether this call failed it
     */
    public function failMigrationIfInProgress(int $id, string $error): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_albums SET migration_status = ?, migration_error = ? WHERE id = ? AND migration_status = ?'
        );
        $stmt->execute([Album::MIGRATION_FAILED, $error, $id, Album::MIGRATION_IN_PROGRESS]);

        return $stmt->rowCount() === 1;
    }

    public function failMigration(int $id, string $error): void
    {
        $stmt = $this->pdo->prepare("UPDATE gallery_albums SET migration_status = 'failed', migration_error = ? WHERE "
            . "id = ?");
        $stmt->execute([$error, $id]);
    }

    public function update(
        int $id,
        string $title,
        ?string $subtitle,
        string $albumDate,
        ?int $sectionId,
        ?string $externalUrl
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE gallery_albums SET title = ?, subtitle = ?, album_date = ?, section_id = ?, external_url = ? '
                . 'WHERE id = ?'
        );
        $stmt->execute([$title, $subtitle, $albumDate, $sectionId, $externalUrl, $id]);
    }

    public function updateOgMetadata(
        int $id,
        ?string $ogTitle,
        ?string $ogDescription,
        ?string $ogImageUrl,
        ?int $ogImageFileId
    ): void
    {
        $stmt = $this->pdo->prepare('UPDATE gallery_albums SET og_title = ?, og_description = ?, og_image_url = ?, '
            . 'og_image_file_id = ? WHERE id = ?');
        $stmt->execute([$ogTitle, $ogDescription, $ogImageUrl, $ogImageFileId, $id]);
    }

    public function setCoverMediaId(int $id, ?int $coverMediaId): void
    {
        $stmt = $this->pdo->prepare('UPDATE gallery_albums SET cover_media_id = ? WHERE id = ?');
        $stmt->execute([$coverMediaId, $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM gallery_albums WHERE id = ?');
        $stmt->execute([$id]);
    }

    /**
     * The title of a row: `title_encrypted` decrypted when there is one,
     * otherwise the clear `title` (every ordinary album, and a delegated one
     * created before the encrypted column existed). An unreadable ciphertext,
     * or no service to read it with, reads as '' — a title is a caption, and
     * a page must not fail for the want of one.
     *
     * @param array<string, mixed> $row
     */
    private function titleOf(array $row): string
    {
        $encrypted = $row['title_encrypted'] ?? null;
        if ($encrypted === null) {
            return (string) $row['title'];
        }
        if ($this->encryption === null) {
            return '';
        }

        try {
            return $this->encryption->decrypt((string) $encrypted, self::TITLE_CONTEXT);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Album
    {
        return new Album(
            id: (int) $row['id'],
            type: (string) $row['type'],
            title: $this->titleOf($row),
            subtitle: $row['subtitle'] !== null ? (string) $row['subtitle'] : null,
            albumDate: (string) $row['album_date'],
            sectionId: $row['section_id'] !== null ? (int) $row['section_id'] : null,
            scoutYearId: (int) $row['scout_year_id'],
            coverMediaId: $row['cover_media_id'] !== null ? (int) $row['cover_media_id'] : null,
            externalUrl: $row['external_url'] !== null ? (string) $row['external_url'] : null,
            ogTitle: $row['og_title'] !== null ? (string) $row['og_title'] : null,
            ogDescription: $row['og_description'] !== null ? (string) $row['og_description'] : null,
            ogImageUrl: $row['og_image_url'] !== null ? (string) $row['og_image_url'] : null,
            ogImageFileId: $row['og_image_file_id'] !== null ? (int) $row['og_image_file_id'] : null,
            locationId: $row['location_id'] !== null ? (int) $row['location_id'] : null,
            migrationStatus: (string) $row['migration_status'],
            migrationTargetId: $row['migration_target_id'] !== null
                ? (int) $row['migration_target_id']
                : null,
            migrationError: $row['migration_error'] !== null ? (string) $row['migration_error'] : null,
            createdBy: $row['created_by'] !== null ? (int) $row['created_by'] : null,
            createdAt: (string) $row['created_at'],
            ownerType: $row['owner_type'] !== null ? (string) $row['owner_type'] : null,
            ownerId: $row['owner_id'] !== null ? (int) $row['owner_id'] : null
        );
    }
}
