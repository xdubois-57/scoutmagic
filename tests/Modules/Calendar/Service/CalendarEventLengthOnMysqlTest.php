<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Calendar\Service\CalendarEventService;
use Modules\Calendar\Service\CalendarException;
use Modules\Calendar\Service\CalendarNotificationService;
use Modules\Calendar\Service\CalendarService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1511: a title or a location longer than its column, typed in the
 * dialog. SQLite stores it whole, so only the production engine shows what
 * the animateur used to get — the engine's refusal, a 500 — and that the
 * service now answers a sentence before any write.
 */
#[Group('database')]
final class CalendarEventLengthOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private CalendarEventService $service;
    private CalendarEventRepository $events;
    private int $calendarId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $calendars = new CalendarRepository($this->pdo, $encryption);
        $this->events = new CalendarEventRepository($this->pdo);
        $calendarService = new CalendarService(
            $calendars,
            $this->events,
            new SectionService(
                new SectionRepository($connection),
                new MemberProfileRepository($connection, $encryption, new MemberBadgeRepository($this->pdo))
            ),
            new CalendarUnitFeedTokenRepository($this->pdo, $encryption)
        );
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register('notify_multiday_events_enabled', '0', 'boolean', 'Rappels', 'desc', 'calendar');
        $settings->register('notify_multiday_events_days_before', '14', 'text', 'Délai', 'desc', 'calendar');
        $this->service = new CalendarEventService(
            $this->events,
            $calendarService,
            new CalendarNotificationService(
                new SchedulerService(new SchedulerRepository($this->pdo)),
                $settings,
                $calendarService,
                $this->events
            )
        );
        $this->calendarId = $calendars->createSupplementaryCalendar(
            'Animateurs',
            true,
            Calendar::VISIBILITY_PUBLIC,
            'tok'
        );
    }

    /** The premise: the engine refuses what SQLite keeps. */
    public function testTheEngineRefusesATitlePastItsColumn(): void
    {
        $this->expectException(\PDOException::class);
        $this->events->create(
            $this->calendarId,
            str_repeat('x', CalendarEventService::MAX_TITLE_LENGTH + 1),
            '2026-03-15',
            null,
            null,
            null,
            null,
            null,
            null,
            false
        );
    }

    public function testTheServiceAnswersASentenceBeforeTheEngineIsAsked(): void
    {
        foreach (
            [
                [str_repeat('x', CalendarEventService::MAX_TITLE_LENGTH + 1), null, 'Le titre est trop long'],
                [
                    'Camp',
                    str_repeat('x', CalendarEventService::MAX_LOCATION_LENGTH + 1),
                    'La localisation est trop longue',
                ],
            ] as [$title, $location, $message]
        ) {
            try {
                $this->service->createEvent(
                    $this->calendarId,
                    $title,
                    '2026-03-15',
                    null,
                    null,
                    null,
                    $location,
                    null,
                    null,
                    false,
                    Role::CHIEF
                );
                $this->fail('A value past its column was accepted.');
            } catch (CalendarException $e) {
                $this->assertStringStartsWith($message, $e->getMessage());
            }
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calendar_events')->fetchColumn());
    }
}
