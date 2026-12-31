<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Config\AppClock;
use Core\Service\DateInput;
use Modules\Calendar\Repository\CalendarFeedLabelRepository;

/**
 * The calendar names the feeds are to use now, with the revision that says
 * when they last changed (#2264).
 *
 * The change is noticed when a feed is served, by comparing with the names
 * the last feed used. A section is renamed from more than one place — the
 * section page, a Desk import — and none of them has to know that a feed
 * exists.
 */
class CalendarFeedLabelService
{
    /** Attempts before giving up on a row another request keeps changing. */
    private const ATTEMPTS = 3;

    public function __construct(
        private CalendarService $calendarService,
        private CalendarFeedLabelRepository $repository
    ) {
    }

    /**
     * The names and the revision they were compared with, always together: a
     * revision read later could belong to a newer name, which the next feed
     * would then publish under a revision the agendas already hold.
     */
    public function current(?\DateTimeImmutable $now = null): FeedLabels
    {
        $now ??= AppClock::now();
        $labels = [];
        $revision = 0;

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $stored = $this->repository->find();
            $labels = $this->calendarService->feedLabelsByCalendarId();
            if ($stored === null) {
                // The first feed ever served with prefixes: every agenda
                // already subscribed holds the bare titles.
                $this->repository->insertFirst($labels, $now);
                continue;
            }

            $revision = $stored['revision'];
            if ($this->isAnyRenamed($stored['labels'], $labels)) {
                $this->repository->replace($revision, $labels, $now);
                continue;
            }

            if ($stored['labels'] !== $labels) {
                // A calendar that appeared or went is recorded without a new
                // revision: no event already in an agenda changed its title.
                $this->repository->replace($revision, $labels, null);
            }

            return new FeedLabels(
                $labels,
                $revision,
                DateInput::requireFromStorage($stored['changed_at'], 'calendar feed labels', AppClock::zone())
            );
        }

        // Renamed again under every attempt: the revision these names would
        // have taken, so the agendas read them as new.
        return new FeedLabels($labels, $revision + 1, $now);
    }

    /**
     * @param array<int, string> $before
     * @param array<int, string> $after
     */
    private function isAnyRenamed(array $before, array $after): bool
    {
        foreach ($after as $calendarId => $label) {
            if (isset($before[$calendarId]) && $before[$calendarId] !== $label) {
                return true;
            }
        }

        return false;
    }
}
