<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\File\FileRepository;
use Core\File\UploadHandler;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Gallery\Repository\Album;
use Modules\Gallery\Repository\AlbumRepository;
use Modules\Gallery\Repository\MediaRepository;
use Core\Storage\Location\StorageLocationRepository;
use Modules\Gallery\Service\FfmpegAvailability;
use Modules\Gallery\Service\GalleryAccessService;
use Modules\Gallery\Service\GalleryMemberQueryService;
use Modules\Gallery\Service\MediaService;
use Core\Storage\Location\Backend\StorageBackendFactory;
use Core\Storage\Location\StorageLocationService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Gallery\GalleryTestHelper;
use Modules\Gallery\Service\GalleryStorageWiring;
use Modules\Gallery\Service\GalleryLocationService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class GalleryMemberQueryServiceTest extends TestCase
{
    private GalleryLocationService $galleryLocationService;

    private \PDO $pdo;
    private AlbumRepository $albumRepository;
    private GalleryMemberQueryService $service;
    private int $authorId;
    private int $scoutYearId;
    private int $sectionId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GalleryTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->albumRepository = GalleryTestHelper::albumRepository($this->pdo);
        $mediaRepository = new MediaRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $scoutYearService = new ScoutYearService($this->pdo);

        $accessService = $this->createStub(GalleryAccessService::class);
        $storageLocationRepository = new StorageLocationRepository($this->pdo, $encryption);
        $storageBackendFactory = new StorageBackendFactory($storageLocationRepository, sys_get_temp_dir());
        $settingService = $this->createStub(\Core\Config\SettingService::class);
        $settingService->method('get')->willReturnCallback(fn($key, $module, $default) => $default);
        $storageWiring = GalleryStorageWiring::build(
                $this->pdo, $encryption, $settingService, sys_get_temp_dir(), $this->albumRepository
            );
        $storageLocationService = $storageWiring->locationService;
        $this->galleryLocationService = $storageWiring->galleryLocations;
        $mediaService = new MediaService(
            $mediaRepository, $this->albumRepository, new UploadHandler(new FileRepository($this->pdo), sys_get_temp_dir()),
            new SchedulerService(new SchedulerRepository($this->pdo)), $settingService,
            $accessService, $storageBackendFactory, $this->galleryLocationService, $this->createStub(FfmpegAvailability::class)
        );

        $this->service = new GalleryMemberQueryService($this->albumRepository, $mediaRepository, $mediaService, $sectionService, $scoutYearService);

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('LOU', 'Louveteaux', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$branchId, 'MEUTE_A', 'Meute A']);
        $this->sectionId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->authorId = (int) $this->pdo->lastInsertId();
    }

    public function testReturnsEmptyArrayForUnknownScoutYearLabel(): void
    {
        $this->albumRepository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);

        $result = $this->service->getAlbumsForMember([], 'unknown-year', 10, Role::CHIEF);

        $this->assertSame([], $result);
    }

    public function testReturnsUnitWideAlbumRegardlessOfSectionCodes(): void
    {
        $this->albumRepository->create(Album::TYPE_LOCAL, 'Camp', null, '2026-01-01', null, $this->scoutYearId, null, null, $this->authorId);

        $result = $this->service->getAlbumsForMember([], '2025-2026', 10, Role::CHIEF);

        $this->assertCount(1, $result);
        $this->assertSame('Camp', $result[0]['title']);
        $this->assertSame('/gallery/' . $result[0]['id'], $result[0]['url']);
    }

    public function testHidesSectionScopedAlbumWhenSectionCodeNotProvided(): void
    {
        $this->albumRepository->create(Album::TYPE_LOCAL, 'Réunion Meute', null, '2026-01-01', $this->sectionId, $this->scoutYearId, null, null, $this->authorId);

        $result = $this->service->getAlbumsForMember([], '2025-2026', 10, Role::CHIEF);

        $this->assertSame([], $result);
    }

    public function testShowsSectionScopedAlbumWhenSectionCodeMatches(): void
    {
        $this->albumRepository->create(Album::TYPE_LOCAL, 'Réunion Meute', null, '2026-01-01', $this->sectionId, $this->scoutYearId, null, null, $this->authorId);

        $result = $this->service->getAlbumsForMember(['MEUTE_A'], '2025-2026', 10, Role::CHIEF);

        $this->assertCount(1, $result);
        $this->assertSame('Réunion Meute', $result[0]['title']);
    }

    public function testExternalAlbumUrlPointsDirectlyAtTheExternalLink(): void
    {
        $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Album externe', null, '2026-01-01', null, $this->scoutYearId, 'https://example.com/x', null, $this->authorId);

        $result = $this->service->getAlbumsForMember([], '2025-2026', 10, Role::CHIEF);

        $this->assertSame('https://example.com/x', $result[0]['url']);
    }

    public function testRespectsTheLimit(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->albumRepository->create(Album::TYPE_LOCAL, "Album $i", null, '2026-01-0' . ($i + 1), null, $this->scoutYearId, null, null, $this->authorId);
        }

        $result = $this->service->getAlbumsForMember([], '2025-2026', 2, Role::CHIEF);

        $this->assertCount(2, $result);
    }

    public function testNeverReturnsADelegatedAlbumEvenUnitWide(): void
    {
        // Api\GalleryAlbumProvider is a public entry point any core/module
        // consumer can call — a delegated album must stay reachable only
        // through its own owning module, never through this one.
        $this->albumRepository->create(
            Album::TYPE_LOCAL, 'Groupe Louveteaux', null, '2026-01-01', null, $this->scoutYearId, null, null,
            $this->authorId, 'discussion_group', 42
        );

        $result = $this->service->getAlbumsForMember([], '2025-2026', 10, Role::CHIEF);

        $this->assertSame([], $result);
    }

    /**
     * Issue #1539. The member page of a record three years old used to
     * list that year's albums to a parent — title, cover and, for an
     * external album, the link that is its whole access — although the
     * gallery refuses them (AlbumVisibility, issue #1112). Below `chief`
     * the year must be one the reader may open; a chief keeps every year.
     */
    public function testAnOldYearsAlbumsAreListedToAChiefButToNobodyBelow(): void
    {
        [$oldLabel, $oldYearId] = $this->yearYearsAgo(3);
        $this->albumRepository->create(Album::TYPE_EXTERNAL, 'Camp ancien', null, '2023-07-01', null, $oldYearId, 'https://example.com/old', null, $this->authorId);
        $this->albumRepository->create(Album::TYPE_LOCAL, 'Réunion ancienne', null, '2023-07-02', $this->sectionId, $oldYearId, null, null, $this->authorId);

        foreach ([Role::PUBLIC, Role::IDENTIFIED, Role::INTENDANT] as $role) {
            $this->assertSame([], $this->service->getAlbumsForMember(['MEUTE_A'], $oldLabel, 10, $role), $role->value);
        }
        $this->assertCount(2, $this->service->getAlbumsForMember(['MEUTE_A'], $oldLabel, 10, Role::CHIEF));
        $this->assertCount(2, $this->service->getAlbumsForMember(['MEUTE_A'], $oldLabel, 10, Role::ADMIN));
    }

    public function testTheCurrentAndThePreviousYearsAlbumsStillReachAParent(): void
    {
        foreach ([0, 1] as $yearsAgo) {
            [$label, $yearId] = $this->yearYearsAgo($yearsAgo);
            $this->albumRepository->create(Album::TYPE_LOCAL, 'Réunion ' . $label, null, '2026-01-01', $this->sectionId, $yearId, null, null, $this->authorId);

            $result = $this->service->getAlbumsForMember(['MEUTE_A'], $label, 10, Role::IDENTIFIED);

            $this->assertSame(['Réunion ' . $label], array_column($result, 'title'));
        }
    }

    /**
     * The scout year $yearsAgo years before today's — created when it is
     * not there yet, as the setUp() year may already be one of them.
     *
     * @return array{0: string, 1: int}
     */
    private function yearYearsAgo(int $yearsAgo): array
    {
        $label = ScoutYearService::labelForDate(new \DateTimeImmutable('-' . $yearsAgo . ' years'));

        return [$label, (new ScoutYearService($this->pdo))->ensureYear($label)];
    }
}
