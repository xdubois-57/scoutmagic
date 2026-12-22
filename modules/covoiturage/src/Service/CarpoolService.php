<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

use Core\Geo\GeoPoint;
use Core\Geo\PointSubmission;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Service\DateInput;
use Core\Service\TextNormalizerService;
use Core\View\SearchPickerResult;
use Core\View\SectionPickerHelper;
use Modules\Calendar\Api\CalendarEventLookupInterface;
use Modules\Calendar\Api\EventLocationWriterInterface;
use Modules\Calendar\Api\EventSummary;
use Modules\Covoiturage\Repository\Carpool;
use Modules\Covoiturage\Repository\CarpoolEvent;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Repository\Offer;
use Modules\Covoiturage\Repository\OfferRepository;

/**
 * Organising a carpool — the staff half of the module (D1: only a chief
 * creates one).
 *
 * The calendar is an OPTIONAL dependency (ARCHITECTURE.md §7.5): without
 * it there is no event to link, and a carpool is simply managed by its
 * creator's own section — which is what {@see creatorSectionId()} answers,
 * and why no screen has to ask.
 */
class CarpoolService
{
    /** Said beside the delete button, and by the refusal, in the same words. */
    public const DELETE_REFUSED = 'Suppression impossible : des familles se sont déjà organisées. '
        . 'Modifiez le covoiturage, ou prévenez-les.';

    public const RETURN_REMOVAL_REFUSED = 'Des voitures sont déjà proposées pour le retour : il ne peut plus '
        . 'être retiré. Leurs conducteurs doivent d\'abord les annuler.';

    /** How many suggestions the event search returns. */
    private const SEARCH_LIMIT = 15;

    public function __construct(
        private CarpoolRepository $carpools,
        private OfferRepository $offers,
        private SectionService $sections,
        private MemberService $members,
        private ?CalendarEventLookupInterface $calendar = null,
        /**
         * Who each carpool is for (#1893). Left out, no event can be
         * checked for its level, and a carpool linked to events is refused:
         * the safe reading.
         */
        ?CarpoolAudience $audience = null,
        /**
         * The calendar's write contract for an event's place (#1894): null
         * with the module off, and then no event is ever updated.
         */
        private ?EventLocationWriterInterface $eventPlaceWriter = null
    ) {
        $this->audience = $audience ?? new CarpoolAudience();
    }

    private CarpoolAudience $audience;

    public const MIXED_LEVELS_REFUSED = 'Ces évènements sont sur des calendriers de visibilités différentes '
        . '(public, animateurs, Staff d\'U) : un covoiturage commun montrerait aux uns l\'activité réservée aux '
        . 'autres. Organisez un covoiturage par niveau de visibilité.';

    public const UNRESOLVED_EVENT_REFUSED = 'Le calendrier ne peut plus dire à qui s\'adresse un de ces évènements '
        . '(sa section a été masquée ou désactivée) : le covoiturage ne serait visible d\'aucune famille. Retirez-le '
        . 'ou choisissez un évènement d\'une section active.';

    public const WIDENING_TO_FREE_TRIP = 'Sans évènement lié, ce covoiturage devient un trajet libre : tous les '
        . 'membres identifiés le verront, et plus seulement les familles des évènements. Cochez la confirmation '
        . 'pour l\'enregistrer ainsi, ou liez-lui à nouveau un évènement.';

