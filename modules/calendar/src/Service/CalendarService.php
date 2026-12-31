<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Security\CapabilityToken;
use Core\Security\Role;
use Core\Service\DateInput;
use Core\Service\TextNormalizerService;
use Core\View\MonthGrid\GridEvent;
use Modules\Calendar\Api\CalendarEventLookupInterface;
use Modules\Calendar\Api\EventSummary;
use Modules\Calendar\Repository\Calendar;
use Modules\Calendar\Repository\CalendarEvent;
use Modules\Calendar\Repository\CalendarEventRepository;
use Modules\Calendar\Repository\CalendarRepository;
use Modules\Calendar\Repository\CalendarUnitFeedTokenRepository;
use Modules\Retro\Api\RetroEventLinkLookupInterface;

class CalendarService implements
    CalendarEventLookupInterface,
    \Modules\Calendar\Api\CalendarDirectoryInterface,
    \Modules\Calendar\Api\SectionEventLookupInterface
{
    private const DEFAULT_CALENDAR_NAME = 'Animateurs';
    /** Fixed accent color (bordeaux) for every supplementary calendar's
     *  event bars (Animateurs, custom ones) — section calendars use their
     *  own color instead (see colorsByCalendarId()). */
    private const SUPPLEMENTARY_CALENDAR_COLOR = '#800020';

    /**
     * age_branches.sort_order values for Baladins/Louveteaux/Éclaireurs/
     * Pionniers (Core\Import\AgeBranchRepository::canonicalSortOrder) — the
     * only branches whose section calendars default to public visibility.
     * Every other branch (Staff d'U, Route, Iama, unknown) defaults to
     * chief-only — same "core animés branches" boundary as the SOS Staff
     * d'U module's default included-sections seeding.
     */
    private const PUBLIC_BY_DEFAULT_BRANCH_SORT_ORDERS = [10, 20, 30, 40];

    public function __construct(
        private CalendarRepository $calendarRepository,
        private CalendarEventRepository $eventRepository,
        private SectionService $sectionService,
        private CalendarUnitFeedTokenRepository $unitFeedTokenRepository,
        private ?RetroEventLinkLookupInterface $retroEventLinkLookup = null
    ) {
    }

    /**
     * Idempotent: creates a calendar for every active, visible section that
     * doesn't have one yet (called on every relevant page load, same
     * pattern as Core\Badge\BadgeService::ensureDefaults()). Baladins,
     * Louveteaux, Éclaireurs, and Pionniers sections default to public
     * visibility; every other branch (Staff d'U, Route, Iama, unknown)
     * defaults to chief-only.
     */
    public function ensureSectionCalendars(): void
    {
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            if ($this->calendarRepository->findBySectionId($section['id']) !== null) {
                continue;
            }
            $visibility = in_array($section['branch_sort_order'], self::PUBLIC_BY_DEFAULT_BRANCH_SORT_ORDERS, true)
                ? Calendar::VISIBILITY_PUBLIC
                : Calendar::VISIBILITY_CHIEF;
            $this->calendarRepository->createSectionCalendar($section['id'], $visibility);
        }
    }

    /**
     * Idempotent: creates the "Animateurs" default supplementary calendar
     * if missing. Chief-only visibility by default — it is meant for
     * identified animateurs, not anonymous public visitors; an admin can
     * still widen it from the config page like any other calendar.
     */
    public function ensureDefaultCalendar(): void
    {
        if ($this->calendarRepository->findDefaultCalendar() !== null) {
            return;
        }
        $this->calendarRepository->createSupplementaryCalendar(
            self::DEFAULT_CALENDAR_NAME,
            true,
            Calendar::VISIBILITY_CHIEF,
            $this->generateToken()
        );
    }

    /** @return Calendar[] */
    public function getSectionCalendars(): array
    {
        return $this->calendarRepository->findSectionCalendars();
    }

    /** @return Calendar[] */
    public function getSupplementaryCalendars(): array
    {
        return $this->calendarRepository->findSupplementaryCalendars();
    }

    /**
     * Every calendar with a label fit to put in front of a human — the list
     * any other module needs to offer a choice of calendar (ARCHITECTURE.md
     * §7.5).
     *
     * A **section** calendar has no name of its own: `calendar_calendars.
     * name` is null for it and the label belongs to the section, resolved
     * through SectionService. Rendering `calendar.name` directly therefore
     * produced a list of blank options with only "Animateurs" — the one
     * supplementary calendar — readable, which is exactly what a consuming
     * module did before this method existed. Resolving it here rather than
     * in each consumer is what stops the next one making the same mistake.
     *
     * The fallbacks descend rather than give up: the section's name, its
     * Desk code when it has not been named yet, and finally the calendar's
     * own id. A unit that has not finished configuring its sections still
     * gets a list it can tell apart.
     *
     * @return array<int, array{id: int, label: string, is_section: bool}>
     */
    public function listSelectableCalendars(): array
    {
        $sectionsById = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            $sectionsById[(int) $section['id']] = $section;
        }

        $selectable = [];

        foreach ($this->getSectionCalendars() as $calendar) {
            $section = $sectionsById[(int) $calendar->sectionId] ?? null;
            $label = null;

            if ($section !== null) {
                // The section's own name when it has been given one, and
                // its Desk code — always present — when it has not. A unit
                // that has not finished naming its sections still gets a
                // list it can tell apart.
                $label = self::firstNonEmpty([$section['name'], $section['desk_code']]);
            }

            $selectable[] = [
                'id' => $calendar->id,
                'label' => $label ?? ('Section #' . $calendar->sectionId),
                'is_section' => true,
            ];
        }

        foreach ($this->getSupplementaryCalendars() as $calendar) {
            $selectable[] = [
                'id' => $calendar->id,
                'label' => self::firstNonEmpty([$calendar->name]) ?? ('Calendrier #' . $calendar->id),
                'is_section' => false,
            ];
        }

        return $selectable;
    }

    /**
     * Api\CalendarDirectoryInterface implementation — the same list as
     * listSelectableCalendars(), as public DTOs a consuming module may
     * hold without touching this module's internals.
     *
     * @return list<\Modules\Calendar\Api\SelectableCalendar>
     */
    public function selectableCalendars(): array
    {
        return array_map(
            static fn(array $calendar): \Modules\Calendar\Api\SelectableCalendar =>
                new \Modules\Calendar\Api\SelectableCalendar(
                    (int) $calendar['id'],
                    (string) $calendar['label'],
                    (bool) $calendar['is_section']
                ),
            $this->listSelectableCalendars()
        );
    }

    /**
     * The first of $candidates that is a non-blank string, or null.
     *
     * @param array<int, mixed> $candidates
     */
    private static function firstNonEmpty(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    public function findById(int $id): ?Calendar
    {
        return $this->calendarRepository->findById($id);
    }

    public function findByIcsToken(string $token): ?Calendar
    {
        return $this->calendarRepository->findByIcsToken($token);
    }

    /**
     * Calendars a viewer with the given effective role may see on the
     * public page: public calendars always, chief-only calendars for
     * chief+ roles, admin-only calendars for admin+ (chef d'unité) roles.
     * This is a display filter only — it never restricts the ICS feed
     * link, which stays reachable to anyone who has it (see §2 spec).
     *
     * @return Calendar[]
     */
    public function getVisibleCalendars(Role $viewerRole): array
    {
        return array_values(array_filter(
            $this->calendarRepository->findAll(),
            fn(Calendar $c) => $this->isVisibleToRole($c, $viewerRole)
        ));
    }

    public function isVisibleToRole(Calendar $calendar, Role $viewerRole): bool
    {
        return match ($calendar->visibility) {
            Calendar::VISIBILITY_PUBLIC => true,
            Calendar::VISIBILITY_CHIEF => $viewerRole->hasAccess(Role::CHIEF),
            Calendar::VISIBILITY_ADMIN => $viewerRole->hasAccess(Role::ADMIN),
            default => false,
        };
    }

    /**
     * Calendar ids to query for the public page: all calendars visible to
     * the viewer, or — when a specific section is selected — only that
     * section's own calendar (the section picker narrows to one section,
     * it doesn't additionally pull in supplementary calendars).
     *
     * @return int[]
     */
    public function resolveCalendarIdsForPublicPage(?int $selectedSectionId, Role $viewerRole): array
    {
        $visible = $this->getVisibleCalendars($viewerRole);

        if ($selectedSectionId !== null) {
            $visible = array_filter($visible, fn(Calendar $c) => $c->sectionId === $selectedSectionId);
        }

        return array_values(array_map(fn(Calendar $c) => $c->id, $visible));
    }

    /** `HH:MM` from a stored `HH:MM[:SS]`, null when there is none. */
    private static function hourMinute(?string $time): ?string
    {
        return $time === null || $time === '' ? null : substr($time, 0, 5);
    }

    /**
     * Api\CalendarEventLookupInterface implementation — see its docblock.
     */
    public function findEventsInWindow(
        \DateTimeInterface $windowStart,
        \DateTimeInterface $windowEnd,
        ?int $sectionId,
        Role $viewerRole
    ): array {
        $visible = $this->getVisibleCalendars($viewerRole);
        if ($sectionId !== null) {
            $visible = array_filter(
                $visible,
                fn(Calendar $c) => $c->sectionId === null || $c->sectionId === $sectionId
            );
        }
        $calendarIds = array_values(array_map(fn(Calendar $c) => $c->id, $visible));
        if ($calendarIds === []) {
            return [];
        }

        $events = $this->eventRepository->findByCalendarIdsWithEffectiveEndInRange(
            $calendarIds,
            $windowStart->format('Y-m-d'),
            $windowEnd->format('Y-m-d')
        );
        $context = $this->summaryContext();

        return array_map(fn(CalendarEvent $e) => $this->summarize($e, $context), $events);
    }

    /**
     * Api\CalendarEventLookupInterface implementation — see its docblock.
     */
    public function findEventById(int $eventId, Role $viewerRole): ?EventSummary
    {
        $event = $this->eventRepository->findById($eventId);
        if ($event === null) {
            return null;
        }

        $calendar = $this->calendarRepository->findById($event->calendarId);
        if ($calendar === null || !$this->isVisibleToRole($calendar, $viewerRole)) {
            return null;
        }

        return $this->summarize($event, $this->summaryContext());
    }

    /**
     * Api\CalendarEventLookupInterface implementation — see its docblock.
     *
     * Bounded twice: two years ahead at most, and $limit results. A unit
     * publishes a few hundred events a year across all its calendars, so
     * one fetch filtered here stays small — and the folding has to be
     * TextNormalizerService's, which no SQL LIKE reproduces on both engines.
     */
    public function searchUpcomingEvents(string $query, Role $viewerRole, int $limit = 20): array
    {
        $calendarIds = array_values(array_map(fn(Calendar $c) => $c->id, $this->getVisibleCalendars($viewerRole)));
        if ($calendarIds === [] || $limit <= 0) {
            return [];
        }

        $today = new \DateTimeImmutable('today');
        $events = $this->eventRepository->findByCalendarIdsWithEffectiveEndInRange(
            $calendarIds,
            $today->format('Y-m-d'),
            $today->modify('+2 years')->format('Y-m-d')
        );

        $words = array_values(array_filter(
            explode(' ', TextNormalizerService::fold($query)),
            static fn(string $word): bool => $word !== ''
        ));
        $context = $this->summaryContext();

        $found = [];
        foreach ($events as $event) {
            $summary = $this->summarize($event, $context);
            $haystack = TextNormalizerService::fold(
                $summary->title . ' ' . $summary->calendarName . ' ' . ($summary->sectionName ?? '')
            );
            foreach ($words as $word) {
                if (!str_contains($haystack, $word)) {
                    continue 2;
                }
            }
            $found[] = $summary;
            if (count($found) >= $limit) {
                break;
            }
        }

        return $found;
    }

    /**
     * What turning an event into an Api\EventSummary needs, fetched once
     * per call rather than once per event: every calendar's label, and the
     * section (id and name) behind each section calendar.
     *
     * @return array{labels: array<int, string>, sections: array<int, array{id: int, name: string}>}
     */
    private function summaryContext(): array
    {
        $labels = $this->labelsByCalendarId();
        $sections = [];
        foreach ($this->calendarRepository->findAll() as $calendar) {
            if ($calendar->sectionId !== null) {
                $sections[$calendar->id] = [
                    'id' => $calendar->sectionId,
                    'name' => $labels[$calendar->id] ?? 'Section',
                ];
            }
        }

        return ['labels' => $labels, 'sections' => $sections];
    }

    /**
     * @param array{labels: array<int, string>, sections: array<int, array{id: int, name: string}>} $context
     */
    private function summarize(CalendarEvent $event, array $context): EventSummary
    {
        $section = $context['sections'][$event->calendarId] ?? null;
        $location = $event->location !== null && trim($event->location) !== '' ? $event->location : null;

        return new EventSummary(
            id: $event->id,
            title: $event->title,
            calendarName: $context['labels'][$event->calendarId] ?? 'Calendrier',
            startDate: $event->startDate,
            endDate: $event->endDate ?? $event->startDate,
            description: $event->description,
            location: $location,
            sectionId: $section['id'] ?? null,
            sectionName: $section['name'] ?? null,
            startTime: self::hourMinute($event->startTime),
            endTime: $event->startTime === null ? null : self::hourMinute($event->endTime),
            point: $event->point,
            pointIsManual: $event->pointIsManual
        );
    }

    /**
     * Api\CalendarEventLookupInterface implementation — see its docblock.
     *
     * One repository fetch covers every visible section calendar; events
     * are bucketed by calendar afterwards, so a unit with eight sections
     * still costs one query, not eight.
     */
    public function sectionActivityForMonth(int $year, int $month, Role $viewerRole): array
    {
        $this->ensureSectionCalendars();

        $calendarBySectionId = [];
        foreach ($this->getSectionCalendars() as $calendar) {
            if ($calendar->sectionId !== null && $this->isVisibleToRole($calendar, $viewerRole)) {
                $calendarBySectionId[$calendar->sectionId] = $calendar;
            }
        }
        if ($calendarBySectionId === []) {
            return [];
        }

        $colors = $this->colorsByCalendarId();
        $firstOfMonth = DateInput::firstOfMonth($year, $month);
        $monthStart = $firstOfMonth->format('Y-m-d');
        $monthEnd = $firstOfMonth->modify('last day of this month')->format('Y-m-d');

        $calendarIds = array_map(fn(Calendar $c) => $c->id, array_values($calendarBySectionId));
        $titlesByCalendarAndDay = [];
        foreach ($this->getEventsForMonth($calendarIds, $year, $month) as $event) {
            // A multi-day event marks every day it covers, clamped to the
            // month being rendered.
            $start = max($event->startDate, $monthStart);
            $end = min($event->endDate ?? $event->startDate, $monthEnd);
            $cursor = DateInput::requireFromStorage($start, 'calendar_events.start_date');
            $endDate = DateInput::requireFromStorage($end, 'calendar_events.end_date');
            while ($cursor <= $endDate) {
                $titlesByCalendarAndDay[$event->calendarId][$cursor->format('Y-m-d')][] = $event->title;
                $cursor = $cursor->modify('+1 day');
            }
        }

        $activity = [];
        foreach ($calendarBySectionId as $sectionId => $calendar) {
            $activity[$sectionId] = new \Modules\Calendar\Api\SectionMonthActivity(
                sectionId: $sectionId,
                color: $colors[$calendar->id] ?? self::SUPPLEMENTARY_CALENDAR_COLOR,
                eventTitlesByDay: $titlesByCalendarAndDay[$calendar->id] ?? []
            );
        }
        return $activity;
    }

    /**
     * Api\SectionEventLookupInterface implementation — see its docblock.
     * No viewer role: the contract answers a structural question and the
     * consumer owns the authorization.
     */
    public function findSectionEventsInWindow(
        int $sectionId,
        \DateTimeInterface $windowStart,
        \DateTimeInterface $windowEnd
    ): array {
        $calendar = $this->calendarRepository->findBySectionId($sectionId);
        if ($calendar === null) {
            return [];
        }

        $events = $this->eventRepository->findByCalendarIdsWithEffectiveEndInRange(
            [$calendar->id],
            $windowStart->format('Y-m-d'),
            $windowEnd->format('Y-m-d')
        );

        return array_values(array_map(
            fn(CalendarEvent $e) => $this->toSectionEvent($e, $sectionId),
            $events
        ));
    }

    /**
     * Api\SectionEventLookupInterface implementation — see its docblock.
     */
    public function findSectionEvent(int $eventId): ?\Modules\Calendar\Api\SectionEvent
    {
        $event = $this->eventRepository->findById($eventId);
        if ($event === null) {
            return null;
        }

        $calendar = $this->calendarRepository->findById($event->calendarId);
        // A supplementary calendar answers exactly like a missing event:
        // the contract refuses to let a consumer map out which ids exist.
        if ($calendar === null || $calendar->sectionId === null) {
            return null;
        }

        return $this->toSectionEvent($event, $calendar->sectionId);
    }

    /**
     * Api\SectionEventLookupInterface implementation — see its docblock.
     *
     * Two statements whatever the number of ids: the events, then the
     * calendars they sit on. The section calendars are already a bounded
     * set (one per section), so they are read whole rather than filtered
     * by the ids that happened to come back.
     */
    public function findSectionEvents(array $eventIds): array
    {
        $events = $this->eventRepository->findByIds($eventIds);
        if ($events === []) {
            return [];
        }

        $sectionIdByCalendarId = [];
        foreach ($this->getSectionCalendars() as $calendar) {
            if ($calendar->sectionId !== null) {
                $sectionIdByCalendarId[$calendar->id] = $calendar->sectionId;
            }
        }

        $sectionEvents = [];
        foreach ($events as $event) {
            $sectionId = $sectionIdByCalendarId[$event->calendarId] ?? null;
            if ($sectionId !== null) {
                $sectionEvents[$event->id] = $this->toSectionEvent($event, $sectionId);
            }
        }

        return $sectionEvents;
    }

    private function toSectionEvent(CalendarEvent $event, int $sectionId): \Modules\Calendar\Api\SectionEvent
    {
        return new \Modules\Calendar\Api\SectionEvent(
            id: $event->id,
            sectionId: $sectionId,
            title: $event->title,
            startDate: $event->startDate,
            endDate: $event->endDate ?? $event->startDate,
            startTime: $event->startTime,
            endTime: $event->endTime
        );
    }

    /**
     * Api\CalendarDirectoryInterface implementation — see its docblock.
     */
    public function defaultCalendarId(): ?int
    {
        return $this->calendarRepository->findDefaultCalendar()?->id;
    }

    /**
     * @throws CalendarException on invalid name or a name collision
     */
    public function addCalendar(string $name, string $visibility): Calendar
    {
        $name = trim($name);
        if ($name === '') {
            throw new CalendarException('Le nom du calendrier est obligatoire.');
        }
        $this->assertValidVisibility($visibility);

        foreach ($this->calendarRepository->findSupplementaryCalendars() as $existing) {
            if ($existing->name === $name) {
                throw new CalendarException('Un calendrier avec ce nom existe déjà.');
            }
        }

        $id = $this->calendarRepository->createSupplementaryCalendar($name, false, $visibility, $this->generateToken());

        // Same implication as updateVisibility(): a calendar created for
        // the chefs d'unité alone must not be born claiming the animateurs
        // may edit it. The column's DEFAULT is 'chief', so without this the
        // contradictory state would exist from the first INSERT.
        if ($visibility === Calendar::VISIBILITY_ADMIN) {
            $this->calendarRepository->updateEditRoleMin($id, Calendar::EDIT_ROLE_ADMIN);
        }
        $calendar = $this->calendarRepository->findById($id);
        \assert($calendar !== null);
        return $calendar;
    }

    /**
     * Whether « Les chefs d'unité » may be chosen for who sees this calendar.
     * Not for a section calendar (issue #2034): the presence pages and the
     * multi-day reminder answer to the section's staff, not to `visibility`,
     * so its events would still reach them. Calendars set so before keep it
     * until it is changed. Staff d'U is the exception (maintainer's decision
     * on the review of #2034): its staff are the chefs d'unité themselves.
     */
    public function mayBeReservedToTheChefsDUnite(Calendar $calendar): bool
    {
        if ($calendar->sectionId === null) {
            return true;
        }
        $section = $this->sectionService->getSection($calendar->sectionId);

        return $section !== null && $section['desk_code'] === UnitStaffSectionService::DESK_CODE;
    }

    /**
     * @throws CalendarException when the calendar doesn't exist or the
     *                           visibility value is invalid
     */
    public function updateVisibility(int $id, string $visibility): void
    {
        $calendar = $this->calendarRepository->findById($id);
        if ($calendar === null) {
            throw new CalendarException('Calendrier introuvable.');
        }
        $this->assertValidVisibility($visibility);
        if ($visibility === Calendar::VISIBILITY_ADMIN && !$this->mayBeReservedToTheChefsDUnite($calendar)) {
            throw new CalendarException(
                "Un calendrier de section ne peut pas être réservé aux chefs d'unité : les animateurs de la section "
                    . 'voient ses évènements dans les présences. Choisissez « Tous » ou « Les animateurs ».'
            );
        }
        $this->calendarRepository->updateVisibility($id, $visibility);

        // Narrowing WHO SEES implies narrowing WHO WRITES: a calendar only
        // the chefs d'unité can see cannot be left claiming the animateurs
        // may edit it. The implication runs one way only — raising the
        // write requirement never widens the audience — so this is applied
        // here rather than refused. Refusing would make "visible by the
        // chefs d'unité" unreachable in one step from the default, since
        // every calendar starts at edit_role_min 'chief'.
        if ($visibility === Calendar::VISIBILITY_ADMIN && $calendar->editRoleMin !== Calendar::EDIT_ROLE_ADMIN) {
            $this->calendarRepository->updateEditRoleMin($id, Calendar::EDIT_ROLE_ADMIN);
        }
    }

    /**
     * "Who may modify the events", the other half of updateVisibility().
     *
     * @throws CalendarException
     */
    public function updateEditRoleMin(int $id, string $editRoleMin): void
    {
        $calendar = $this->calendarRepository->findById($id);
        if ($calendar === null) {
            throw new CalendarException('Calendrier introuvable.');
        }
        $this->assertValidEditRole($editRoleMin);
        $this->assertEditRoleNotWiderThanVisibility($editRoleMin, $calendar->visibility);
        $this->calendarRepository->updateEditRoleMin($id, $editRoleMin);
    }

    /**
     * Regenerate a supplementary calendar's ICS token, invalidating the
     * previous link immediately (existing subscriptions stop updating).
     * Section calendars have no individual ICS link.
     *
     * @throws CalendarException
     */
    public function regenerateToken(int $id): Calendar
    {
        $calendar = $this->calendarRepository->findById($id);
        if ($calendar === null) {
            throw new CalendarException('Calendrier introuvable.');
        }
        if ($calendar->isSectionCalendar()) {
            throw new CalendarException("Un calendrier de section n'a pas de lien ICS individuel.");
        }
        $this->calendarRepository->updateIcsToken($id, $this->generateToken());
        $updated = $this->calendarRepository->findById($id);
        \assert($updated !== null);
        return $updated;
    }

    /**
     * Delete a supplementary, non-default calendar with no events. Section
     * calendars, the default "Animateurs" calendar, and any calendar that
     * already has events can never be deleted — only deactivated by
     * changing its visibility — mirroring
     * Core\Badge\BadgeService::delete()'s never-silently-lose-data guard.
     *
     * @throws CalendarException
     */
    public function delete(int $id): void
    {
        $calendar = $this->calendarRepository->findById($id);
        if ($calendar === null) {
            throw new CalendarException('Calendrier introuvable.');
        }
        if ($calendar->isSectionCalendar()) {
            throw new CalendarException('Un calendrier de section ne peut pas être supprimé.');
        }
        if ($calendar->isDefault) {
            throw new CalendarException('Le calendrier par défaut ne peut pas être supprimé.');
        }
        if ($this->eventRepository->calendarHasEvents($id)) {
            throw new CalendarException('Ce calendrier contient des évènements — il ne peut pas être supprimé.');
        }
        $this->calendarRepository->delete($id);
    }

    /**
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function getEventsForMonth(array $calendarIds, int $year, int $month): array
    {
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to = date('Y-m-t', (int) strtotime($from));
        return $this->eventRepository->findByCalendarIdsInRange($calendarIds, $from, $to);
    }

    /**
     * Events for the grid date range (the same Monday-on/before-the-1st to
     * Sunday-on/after-the-last-day span Core\View\MonthGrid\MonthGridBuilder
     * computes internally) — a thin fetch helper, kept here since it's the
     * only place that knows the calendar module's date/calendar-id
     * filtering; the grid *layout* itself lives in MonthGridBuilder.
     *
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function getEventsForGrid(int $year, int $month, array $calendarIds): array
    {
        if (count($calendarIds) === 0) {
            return [];
        }

        $firstOfMonth = DateInput::firstOfMonth($year, $month);
        $lastOfMonth = $firstOfMonth->modify('last day of this month');
        $isoWeekdayOfFirst = (int) $firstOfMonth->format('N');
        $gridStart = $firstOfMonth->modify('-' . ($isoWeekdayOfFirst - 1) . ' days');
        $isoWeekdayOfLast = (int) $lastOfMonth->format('N');
        $gridEnd = $lastOfMonth->modify('+' . (7 - $isoWeekdayOfLast) . ' days');

        return $this->eventRepository->findByCalendarIdsInRange(
            $calendarIds,
            $gridStart->format('Y-m-d'),
            $gridEnd->format('Y-m-d')
        );
    }

    /**
     * Map calendar events into the generic
     * Core\View\MonthGrid\GridEvent shape MonthGridBuilder consumes. The
     * data bag mirrors what a page's click-to-{edit,view-details} dialog
     * reads off each bar's dataset (data-id, data-calendar-id,
     * data-calendar-label, ...) — harmless and unused on pages that don't
     * wire up any click behavior.
     *
     * $viewerRole/$viewerEmail/$scoutYearId resolve a linked retro board's
     * link (Api\RetroEventLinkLookupInterface) for that reader — the retro
     * module decides who may see it (issue #833). Left null (the default)
     * on pages with no such reader, which simply omits the retro-* keys.
     *
     * $forEditor adds what only the chiefs' edit modal reads: whether the
     * event has a board at all, and its auto-create flag. Neither is gated
     * by the board's access mode, so a reader page must never ask for them —
     * a parent on « Notre unité » would learn that an animators-only
     * retrospective exists.
     *
     * @param CalendarEvent[] $events
     * @return GridEvent[]
     */
    public function toGridEvents(
        array $events,
        ?Role $viewerRole = null,
        ?string $viewerEmail = null,
        ?int $scoutYearId = null,
        bool $forEditor = false
    ): array
    {
        $colors = $this->colorsByCalendarId();
        $labels = $this->labelsByCalendarId();

        return array_map(function (CalendarEvent $event) use (
            $colors,
            $labels,
            $viewerRole,
            $viewerEmail,
            $scoutYearId,
            $forEditor
        ): GridEvent {
            $calendarLabel = $labels[$event->calendarId] ?? 'Calendrier';

            $tooltip = $event->title;
            if ($event->startTime !== null) {
                $tooltip .= ' — ' . substr($event->startTime, 0, 5);
            }
            if ($event->location !== null) {
                $tooltip .= ' — ' . $event->location;
            }
            $tooltip .= " ({$calendarLabel})";

            $data = [
                'id' => (string) $event->id,
                'calendar-id' => (string) $event->calendarId,
                'calendar-label' => $calendarLabel,
                'title' => $event->title,
                'start-date' => $event->startDate,
                'end-date' => $event->endDate ?? '',
                'start-time' => $event->startTime !== null ? substr($event->startTime, 0, 5) : '',
                'end-time' => $event->endTime !== null ? substr($event->endTime, 0, 5) : '',
                'location' => $event->location ?? '',
                'description' => $event->description ?? '',
            ];
            if ($forEditor) {
                // The edit dialog's map (#1894) reopens on the saved point,
                // and knows whether a human placed it.
                $data['latitude'] = $event->point !== null ? sprintf('%.6F', $event->point->latitude) : '';
                $data['longitude'] = $event->point !== null ? sprintf('%.6F', $event->point->longitude) : '';
                $data['point-manual'] = $event->pointIsManual ? '1' : '0';
            }

            if ($viewerRole !== null && $this->retroEventLinkLookup !== null) {
                if ($forEditor) {
                    $data['auto-create-retro'] = $event->autoCreateRetro ? '1' : '0';
                    $data['has-linked-retro'] = $this->retroEventLinkLookup->hasLinkedBoard($event->id) ? '1' : '0';
                }
                $link = $this->retroEventLinkLookup->findLinkedBoardLink(
                    $event->id,
                    $viewerRole,
                    $viewerEmail,
                    $scoutYearId
                );
                $data['retro-link'] = $link->url ?? '';
                $data['retro-link-title'] = $link->title ?? '';
            }

            return new GridEvent(
                id: (string) $event->id,
                startDate: $event->startDate,
                endDate: $event->endDate,
                label: $event->title,
                color: $colors[$event->calendarId] ?? '#6c757d',
                tooltip: $tooltip,
                data: $data
            );
        }, $events);
    }

    /**
     * @param int[] $calendarIds
     * @return CalendarEvent[]
     */
    public function getUpcomingEvents(array $calendarIds, int $limit = 10): array
    {
        return $this->eventRepository->findUpcoming($calendarIds, (new \DateTimeImmutable())->format('Y-m-d'), $limit);
    }

    /**
     * Every event ever created in a calendar, any date — used to build a
     * full ICS feed (unlike getEventsForMonth()/getUpcomingEvents(), which
     * are for the on-page month grid and "next events" list only).
     *
     * @return CalendarEvent[]
     */
    public function getAllEventsForCalendar(int $calendarId): array
    {
        return $this->eventRepository->findByCalendarId($calendarId);
    }

    /**
     * Idempotent: returns the existing "unité complète" feed token, or
     * creates one on first access.
     */
    public function getOrCreateUnitFeedToken(): string
    {
        $existing = $this->unitFeedTokenRepository->findToken();
        if ($existing !== null) {
            return $existing;
        }
        $token = $this->generateToken();
        $this->unitFeedTokenRepository->setToken($token);
        return $token;
    }

    /**
     * Regenerate the "unité complète" feed token, invalidating the
     * previous link immediately.
     */
    public function regenerateUnitFeedToken(): string
    {
        $token = $this->generateToken();
        $this->unitFeedTokenRepository->setToken($token);
        return $token;
    }

    public function isValidUnitFeedToken(string $token): bool
    {
        return $token !== '' && $this->unitFeedTokenRepository->tokenExists($token);
    }

    public function generateToken(): string
    {
        return CapabilityToken::generate();
    }

    /**
     * Event-bar color for every known calendar: section calendars use
     * SectionService::colorForSection() (branch color, or the dedicated
     * "Staff d'U" color — same helper the admin page, the section pickers,
     * and trombinoscope all use, so a section's color is consistent
     * everywhere it appears); supplementary calendars all use one fixed
     * accent (bordeaux) so they're visually distinguishable from section
     * events at a glance.
     *
     * @return array<int, string> calendarId => hex color
     */
    public function colorsByCalendarId(): array
    {
        $sectionsById = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            $sectionsById[$section['id']] = $section;
        }

        $colors = [];
        foreach ($this->calendarRepository->findAll() as $calendar) {
            $section = $calendar->sectionId !== null ? ($sectionsById[$calendar->sectionId] ?? null) : null;
            $colors[$calendar->id] = $section !== null
                ? SectionService::colorForSection($section)
                : self::SUPPLEMENTARY_CALENDAR_COLOR;
        }
        return $colors;
    }

    /**
     * Display label for every known calendar: a section calendar's label
     * is its section's name (or desk_code if unnamed), a supplementary
     * calendar's label is its own name — the single source of truth for
     * "what do we call this calendar", used by the calendar-picker
     * (Service\CalendarPickerService::buildOptions()) and by
     * toGridEvents() (so a bar's/upcoming-event's own data carries which
     * calendar it belongs to, e.g. for the public page's event list and
     * detail dialog).
     *
     * @return array<int, string> calendarId => label
     */
    public function labelsByCalendarId(): array
    {
        $sectionsById = [];
        foreach ($this->sectionService->getAllWithBranches() as $section) {
            $sectionsById[$section['id']] = $section;
        }

        $labels = [];
        foreach ($this->calendarRepository->findAll() as $calendar) {
            if ($calendar->sectionId !== null) {
                $section = $sectionsById[$calendar->sectionId] ?? null;
                $labels[$calendar->id] = $section !== null ? ($section['name'] ?? $section['desk_code']) : 'Section';
                continue;
            }
            $labels[$calendar->id] = $calendar->name ?? 'Calendrier';
        }
        return $labels;
    }

    /**
     * What the ICS feeds call each calendar in front of its events' titles
     * (#2264): the section's configured name, a supplementary calendar's own.
     *
     * Not labelsByCalendarId(), which reads the sections a page may show: the
     * « Unité complète » feed carries a hidden or inactive section's events
     * too, and they would all be « Section ». A section nobody named is
     * called by its branch — never its Desk code, which means nothing to a
     * family.
     *
     * @return array<int, string> calendarId => label, never empty
     */
    public function feedLabelsByCalendarId(): array
    {
        $calendars = $this->calendarRepository->findAll();
        $sections = $this->sectionsBehind($calendars);

        $labels = [];
        foreach ($calendars as $calendar) {
            $section = $calendar->sectionId !== null ? ($sections[$calendar->sectionId] ?? null) : null;
            $candidates = $calendar->sectionId !== null
                ? [$section['name'] ?? '', $section['branch_name'] ?? '', 'Section']
                : [$calendar->name ?? '', 'Calendrier'];
            foreach ($candidates as $candidate) {
                // One line, one spacing: it goes in the middle of a title.
                $label = trim((string) preg_replace('/\s+/u', ' ', $candidate));
                if ($label !== '') {
                    $labels[$calendar->id] = $label;
                    break;
                }
            }
        }

        ksort($labels);

        return $labels;
    }

    /**
     * The names that are certainly each calendar's own — for recognising one
     * in a title copied from elsewhere (ImportedTitleNormalizer), so no
     * fallback here: a branch may have several sections.
     *
     * @return array<int, list<string>>
     */
    public function ownNamesByCalendarId(): array
    {
        $calendars = $this->calendarRepository->findAll();
        $sections = $this->sectionsBehind($calendars);

        $names = [];
        foreach ($calendars as $calendar) {
            $section = $calendar->sectionId !== null ? ($sections[$calendar->sectionId] ?? null) : null;
            $own = $calendar->sectionId !== null
                ? [$section['name'] ?? '', $section['desk_code'] ?? '']
                : [$calendar->name ?? ''];
            $names[$calendar->id] = array_values(array_filter(
                array_map('trim', $own),
                static fn(string $name): bool => $name !== ''
            ));
        }

        return $names;
    }

    /**
     * @param Calendar[] $calendars
     * @return array<int, array{name: ?string, desk_code: string, branch_name: string}> by section id, hidden
     *         and inactive ones included
     */
    private function sectionsBehind(array $calendars): array
    {
        $ids = array_filter(
            array_map(static fn(Calendar $calendar): ?int => $calendar->sectionId, $calendars),
            static fn(?int $id): bool => $id !== null
        );

        return $this->sectionService->findByIds(array_values($ids));
    }

    private function assertValidVisibility(string $visibility): void
    {
        $valid = [Calendar::VISIBILITY_PUBLIC, Calendar::VISIBILITY_CHIEF, Calendar::VISIBILITY_ADMIN];
        if (!in_array($visibility, $valid, true)) {
            throw new CalendarException('Visibilité invalide.');
        }
    }

    private function assertValidEditRole(string $editRoleMin): void
    {
        if (!in_array($editRoleMin, [Calendar::EDIT_ROLE_CHIEF, Calendar::EDIT_ROLE_ADMIN], true)) {
            throw new CalendarException('Droit de modification invalide.');
        }
    }

    /**
     * A role that cannot SEE a calendar must never be told it may write in
     * it. Checked in the Service, not only in the form, because the pair
     * arrives from a request body and the form is not the boundary
     * (SECURITY.md §3).
     *
     * Only asked on the WRITE side. Lowering edit_role_min to 'chief' on a
     * calendar the animateurs cannot see is a request for something
     * impossible, and the only way to grant it would be to widen the
     * audience — which the caller did not ask for and must not get by
     * surprise. updateVisibility() handles the other direction by
     * implication instead, since narrowing the audience genuinely does
     * narrow the writers.
     *
     * Visibility 'public' and 'chief' constrain nothing here: both are at
     * least as wide as either edit role.
     *
     * @throws CalendarException
     */
    private function assertEditRoleNotWiderThanVisibility(string $editRoleMin, string $visibility): void
    {
        if ($visibility === Calendar::VISIBILITY_ADMIN && $editRoleMin !== Calendar::EDIT_ROLE_ADMIN) {
            throw new CalendarException(
                "Un calendrier visible par les chefs d'unité seulement ne peut pas être modifiable par les animateurs."
            );
        }
    }
}
