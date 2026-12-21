<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Task;

use Core\Geo\GeocodingResult;
use Core\Geo\GeocodingService;
use Core\Geo\GeocodingThrottle;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Calendar\Repository\CalendarEventRepository;

/**
 * Finds the point of exactly ONE event's location per run, then re-arms
 * itself while more are waiting (#1894) — the shape of the covoiturage and
 * camps tasks, for the same reason: Nominatim allows one request per
 * second and Core\Scheduler has no limiter, so the limit is the shape of
 * the task (Core\Geo\GeocodingService). Seeded by the composition root
 * only when an event is actually waiting, never as if it were periodic.
 *
 * Only events not over yet are queued (CalendarEventRepository::
 * findNextToGeocode()): a past event is nobody's journey any more. The
 * point is optional everywhere — without it the maps link and the ICS feed
 * carry the location text alone. An « unknown » answer is stamped and
 * erases nothing, a point a chief placed is never touched, and an
 * unavailable service stamps nothing (Core\Geo\GeoPointStore, #1491).
 */
class GeocodeEventsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'geocode_events';
    public const REFERENCE = 'calendar_geocode';

    /** Comfortably above Nominatim's one-per-second floor. */
    private const SECONDS_BETWEEN_EVENTS = 5;

    /**
     * Both optional, as for the camps module's task: the scheduler builds
     * a handler with `new $class()`; a test hands in a geocoder that
     * answers without the network and a pause that does not sleep.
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
        if ((string) ($context->settings->get('calendar_geocoding_enabled', 'calendar', '1') ?? '1') !== '1') {
            return;
        }

        $pdo = $context->connection->getPdo();
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $events = new CalendarEventRepository($pdo);
        $event = $events->findNextToGeocode($today);
        if ($event === null) {
            return;
        }

        $geocoder = $this->geocoder ?? new GeocodingService((string) ($context->settings->get('base_url') ?? ''));
        // The site-wide one-per-second limiter the form lookup shares. Busy
        // means another request just left: try again shortly, stamp nothing.
        [$ran, $result] = (new GeocodingThrottle($pdo, $this->pause))->run(
            static fn(): GeocodingResult => $geocoder->geocodeLine((string) $event->location)
        );
        if (!$ran || !$result instanceof GeocodingResult) {
            $this->rearm($pdo, self::SECONDS_BETWEEN_EVENTS);

            return;
        }

        if ($result->isUnavailable()) {
            // No answer, or a refusal (issue #1491): nothing is stamped, the
            // pass stops here, and the next try is half an hour away — the
            // camps module's task does the same, for the same reason. One
            // line per pass, no address.
            $pending = $events->countPendingGeocoding($today);
            $context->journal->log(
                'calendar',
                'event_geocoding_unavailable',
                'warning',
                sprintf(
                    'Géocodage des évènements interrompu : le service de géocodage est indisponible (%s). '
                    . '%d évènement(s) en attente, nouvel essai dans %d minutes.',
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

        // The answer is for the location READ above; an event saved with
        // another location while the lookup was in flight is left in the
        // queue, and the next pass looks up the one it holds now (#1701).
        // A point found is a new revision for the feeds, in the same
        // transaction; « unknown » and a refused stale write change nothing.
        $pdo->beginTransaction();
        try {
            $recorded = $events->points()->recordGeocoding(
                $event->id,
                $result->point,
                new \DateTimeImmutable(),
                $event->updatedAt,
                $event->geocodingRevision
            );
            if ($recorded && $result->point !== null) {
                $events->markRevised($event->id);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        // « Unknown » is stamped and never retried; without this line an
        // event that never gets a point would have no explanation anywhere.
        // Its id and nothing else — a journal travels in a support archive.
        if ($recorded && $result->isUnknown()) {
            $context->journal->log(
                'calendar',
                'event_not_geocoded',
                'info',
                sprintf(
                    'Évènement #%d : localisation non reconnue par le service de géocodage. '
                    . 'Le lien de carte ouvrira le texte du lieu ; un point peut être placé à la main.',
                    $event->id
                ),
                ['event_id' => $event->id]
            );
        }

        if ($events->countPendingGeocoding($today) > 0) {
            $this->rearm($pdo, self::SECONDS_BETWEEN_EVENTS);
        }
    }

    private function rearm(\PDO $pdo, int $seconds): void
    {
        SchedulerService::forPdo($pdo)->rearm(
            'calendar',
            self::TASK_KEY,
            self::REFERENCE,
            new \DateTimeImmutable('+' . $seconds . ' seconds')
        );
    }
}