    /**
     * The section a carpool created by this viewer is managed by, beside the
     * sections of its events — the answer that replaced the « Section
     * concernée » field of the organiser form (issue #650).
     *
     * It is the viewer's OWN section: among the members linked to their
     * address, the highest-role one, then that member's main function's
     * section — the same reading every other screen of the site starts from
     * (Core\View\SectionPickerHelper).
     *
     * **Resolved by Desk code, deliberately, and not against the list a
     * picker would offer** (raised in review of #650). That list comes from
     * `getAllWithBranches()`, which drops inactive AND hidden sections,
     * while `SectionStaffAuthorizationService::getStaffedSections()` keeps
     * them — so a chief staffs a hidden section the list never mentions.
     * Resolving against it would store no section for that chief's
     * carpools, and their section's staff would lose the passengers this
     * change exists to show them. `findByDeskCode()` filters on neither
     * flag.
     *
     * **And the answer is then kept only if the creator actually STAFFS
     * that section** (raised in review too, and it is the same lesson from
     * the other side). The main-function rule is blind to role:
     * `MemberProfile::getMainFunction()` returns whichever function Desk
     * flagged « Fonction principale », or simply the first one, with no
     * regard for `functionRole`. The access check this section feeds,
     * `CarpoolViewer::isStaffOf()`, reads `staffedSectionIds`, which
     * `StaffedSectionRepository` builds WITH a role filter — « without the
     * role filter, every animé would come back as an animateur of their own
     * section », says its own comment.
     *
     * Left unchecked, the two disagree: a chief of section B whose
     * main-flagged function sits in section A would freeze the carpool onto
     * A, handing A's staff the passengers of children they do not follow
     * while B's staff — and the creator's own colleagues — see nothing.
     * Intersecting with `$viewer->staffedSectionIds` closes it with the
     * SAME array `isStaffOf()` will consult, so the grant and its check
     * cannot come from different readings. The main-function rule stays
     * what it was: the selector among the sections a creator staffs.
     *
     * **Null is a real answer and is stored as such.** An account linked to
     * no member, or to one with no main function, creates a carpool with no
     * section: it is managed by its creator, by the Staff d'U, and by the
     * sections of its events. No section is chosen in its place — the
     * variant used here refuses the « first available section » fallback for
     * exactly that reason, because a section picked at random would be
     * handed the passengers of children it does not follow.
     *
     * Read at creation ONLY, never on update: see validate(). A chief who
     * changes section next year leaves the carpool where it was, and a
     * carpool edited by somebody else keeps its creator's section.
     */
    public function creatorSectionId(CarpoolViewer $viewer): ?int
    {
        $code = SectionPickerHelper::resolveMainSectionCode(
            $this->members->getLinkedMembers($viewer->email, $viewer->scoutYearId)
        );
        if ($code === null) {
            return null;
        }

        $section = $this->sections->findByDeskCode($code);
        if ($section === null) {
            return null;
        }

        return in_array($section['id'], $viewer->staffedSectionIds, true) ? $section['id'] : null;
    }

    public function hasCalendar(): bool
    {
        return $this->calendar !== null;
    }

    /**
     * The event picker's answer: upcoming events the chief may see,
     * warning on those that already have a carpool.
     *
     * @return list<SearchPickerResult>
     */
    public function searchEvents(string $query, CarpoolViewer $viewer): array
    {
        if ($this->calendar === null) {
            return [];
        }
        $events = $this->calendar->searchUpcomingEvents($query, $viewer->role, self::SEARCH_LIMIT);
        $taken = $this->carpools->carpoolIdsByEvent(array_map(static fn(EventSummary $e): int => $e->id, $events));

        return array_map(static function (EventSummary $event) use ($taken): SearchPickerResult {
            $subtitle = 'calendrier ' . $event->calendarName;
            if ($event->location !== null) {
                $subtitle .= ' · ' . $event->location;
            }

            return new SearchPickerResult(
                $event->id,
                $event->title . ' · ' . CarpoolFormat::day($event->startDate),
                $subtitle,
                $event->sectionName ?? $event->calendarName,
                isset($taken[$event->id])
                    ? 'Un covoiturage existe déjà pour cet évènement — mieux vaut le rejoindre.'
                    : null
            );
        }, $events);
    }

    /**
     * The places the given events announce, distinct, in their order — so
     * the form can take the first as the address and warn when there are
     * several.
     *
     * @param list<int> $eventIds
     * @return list<string>
     */
    public function eventLocations(array $eventIds, CarpoolViewer $viewer): array
    {
        $locations = [];
        foreach ($this->resolveEvents($eventIds, $viewer) as $event) {
            if ($event->location !== null) {
                $locations[TextNormalizerService::placeKey($event->location)] ??= $event->location;
            }
        }

        return array_values($locations);
    }

