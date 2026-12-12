<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the gallery holds on one account, for its RGPD provider
 * (docs/privacy/inventory.md, « gallery »): the albums it created and the
 * traces of its ZIP downloads. A photo is not tied to anybody — no column
 * names who is on it — so nothing here looks for one.
 */
class GalleryPrivacyRepository
{
    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * @param list<int> $accountIds
     * @return list<array{title: string, album_date: string, created_at: string}>
     */
    public function albumsOf(array $accountIds): array
    {
        // The title of a delegated album is stored encrypted (issue #1751):
        // a title that no longer decrypts reads PrivacyRows::UNREADABLE
        // rather than failing the whole copy.
        $sql = 'SELECT title, title_encrypted, album_date, created_at FROM gallery_albums'
            . ' WHERE created_by IN ({in}) ORDER BY album_date, id';
        $rows = $this->rows->fetchAll($sql, $accountIds);

        $albums = [];
        foreach ($rows as $row) {
            $title = $row['title_encrypted'] !== null
                ? $this->rows->decrypt($row['title_encrypted'], AlbumRepository::TITLE_CONTEXT)
                : $row['title'];
            $albums[] = [
                'title' => (string) $title,
                'album_date' => (string) $row['album_date'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $albums;
    }

    /** @param list<int> $accountIds */
    public function countAlbumsOf(array $accountIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM gallery_albums WHERE created_by IN ({in})', $accountIds);
    }

    /** @param list<int> $accountIds */
    public function unlinkAlbumsOf(array $accountIds): int
    {
        return $this->rows->execute(
            'UPDATE gallery_albums SET created_by = NULL WHERE created_by IN ({in})',
            $accountIds
        );
    }

    /** @param list<int> $accountIds */
    public function countZipDownloadsOf(array $accountIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM gallery_zip_downloads WHERE user_account_id IN ({in})',
            $accountIds
        );
    }

    /** @param list<int> $accountIds */
    public function deleteZipDownloadsOf(array $accountIds): int
    {
        return $this->rows->execute('DELETE FROM gallery_zip_downloads WHERE user_account_id IN ({in})', $accountIds);
    }
}
