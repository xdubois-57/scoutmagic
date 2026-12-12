<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Gallery\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Modules\Gallery\Privacy\GalleryPersonalDataProvider;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Privacy\GalleryProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Modules\Gallery\GalleryTestHelper;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The gallery's answer to the RGPD contract (chantier #1672, IT-03).
 * `gallery_albums.created_by` was NOT NULL without cascade: the creator's
 * account could not be deleted. It is nullable now, and the album — every
 * photo in it — survives its creator.
 */
#[Group('database')]
final class GalleryPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('gallery', new GalleryProcessingDeclarations(), new GalleryPersonalDataProvider($this->context));
    }

    public function testOneAccountsAlbumsAreReturnedAndNotAnothers(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $this->album($chef, 'Week-end de section');
        $this->album($other, 'Camp d\'été');

        $export = (new GalleryPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef]));

        $this->assertSame(['Week-end de section'], array_column(self::block($export, 'Albums que vous avez créés')->records, 'Album'));
    }

    public function testTheTitleOfADelegatedAlbumIsExportedDecrypted(): void
    {
        $chef = $this->account('chef@example.org');
        (new AlbumRepository($this->pdo, $this->encryption))->create(
            Album::TYPE_LOCAL, 'Ferme Dupont — juillet', null, '2026-07-01', null, $this->yearId,
            null, null, $chef, 'camp_stay', 3
        );

        $export = (new GalleryPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef]));

        $this->assertSame(
            ['Ferme Dupont — juillet'],
            array_column(self::block($export, 'Albums que vous avez créés')->records, 'Album')
        );
    }

    public function testThePreviewCountsAndTheCreatorsAccountCanBeErasedWhileTheAlbumStays(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $album = $this->album($chef, 'Week-end de section');
        $kept = $this->album($other, 'Camp d\'été');
        $this->pdo->prepare('INSERT INTO gallery_zip_downloads (user_account_id, created_at) VALUES (?, NOW())')->execute([$chef]);
        $subject = new PrivacySubject([], [$chef], ['chef@example.org']);
        $provider = new GalleryPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'album_authorship'));
        $this->assertSame(1, self::lineCount($preview, 'zip_downloads'));
        $this->assertNull(self::lineCount($preview, 'photos_and_videos'), 'Nobody is tied to a photo: not countable.');

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([1, 1], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$chef]));
        $found = (GalleryTestHelper::albumRepository($this->pdo))->findById($album);
        $this->assertNotNull($found, 'The unit\'s album survives its creator.');
        $this->assertNull($found->createdBy);
        $this->assertSame(1, $this->countWhere('gallery_albums', 'id = ? AND created_by = ?', [$kept, $other]));
    }

    private function album(int $creator, string $title): int
    {
        $this->pdo->prepare(
            "INSERT INTO gallery_albums (type, title, album_date, scout_year_id, created_by) VALUES ('local', ?, '2026-10-10', ?, ?)"
        )->execute([$title, $this->yearId, $creator]);

        return (int) $this->pdo->lastInsertId();
    }
}
