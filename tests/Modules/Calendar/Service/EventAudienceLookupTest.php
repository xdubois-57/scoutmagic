<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Modules\Calendar\Api\EventAudienceLookupInterface;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarService;
use Modules\Calendar\Service\EventAudienceLookup;
use Modules\Calendar\Service\PersonalFeedService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/**
 * Who an event concerns, as the carpool module asks it (#1893): the very
 * scope of « Mes évènements », section link AND calendar visibility, over
 * the real PersonalFeedService.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class EventAudienceLookupTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private CalendarService $calendars;
    private CalendarRepository $calendarRepository;
    private CalendarEventRepository $events;
    private EventAudienceLookup $lookup;
    private int $scoutYearId;
    private int $louveteaux;
    private int $baladins;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->calendarRepository = new CalendarRepository($this->pdo, $this->encryption);
        $this->events = new CalendarEventRepository($this->pdo);
        $sectionService = new SectionService(
            new SectionRepository($connection),
            new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
        );
        $this->calendars = new CalendarService(
            $this->calendarRepository,
            $this->events,
            $sectionService,
            new CalendarUnitFeedTokenRepository($this->pdo, $this->encryption)
        );
        $memberYears = new MemberYearRepository($this->pdo);
        $feed = new PersonalFeedService(
            new CalendarPersonalTokenRepository($this->pdo, $this->encryption),
            $this->calendars,
            $this->events,
            new RoleResolver($memberYears, $this->encryption, $this->pdo),
            new MemberService($memberYears, new MemberProfileRepository($connection, $this->encryption)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $sectionService
        );
        $this->lookup = new EventAudienceLookup($this->calendars, $this->events, $feed);

        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')
            ->execute(['2025-2026', '2025-09-01', '2026-08-31']);
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $this->louveteaux = $this->section('LOU01', 'Louveteaux');
        $this->baladins = $this->section('BAL01', 'Baladins');
        $this->member('louveteaux@test.be', $this->louveteaux, 'identified');
        $this->member('baladins@test.be', $this->baladins, 'identified');
        $this->member('chef-louveteaux@test.be', $this->louveteaux, 'chief');
        $this->calendars->ensureSectionCalendars();
        $this->calendars->ensureDefaultCalendar();
    }

    public function testAPublicSectionEventConcernsThatSectionsFamiliesOnly(): void
    {
        $event = $this->event($this->sectionCalendar($this->louveteaux), 'Sortie Louveteaux');

        $this->assertSame([$event], $this->lookup->eventsConcerning([$event], 'louveteaux@test.be', $this->scoutYearId));
        // Public on the calendar page, yet not this family's: the reason the
        // calendar's visibility alone was not enough (#1893).
        $this->assertSame([], $this->lookup->eventsConcerning([$event], 'baladins@test.be', $this->scoutYearId));
        $this->assertSame(
            [$event => EventAudienceLookupInterface::LEVEL_PUBLIC],
            $this->lookup->visibilityLevels([$event])
        );
    }

    public function testASectionCalendarReservedToTheChefsConcernsItsChefsAndNotItsParents(): void
    {
        $calendar = $this->sectionCalendar($this->louveteaux);
        $this->pdo->prepare('UPDATE calendar_calendars SET visibility = ? WHERE id = ?')
            ->execute([Calendar::VISIBILITY_CHIEF, $calendar]);
        $event = $this->event($calendar, 'Réunion de staff');

        $this->assertSame([], $this->lookup->eventsConcerning([$event], 'louveteaux@test.be', $this->scoutYearId));
        $this->assertSame([$event], $this->lookup->eventsConcerning([$event], 'chef-louveteaux@test.be', $this->scoutYearId));
        $this->assertSame([$event => EventAudienceLookupInterface::LEVEL_CHIEF], $this->lookup->visibilityLevels([$event]));
    }

    public function testAPublicSupplementaryCalendarConcernsEveryIdentifiedAccount(): void
    {
        $unit = $this->calendars->addCalendar('Unité', Calendar::VISIBILITY_PUBLIC);
        $event = $this->event($unit->id, 'Fête d\'unité');

        $this->assertSame([$event], $this->lookup->eventsConcerning([$event], 'baladins@test.be', $this->scoutYearId));
        $this->assertSame([$event], $this->lookup->eventsConcerning([$event], 'louveteaux@test.be', $this->scoutYearId));
        // No address, no account: nothing.
        $this->assertSame([], $this->lookup->eventsConcerning([$event], '', $this->scoutYearId));
    }

    public function testSeveralEventsAreAnsweredInOneCallAndAMissingOneIsLeftOut(): void
    {
        $louveteaux = $this->event($this->sectionCalendar($this->louveteaux), 'Fête — Louveteaux');
        $baladins = $this->event($this->sectionCalendar($this->baladins), 'Fête — Baladins');
        $admin = $this->calendars->addCalendar('Staff d\'U', Calendar::VISIBILITY_ADMIN);
        $staff = $this->event($admin->id, 'Conseil d\'unité');

        $this->assertSame(
            [
                $louveteaux => EventAudienceLookupInterface::LEVEL_PUBLIC,
                $baladins => EventAudienceLookupInterface::LEVEL_PUBLIC,
                $staff => EventAudienceLookupInterface::LEVEL_ADMIN,
            ],
            $this->sorted($this->lookup->visibilityLevels([$louveteaux, $baladins, $staff, 9999]))
        );
        $this->assertSame(
            [$louveteaux],
            $this->lookup->eventsConcerning([$louveteaux, $baladins, 9999], 'louveteaux@test.be', $this->scoutYearId)
        );
    }

    /**
     * A section hidden or deactivated after its event was linked is in no
     * family's scope: its events have no level, so the carpool reads as
     * UNRESOLVED and is flagged, rather than sound and seen by nobody.
     */
    public function testAnEventOfAHiddenOrDeactivatedSectionHasNoLevel(): void
    {
        $hidden = $this->event($this->sectionCalendar($this->louveteaux), 'Sortie Louveteaux');
        $inactive = $this->event($this->sectionCalendar($this->baladins), 'Sortie Baladins');
        $this->pdo->prepare('UPDATE sections SET is_visible = 0 WHERE id = ?')->execute([$this->louveteaux]);
        $this->pdo->prepare('UPDATE sections SET is_active = 0 WHERE id = ?')->execute([$this->baladins]);

        $this->assertSame([], $this->lookup->visibilityLevels([$hidden, $inactive]));
        $this->assertSame([], $this->lookup->eventsConcerning([$hidden], 'louveteaux@test.be', $this->scoutYearId));
    }

    /**
     * @param array<int, string> $levels
     * @return array<int, string>
     */
    private function sorted(array $levels): array
    {
        ksort($levels);

        return $levels;
    }

    private function sectionCalendar(int $sectionId): int
    {
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        $this->assertNotNull($calendar);

        return $calendar->id;
    }

    private function event(int $calendarId, string $title): int
    {
        return $this->events->create($calendarId, $title, '2026-03-14', null, null, null, null, null, null);
    }

    private function section(string $deskCode, string $name): int
    {
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)')
            ->execute([$deskCode, $deskCode, 10]);
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute([$deskCode, $branchId, $name]);

        return (int) $this->pdo->lastInsertId();
    }

    private function member(string $email, int $sectionId, string $functionRole): void
    {
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute([$this->encryption->encrypt($email, 'user_accounts.email'), $this->encryption->blindIndex($email, 'email')]);

        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute(['DESK_' . uniqid()]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->scoutYearId,
            $this->encryption->encrypt('Jean', 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare('INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES (?, ?, ?, 1)')
            ->execute([$functionRole, $functionRole, $functionRole]);
        $function = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $function->execute([$functionRole]);
        $branch = $this->pdo->prepare('SELECT age_branch_id FROM sections WHERE id = ?');
        $branch->execute([$sectionId]);
        $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function) VALUES (?, ?, ?, ?, 1)'
        )->execute([$memberYearId, (int) $function->fetchColumn(), $sectionId, (int) $branch->fetchColumn()]);
    }
}
