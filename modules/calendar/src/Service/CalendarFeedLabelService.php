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

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $stored = $this->repository->find();
            $labels = $this->calendarService->feedLabelsByCalendarId();
            if ($stored === null) {
                // The first feed ever served with prefixes: every agenda
                // already subscribed holds the bare titles.
                $this->repository->insertFirst($labels, $now);
                continue;
            }

            if ($this->isAnyRenamed($stored['labels'], $labels)) {
                $this->repository->replace($stored['revision'], $labels, $now);
                continue;
            }

            if ($stored['labels'] !== $labels) {
                // A calendar that appeared or went is recorded without a new
                // revision: no event already in an agenda changed its title.
                $this->repository->replace($stored['revision'], $labels, null);
            }

            return $this->feedLabels($labels, $stored);
        }

        // Renamed again under every attempt: the names stored with their own
        // revision. The next feed brings the newer ones, under a newer one.
        $stored = $this->repository->find()
            ?? throw new \RuntimeException('The calendar feed labels could not be stored.');

        return $this->feedLabels($stored['labels'], $stored);
    }

    /**
     * @param array<int, string> $labels
     * @param array{labels: array<int, string>, revision: int, changed_at: string} $stored
     */
    private function feedLabels(array $labels, array $stored): FeedLabels
    {
        return new FeedLabels(
            $labels,
            $stored['revision'],
            DateInput::requireFromStorage($stored['changed_at'], 'calendar feed labels', AppClock::zone())
        );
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
