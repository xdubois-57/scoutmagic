<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage;

use Core\Geo\GeoPoint;
use Modules\Calendar\Api\EventLocationWriterInterface;

/**
 * The calendar's write contract for an event's place (#1894), recording
 * what the carpool asked — the calendar's own side is tested in
 * Tests\Modules\Calendar\Service\EventLocationWriterTest.
 */
final class FakeEventLocationWriter implements EventLocationWriterInterface
{
    /** @var list<array{account: int, event: int, location: string, point: ?string, manual: bool}> */
    public array $relocated = [];

    /**
     * @param list<int>|null $editable the events the account may edit; null: all
     */
    public function __construct(
        private ?array $editable = null,
        private ?\RuntimeException $failure = null
    ) {
    }

    public function editableEventIds(int $userAccountId, array $eventIds): array
    {
        return array_values(array_filter(
            $eventIds,
            fn(int $id): bool => $this->editable === null || in_array($id, $this->editable, true)
        ));
    }

    public function relocate(
        int $userAccountId,
        int $eventId,
        string $location,
        ?GeoPoint $point,
        bool $pointIsManual
    ): void {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->relocated[] = [
            'account' => $userAccountId,
            'event' => $eventId,
            'location' => $location,
            'point' => $point?->line(),
            'manual' => $pointIsManual,
        ];
    }
}
