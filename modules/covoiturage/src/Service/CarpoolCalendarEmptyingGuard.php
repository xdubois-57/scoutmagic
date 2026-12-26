<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Modules\Calendar\Api\CalendarEmptyingGuardInterface;
use Modules\Covoiturage\Repository\CarpoolRepository;

/**
 * Refuses the emptying of a calendar while a carpool still to come is linked
 * to one of its events (issue #2112, the maintainer's decision). A carpool
 * whose event is gone closes to the families who have not joined it yet
 * (CarpoolAudience::UNRESOLVED): acceptable for one event an animateur
 * deletes knowingly, not for every outing of a calendar at once.
 *
 * A carpool whose last trip is over refuses nothing. Wired only while the
 * module is enabled: switched off, nobody could settle the carpool.
 */
final class CarpoolCalendarEmptyingGuard implements CalendarEmptyingGuardInterface
{
    /** Titles named in the refusal; the others are counted. */
    private const NAMED_TITLES = 3;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private CarpoolRepository $carpools,
        private ?\Closure $clock = null
    ) {
    }

    public function refusalFor(array $eventIds): ?string
    {
        $today = ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable())->format('Y-m-d');
        $titles = $this->carpools->eventTitlesOfCarpoolsFrom($eventIds, $today);
        if ($titles === []) {
            return null;
        }

        $named = '« ' . implode(' », « ', array_slice($titles, 0, self::NAMED_TITLES)) . ' »';
        $others = count($titles) - self::NAMED_TITLES;
        if ($others > 0) {
            $named .= $others > 1 ? ' et ' . $others . ' autres' : ' et un autre';
        }

        return (count($titles) > 1
            ? 'Un ou plusieurs covoiturages à venir sont liés à des évènements de ce calendrier : '
            : 'Un covoiturage à venir est lié à un évènement de ce calendrier : ')
            . $named . '. Rien n\'a été supprimé. Dans « Organiser les covoiturages », retirez '
            . 'ces évènements du covoiturage ou supprimez-le, puis recommencez.';
    }
}