    /**
     * The events a refused form had chosen, re-read so its chips show their
     * titles again (issue #692) — keyed by id; an id the viewer may no
     * longer see is simply absent.
     *
     * @param list<int> $eventIds
     * @return array<int, EventSummary>
     */
    public function chosenEvents(array $eventIds, CarpoolViewer $viewer): array
    {
        $events = [];
        foreach ($this->resolveEvents($eventIds, $viewer) as $event) {
            $events[$event->id] = $event;
        }

        return $events;
    }

    /**
     * The outing's dates the chosen events suggest (issue #692): the
     * earliest start for the way there, the latest end for the way back —
     * as `Y-m-d`, what the form's date fields hold. Null when no event is
     * visible.
     *
     * An outing that starts and ends the same day suggests no return: the
     * calendar gives a one-day event its start as its end, and filling the
     * return with it would quietly turn a one-way outing into a round trip,
     * where the form says « Laissez le retour vide pour une sortie d'un seul
     * trajet ».
     *
     * @param list<int> $eventIds
     * @return array{outbound: string, return: string|null}|null
     */
    public function eventDates(array $eventIds, CarpoolViewer $viewer): ?array
    {
        $starts = [];
        $ends = [];
        foreach ($this->resolveEvents($eventIds, $viewer) as $event) {
            $starts[] = substr($event->startDate, 0, 10);
            $ends[] = substr($event->endDate !== '' ? $event->endDate : $event->startDate, 0, 10);
        }
        if ($starts === []) {
            return null;
        }

        $outbound = min($starts);
        $return = max($ends);

        return ['outbound' => $outbound, 'return' => $return > $outbound ? $return : null];
    }

    /**
     * @param array<string, mixed> $input the organiser form
     * @throws CarpoolException
     */
    public function create(array $input, CarpoolViewer $viewer): int
    {
        if (!$viewer->mayCreate()) {
            throw new CarpoolException('Seul un animateur peut organiser un covoiturage.');
        }
        $data = $this->validate($input, $viewer, null);

        // One transaction (#1893): never a carpool without the events that
        // decide who sees it.
        return $this->carpools->transactionally(function () use ($data, $viewer): int {
            $id = $this->carpools->create(
                $data['address'],
                $data['outbound'],
                $data['return'],
                // Taken HERE and nowhere else: the one write of this column
                // (issue #650), which is what « figée à la création » means.
                $this->creatorSectionId($viewer),
                $viewer->accountId
            );
            $this->carpools->replaceEvents($id, $data['events']);
            // A point placed before saving is a human's point — unless the
            // form says it came from the address and nobody touched it
            // (#642). None at all leaves the address to the geocoding task:
            // a new carpool has no lock for « Réinitialiser » to lift (#1678).
            $point = $data['point'];
            if ($point->point !== null) {
                $point->writeTo($this->carpools->points(), $id, new \DateTimeImmutable());
            }
            $this->settleEventPlaces($id, $data, $viewer);

            return $id;
        });
    }

