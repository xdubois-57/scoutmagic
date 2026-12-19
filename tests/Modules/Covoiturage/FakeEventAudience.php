<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage;

use Modules\Calendar\Api\EventAudienceLookupInterface;
use Modules\Covoiturage\Service\CarpoolAudience;

/**
 * The calendar's audience contract (#1893) over fixed answers.
 *
 * Left open — open() — every event asked about exists on a public calendar
 * and concerns everybody: what the module did before #1893, so a test about
 * something else keeps its meaning. A test about the audience names the
 * levels and who each event concerns.
 */
final class FakeEventAudience implements EventAudienceLookupInterface
{
    /** How many times the calendar was asked, either question. */
    public int $calls = 0;

    /**
     * Run once the concern has been answered — a calendar changed by
     * somebody else between two calls of the same request.
     *
     * @var (\Closure(self): void)|null
     */
    public ?\Closure $afterConcerning = null;

    /**
     * @param array<int, string>|null $levels event id => level; null: every
     *        event exists, public
     * @param array<string, list<int>>|null $concerning email => event ids;
     *        null: every event concerns everybody
     */
    public function __construct(private ?array $levels = null, private ?array $concerning = null)
    {
    }

    public static function open(): self
    {
        return new self();
    }

    /** CarpoolAudience over an open calendar. */
    public static function openAudience(): CarpoolAudience
    {
        return new CarpoolAudience(self::open());
    }

    public function visibilityLevels(array $eventIds): array
    {
        $this->calls++;
        if ($this->levels === null) {
            return array_fill_keys($eventIds, self::LEVEL_PUBLIC);
        }

        return array_intersect_key($this->levels, array_flip($eventIds));
    }

    /** A calendar's visibility changed, as an admin would. */
    public function setLevel(int $eventId, string $level): void
    {
        $this->levels[$eventId] = $level;
    }

    public function eventsConcerning(array $eventIds, string $email, int $scoutYearId): array
    {
        $this->calls++;
        if ($this->afterConcerning !== null) {
            $hook = $this->afterConcerning;
            $this->afterConcerning = null;
            try {
                return $this->concern($eventIds, $email);
            } finally {
                $hook($this);
            }
        }

        return $this->concern($eventIds, $email);
    }

    /**
     * @param list<int> $eventIds
     * @return list<int>
     */
    private function concern(array $eventIds, string $email): array
    {
        if ($email === '') {
            return [];
        }
        if ($this->concerning === null) {
            return $this->levels === null
                ? $eventIds
                : array_values(array_intersect($eventIds, array_keys($this->levels)));
        }

        return array_values(array_intersect($eventIds, $this->concerning[$email] ?? []));
    }
}
