<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Repository;

use Core\Security\EncryptionService;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #2112: the set of events compared with the confirmation is the set
 * that is deleted, because nobody can add one to that calendar meanwhile.
 * SQLite has no FOR UPDATE, so only the production engine can say it.
 */
#[Group('database')]
final class CalendarEventLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testNoEventCanJoinALockedCalendarUntilTheTransactionEnds(): void
    {
        $pdo = $this->productionEngine();
        $calendars = new CalendarRepository($pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $calendarId = $calendars->createSupplementaryCalendar('Camps', false, Calendar::VISIBILITY_PUBLIC, 'tok');
        $events = new CalendarEventRepository($pdo);
        $id = $events->create($calendarId, 'Sortie', '2026-01-01', null, null, null, null, null, null);

        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $otherEvents = new CalendarEventRepository($other);

        $pdo->beginTransaction();
        $this->assertSame([$id], $events->lockIdsOfCalendar($calendarId));
        try {
            $otherEvents->create($calendarId, 'Ajoutée', '2026-02-01', null, null, null, null, null, null);
            $this->fail('An event joined a calendar being emptied.');
        } catch (\PDOException $e) {
            $this->assertSame(1205, $e->errorInfo[1] ?? null, $e->getMessage());
        }
        $pdo->commit();

        $added = $otherEvents->create($calendarId, 'Ajoutée', '2026-02-01', null, null, null, null, null, null);
        $this->assertNotNull($events->findById($added));
    }
}
