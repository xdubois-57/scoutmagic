<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Task;

use Core\Geo\GeocodingResult;
use Core\Geo\GeocodingService;
use Core\Geo\GeocodingThrottle;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Covoiturage\Repository\CarpoolRepository;

/**
 * Finds the point of exactly ONE carpool's address per run, then re-arms
 * itself while more are waiting — the camps module's shape, and the same
 * reason: Nominatim allows one request per second and Core\Scheduler has
 * no limiter, so the limit is the shape of the task (Core\Geo\
 * GeocodingService). Seeded by the composition root only when a carpool is
 * actually waiting, never as if it were periodic.
 *
 * The point is optional everywhere: without it the maps link opens the
 * address (Core\Geo\MapsLink). An « unknown » answer is stamped and erases
 * nothing, and a point a chief placed by hand is never touched — both rules
 * are Core\Geo\GeoPointStore's. An unavailable service stamps nothing: the
 * pass stops and is retried half an hour later (issue #1491).
 */
class GeocodeCarpoolsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'geocode_carpools';
    public const REFERENCE = 'covoiturage_geocode';

    /** Comfortably above Nominatim's one-per-second floor. */
    private const SECONDS_BETWEEN_CARPOOLS = 5;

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
        if ((string) ($context->settings->get('covoiturage_geocoding_enabled', 'covoiturage', '1') ?? '1') !== '1') {
            return;
        }

        $pdo = $context->connection->getPdo();
        $carpools = new CarpoolRepository($pdo);
        $carpool = $carpools->findNextToGeocode();
        if ($carpool === null) {
            return;
        }

        $geocoder = $this->geocoder ?? new GeocodingService((string) ($context->settings->get('base_url') ?? ''));
        // The site-wide one-per-second limiter the form lookup shares. Busy
        // means another request just left: try again shortly, stamp nothing.
        [$ran, $result] = (new GeocodingThrottle($pdo, $this->pause))->run(
            static fn(): GeocodingResult => $geocoder->geocodeLine($carpool->address)
        );
        if (!$ran || !$result instanceof GeocodingResult) {
            $this->rearm($pdo, self::SECONDS_BETWEEN_CARPOOLS);

            return;
        }

        if ($result->isUnavailable()) {
            // No answer, or a refusal (issue #1491): nothing is stamped, the
            // pass stops here, and the next try is half an hour away — the
            // camps module's task does the same, for the same reason. One
            // line per pass, no address.
            $pending = $carpools->countPendingGeocoding();
            $context->journal->log(
                'covoiturage',
                'carpool_geocoding_unavailable',
                'warning',
                sprintf(
                    'Géocodage des covoiturages interrompu : le service de géocodage est indisponible (%s). '
                    . '%d covoiturage(s) en attente, nouvel essai dans %d minutes.',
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

        // The answer is for the address READ above; a carpool saved with
        // another address while the lookup was in flight is left in the
        // queue, and the next pass looks up the address it holds now
        // (#1701). Nothing to say either way: the pass simply goes on.
        $recorded = $carpools->points()->recordGeocoding(
            $carpool->id,
            $result->point,
            new \DateTimeImmutable(),
            $carpool->updatedAt,
            $carpool->geocodingRevision
        );

        // « Unknown » is stamped and never retried; without this line a
        // carpool that never gets a point would have no explanation
        // anywhere. Its id and nothing else — the address is what was
        // refused, and a journal travels in a support archive.
        if ($recorded && $result->isUnknown()) {
            $context->journal->log(
                'covoiturage',
                'carpool_not_geocoded',
                'info',
                sprintf(
                    'Covoiturage #%d : adresse non reconnue par le service de géocodage. '
                    . 'Le lien de carte ouvrira l\'adresse ; un point peut être placé à la main.',
                    $carpool->id
                ),
                ['carpool_id' => $carpool->id]
            );
        }

        if ($carpools->countPendingGeocoding() > 0) {
            $this->rearm($pdo, self::SECONDS_BETWEEN_CARPOOLS);
        }
    }

    private function rearm(\PDO $pdo, int $seconds): void
    {
        SchedulerService::forPdo($pdo)->rearm(
            'covoiturage',
            self::TASK_KEY,
            self::REFERENCE,
            new \DateTimeImmutable('+' . $seconds . ' seconds')
        );
    }
}
