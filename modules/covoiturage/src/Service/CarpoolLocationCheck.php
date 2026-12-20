<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Core\Geo\GeoPoint;
use Core\Service\TextNormalizerService;
use Modules\Calendar\Api\EventSummary;

/**
 * Whether a carpool's place and its events' agree (#1894) — the one rule
 * the organiser form's warning, the « mettre à jour les évènements » box
 * and the save itself all ask, so the page cannot announce what the save
 * would not do.
 *
 * An event differs from the carpool when:
 *
 * - its location text is another one — or it has none. Texts are compared
 *   folded (TextNormalizerService::placeKey()): case, accents and spacing are
 *   formatting, not another place;
 * - or, when the carpool has a point, the event has none, or one more than
 *   TOLERANCE_METRES away. Two points closer than that are the same place
 *   read twice — a geocoder's precision, a pin nudged — not a divergence.
 *
 * A carpool without a point compares text alone: its point is still to be
 * found, and nothing says the event's is wrong.
 */
final class CarpoolLocationCheck
{
    /** The maintainer's tolerance between two points (#1894). */
    public const TOLERANCE_METRES = 100.0;

    /**
     * @param list<EventSummary> $events
     * @return list<EventSummary> the events whose place is not the carpool's
     */
    public static function diverging(string $address, ?GeoPoint $point, array $events): array
    {
        $text = TextNormalizerService::placeKey($address);
        if ($text === '') {
            return [];
        }

        return array_values(array_filter(
            $events,
            static fn(EventSummary $event): bool => TextNormalizerService::placeKey($event->location) !== $text
                || ($point !== null && (
                    $event->point === null || $event->point->metresTo($point) > self::TOLERANCE_METRES
                ))
        ));
    }

    /**
     * The point an event already gives this address, to take rather than
     * look the text up again (#1894) — the first event of the same text
     * that has one, with whether a human placed it.
     *
     * @param list<EventSummary> $events
     * @return array{point: GeoPoint, manual: bool}|null
     */
    public static function eventPointFor(string $address, array $events): ?array
    {
        $text = TextNormalizerService::placeKey($address);
        foreach ($events as $event) {
            if ($event->point !== null && $text !== '' && TextNormalizerService::placeKey($event->location) === $text) {
                return ['point' => $event->point, 'manual' => $event->pointIsManual];
            }
        }

        return null;
    }
}