    /**
     * @param array<string, mixed> $input
     * @throws CarpoolException
     */
    public function update(Carpool $carpool, array $input, CarpoolViewer $viewer): void
    {
        if (!$viewer->mayOrganize($carpool)) {
            throw new CarpoolException('Ce covoiturage concerne une autre section : vous ne pouvez pas le modifier.');
        }
        // What the form was opened on (#1905). Asked before the rest, so that
        // a form overtaken by another save is told that, and nothing else.
        // Required: an input that says nothing of it is refused, never
        // compared with the carpool it is about to overwrite.
        $opened = (string) ($input['version'] ?? '');
        $this->assertUnchanged($carpool->id, $opened);
        $data = $this->validate($input, $viewer, $carpool);
        if ($data['return'] === null && $carpool->hasReturn() && $this->hasReturnOffers($carpool)) {
            // Without a return date the return tab disappears, and with it
            // every car proposed for it and every seat already granted.
            throw new CarpoolException(self::RETURN_REMOVAL_REFUSED);
        }

        // One transaction (#1893): a save that fails halfway keeps the
        // events it had — and so the audience they give it.
        $this->carpools->transactionally(function () use ($carpool, $data, $viewer, $opened): void {
            // Asked again under the lock: two saves arriving together.
            $this->carpools->lockCarpool($carpool->id);
            $this->assertUnchanged($carpool->id, $opened);
            $this->carpools->update(
                $carpool->id,
                $data['address'],
                $data['outbound'],
                $data['return']
            );
            $this->carpools->replaceEvents($carpool->id, $data['events']);
            $this->savePointOf($carpool, $data);
            $this->settleEventPlaces($carpool->id, $data, $viewer);
        });
    }

    /**
     * @throws CarpoolChangedException
     */
    private function assertUnchanged(int $carpoolId, string $opened): void
    {
        if ($this->carpools->findById($carpoolId)?->formVersion() !== $opened) {
            throw new CarpoolChangedException(
                'Ce covoiturage a été modifié pendant que vous le complétiez. Rien n\'a été enregistré : '
                . 'voici sa version actuelle, refaites vos changements.'
            );
        }
    }

    /**
     * The carpool's place and its events' after a save (#1894), inside the
     * save's transaction:
     *
     * 1. **An event's point is taken rather than looked up again**: the
     *    carpool still has none of its own, and an event of the same text
     *    has one — a human's stays a human's (GeoPointStore::copy()), one
     *    the calendar found is recorded as found, so the task does not ask
     *    Nominatim for it a second time.
     * 2. **The events are updated only when the organiser asked**
     *    (`sync_event_locations`), and only those whose place differs —
     *    re-read here, on the values just saved. The organiser's OWN
     *    calendar rights decide, checked again by the calendar: one event
     *    they may not edit refuses the whole save, carpool included, rather
     *    than updating half of them. The point goes with the text, or is
     *    removed when the carpool has none (the maintainer's decision).
     *
     * @param array{
     *     address: string,
     *     point: PointSubmission,
     *     summaries: list<EventSummary>,
     *     sync: bool,
     *     sync_ids: list<int>
     * } $data
     * @throws CarpoolException
     */
    private function settleEventPlaces(int $carpoolId, array $data, CarpoolViewer $viewer): void
    {
        $saved = $this->carpools->findById($carpoolId);
        if ($saved === null) {
            return;
        }
        $taken = CarpoolLocationCheck::eventPointFor($saved->address, $data['summaries']);
        if ($saved->point === null && !$saved->pointIsManual && $taken !== null) {
            $points = $this->carpools->points();
            // « Réinitialiser » gives the point back to the address: the
            // event's point for that address is taken, but never its lock.
            if ($taken['manual'] && !$data['point']->reset) {
                $points->copy($carpoolId, $taken['point'], true, new \DateTimeImmutable());
            } else {
                $points->recordGeocoding($carpoolId, $taken['point'], new \DateTimeImmutable());
            }
            $saved = $this->carpools->findById($carpoolId) ?? $saved;
        }
        if (!$data['sync']) {
            return;
        }

        // Read again inside the transaction: an event changed since the form
        // was validated is judged on what it holds now.
        $fresh = $this->resolveEvents(
            array_map(static fn(EventSummary $e): int => $e->id, $data['summaries']),
            $viewer
        );
        $diverging = CarpoolLocationCheck::diverging($saved->address, $saved->point, $fresh);
        if ($diverging === []) {
            return;
        }
        $blocked = $this->blockedTitles($diverging, $viewer);
        if ($blocked !== []) {
            throw new CarpoolException(self::syncRefusal($blocked));
        }
        $ids = array_map(static fn(EventSummary $e): int => $e->id, $diverging);
        $confirmed = $data['sync_ids'];
        sort($ids);
        sort($confirmed);
        // The organiser ticked the box for the events they were shown, and
        // for nothing else: a list that moved since is theirs to check again.
        if ($ids !== $confirmed) {
            throw new CarpoolException(
                'La localisation des évènements a changé depuis l\'affichage du formulaire : vérifiez la liste '
                . 'et cochez de nouveau la mise à jour des évènements. Rien n\'a été enregistré.'
            );
        }
        \assert($this->eventPlaceWriter !== null);
        foreach ($diverging as $event) {
            try {
                $this->eventPlaceWriter->relocate(
                    $viewer->accountId,
                    $event->id,
                    $saved->address,
                    $saved->point,
                    $saved->pointIsManual
                );
            } catch (\RuntimeException $e) {
                // A fixed sentence: the calendar's message may be a
                // technical one (AGENTS.md, exception messages); $e keeps it.
                throw new CarpoolException(
                    'La localisation de « ' . $event->title . ' » n\'a pas pu être mise à jour dans le '
                    . 'calendrier. Rien n\'a été enregistré : réessayez, ou décochez la mise à jour des évènements.',
                    0,
                    $e
                );
            }
        }
    }

