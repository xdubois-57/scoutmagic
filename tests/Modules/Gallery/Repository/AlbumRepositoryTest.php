<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Repository;

use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class AlbumRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private AlbumRepository $repository;
    private int $authorId;
    private int $scoutYearId;
    private int $sectionId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $this->repository = GalleryTestHelper::albumRepository($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$branchId, 'MEUTE_A', 'Meute A']);
        $this->sectionId = (int) $this->pdo->lastInsertId();
    }

    public function testADelegatedAlbumTitleIsStoredEncryptedAndReadBackInClear(): void
    {
        $id = $this->repository->create(
            Album::TYPE_LOCAL, 'Ferme Dupont — juillet', null, '2026-07-01', null, $this->scoutYearId,
            null, null, $this->authorId, 'camp_stay', 7
        );

        $row = $this->pdo->query('SELECT title, title_encrypted FROM gallery_albums WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('', $row['title'], 'the clear column of a delegated album stays empty');
        $this->assertNotEmpty($row['title_encrypted']);
        $this->assertStringNotContainsString('Dupont', (string) $row['title_encrypted']);

        $this->assertSame('Ferme Dupont — juillet', $this->repository->findById($id)->title);
    }

    public function testAPlainAlbumTitleStaysInClear(): void
    {
        $id = $this->repository->create(
            Album::TYPE_LOCAL, 'Fête de groupe', null, '2026-07-01', $this->sectionId, $this->scoutYearId,
            null, null, $this->authorId
        );

        $row = $this->pdo->query('SELECT title, title_encrypted FROM gallery_albums WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Fête de groupe', $row['title']);
        $this->assertNull($row['title_encrypted']);
    }

    public function testADelegatedAlbumNeedsTheEncryptionServiceToBeCreated(): void
    {
        $this->expectException(\LogicException::class);

        (new AlbumRepository($this->pdo))->create(
            Album::TYPE_LOCAL, 'Ferme Dupont', null, '2026-07-01', null, $this->scoutYearId,
            null, null, $this->authorId, 'camp_stay', 8
        );
    }

    public function testAnAlbumWhoseTitleCannotBeDecryptedReadsWithAnEmptyTitle(): void
    {
        $id = $this->repository->create(
            Album::TYPE_LOCAL, 'Ferme Dupont', null, '2026-07-01', null, $this->scoutYearId,
            null, null, $this->authorId, 'camp_stay', 9
        );

        $this->assertSame('', (new AlbumRepository($this->pdo))->findById($id)->title);
    }

    public function testAnAlbumTitleEncryptedUnderAnotherKeyReadsWithAnEmptyTitle(): void
    {
        $id = $this->repository->create(
            Album::TYPE_LOCAL, 'Ferme Dupont', null, '2026-07-01', null, $this->scoutYearId,
            null, null, $this->authorId, 'camp_stay', 10
        );

        $otherKey = new AlbumRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('c', 32), str_repeat('d', 32))
        );

        $this->assertSame('', $otherKey->findById($id)->title);
    }

    public function testCreateAndFindById(): void
    {
        $id = $this->repository->create(Album::TYPE_LOCAL, 'Camp d\'été', 'Semaine 1', '2026-07-01', $this->sectionId, $this->scoutYearId, null, null, $this->authorId);

        $album = $this->repository->findById($id);

        $this->assertNotNull($album);
        $this->assertSame('Camp d\'été', $album->title);
        $this->assertSame('Semaine 1', $album->subtitle);
        $this->assertSame($this->sectionId, $album->sectionId);
        $this->assertTrue($album->isLocal());
        $this->assertNull($album->coverMediaId);
    }

    public function testCreateExternalAlbum(): void
    {
        $id = $this->repository->create(Album::TYPE_EXTERNAL, 'Album partagé', null, '2026-06-01', null, $this->scoutYearId, 'https://example.com/album', null, $this->authorId);

        $album = $this->repository->findById($id);

        $this->assertFalse($album->isLocal());
        $this->assertSame('https://example.com/album', $album->externalUrl);
        $this->assertNull($album->sectionId);
    }

    public function testExternalAlbumsAreFoundByAddressPrefixWithWildcardsTakenLiterally(): void
    {
        $exact = $this->repository->create(
            Album::TYPE_EXTERNAL,
            'A',
            null,
            '2026-06-01',
            null,
            $this->scoutYearId,
            'https://example.com/a_1%#x',
            null,
            $this->authorId
        );
        $this->repository->create(
            Album::TYPE_EXTERNAL,
            'B',
            null,
            '2026-06-01',
            null,
            $this->scoutYearId,
            'https://example.com/ab1',
            null,
            $this->authorId
        );
        $this->repository->create(
            Album::TYPE_LOCAL,
            'C',
            null,
            '2026-06-01',
            null,
            $this->scoutYearId,
            null,
            null,
            $this->authorId
        );

        $this->assertSame(
            [['id' => $exact, 'external_url' => 'https://example.com/a_1%#x']],
            $this->repository->findExternalByUrlPrefix('https://example.com/a_1%')
        );
        $this->assertCount(2, $this->repository->findExternalByUrlPrefix('https://example.com/a'));
        $this->assertSame([], $this->repository->findExternalByUrlPrefix('https://example.com/a!'));
    }

    public function testUpdateChangesFields(): void
    {
        $id = $this->repository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', $this->sectionId, $this->scoutYearId, null, null, $this->authorId);

        $this->repository->update($id, 'Nouveau titre', 'Sous-titre', '2026-02-01', null, null);

        $album = $this->repository->findById($id);
        $this->assertSame('Nouveau titre', $album->title);
        $this->assertSame('Sous-titre', $album->subtitle);
        $this->assertSame('2026-02-01', $album->albumDate);
        $this->assertNull($album->sectionId);
    }

    public function testUpdateOgMetadata(): void
    {
        $id = $this->repository->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com', null, $this->authorId);

        $this->repository->updateOgMetadata($id, 'OG Title', 'OG Description', 'https://example.com/image.jpg', null);

        $album = $this->repository->findById($id);
        $this->assertSame('OG Title', $album->ogTitle);
        $this->assertSame('OG Description', $album->ogDescription);
        $this->assertSame('https://example.com/image.jpg', $album->ogImageUrl);
        $this->assertNull($album->ogImageFileId);
    }

    public function testUpdateOgMetadataStoresTheCachedImageFileId(): void
    {
        $id = $this->repository->create(Album::TYPE_EXTERNAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com', null, $this->authorId);
        $stmt = $this->pdo->prepare("INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min) VALUES ('a', 'a', 'image/jpeg', 1, 'identified')");
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();

        $this->repository->updateOgMetadata($id, 'OG Title', 'OG Description', 'https://example.com/image.jpg', $fileId);

        $album = $this->repository->findById($id);
        $this->assertSame($fileId, $album->ogImageFileId);
    }

    public function testSetCoverMediaId(): void
    {
        $id = $this->repository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);

        $this->repository->setCoverMediaId($id, 42);

        $this->assertSame(42, $this->repository->findById($id)->coverMediaId);
    }

    public function testDeleteRemovesAlbum(): void
    {
        $id = $this->repository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);

        $this->repository->delete($id);

        $this->assertNull($this->repository->findById($id));
    }

    public function testFindVisibleFiltersBySectionAndYear(): void
    {
        $sectionAlbumId = $this->repository->create(Album::TYPE_LOCAL, 'Section album', null, '2026-01-01', $this->sectionId, $this->scoutYearId, null, null, $this->authorId);
        $unitWideId = $this->repository->create(Album::TYPE_LOCAL, 'Unit-wide album', null, '2026-01-02', null, $this->scoutYearId, null, null, $this->authorId);

        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([1, 'OTHER', 'Autre section']);
        $otherSectionId = (int) $this->pdo->lastInsertId();
        $this->repository->create(Album::TYPE_LOCAL, 'Other section album', null, '2026-01-03', $otherSectionId, $this->scoutYearId, null, null, $this->authorId);

        $visible = $this->repository->findVisible([$this->sectionId], [$this->scoutYearId]);
        $visibleIds = array_map(fn(Album $a) => $a->id, $visible);

        $this->assertContains($sectionAlbumId, $visibleIds);
        $this->assertContains($unitWideId, $visibleIds);
        $this->assertCount(2, $visible);
    }

    public function testFindVisibleReturnsUnitWideAlbumsEvenWithNoLinkedSections(): void
    {
        $unitWideId = $this->repository->create(Album::TYPE_LOCAL, 'Unit-wide', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);
        $this->repository->create(Album::TYPE_LOCAL, 'Section-only', null, '2026-01-01', $this->sectionId, $this->scoutYearId, null, null, $this->authorId);

        $visible = $this->repository->findVisible([], [$this->scoutYearId]);

        $this->assertCount(1, $visible);
        $this->assertSame($unitWideId, $visible[0]->id);
    }

    public function testFindVisibleReturnsEmptyWhenNoScoutYears(): void
    {
        $this->repository->create(Album::TYPE_LOCAL, 'Titre', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);

        $this->assertSame([], $this->repository->findVisible([], []));
    }

    // --- Delegated albums (owner_type/owner_id) -------------------------

    public function testCreateWithOwnerMarksTheAlbumDelegated(): void
    {
        $id = $this->repository->create(
            Album::TYPE_LOCAL, 'Groupe Louveteaux', null, '2026-01-01', null, $this->scoutYearId, null, null,
            $this->authorId, 'discussion_group', 42
        );

        $album = $this->repository->findById($id);

        $this->assertTrue($album->isDelegated());
        $this->assertSame('discussion_group', $album->ownerType);
        $this->assertSame(42, $album->ownerId);
    }

    public function testAnOrdinaryAlbumIsNeverDelegated(): void
    {
        $id = $this->repository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);

        $album = $this->repository->findById($id);

        $this->assertFalse($album->isDelegated());
        $this->assertNull($album->ownerType);
        $this->assertNull($album->ownerId);
    }

    public function testFindByOwnerFindsTheDelegatedAlbum(): void
    {
        $id = $this->repository->create(
            Album::TYPE_LOCAL, 'Groupe Louveteaux', null, '2026-01-01', null, $this->scoutYearId, null, null,
            $this->authorId, 'discussion_group', 42
        );

        $found = $this->repository->findByOwner('discussion_group', 42);

        $this->assertNotNull($found);
        $this->assertSame($id, $found->id);
    }

    public function testFindByOwnerReturnsNullWhenNoAlbumMatches(): void
    {
        $this->assertNull($this->repository->findByOwner('discussion_group', 999));
    }

    public function testFindByOwnerNeverMatchesADifferentOwnerType(): void
    {
        $this->repository->create(
            Album::TYPE_LOCAL, 'Groupe Louveteaux', null, '2026-01-01', null, $this->scoutYearId, null, null,
            $this->authorId, 'discussion_group', 42
        );

        $this->assertNull($this->repository->findByOwner('some_other_type', 42));
    }

    public function testFindAllExcludesDelegatedAlbums(): void
    {
        $ordinaryId = $this->repository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);
        $this->repository->create(
            Album::TYPE_LOCAL, 'Délégué', null, '2026-01-01', null, $this->scoutYearId, null, null,
            $this->authorId, 'discussion_group', 42
        );

        $ids = array_map(fn(Album $a) => $a->id, $this->repository->findAll());

        $this->assertContains($ordinaryId, $ids);
        $this->assertCount(1, $ids);
    }

    public function testFindVisibleExcludesDelegatedAlbumsEvenUnitWide(): void
    {
        $ordinaryId = $this->repository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);
        // A delegated album with no section (unit-wide by gallery's own
        // reasoning) must still never surface here.
        $this->repository->create(
            Album::TYPE_LOCAL, 'Délégué', null, '2026-01-01', null, $this->scoutYearId, null, null,
            $this->authorId, 'discussion_group', 42
        );

        $visible = $this->repository->findVisible([], [$this->scoutYearId]);
        $ids = array_map(fn(Album $a) => $a->id, $visible);

        $this->assertContains($ordinaryId, $ids);
        $this->assertCount(1, $ids);
    }

    /**
     * The manage/chief lists filter by scout year in SQL — an
     * installation's whole album history is never read to show two
     * seasons of it. Delegated albums stay excluded, like findAll().
     */
    public function testFindByScoutYearIdsFiltersInSqlAndExcludesDelegated(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2020-2021', '2020-09-01', '2021-08-31')");
        $oldYearId = (int) $this->pdo->lastInsertId();

        $recent = $this->repository->create(Album::TYPE_LOCAL, 'Récent', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);
        $this->repository->create(Album::TYPE_LOCAL, 'Ancien', null, '2020-10-01', null, $oldYearId, null, null, $this->authorId);

        $found = $this->repository->findByScoutYearIds([$this->scoutYearId]);

        $this->assertSame([$recent], array_map(fn(Album $a) => $a->id, $found));
        $this->assertSame([], $this->repository->findByScoutYearIds([]));
    }

}
