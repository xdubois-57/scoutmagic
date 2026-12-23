<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Service;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Modules\SosStaff\Repository\OnCallAssignment;
use Modules\SosStaff\Repository\OnCallRepository;
use Modules\SosStaff\Repository\SosSettingsRepository;
use Modules\SosStaff\Service\OnCallService;
use Modules\SosStaff\Service\SosSettingsService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\SosStaff\SosStaffTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class OnCallServiceTest extends TestCase
{
    private \PDO $pdo;
    private OnCallService $service;
    private OnCallRepository $onCallRepository;
    private SchedulerService $schedulerService;
    private SchedulerRepository $schedulerRepository;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-01 00:00:00');
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SosStaffTestHelper::createTables($this->pdo);

        $this->onCallRepository = new OnCallRepository($this->pdo);
        $this->schedulerRepository = new SchedulerRepository($this->pdo);
        $this->schedulerService = new SchedulerService($this->schedulerRepository);

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register('transition_hour', '10:00', 'text', 'Heure', 'desc', 'sos_staff');
        $settingService->register('email_notifications_enabled', '1', 'boolean', 'Emails', 'desc', 'sos_staff');

        $settingsService = $this->createStub(SosSettingsService::class);
        $settingsService->method('getTransitionHour')->willReturn('10:00');

        // « Now » is pinned before the months these tests plan: only a
        // transition still to come is scheduled (issue #1102).
        $this->service = new OnCallService(
            $this->onCallRepository,
            $this->schedulerService,
            $settingsService,
            fn(): \DateTimeImmutable => $this->now
        );
    }

    private function pendingReferencesFor(string $moduleId, string $taskKey): array
    {
        $rows = $this->schedulerService->findAllForTask($moduleId, $taskKey, 1000);
        return array_values(array_map(
            fn($r) => $r['reference'],
            array_filter($rows, fn($r) => $r['status'] === 'pending')
        ));
    }

    public function testGetMonthGridReturnsAllDaysOfMonth(): void
    {
        $grid = $this->service->getMonthGrid(2026, 7);

        $this->assertCount(31, $grid['days']);
        $this->assertSame('2026-07-01', $grid['days'][0]['date']);
        $this->assertSame('2026-07-31', $grid['days'][30]['date']);
    }

    /**
     * Module spec §2.6 "unicité de garde": several people can be marked on
     * call the same day, and the ROSTER ORDER decides who the calls
     * actually reach. The phone layout names that person on every row, so
     * the rule is resolved here rather than a second time in a template.
     */
    public function testResolveTargetsForMonthPicksTheFirstRosterMemberMarked(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            // Deliberately stored in the reverse of the roster order.
            new OnCallAssignment(9, '2026-07-05', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(4, '2026-07-05', OnCallAssignment::STATE_ONCALL),
        ]);

        $targets = $this->service->resolveTargetsForMonth(2026, 7, [4, 9]);

        $this->assertSame(4, $targets['2026-07-05']['member_id']);
        $this->assertSame(2, $targets['2026-07-05']['oncall_count']);
    }

    public function testResolveTargetsForMonthCoversEveryDayAndSaysNullForAnUnassignedOne(): void
    {
        $targets = $this->service->resolveTargetsForMonth(2026, 7, [4]);

        $this->assertCount(31, $targets);
        $this->assertNull($targets['2026-07-14']['member_id']);
        $this->assertSame(0, $targets['2026-07-14']['oncall_count']);
    }

    /**
     * An « indisponible » mark is not a duty: it says who must NOT be
     * called, and leaves the day to the default number.
     */
    public function testResolveTargetsForMonthIgnoresAnUnavailableMark(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(4, '2026-07-05', OnCallAssignment::STATE_UNAVAILABLE),
        ]);

        $targets = $this->service->resolveTargetsForMonth(2026, 7, [4]);

        $this->assertNull($targets['2026-07-05']['member_id']);
        $this->assertSame(0, $targets['2026-07-05']['oncall_count']);
    }

    /**
     * A member marked on call but absent from the roster (no Staff d'U
     * function, or no mobile) reaches nobody — exactly as
     * computeAndScheduleTransitions() already reads it, so the page and
     * the scheduled redirection can never disagree.
     */
    public function testResolveTargetsForMonthIgnoresAMemberOutsideTheRoster(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(77, '2026-07-05', OnCallAssignment::STATE_ONCALL),
        ]);

        $targets = $this->service->resolveTargetsForMonth(2026, 7, [4]);

        $this->assertNull($targets['2026-07-05']['member_id']);
        $this->assertSame(1, $targets['2026-07-05']['oncall_count']);
        // …and no longer silently (issue #1520): the day is not covered.
        $this->assertSame([77], $targets['2026-07-05']['uncovered_member_ids']);
    }

    /**
     * Issue #1520: a duty of somebody no longer in the list is uncovered
     * only on a day nobody of the list holds — and an « indisponible » mark
     * is no duty at all.
     */
    public function testUncoveredDutiesAreTheDaysOnlySomebodyOutsideTheListHolds(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(77, '2026-07-05', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(77, '2026-07-06', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(4, '2026-07-06', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(77, '2026-07-07', OnCallAssignment::STATE_UNAVAILABLE),
            new OnCallAssignment(88, '2026-07-08', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(77, '2026-07-08', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(77, '2026-07-20', OnCallAssignment::STATE_ONCALL),
        ]);

        $this->assertSame(
            [
                ['date' => '2026-07-05', 'member_id' => 77],
                ['date' => '2026-07-08', 'member_id' => 77],
                ['date' => '2026-07-08', 'member_id' => 88],
            ],
            $this->service->uncoveredDuties('2026-07-01', '2026-07-10', [4])
        );
        $targets = $this->service->resolveTargetsForMonth(2026, 7, [4]);
        $this->assertSame([], $targets['2026-07-06']['uncovered_member_ids'], 'the list holds that day');
        $this->assertSame([], $targets['2026-07-07']['uncovered_member_ids'], 'unavailable is no duty');
    }

    /** The members the planning page shows apart: any row in the month, outside the list. */
    public function testUnlistedMembersAreThoseWithARowInTheMonthOutsideTheList(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-08-31', [
            new OnCallAssignment(77, '2026-07-07', OnCallAssignment::STATE_UNAVAILABLE),
            new OnCallAssignment(4, '2026-07-06', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(55, '2026-07-31', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(66, '2026-08-01', OnCallAssignment::STATE_ONCALL),
        ]);

        $this->assertSame([55, 77], $this->service->unlistedMemberIdsForMonth(2026, 7, [4]));
    }

    public function testGetMonthGridMarksWeekends(): void
    {
        // 2026-07-04 is a Saturday.
        $grid = $this->service->getMonthGrid(2026, 7);

        $day4 = $grid['days'][3];
        $this->assertSame('2026-07-04', $day4['date']);
        $this->assertTrue($day4['is_weekend']);

        $day1 = $grid['days'][0];
        $this->assertSame('2026-07-01', $day1['date']);
        $this->assertFalse($day1['is_weekend']);
    }

    public function testGetMonthGridIncludesStatesForAssignedDays(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(1, '2026-07-05', OnCallAssignment::STATE_ONCALL),
        ]);

        $grid = $this->service->getMonthGrid(2026, 7);

        $this->assertSame(OnCallAssignment::STATE_ONCALL, $grid['states']['2026-07-05'][1]);
    }

    public function testSaveMonthPersistsAssignments(): void
    {
        $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        $grid = $this->service->getMonthGrid(2026, 7);
        $this->assertSame(OnCallAssignment::STATE_ONCALL, $grid['states']['2026-07-05'][1]);
    }

    public function testSaveMonthSchedulesTransitionOnFirstOnCallDay(): void
    {
        $result = $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        // Two real transitions: into member 1 on the 5th, and back to the
        // default number on the 6th once the (single-day) streak ends —
        // without that second transition the redirect would incorrectly
        // stay pointed at member 1 forever.
        $this->assertCount(2, $result['transitions']);
        $this->assertSame('2026-07-05', $result['transitions'][0]['date']);
        $this->assertSame(1, $result['transitions'][0]['member_id']);
        $this->assertSame('2026-07-06', $result['transitions'][1]['date']);
        $this->assertNull($result['transitions'][1]['member_id']);
    }

    public function testSaveMonthDoesNotScheduleTransitionOnConsecutiveSamePersonDays(): void
    {
        $cells = [];
        foreach (range(5, 10) as $day) {
            $cells[] = ['member_id' => 1, 'date' => sprintf('2026-07-%02d', $day), 'state' => OnCallAssignment::STATE_ONCALL];
        }

        $result = $this->service->saveMonth(2026, 7, $cells, [1], 100);

        // Two transitions bracket the streak: into member 1 on the first
        // day, back to default the day after the last — nothing in
        // between, even though the streak spans 6 days.
        $this->assertCount(2, $result['transitions']);
        $this->assertSame('2026-07-05', $result['transitions'][0]['date']);
        $this->assertSame(1, $result['transitions'][0]['member_id']);
        $this->assertSame('2026-07-11', $result['transitions'][1]['date']);
        $this->assertNull($result['transitions'][1]['member_id']);
    }

    public function testSaveMonthSchedulesTransitionWhenPersonChanges(): void
    {
        $cells = [
            ['member_id' => 1, 'date' => '2026-07-01', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => 2, 'date' => '2026-07-06', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => 2, 'date' => '2026-07-10', 'state' => OnCallAssignment::STATE_ONCALL],
        ];

        $result = $this->service->saveMonth(2026, 7, $cells, [1, 2], 100);

        $dates = array_column($result['transitions'], 'date');
        $this->assertContains('2026-07-01', $dates);
        $this->assertContains('2026-07-06', $dates);
    }

    public function testSaveMonthUsesFirstRosterMemberWhenMultipleOnCallSameDay(): void
    {
        $cells = [
            ['member_id' => 2, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ];

        // Roster order [1, 2] — member 1 wins even though member 2's row
        // was inserted first.
        $result = $this->service->saveMonth(2026, 7, $cells, [1, 2], 100);

        $this->assertSame(1, $result['transitions'][0]['member_id']);
    }

    public function testSaveMonthChecksPreviousMonthLastDayToAvoidRedundantTransition(): void
    {
        // June 30 already has member 1 on call.
        $this->onCallRepository->replaceRange('2026-06-01', '2026-06-30', [
            new OnCallAssignment(1, '2026-06-30', OnCallAssignment::STATE_ONCALL),
        ]);

        // July 1 also has member 1 — no real change on the 1st itself, so
        // the only transition is the 2nd reverting to default (nothing is
        // marked for the rest of July in this test).
        $result = $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-01', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        $dates = array_column($result['transitions'], 'date');
        $this->assertNotContains('2026-07-01', $dates);
        $this->assertContains('2026-07-02', $dates);
    }

    public function testSaveMonthSchedulesDay1TransitionWhenPersonDiffersFromPreviousMonth(): void
    {
        $this->onCallRepository->replaceRange('2026-06-01', '2026-06-30', [
            new OnCallAssignment(1, '2026-06-30', OnCallAssignment::STATE_ONCALL),
        ]);

        $result = $this->service->saveMonth(2026, 7, [
            ['member_id' => 2, 'date' => '2026-07-01', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1, 2], 100);

        $this->assertSame('2026-07-01', $result['transitions'][0]['date']);
        $this->assertSame(2, $result['transitions'][0]['member_id']);
    }

    public function testSaveMonthCancelsStalePendingTransitionsOnResave(): void
    {
        $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-03', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        $pending = $this->pendingReferencesFor(OnCallService::MODULE_ID, OnCallService::TASK_KEY);
        // The stale day-5/day-6 pair from the first save must be gone,
        // replaced by the fresh day-3/day-4 pair (order not asserted —
        // findAllForTask() sorts newest run_at first).
        $this->assertEqualsCanonicalizing(['2026-07-03', '2026-07-04'], $pending);
    }

    public function testResolveTargetForDateReturnsOnCallMemberOrNull(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(1, '2026-07-05', OnCallAssignment::STATE_ONCALL),
        ]);

        $this->assertSame(1, $this->service->resolveTargetForDate('2026-07-05', [1]));
        $this->assertNull($this->service->resolveTargetForDate('2026-07-06', [1]));
    }

    /**
     * Issue #1026: a day's duty starts at the changeover hour, so before
     * it the line is still the previous day's. The dashboard compares the
     * provider's real state with THIS, and a flat « today's target » would
     * flag a healthy redirection every morning of a handover.
     */
    public function testTheExpectedTargetIsStillYesterdaysBeforeTheChangeoverHour(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(1, '2026-07-04', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(2, '2026-07-05', OnCallAssignment::STATE_ONCALL),
        ]);

        $expected = $this->service->resolveExpectedTargetAt(new \DateTimeImmutable('2026-07-05 09:59:00'), [1, 2]);

        $this->assertSame(
            ['date' => '2026-07-04', 'member_id' => 1, 'previous_member_id' => null],
            $expected
        );
    }

    public function testTheExpectedTargetIsTodaysFromTheChangeoverHourOn(): void
    {
        $this->onCallRepository->replaceRange('2026-07-01', '2026-07-31', [
            new OnCallAssignment(1, '2026-07-04', OnCallAssignment::STATE_ONCALL),
            new OnCallAssignment(2, '2026-07-05', OnCallAssignment::STATE_ONCALL),
        ]);

        $expected = $this->service->resolveExpectedTargetAt(new \DateTimeImmutable('2026-07-05 10:00:00'), [1, 2]);

        $this->assertSame(
            ['date' => '2026-07-05', 'member_id' => 2, 'previous_member_id' => 1],
            $expected
        );
    }

    public function testTheExpectedTargetIsNullWhenNobodyIsOnDutyAndThatMeansTheDefaultNumber(): void
    {
        $expected = $this->service->resolveExpectedTargetAt(new \DateTimeImmutable('2026-07-05 12:00:00'), [1, 2]);

        $this->assertNull($expected['member_id']);
        $this->assertNull($expected['previous_member_id']);
    }

    public function testTheExpectedTargetCrossesAMonthBoundary(): void
    {
        $this->onCallRepository->replaceRange('2026-06-01', '2026-06-30', [
            new OnCallAssignment(1, '2026-06-30', OnCallAssignment::STATE_ONCALL),
        ]);

        $expected = $this->service->resolveExpectedTargetAt(new \DateTimeImmutable('2026-07-01 08:00:00'), [1]);

        $this->assertSame('2026-06-30', $expected['date']);
        $this->assertSame(1, $expected['member_id']);
    }

    public function testSaveMonthIncludesScoutYearIdInScheduledPayload(): void
    {
        $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 42);

        $rows = $this->schedulerService->findAllForTask(OnCallService::MODULE_ID, OnCallService::TASK_KEY, 1000);
        $payload = json_decode($rows[0]['payload'], true);
        $this->assertSame(42, $payload['scout_year_id']);
    }

    public function testCleanupOlderThanOneYearRemovesOldAssignmentsAndScheduledActions(): void
    {
        $this->onCallRepository->replaceRange('2024-01-01', '2024-01-31', [
            new OnCallAssignment(1, '2024-01-15', OnCallAssignment::STATE_ONCALL),
        ]);
        $this->schedulerRepository->create(OnCallService::MODULE_ID, OnCallService::TASK_KEY, '2024-01-15 10:00:00', null, '2024-01-15');

        $deleted = $this->service->cleanupOlderThanOneYear();

        $this->assertSame(1, $deleted);
        $this->assertSame([], $this->onCallRepository->findForRange('2024-01-01', '2024-01-31'));
        $this->assertSame([], $this->schedulerRepository->findByModuleAndTaskKey(OnCallService::MODULE_ID, OnCallService::TASK_KEY));
    }

    /**
     * Issue #1102, case 2, reproduced: August is planned with Alice from
     * the 1st; July had Alice on the 31st, so no handover was due on the
     * 1st. The chef then changes the 31st to Bob. A handover to Bob on the
     * 31st was scheduled — and none back to Alice on the 1st: Bob kept the
     * line for the whole camp.
     */
    public function testCorrectingTheLastDayOfAMonthReschedulesTheFirstOfTheNext(): void
    {
        $alice = 1;
        $bob = 2;
        $august = [];
        foreach (range(1, 10) as $day) {
            $august[] = [
                'member_id' => $alice,
                'date' => sprintf('2026-08-%02d', $day),
                'state' => OnCallAssignment::STATE_ONCALL,
            ];
        }
        $this->service->saveMonth(2026, 7, [
            ['member_id' => $alice, 'date' => '2026-07-31', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [$alice, $bob], 100);
        $this->service->saveMonth(2026, 8, $august, [$alice, $bob], 100);

        $this->service->saveMonth(2026, 7, [
            ['member_id' => $bob, 'date' => '2026-07-31', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [$alice, $bob], 100);

        self::assertSame(
            ['2026-07-31' => $bob, '2026-08-01' => $alice, '2026-08-11' => null],
            $this->pendingTargets()
        );
    }

    /**
     * Whoever is on duty on the last day must still hand back to the
     * default number on the 1st, even when nobody has planned the next
     * month yet.
     */
    public function testADutyOnTheLastDayEndsOnTheFirstOfAnUnplannedMonth(): void
    {
        $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-31', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        self::assertSame(['2026-07-31' => 1, '2026-08-01' => null], $this->pendingTargets());
    }

    /**
     * A change whose moment has passed is not scheduled: the scheduler
     * would replay every one of them as overdue, notifying each pair, only
     * to end where RedirectReconciler puts the line anyway. Today's
     * changeover counts as passed once its hour is.
     */
    public function testOnlyTransitionsStillToComeAreScheduled(): void
    {
        $this->now = new \DateTimeImmutable('2026-07-20 12:00:00');

        $result = $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-05', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => 1, 'date' => '2026-07-20', 'state' => OnCallAssignment::STATE_ONCALL],
            ['member_id' => 1, 'date' => '2026-07-21', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        self::assertSame(['2026-07-22'], array_column($result['transitions'], 'date'));
        self::assertSame(['2026-07-22' => null], $this->pendingTargets());
    }

    public function testNextPendingTransitionIsTheNearestStillToCome(): void
    {
        $this->service->saveMonth(2026, 7, [
            ['member_id' => 1, 'date' => '2026-07-10', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1], 100);

        $next = $this->service->nextPendingTransition();

        self::assertSame(['2026-07-10', 1, '2026-07-10 10:00'], [
            $next['date'] ?? null, $next['member_id'] ?? null, $next['run_at']->format('Y-m-d H:i'),
        ]);
    }

    /**
     * Issue #2039: every save leaves the transitions it replaced behind as
     * canceled rows. Forty saves of a month seven months away left more than
     * a thousand of them, all due later than next week's: a capped list,
     * newest first, held nothing else — so the page announced no next
     * transition, and a new save of the near month canceled nothing.
     */
    public function testTheNearTransitionsAreFoundBehindAThousandCanceledOnes(): void
    {
        $this->service->saveMonth(2026, 6, [
            ['member_id' => 1, 'date' => '2026-06-05', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1, 2], 100);
        $this->pdo->beginTransaction();
        for ($i = 0; $i < 1200; $i++) {
            $id = $this->schedulerRepository->create(
                OnCallService::MODULE_ID,
                OnCallService::TASK_KEY,
                '2027-01-10 10:00:00',
                '{"member_id":2}',
                '2027-01-10'
            );
            $this->schedulerRepository->cancel($id);
        }
        $this->pdo->commit();

        self::assertSame('2026-06-05', $this->service->nextPendingTransition()['date'] ?? null);

        $this->service->saveMonth(2026, 6, [
            ['member_id' => 2, 'date' => '2026-06-08', 'state' => OnCallAssignment::STATE_ONCALL],
        ], [1, 2], 100);

        $live = array_column(
            $this->schedulerService->findLiveForTask(OnCallService::MODULE_ID, OnCallService::TASK_KEY),
            'reference'
        );
        sort($live);
        self::assertSame(['2026-06-08', '2026-06-09'], $live, 'the transitions of the 5th and 6th are canceled');
        self::assertSame('2026-06-08', $this->service->nextPendingTransition()['date'] ?? null);
    }

    /** @return array<string, ?int> pending transitions, date => target */
    private function pendingTargets(): array
    {
        $targets = [];
        $rows = $this->schedulerService->findAllForTask(OnCallService::MODULE_ID, OnCallService::TASK_KEY, 1000);
        foreach ($rows as $row) {
            if ($row['status'] === 'pending') {
                $targets[(string) $row['reference']] = json_decode((string) $row['payload'], true)['member_id'];
            }
        }
        ksort($targets);

        return $targets;
    }
}