    /**
     * The titles of the events among these that this organiser may not edit
     * in the calendar — all of them when the calendar cannot be written to.
     *
     * @param list<EventSummary> $events
     * @return list<string>
     */
    private function blockedTitles(array $events, CarpoolViewer $viewer): array
    {
        $editable = $this->eventPlaceWriter?->editableEventIds(
            $viewer->accountId,
            array_map(static fn(EventSummary $e): int => $e->id, $events)
        ) ?? [];

        return array_values(array_map(
            static fn(EventSummary $e): string => $e->title,
            array_filter($events, static fn(EventSummary $e): bool => !in_array($e->id, $editable, true))
        ));
    }

    /**
     * @param list<string> $titles
     */
    public static function syncRefusal(array $titles): string
    {
        return 'Vous ne pouvez pas modifier ' . (count($titles) > 1 ? 'ces évènements' : 'cet évènement')
            . ' dans le calendrier : « ' . implode(' », « ', $titles) . ' » (seuls les animateurs de sa section '
            . 'le peuvent). Décochez la mise à jour des évènements pour enregistrer le covoiturage seul.';
    }

    /**
     * What the form says about the place (#1894), for the address and point
     * it holds right now, saved or not: the events' distinct texts (the
     * « même destination » check), the events whose place differs from the
     * carpool's, which of those this organiser may not edit, and the
     * points the events already give — the same rules as the save.
     *
     * @param list<int> $eventIds
     * @return array{
     *     locations: list<string>,
     *     diverging: list<array{id: int, title: string, location: string}>,
     *     blocked: list<string>,
     *     points: list<array{location: string, latitude: float, longitude: float, manual: bool}>,
     *     has_point: bool
     * }
     */
    public function locationState(array $eventIds, string $address, ?GeoPoint $point, CarpoolViewer $viewer): array
    {
        $events = $this->resolveEvents($eventIds, $viewer);
        $locations = [];
        $points = [];
        foreach ($events as $event) {
            if ($event->location === null) {
                continue;
            }
            $locations[TextNormalizerService::placeKey($event->location)] ??= $event->location;
            if ($event->point !== null) {
                $points[] = [
                    'location' => $event->location,
                    'latitude' => $event->point->latitude,
                    'longitude' => $event->point->longitude,
                    'manual' => $event->pointIsManual,
                ];
            }
        }
        // An empty address takes the first event's place at the save.
        $address = trim($address) !== '' ? $address : (string) (array_values($locations)[0] ?? '');
        // The save adopts an event's point when the carpool has none
        // (settleEventPlaces()): the warning compares with that same point,
        // or it would hide an event the save then rewrites.
        $point ??= CarpoolLocationCheck::eventPointFor($address, $events)['point'] ?? null;
        $diverging = CarpoolLocationCheck::diverging($address, $point, $events);

        return [
            'locations' => array_values($locations),
            'diverging' => array_map(
                static fn(EventSummary $e): array => [
                    'id' => $e->id,
                    'title' => $e->title,
                    'location' => $e->location ?? '',
                ],
                $diverging
            ),
            'blocked' => $diverging === [] ? [] : $this->blockedTitles($diverging, $viewer),
            'points' => $points,
            // Whether the save will hold a point — the form's, or the one it
            // adopts from an event — which is what the box's sentence about
            // removing the events' point depends on.
            'has_point' => $point !== null,
        ];
    }

