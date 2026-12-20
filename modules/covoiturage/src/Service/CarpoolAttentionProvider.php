<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Core\Attention\AttentionPoint;
use Core\Attention\AttentionPointProvider;
use Core\Config\AppClock;
use Modules\Covoiturage\Repository\CarpoolRepository;

/**
 * A carpool to come that its families no longer see (#1893): its events are
 * spread over calendars of different levels, or one of them can no longer
 * be found. CarpoolAudience closes such a carpool rather than guess an
 * audience, so somebody has to repair it — its organisers are told on their
 * own page, the Staff d'U here.
 *
 * Bounded like every provider must be: the carpools to come, one read, and
 * one call to the calendar for all their events.
 */
class CarpoolAttentionProvider implements AttentionPointProvider
{
    public function __construct(
        private CarpoolRepository $carpools,
        private CarpoolAudience $audience,
        /** Tests only: the day to read « to come » against. */
        private ?\DateTimeImmutable $today = null
    ) {
    }

    public function sourceLabel(): string
    {
        return 'Covoiturage';
    }

    public function collect(int $scoutYearId): array
    {
        $today = $this->today ?? AppClock::now();
        $carpools = $this->carpools->findEndingOnOrAfter($today->format('Y-m-d'));
        $problems = $this->audience->problemsOf($carpools);

        $points = [];
        foreach ($carpools as $carpool) {
            $why = CarpoolBoard::audienceProblemText($problems[$carpool->id] ?? null);
            if ($why === null) {
                continue;
            }
            $points[] = new AttentionPoint(
                title: 'Le covoiturage « ' . $carpool->title() . ' » du '
                    . CarpoolFormat::day($carpool->outboundDate, $today) . ' est masqué aux familles',
                why: $why,
                actionLabel: 'Modifier le covoiturage',
                actionUrl: '/covoiturage/organiser/' . $carpool->id . '/modifier',
                severity: AttentionPoint::SEVERITY_ATTENTION
            );
        }

        return $points;
    }
}
