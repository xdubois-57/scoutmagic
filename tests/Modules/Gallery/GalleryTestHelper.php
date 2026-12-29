<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery;

class GalleryTestHelper
{
    /**
     * An AlbumRepository able to create a delegated album: its title is
     * stored encrypted (issue #1751), so the repository needs the service.
     */
    public static function albumRepository(\PDO $pdo): \Modules\Gallery\Repository\AlbumRepository
    {
        return new \Modules\Gallery\Repository\AlbumRepository(
            $pdo,
            self::encryption()
        );
    }

    public static function encryption(): \Core\Security\EncryptionService
    {
        return new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    /**
     * The gallery's own tables. `storage_locations` is NOT among them —
     * it is core's, created by Tests\DatabaseTestHelper, because the
     * gallery is one consumer of it rather than its owner.
     */
    public static function createTables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE gallery_albums (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,
            title TEXT NOT NULL,
            title_encrypted BLOB NULL,
            subtitle TEXT NULL,
            album_date TEXT NOT NULL,
            section_id INTEGER NULL,
            scout_year_id INTEGER NOT NULL,
            cover_media_id INTEGER NULL,
            external_url TEXT NULL,
            og_title TEXT NULL,
            og_description TEXT NULL,
            og_image_url TEXT NULL,
            og_image_file_id INTEGER NULL,
            location_id INTEGER NULL,
            owner_type TEXT NULL,
            owner_id INTEGER NULL,
            migration_status TEXT NOT NULL DEFAULT "none",
            migration_target_id INTEGER NULL,
            migration_error TEXT NULL,
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (section_id) REFERENCES sections(id),
            FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
            FOREIGN KEY (created_by) REFERENCES user_accounts(id),
            FOREIGN KEY (location_id) REFERENCES storage_locations(id),
            FOREIGN KEY (migration_target_id) REFERENCES storage_locations(id),
            FOREIGN KEY (og_image_file_id) REFERENCES files(id),
            UNIQUE (owner_type, owner_id)
        )');

        $pdo->exec('CREATE TABLE gallery_media (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            album_id INTEGER NOT NULL,
            media_type TEXT NOT NULL,
            file_id INTEGER NOT NULL,
            thumb_path TEXT NULL,
            medium_path TEXT NULL,
            large_path TEXT NULL,
            original_path TEXT NULL,
            processing_status TEXT NOT NULL DEFAULT "pending",
            processing_error TEXT NULL,
            retry_count INTEGER NOT NULL DEFAULT 0,
            width INTEGER NULL,
            height INTEGER NULL,
            duration_seconds INTEGER NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            original_filename TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (album_id) REFERENCES gallery_albums(id)
        )');

        $pdo->exec('CREATE TABLE gallery_zip_downloads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_account_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
        )');
    }
}