    /**
     * The point after an edit: the address's rules, then the form's.
     *
     * @param array{address: string, point: PointSubmission} $data
     */
    private function savePointOf(Carpool $carpool, array $data): void
    {
        $points = $this->carpools->points();
        $addressChanged = TextNormalizerService::placeKey($carpool->address)
            !== TextNormalizerService::placeKey($data['address']);
        if ($addressChanged) {
            // A different address is a different place on the map; a point
            // a chief placed by hand stays where it is (the core's lock).
            $points->forgetGeocoding($carpool->id);
        }
        // Moved or typed by hand: locked until « Réinitialiser ». Found from
        // the address and left alone: automatic, like the task's. Reset: the
        // lock lifted, the point the address's (#1678). The rules of what
        // the form meant are the core's (Core\Geo\PointSubmission).
        $point = $data['point'];
        if ($point->changes($carpool->point, $carpool->pointIsManual, $addressChanged)) {
            $point->writeTo($points, $carpool->id, new \DateTimeImmutable());
        }
    }

    /**
     * Deleting is refused as soon as a car exists: families have organised
     * themselves around it.
     *
     * @throws CarpoolException
     */
    public function delete(Carpool $carpool, CarpoolViewer $viewer): void
    {
        if (!$viewer->mayOrganize($carpool)) {
            throw new CarpoolException('Ce covoiturage concerne une autre section : vous ne pouvez pas le supprimer.');
        }
        if ($this->hasOffers($carpool)) {
            throw new CarpoolException(self::DELETE_REFUSED);
        }
        $this->carpools->delete($carpool->id);
    }

    public function hasOffers(Carpool $carpool): bool
    {
        return ($this->offers->findByCarpools([$carpool->id])[$carpool->id] ?? []) !== [];
    }

