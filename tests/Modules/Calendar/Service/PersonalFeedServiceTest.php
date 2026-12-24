<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Api\VirtualEvent;
use Modules\Calendar\Api\VirtualEventProviderInterface;
use Modules\Calendar\Api\VirtualEventViewer;
use Modules\Calendar\Service\PersonalFeedService;
use Modules\Calendar\Service\VirtualEventRegistry;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PersonalFeedServiceTest extends TestCase
{
    private \PDO $pdo;
    private PersonalFeedService $service;
    private CalendarService $calendarService;
    private CalendarEventRepository $eventRepository;
    private CalendarPersonalTokenRepository $tokenRepository;
    private EncryptionService $encryption;
    private int $scoutYearId;
    /** @var \Closure(CalendarPersonalTokenRepository): PersonalFeedService */
    private \Closure $serviceWith;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $calendarRepository = new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->eventRepository = new CalendarEventRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository)
);
        $this->calendarService = new CalendarService($calendarRepository, $this->eventRepository, $sectionService, new CalendarUnitFeedTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))));
        $this->tokenRepository = new CalendarPersonalTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));

        $memberYearRepo = new MemberYearRepository($this->pdo);
        $roleResolver = new RoleResolver($memberYearRepo, $this->encryption, $this->pdo);
        $memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
);
        $userAccountRepository = new UserAccountRepository($this->pdo, $this->encryption);

        $this->serviceWith = fn (CalendarPersonalTokenRepository $tokens): PersonalFeedService =>
            new PersonalFeedService(
            $tokens,
            $this->calendarService,
            $this->eventRepository,
            $roleResolver,
            $memberService,
            $userAccountRepository,
            $sectionService
        );
        $this->service = ($this->serviceWith)($this->tokenRepository);

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
    }

    private function createSection(string $deskCode, string $name): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $deskCode, 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createUserAccount(string $email): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute([$this->encryption->encrypt($email, 'user_accounts.email'), $this->encryption->blindIndex(strtolower($email), 'email')]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return int member_year_id
     */
    private function createMemberWithFunction(string $email, int $sectionId, int $branchId, string $functionRole): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $this->encryption->encrypt('Jean', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES ('{$functionRole}', '{$functionRole}', '{$functionRole}', 1)");
        $stmt = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $stmt->execute([$functionRole]);
        $functionId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function) VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $sectionId, $branchId]);

        return $memberYearId;
    }

    public function testGetEventsForTokenReturnsEmptyForUnknownToken(): void
    {
        $this->assertSame([], $this->service->getEventsForToken('nope', $this->scoutYearId));
    }

    public function testGetEventsForTokenReturnsEmptyWhenVisitorHasNoLinkedMembersAndIsNotChief(): void
    {
        $userAccountId = $this->createUserAccount('nobody@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $this->assertSame([], $events);
    }

    public function testGetEventsForTokenIncludesLinkedSectionEvents(): void
    {
        $email = 'parent@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'identified');

        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findBySectionId($sectionId);
        $this->eventRepository->create($sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, null, null);

        $userAccountId = $this->createUserAccount($email);
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $this->assertCount(1, $events);
        $this->assertSame('Réunion', $events[0]->title);
    }

    public function testGetEventsForTokenAppendsTheRetroLinkToTheDescriptionWhenOneIsVisibleToTheViewer(): void
    {
        $email = 'parent@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'identified');
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findBySectionId($sectionId);
        $eventId = $this->eventRepository->create($sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, 'Prévoir le matériel.', null);

        $lookup = $this->createMock(\Modules\Retro\Api\RetroEventLinkLookupInterface::class);
        $lookup->expects($this->once())->method('findLinkedBoardLink')->with($eventId, $this->anything(), $email, $this->scoutYearId)
            ->willReturn(new \Modules\Retro\Api\RetroLinkSummary('https://example.test/r/abc123', 'Rétrospective Réunion'));
        $service = $this->serviceWithLookup($lookup);

        $userAccountId = $this->createUserAccount($email);
        $token = $service->getOrCreateToken($userAccountId);

        $events = $service->getEventsForToken($token, $this->scoutYearId);

        $this->assertCount(1, $events);
        $this->assertStringContainsString('Prévoir le matériel.', $events[0]->description);
        $this->assertStringContainsString('https://example.test/r/abc123', $events[0]->description);
    }

    public function testGetEventsForTokenLeavesTheDescriptionUnchangedWhenNoRetroLinkIsVisible(): void
    {
        $email = 'parent@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'identified');
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findBySectionId($sectionId);
        $this->eventRepository->create($sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, 'Prévoir le matériel.', null);

        $lookup = $this->createStub(\Modules\Retro\Api\RetroEventLinkLookupInterface::class);
        $lookup->method('findLinkedBoardLink')->willReturn(null);
        $service = $this->serviceWithLookup($lookup);

        $userAccountId = $this->createUserAccount($email);
        $token = $service->getOrCreateToken($userAccountId);

        $events = $service->getEventsForToken($token, $this->scoutYearId);

        $this->assertSame('Prévoir le matériel.', $events[0]->description);
    }

    /**
     * A PersonalFeedService built from fresh components, the way a new
     * HTTP request builds one — for tests that change rights between two
     * fetches and assert the second fetch sees the change.
     */
    private function freshService(): PersonalFeedService
    {
        $connection = Connection::withPdo($this->pdo);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);

        return new PersonalFeedService(
            $this->tokenRepository,
            $this->calendarService,
            $this->eventRepository,
            new RoleResolver($memberYearRepo, $this->encryption, $this->pdo),
            new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
),
            new UserAccountRepository($this->pdo, $this->encryption),
            $sectionService
        );
    }

    private function serviceWithPresenceLookup(
        \Modules\Presences\Api\PresenceSheetLinkLookupInterface $lookup
    ): PersonalFeedService {
        $connection = Connection::withPdo($this->pdo);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);

        return new PersonalFeedService(
            $this->tokenRepository,
            $this->calendarService,
            $this->eventRepository,
            new RoleResolver($memberYearRepo, $this->encryption, $this->pdo),
            new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
),
            new UserAccountRepository($this->pdo, $this->encryption),
            $sectionService,
            null,
            $lookup
        );
    }

    /**
     * The presences link travels the same road as the retro one, and the
     * property that matters is the same: it is resolved HERE, for this
     * reader, at generation time — never carried by the token.
     */
    public function testGetEventsForTokenAppendsTheAttendanceSheetLinkForItsReader(): void
    {
        $email = 'akela@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'chief');
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, $this->encryption))->findBySectionId($sectionId);
        $eventId = $this->eventRepository->create(
            $sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, 'Prévoir le matériel.', null
        );

        $lookup = $this->createMock(\Modules\Presences\Api\PresenceSheetLinkLookupInterface::class);
        $lookup->expects($this->once())->method('findSheetLink')->with($eventId, $this->anything(), $email, $this->scoutYearId)
            ->willReturn(new \Modules\Presences\Api\PresenceSheetLink('https://example.test/s/K7m2Qa'));
        $service = $this->serviceWithPresenceLookup($lookup);

        $token = $service->getOrCreateToken($this->createUserAccount($email));
        $events = $service->getEventsForToken($token, $this->scoutYearId);

        $this->assertCount(1, $events);
        $this->assertStringContainsString('Prévoir le matériel.', $events[0]->description);
        $this->assertStringContainsString('Prendre les présences : https://example.test/s/K7m2Qa', $events[0]->description);
    }

    public function testGetEventsForTokenLeavesTheDescriptionUnchangedWhenNoSheetLinkIsOffered(): void
    {
        $email = 'parent@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'identified');
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, $this->encryption))->findBySectionId($sectionId);
        $this->eventRepository->create(
            $sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, 'Prévoir le matériel.', null
        );

        $lookup = $this->createStub(\Modules\Presences\Api\PresenceSheetLinkLookupInterface::class);
        $lookup->method('findSheetLink')->willReturn(null);
        $service = $this->serviceWithPresenceLookup($lookup);

        $token = $service->getOrCreateToken($this->createUserAccount($email));
        $events = $service->getEventsForToken($token, $this->scoutYearId);

        $this->assertSame('Prévoir le matériel.', $events[0]->description);
    }

    /**
     * Both links on one evening: two lines, in a fixed order, with the
     * event's own description still readable above them.
     */
    public function testBothLinksCanShareOneEveningWithoutTramplingTheDescription(): void
    {
        $email = 'akela@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'chief');
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, $this->encryption))->findBySectionId($sectionId);
        $this->eventRepository->create(
            $sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, 'Grand jeu dans le bois.', null
        );

        $retro = $this->createStub(\Modules\Retro\Api\RetroEventLinkLookupInterface::class);
        $retro->method('findLinkedBoardLink')
            ->willReturn(new \Modules\Retro\Api\RetroLinkSummary('https://example.test/r/abc123', 'Rétro'));
        $presences = $this->createStub(\Modules\Presences\Api\PresenceSheetLinkLookupInterface::class);
        $presences->method('findSheetLink')
            ->willReturn(new \Modules\Presences\Api\PresenceSheetLink('https://example.test/s/K7m2Qa'));

        $connection = Connection::withPdo($this->pdo);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $service = new PersonalFeedService(
            $this->tokenRepository,
            $this->calendarService,
            $this->eventRepository,
            new RoleResolver($memberYearRepo, $this->encryption, $this->pdo),
            new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
),
            new UserAccountRepository($this->pdo, $this->encryption),
            new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
),
            $retro,
            $presences
        );

        $token = $service->getOrCreateToken($this->createUserAccount($email));
        $description = $service->getEventsForToken($token, $this->scoutYearId)[0]->description;

        $this->assertStringContainsString('Grand jeu dans le bois.', $description);
        // Asserted present before asserting ordered: strpos() answers
        // false for an absent needle, PHP compares false as 0, and the
        // ordering alone would therefore pass on a feed that lost the
        // very line this test exists to protect.
        $this->assertStringContainsString('Rétrospective : https://example.test/r/abc123', $description);
        $this->assertStringContainsString('Prendre les présences : https://example.test/s/K7m2Qa', $description);
        $this->assertLessThan(
            strpos($description, 'Prendre les présences :'),
            strpos($description, 'Rétrospective :')
        );
    }

    private function serviceWithLookup(\Modules\Retro\Api\RetroEventLinkLookupInterface $lookup): PersonalFeedService
    {
        $connection = Connection::withPdo($this->pdo);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository)
);

        return new PersonalFeedService(
            $this->tokenRepository,
            $this->calendarService,
            $this->eventRepository,
            new RoleResolver($memberYearRepo, $this->encryption, $this->pdo),
            new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
),
            new UserAccountRepository($this->pdo, $this->encryption),
            $sectionService,
            $lookup
        );
    }

    public function testGetEventsForTokenExcludesUnlinkedSectionEvents(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $this->calendarService->ensureSectionCalendars();
        $sectionCalendar = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findBySectionId($sectionId);
        $this->eventRepository->create($sectionCalendar->id, 'Réunion', '2026-03-15', null, null, null, null, null, null);

        // Visitor has no linked members at all.
        $userAccountId = $this->createUserAccount('stranger@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $this->assertSame([], $this->service->getEventsForToken($token, $this->scoutYearId));
    }

    public function testGetEventsForTokenIncludesAnimateursCalendarForChief(): void
    {
        $email = 'chief@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'chief');

        $this->calendarService->ensureDefaultCalendar();
        $default = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findDefaultCalendar();
        $this->eventRepository->create($default->id, 'Réunion animateurs', '2026-03-15', null, null, null, null, null, null);

        $userAccountId = $this->createUserAccount($email);
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $titles = array_map(fn($e) => $e->title, $events);
        $this->assertContains('Réunion animateurs', $titles);
    }

    public function testGetEventsForTokenExcludesAnimateursCalendarForNonChief(): void
    {
        // "Animateurs" defaults to chief-only visibility (not public — it's
        // meant for identified animateurs, not anonymous public visitors,
        // but "identified" itself is below the chief-visibility gate), so a
        // plain identified visitor does not see it.
        $email = 'anime@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'identified');

        $this->calendarService->ensureDefaultCalendar();
        $default = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findDefaultCalendar();
        $this->eventRepository->create($default->id, 'Réunion animateurs', '2026-03-15', null, null, null, null, null, null);

        $userAccountId = $this->createUserAccount($email);
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $this->assertSame([], $events);
    }

    public function testGetEventsForTokenExcludesChiefOnlySupplementaryCalendarForNonChief(): void
    {
        $email = 'anime@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'identified');

        $chiefOnly = $this->calendarService->addCalendar('Réservé chefs', 'chief');
        $this->eventRepository->create($chiefOnly->id, 'Réunion chefs', '2026-03-15', null, null, null, null, null, null);

        $userAccountId = $this->createUserAccount($email);
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $this->assertSame([], $events);
    }

    public function testGetEventsForTokenIncludesNonDefaultSupplementaryCalendarVisibleToChief(): void
    {
        // Widened behavior: every role-visible supplementary calendar is
        // included, not just the one flagged "default" (Animateurs).
        $email = 'chief@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'chief');

        $custom = $this->calendarService->addCalendar('Anniversaires', 'chief');
        $this->eventRepository->create($custom->id, 'Anniversaire', '2026-03-15', null, null, null, null, null, null);

        $userAccountId = $this->createUserAccount($email);
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $titles = array_map(fn($e) => $e->title, $events);
        $this->assertContains('Anniversaire', $titles);
    }

    public function testGetEventsForTokenIncludesStaffduEventsForChiefDUnite(): void
    {
        // No section assigned in the CSV sense — an admin-role function
        // with section_id NULL, exactly what a chef d'unité function looks
        // like before UnitStaffSectionService::syncMembership() runs.
        $email = 'cu@test.be';
        $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('CU', 'Chef Unité', 'admin', 1)");
        $functionId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_CU')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId, $this->encryption->encrypt('CU', 'member_years.first_name'), $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'), $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, NULL)');
        $stmt->execute([$memberYearId, $functionId]);

        // Sync membership into the real "Staff d'U" section (mirrors what
        // DeskImportService/FunctionsController trigger in production).
        $unitStaffSectionService = new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo));
        $unitStaffSectionService->syncMembership($this->scoutYearId);

        $this->calendarService->ensureSectionCalendars();
        $staffduId = $unitStaffSectionService->ensureSection();
        $staffduCalendar = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findBySectionId($staffduId);
        $this->eventRepository->create($staffduCalendar->id, 'Réunion CU', '2026-03-15', null, null, null, null, null, null);

        $userAccountId = $this->createUserAccount($email);
        $token = $this->service->getOrCreateToken($userAccountId);

        $events = $this->service->getEventsForToken($token, $this->scoutYearId);

        $titles = array_map(fn($e) => $e->title, $events);
        $this->assertContains('Réunion CU', $titles);
    }

    public function testResolveCalendarIdsForEmailCanBeCalledDirectlyWithoutAToken(): void
    {
        // Used by the chefs calendar page's "Mes évènements" entry, which
        // knows the logged-in chief's email from the session directly —
        // no personal token involved.
        $email = 'chief@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'chief');
        $this->calendarService->ensureSectionCalendars();
        $this->calendarService->ensureDefaultCalendar();

        $ids = $this->service->resolveCalendarIdsForEmail($email, $this->scoutYearId);

        $sectionCalendar = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findBySectionId($sectionId);
        $default = (new CalendarRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->findDefaultCalendar();
        $this->assertContains($sectionCalendar->id, $ids);
        $this->assertContains($default->id, $ids);
    }

    /**
     * Issue #1348, decision 1: one rule everywhere. « Mes évènements » (and
     * the personal ICS feed, which share this scope) added the calendar of
     * every linked section WITHOUT applying its visibility, so a section
     * calendar reserved to the chefs appeared to the section's parents. It is
     * the rule the notifications now follow: linked AND allowed.
     */
    public function testASectionCalendarReservedToTheChefsIsNotInAParentsPersonalScope(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branch = $this->pdo->prepare('SELECT age_branch_id FROM sections WHERE id = ?');
        $branch->execute([$sectionId]);
        $branchId = (int) $branch->fetchColumn();
        $this->createMemberWithFunction('parent@test.be', $sectionId, $branchId, 'identified');
        $this->createMemberWithFunction('chief@test.be', $sectionId, $branchId, 'chief');
        $this->calendarService->ensureSectionCalendars();
        $calendar = (new CalendarRepository($this->pdo, $this->encryption))->findBySectionId($sectionId);
        $this->pdo->prepare('UPDATE calendar_calendars SET visibility = ? WHERE id = ?')
            ->execute([\Modules\Calendar\Repository\Calendar::VISIBILITY_CHIEF, $calendar->id]);

        $this->assertNotContains($calendar->id, $this->service->resolveCalendarIdsForEmail('parent@test.be', $this->scoutYearId));
        $this->assertContains($calendar->id, $this->service->resolveCalendarIdsForEmail('chief@test.be', $this->scoutYearId));
    }

    /** A public section calendar stays in the personal scope of its parents, as before. */
    public function testAPublicSectionCalendarStaysInTheParentsPersonalScope(): void
    {
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branch = $this->pdo->prepare('SELECT age_branch_id FROM sections WHERE id = ?');
        $branch->execute([$sectionId]);
        $branchId = (int) $branch->fetchColumn();
        $this->createMemberWithFunction('parent@test.be', $sectionId, $branchId, 'identified');
        $this->calendarService->ensureSectionCalendars();
        $calendar = (new CalendarRepository($this->pdo, $this->encryption))->findBySectionId($sectionId);

        $this->assertContains($calendar->id, $this->service->resolveCalendarIdsForEmail('parent@test.be', $this->scoutYearId));
    }

    public function testGetOrCreateTokenReturnsSameTokenOnSubsequentCalls(): void
    {
        $userAccountId = $this->createUserAccount('x@test.be');

        $first = $this->service->getOrCreateToken($userAccountId);
        $second = $this->service->getOrCreateToken($userAccountId);

        $this->assertSame($first, $second);
    }

    public function testRegenerateTokenInvalidatesThePreviousOne(): void
    {
        $userAccountId = $this->createUserAccount('x@test.be');
        $oldToken = $this->service->getOrCreateToken($userAccountId);

        $newToken = $this->service->regenerateToken($userAccountId);

        $this->assertNotSame($oldToken, $newToken);
        $this->assertNull($this->tokenRepository->findUserAccountIdByToken($oldToken));
        $this->assertSame($userAccountId, $this->tokenRepository->findUserAccountIdByToken($newToken));
    }

    // ── Virtual events on the personal feed (§6.32) ─────────────────────

    public function testWithoutARegistryThePersonalFeedCarriesNoVirtualEvents(): void
    {
        // The `rental`-disabled direction, seen from here: no registry at
        // all, and the personal feed is simply the stored events.
        $userAccountId = $this->createUserAccount('x@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $this->assertSame([], $this->service->getVirtualEventsForToken($token, $this->scoutYearId, null));
    }

    public function testARegistryWithNoProvidersCostsNothing(): void
    {
        $userAccountId = $this->createUserAccount('x@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $this->assertSame(
            [],
            $this->service->getVirtualEventsForToken($token, $this->scoutYearId, new VirtualEventRegistry())
        );
    }

    public function testAnUnknownTokenYieldsNoVirtualEventsAndNeverReachesAProvider(): void
    {
        $registry = new VirtualEventRegistry();
        $provider = $this->capturingProvider([$this->virtualEvent('rental-booking-1@scoutmagic')]);
        $registry->register($provider);

        $this->assertSame([], $this->service->getVirtualEventsForToken('nope', $this->scoutYearId, $registry));
        $this->assertNull($provider->lastViewer, 'An unknown token must not even resolve a viewer.');
    }

    public function testAProvidersEventsEnrichTheExistingPersonalFeed(): void
    {
        $userAccountId = $this->createUserAccount('x@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $registry = new VirtualEventRegistry();
        $registry->register($this->capturingProvider([$this->virtualEvent('rental-booking-1@scoutmagic')]));

        $events = $this->service->getVirtualEventsForToken($token, $this->scoutYearId, $registry);

        $this->assertCount(1, $events);
        $this->assertSame('rental-booking-1@scoutmagic', $events[0]->uid);
    }

    public function testTheSameBookingReachingTheReaderTwiceIsStillOneEvent(): void
    {
        // Two providers (or one provider reached through two subscribed
        // calendars) must not put the same stay in the reader's calendar
        // twice — the stable UID is what makes that a deduplication rather
        // than a duplicate (§6.32).
        $userAccountId = $this->createUserAccount('x@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $registry = new VirtualEventRegistry();
        $registry->register($this->capturingProvider([$this->virtualEvent('rental-booking-1@scoutmagic')], 'one'));
        $registry->register($this->capturingProvider([$this->virtualEvent('rental-booking-1@scoutmagic')], 'two'));

        $this->assertCount(1, $this->service->getVirtualEventsForToken($token, $this->scoutYearId, $registry));
    }

    public function testAProviderThatFailsIsLeftOutAndTheOthersStillReachTheFeed(): void
    {
        // One module whose query fails (a table it lost, here) must cost the
        // reader that module's events only, never the whole feed.
        $userAccountId = $this->createUserAccount('x@test.be');
        $token = $this->service->getOrCreateToken($userAccountId);

        $registry = new VirtualEventRegistry();
        $registry->register(new class ($this->pdo) implements VirtualEventProviderInterface {
            public function __construct(private \PDO $pdo)
            {
            }

            public function providerId(): string
            {
                return 'broken';
            }

            public function findVirtualEvents(
                \DateTimeImmutable $windowStart,
                \DateTimeImmutable $windowEnd,
                VirtualEventViewer $viewer
            ): array {
                $this->pdo->query('SELECT id FROM a_table_this_module_lost');

                return [];
            }
        });
        $registry->register($this->capturingProvider([$this->virtualEvent('rental-booking-1@scoutmagic')], 'after'));

        $events = $this->service->getVirtualEventsForToken($token, $this->scoutYearId, $registry);

        $this->assertSame(['rental-booking-1@scoutmagic'], array_map(fn(VirtualEvent $e) => $e->uid, $events));
    }

    public function testTheViewerHandedToProvidersIsResolvedAtGenerationTimeNotAtTokenIssue(): void
    {
        // A token issued while the reader was a chef must not keep granting
        // a chef's view after the function is gone. The rights behind the
        // feed are recomputed on every fetch, so the SAME token yields a
        // different viewer once the member row is deactivated.
        $email = 'chef@test.be';
        $sectionId = $this->createSection('BAL01', 'Renards');
        $branchId = (int) $this->pdo->query("SELECT age_branch_id FROM sections WHERE id = {$sectionId}")->fetchColumn();
        $this->createMemberWithFunction($email, $sectionId, $branchId, 'chief');
        $this->calendarService->ensureSectionCalendars();

        $token = $this->service->getOrCreateToken($this->createUserAccount($email));

        $registry = new VirtualEventRegistry();
        $provider = $this->capturingProvider([]);
        $registry->register($provider);

        $this->service->getVirtualEventsForToken($token, $this->scoutYearId, $registry);
        $whileChief = $provider->lastViewer;
        $this->assertNotNull($whileChief);
        $this->assertSame($email, $whileChief->email);
        $this->assertNotSame([], $whileChief->calendarIds);

        $this->pdo->exec('UPDATE member_years SET is_active = 0');

        // A fresh service, because each real fetch is its own HTTP request
        // with its own composition root: MemberService memoizes linked
        // members for the lifetime of one request, and the guarantee this
        // test pins — a revoked chef loses the chef view — holds at the
        // next fetch, never mid-request (nothing revokes a member inside
        // the request that is also serving their feed).
        $this->freshService()->getVirtualEventsForToken($token, $this->scoutYearId, $registry);
        $afterRevocation = $provider->lastViewer;
        $this->assertNotNull($afterRevocation);
        $this->assertSame([], $afterRevocation->calendarIds);
        $this->assertNotSame($whileChief->role, $afterRevocation->role);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /**
     * A provider that records the viewer it was handed, so the tests above
     * can assert on rights resolution rather than only on output.
     *
     * @param VirtualEvent[] $events
     */
    private function capturingProvider(array $events, string $id = 'fake'): VirtualEventProviderInterface
    {
        return new class ($events, $id) implements VirtualEventProviderInterface {
            public ?VirtualEventViewer $lastViewer = null;

            /**
             * @param VirtualEvent[] $events
             */
            public function __construct(private array $events, private string $id)
            {
            }

            public function providerId(): string
            {
                return $this->id;
            }

            public function findVirtualEvents(
                \DateTimeImmutable $windowStart,
                \DateTimeImmutable $windowEnd,
                VirtualEventViewer $viewer
            ): array {
                $this->lastViewer = $viewer;

                return $this->events;
            }
        };
    }

    private function virtualEvent(string $uid): VirtualEvent
    {
        return new VirtualEvent(
            uid: $uid,
            calendarId: 1,
            title: 'Occupation',
            startDate: '2026-03-15',
            endDate: '2026-03-17'
        );
    }

    // ---- the fetches that presume a subscription (#1867) ----

    public function testAFetchIsRecordedForTheLinksOwnAccount(): void
    {
        $accountId = $this->createUserAccount('feed@test.be');
        $token = $this->service->getOrCreateToken($accountId);

        $this->service->recordFeedFetch($token, new \DateTimeImmutable('2026-12-01 08:00:00'));
        $this->service->recordFeedFetch($token, new \DateTimeImmutable('2026-12-01 14:00:00'));

        $this->assertTrue($this->tokenRepository->isSubscriptionPresumed($accountId));
    }

    public function testAnUnknownTokenRecordsNothing(): void
    {
        $accountId = $this->createUserAccount('feed@test.be');
        $this->service->getOrCreateToken($accountId);

        $this->service->recordFeedFetch('nope', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $this->service->recordFeedFetch('nope', new \DateTimeImmutable('2026-12-01 14:00:00'));

        $this->assertNull($this->pdo->query('SELECT first_fetched_at FROM calendar_personal_tokens')->fetchColumn());
    }

    public function testAnOldTokenRecordsNothingForTheNewLink(): void
    {
        $accountId = $this->createUserAccount('feed@test.be');
        $old = $this->service->getOrCreateToken($accountId);
        $this->service->regenerateToken($accountId);

        $this->service->recordFeedFetch($old, new \DateTimeImmutable('2026-12-01 08:00:00'));

        $this->assertNull($this->pdo->query('SELECT first_fetched_at FROM calendar_personal_tokens')->fetchColumn());
    }

    public function testADatabaseRefusingTheWriteDoesNotReachTheFeed(): void
    {
        $tokens = $this->createStub(CalendarPersonalTokenRepository::class);
        $tokens->method('findUserAccountIdByToken')->willReturn($this->createUserAccount('feed@test.be'));
        $tokens->method('recordFeedFetch')->willThrowException(new \PDOException('read-only'));
        $service = ($this->serviceWith)($tokens);

        $service->recordFeedFetch('tok', new \DateTimeImmutable('2026-12-01 08:00:00'));

        $this->addToAssertionCount(1);
    }

    /**
     * Issue #2043: a deactivated super-admin kept the calendars of the
     * leaders and the administrators, for ever, through the link.
     */
    public function testADeactivatedAccountReadsNothing(): void
    {
        $accountId = $this->createUserAccount('ancien@example.be');
        (new UserAccountRepository($this->pdo, $this->encryption))->grantSuperAdmin($accountId);
        $this->supplementaryEventFor('admin', 'Réunion');
        $token = $this->service->getOrCreateToken($accountId);
        $registry = new VirtualEventRegistry();
        $registry->register($this->capturingProvider([$this->virtualEvent('rental-booking-1@scoutmagic')]));
        $this->assertSame(['Réunion'], $this->titlesFor($token), 'active, the link shows it');

        (new UserAccountRepository($this->pdo, $this->encryption))->deactivate($accountId);

        $this->assertSame([], $this->titlesFor($token));
        $this->assertSame([], $this->service->getVirtualEventsForToken($token, $this->scoutYearId, $registry));
    }

    /** An account that could no longer sign in reads what an anonymous visitor would. */
    public function testAnAccountWhoseAddressReachesNoMemberKeepsOnlyThePublicCalendars(): void
    {
        $token = $this->service->getOrCreateToken($this->createUserAccount('partie@example.be'));
        $this->supplementaryEventFor('public', 'Fête');
        $this->supplementaryEventFor('chief', 'Réunion de staff');
        $provider = $this->capturingProvider([]);
        $registry = new VirtualEventRegistry();
        $registry->register($provider);

        $this->assertSame(['Fête'], $this->titlesFor($token));
        $this->service->getVirtualEventsForToken($token, $this->scoutYearId, $registry);
        $this->assertSame(\Core\Security\Role::PUBLIC, $provider->lastViewer?->role);
        $this->assertNull($provider->lastViewer->email, 'no other module takes them for an identified reader');
    }

    private function supplementaryEventFor(string $visibility, string $title): void
    {
        $calendar = $this->calendarService->addCalendar($title, $visibility);
        $this->eventRepository->create($calendar->id, $title, '2026-03-15', null, null, null, null, null, null);
    }

    /** @return list<string> */
    private function titlesFor(string $token): array
    {
        return array_values(array_map(
            static fn($event): string => $event->title,
            $this->service->getEventsForToken($token, $this->scoutYearId)
        ));
    }
}
