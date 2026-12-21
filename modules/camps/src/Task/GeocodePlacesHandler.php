<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Task;

use Core\Geo\GeocodingResult;
use Core\Geo\GeocodingService;
use Core\Geo\GeocodingThrottle;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Camps\Repository\PlaceRepository;

/**
 * Geocodes exactly ONE place per run, then re-schedules itself when more
 * are pending.
 *
 * One per run IS the rate limit. Nominatim's usage policy allows at most
 * one request per second and Core\Scheduler offers no throttling, so the
 * limit is expressed as the shape of the task rather than as a sleep
 * inside it — a sleep would hold a web request open, since the scheduler
 * on this site is driven by page loads. Same self-pacing shape as
 * Core\Maintenance\Task\AutoBackupHandler.
 *
 * A service that does not answer, or refuses, is not an answer (issue
 * #1491): the place is left unstamped, the pass stops, one warning is
 * journalled, and the task re-arms itself half an hour ahead.
 *
 * On an installation without a real cron this drains slowly. That is
 * acceptable and stated in the module's help: coordinates are a
 * convenience, and typing them by hand always works — and always wins,
 * because a manually-set place is never geocoded again.
 */
class GeocodePlacesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'geocode_places';
    public const REFERENCE = 'camps_geocode_places';

    /** Comfortably above Nominatim's one-per-second floor. */
    private const SECONDS_BETWEEN_PLACES = 5;

    /**
     * Both optional: the scheduler builds a handler with `new $class()`,
     * and production takes the real geocoder and the real one-second
     * pause. A test hands in a geocoder that answers without the network,
     * and a pause that does not sleep.
     *
     * @param (\Closure(int): void)|null $pause handed to GeocodingThrottle
     */
    public function __construct(
        private ?GeocodingService $geocoder = null,
        private ?\Closure $pause = null
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        if ((string) ($context->settings->get('camps_geocoding_enabled', 'camps', '1') ?? '1') !== '1') {
            // Switched off: nothing is sent to Nominatim, and the task
            // stops re-arming rather than spinning on a disabled feature.
            return;
        }

        $pdo = $context->connection->getPdo();
        $places = new PlaceRepository($pdo, $context->encryption);

        $place = $places->findNextToGeocode();
        if ($place === null) {
            return;
        }

        $geocoder = $this->geocoder ?? new GeocodingService((string) ($context->settings->get('base_url') ?? ''));
        // The site-wide one-per-second limiter the carpool form's lookup
        // shares. Busy means another request just left: try again shortly,
        // and stamp nothing — this place was not looked up.
        [$ran, $result] = (new GeocodingThrottle($pdo, $this->pause))->run(
            static fn(): GeocodingResult => $geocoder->geocode(
                $place->address,
                $place->postalCode,
                $place->city,
                $place->country
            )
        );
        if (!$ran || !$result instanceof GeocodingResult) {
            $this->rearm($pdo, self::SECONDS_BETWEEN_PLACES);

            return;
        }

        if ($result->isUnavailable()) {
            // No answer, or a refusal (issue #1491): nothing was learnt
            // about this address, so nothing is stamped and the place stays
            // first in the queue. The pass stops HERE rather than trying the
            // next place against a service that just refused, and the next
            // try is half an hour away (GeocodingService::
            // RETRY_AFTER_UNAVAILABLE_SECONDS) — Nominatim asks a refused
            // client to back off. The pending row this re-arm leaves is also
            // what keeps the composition root's seed() from bringing the
            // retry forward to a minute. One line per pass, never per
            // place, and neither the address nor the place: the place is
            // not the cause.
            $pending = $places->countPendingGeocoding();
            $context->journal->log(
                'camps',
                'place_geocoding_unavailable',
                'warning',
                sprintf(
                    'Géocodage des lieux interrompu : le service de géocodage est indisponible (%s). '
                    . '%d lieu(x) en attente, nouvel essai dans %d minutes.',
                    $result->status === GeocodingResult::STATUS_NETWORK
                        ? 'pas de réponse'
                        : 'réponse HTTP ' . $result->status,
                    $pending,
                    intdiv(GeocodingService::RETRY_AFTER_UNAVAILABLE_SECONDS, 60)
                ),
                ['status' => $result->status, 'pending' => $pending]
            );
            $this->rearm($pdo, GeocodingService::RETRY_AFTER_UNAVAILABLE_SECONDS);

            return;
        }

        // Found or unknown: an ANSWER, stamped either way. Without the
        // stamp, a place whose address means nothing to Nominatim would be
        // retried on every single run, for ever, and would block the queue
        // behind it. The rule itself is the core's (Core\Geo\GeoPointStore):
        // a failure never erases a point.
        //
        // The answer is for the address READ above: a place saved with
        // another address while the lookup was in flight is left in the
        // queue, and the next pass looks up the address it holds now
        // (#1701).
        $recorded = $places->recordGeocoding(
            $place->id,
            $result->point?->latitude,
            $result->point?->longitude,
            new \DateTimeImmutable(),
            $place->updatedAt,
            $place->geocodingRevision
        );

        // « Unknown » is stamped and never retried, so without this line a
        // place that never appears on the map has no explanation anywhere
        // — and « pourquoi mes lieux ne sont pas sur la carte » is the
        // question this module gets. The place id and nothing else: the
        // address is what was refused, and it does not need repeating in
        // a journal that travels in a support archive.
        if ($recorded && $result->isUnknown()) {
            $context->journal->log(
                'camps',
                'camps_place_not_geocoded',
                'info',
                sprintf(
                    'Lieu #%d : adresse non reconnue par le service de géocodage. '
                    . 'Les coordonnées peuvent être saisies à la main, et le seront alors définitivement.',
                    $place->id
                ),
                ['place_id' => $place->id]
            );
        }

        if ($places->countPendingGeocoding() > 0) {
            $this->rearm($pdo, self::SECONDS_BETWEEN_PLACES);
        }
    }

    private function rearm(\PDO $pdo, int $seconds): void
    {
        SchedulerService::forPdo($pdo)->rearm(
            'camps',
            self::TASK_KEY,
            self::REFERENCE,
            new \DateTimeImmutable('+' . $seconds . ' seconds')
        );
    }
}