    private function hasReturnOffers(Carpool $carpool): bool
    {
        foreach ($this->offers->findByCarpools([$carpool->id])[$carpool->id] ?? [] as $offer) {
            if ($offer->direction === Offer::RETURN) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $input
     * The section is deliberately absent: it is never read from the form
     * (issue #650 removed the field, and honouring a hand-built
     * `section_id` would let the sender choose who sees the passengers),
     * and it is never written by an edit. create() takes it from the
     * creator instead.
     *
     * @return array{address: string, outbound: string, return: ?string,
     *               events: list<CarpoolEvent>, point: PointSubmission,
     *               summaries: list<EventSummary>, sync: bool, sync_ids: list<int>}
     * @throws CarpoolException
     */
    private function validate(array $input, CarpoolViewer $viewer, ?Carpool $existing): array
    {
        $eventIds = $this->intList($input['event_ids'] ?? []);
        $events = $this->resolveEvents($eventIds, $viewer);
        if (count($events) !== count($eventIds)) {
            throw new CarpoolException('Un des évènements choisis n\'existe plus ou ne vous est pas visible.');
        }
        // The audience is the events' (#1893): never one built from levels
        // that would show an animateurs' activity to the families.
        $problem = $this->audience->selectionProblem($eventIds);
        if ($problem !== null) {
            throw new CarpoolException(
                $problem === CarpoolAudience::MIXED ? self::MIXED_LEVELS_REFUSED : self::UNRESOLVED_EVENT_REFUSED
            );
        }
        // Dropping every event opens the carpool to the whole unit: said,
        // and confirmed, never done in passing.
        if (
            $existing !== null
            && $existing->events !== []
            && $eventIds === []
            && ($input['confirm_free_trip'] ?? '') !== '1'
        ) {
            throw new AudienceWideningException(self::WIDENING_TO_FREE_TRIP);
        }

        // One event, one carpool: offer to join the one that exists.
        $taken = $this->carpools->carpoolIdsByEvent($eventIds);
        foreach ($events as $event) {
            $owner = $taken[$event->id] ?? null;
            if ($owner !== null && $owner !== $existing?->id) {
                throw new DuplicateCarpoolException(
                    'Un covoiturage existe déjà pour « ' . $event->title . ' ». Rejoignez-le plutôt que d\'en '
                    . 'créer un second : les familles se répartiraient sur deux listes.',
                    $owner
                );
            }
        }

        $locations = $this->eventLocations($eventIds, $viewer);
        if (count($locations) > 1 && ($input['confirm_locations'] ?? '') !== '1') {
            throw new LocationMismatchException(
                'Les évènements retenus n\'indiquent pas tous le même lieu. Un covoiturage n\'a qu\'une '
                . 'destination : vérifiez l\'adresse, puis confirmez.',
                $locations
            );
        }

        $address = trim((string) ($input['address'] ?? ''));
        if ($address === '' && $locations !== []) {
            $address = $locations[0];
        }
        if ($address === '') {
            throw new CarpoolException('Indiquez l\'adresse de la sortie : c\'est la destination de tous les allers.');
        }
        if (mb_strlen($address) > 255) {
            throw new CarpoolException('L\'adresse est trop longue (255 caractères au plus).');
        }

        $outbound = DateInput::isoStringOrNull(trim((string) ($input['outbound_date'] ?? '')));
        if ($outbound === null) {
            throw new CarpoolException('Indiquez la date de l\'aller.');
        }
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        if ($outbound < $today && ($existing === null || $existing->outboundDate !== $outbound)) {
            throw new CarpoolException(
                'La date de l\'aller est déjà passée : un covoiturage prépare une sortie à venir.'
            );
        }
        $returnRaw = trim((string) ($input['return_date'] ?? ''));
        $return = $returnRaw === '' ? null : DateInput::isoStringOrNull($returnRaw);
        if ($returnRaw !== '' && $return === null) {
            throw new CarpoolException('La date du retour n\'est pas une date valide.');
        }
        if ($return !== null && $return < $outbound) {
            throw new CarpoolException('Le retour ne peut pas précéder l\'aller.');
        }

        return [
            'address' => $address,
            'outbound' => $outbound,
            'return' => $return,
            'events' => array_map(
                static fn(EventSummary $e): CarpoolEvent
                    => new CarpoolEvent($e->id, $e->title, $e->sectionId, $e->sectionName),
                $events
            ),
            // An untouched pin found for another address is dropped there,
            // and the geocoding task finds this address's point.
            'point' => PointSubmission::fromInput($input, $address),
            // Read again at the save, for the event points (#1894).
            'summaries' => $events,
            'sync' => ($input['sync_event_locations'] ?? '') === '1',
            // The events the form listed when the box was ticked.
            'sync_ids' => $this->intList($input['sync_event_ids'] ?? ''),
        ];
    }

    /**
     * The events behind $eventIds, re-read server-side and filtered by what
     * the viewer may see — a posted id is never trusted for its title or
     * its section.
     *
     * @param list<int> $eventIds
     * @return list<EventSummary>
     */
    private function resolveEvents(array $eventIds, CarpoolViewer $viewer): array
    {
        if ($this->calendar === null) {
            return [];
        }
        $events = [];
        foreach ($eventIds as $eventId) {
            $event = $this->calendar->findEventById($eventId, $viewer->role);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @return list<int>
     */
    private function intList(mixed $values): array
    {
        if (!is_array($values)) {
            $values = $values === null || $values === '' ? [] : explode(',', (string) $values);
        }
        $ids = [];
        foreach ($values as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
