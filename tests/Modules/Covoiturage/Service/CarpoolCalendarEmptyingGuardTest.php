<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Covoiturage\Service;

use Modules\Covoiturage\Repository\CarpoolEvent;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Service\CarpoolCalendarEmptyingGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Covoiturage\CovoiturageTestHelper;

/** Issue #2112: a calendar is not emptied under a carpool still to come. */
#[Group('database')]
final class CarpoolCalendarEmptyingGuardTest extends TestCase
{
    private CarpoolRepository $carpools;
    private CarpoolCalendarEmptyingGuard $guard;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        CovoiturageTestHelper::createTables($pdo);
        $this->carpools = new CarpoolRepository($pdo);
        $this->guard = new CarpoolCalendarEmptyingGuard(
            $this->carpools,
            static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-06-15 10:00')
        );
    }

    /** @return array<string, array{string, ?string, bool}> */
    public static function trips(): array
    {
        return [
            'one trip, yesterday' => ['2026-06-14', null, false],
            'one trip, today' => ['2026-06-15', null, true],
            'the return still to come' => ['2026-06-12', '2026-06-15', true],
            'both trips over' => ['2026-06-12', '2026-06-14', false],
        ];
    }

    #[DataProvider('trips')]
    public function testOnlyACarpoolWhoseLastTripIsNotOverRefuses(string $out, ?string $return, bool $refuses): void
    {
        $this->carpool($out, $return, [12 => 'Grand camp']);

        $refusal = $this->guard->refusalFor([11, 12]);

        $this->assertSame($refuses, $refusal !== null);
        if ($refusal !== null) {
            $this->assertStringContainsString('« Grand camp »', $refusal);
            $this->assertStringContainsString('« Organiser les covoiturages »', $refusal);
        }
    }

    public function testACarpoolOfAnotherCalendarOrWithoutAnEventRefusesNothing(): void
    {
        $this->carpool('2026-07-01', null, [99 => 'Ailleurs']);
        $this->carpool('2026-07-01', null, []);

        $this->assertNull($this->guard->refusalFor([11, 12]));
        $this->assertNull($this->guard->refusalFor([]));
    }

    public function testThreeTitlesAreNamedAndTheOthersCounted(): void
    {
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->carpool('2026-07-0' . $id, null, [$id => 'Sortie ' . $id]);
        }

        // More ids than one query takes, so the chunks are put together.
        $refusal = (string) $this->guard->refusalFor(range(1, 1200));

        $this->assertStringContainsString('« Sortie 1 », « Sortie 2 », « Sortie 3 » et 2 autres.', $refusal);
    }

    /** @param array<int, string> $events */
    private function carpool(string $outbound, ?string $return, array $events): void
    {
        $id = $this->carpools->create('Parking', $outbound, $return, null, null);
        $this->carpools->replaceEvents($id, array_map(
            static fn(int $eventId, string $title): CarpoolEvent => new CarpoolEvent($eventId, $title, null, null),
            array_keys($events),
            $events
        ));
    }
}
