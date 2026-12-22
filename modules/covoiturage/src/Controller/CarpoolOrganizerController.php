<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Controller;

use Core\Geo\AddressLocator;
use Core\Geo\AddressLookup;
use Core\Geo\GeoPoint;
use Core\Geo\GeoPointException;
use Core\Geo\PointSubmission;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\SectionService;
use Core\Security\AuthSession;
use Core\View\SearchPickerResult;
use Modules\Covoiturage\Repository\Carpool;
use Modules\Covoiturage\Repository\CarpoolRepository;
use Modules\Covoiturage\Service\AudienceWideningException;
use Modules\Covoiturage\Service\CarpoolBoard;
use Modules\Covoiturage\Service\CarpoolChangedException;
use Modules\Covoiturage\Service\CarpoolException;
use Modules\Covoiturage\Service\CarpoolService;
use Modules\Covoiturage\Service\CarpoolViewer;
use Modules\Covoiturage\Service\CarpoolViewerResolver;
use Modules\Covoiturage\Service\DuplicateCarpoolException;
use Modules\Covoiturage\Service\LocationMismatchException;
use Twig\Environment;

/**
 * « Organiser les covoiturages » in the Espace animateurs (D2): only a
 * chief creates a carpool (D1). The staff view is additive — the same
 * chief offers seats from the members' page like everybody else.
 */
class CarpoolOrganizerController extends AbstractController
{
    private ?CarpoolViewer $viewer = null;
    private string $viewerKey = '';

    public function __construct(
        Environment $twig,
        private CarpoolRepository $carpools,
        private CarpoolService $service,
        private CarpoolBoard $board,
        private SectionService $sections,
        private CarpoolViewerResolver $viewers,
        // Null when « Retrouver le point depuis l'adresse » is switched off:
        // the form then never asks, and the route answers « not found ».
        private ?AddressLocator $locator = null
    ) {
        parent::__construct($twig);
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return $this->render('@covoiturage/organize/list.html.twig', [
            'carpools' => $this->board->organizerList($this->viewer()),
            'delete_refused' => CarpoolService::DELETE_REFUSED,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        return $this->renderForm(null, [], []);
    }

    /**
     * @param array<string, string> $params
     */
    public function store(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/covoiturage/organiser/nouveau')) !== null) {
            return $guard;
        }

        try {
            $id = $this->service->create($request->getBodyAll(), $this->viewer());
        } catch (CarpoolException | GeoPointException $e) {
            return $this->renderForm(null, $request->getBodyAll(), [$e->getMessage()], $e);
        }

        FlashMessage::set('success', 'Covoiturage créé : les familles peuvent y proposer leurs places.');

        return $this->redirect('/covoiturage/' . $id);
    }

    /**
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        $carpool = $this->consultableCarpool((int) ($params['id'] ?? 0));
        if ($carpool === null) {
            return $this->notFound();
        }
        if (!$this->viewer()->mayOrganize($carpool)) {
            return $this->forbidden(
                'Ce covoiturage concerne une autre section : vous ne pouvez pas le modifier.',
                $request
            );
        }

        return $this->renderForm($carpool, [], []);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $carpool = $this->consultableCarpool((int) ($params['id'] ?? 0));
        if ($carpool === null) {
            return $this->notFound();
        }
        if (($guard = $this->guardCsrf($request, '/covoiturage/organiser/' . $carpool->id . '/modifier')) !== null) {
            return $guard;
        }

        if (!$this->viewer()->mayOrganize($carpool)) {
            // Refused before the form is drawn again: a refused update must
            // not hand back the carpool's own values to someone who may
            // not change it.
            return $this->forbidden(
                'Ce covoiturage concerne une autre section : vous ne pouvez pas le modifier.',
                $request
            );
        }

        // A request that says nothing of what it was opened on is refused like
        // an overtaken one: dropping the field must not skip the comparison.
        $input = $request->getBodyAll() + ['version' => ''];

        try {
            $this->service->update($carpool, $input, $this->viewer());
        } catch (CarpoolChangedException $e) {
            // Drawn on what the carpool holds now, never on what was typed
            // over the earlier one: sending that again would erase the change.
            $current = $this->consultableCarpool($carpool->id);

            if ($current === null) {
                return $this->notFound();
            }
            // The other save may have taken this organiser's section off it.
            if (!$this->viewer()->mayOrganize($current)) {
                return $this->forbidden(
                    'Ce covoiturage concerne une autre section : vous ne pouvez pas le modifier.',
                    $request
                );
            }

            return $this->renderForm($current, [], [$e->getMessage()]);
        } catch (CarpoolException | GeoPointException $e) {
            return $this->renderForm($carpool, $request->getBodyAll(), [$e->getMessage()], $e);
        }

        FlashMessage::set('success', 'Covoiturage modifié.');

        return $this->redirect('/covoiturage/' . $carpool->id);
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $carpool = $this->consultableCarpool((int) ($params['id'] ?? 0));
        if ($carpool === null) {
            return $this->notFound();
        }
        if (($guard = $this->guardCsrf($request, '/covoiturage/organiser')) !== null) {
            return $guard;
        }

        try {
            $this->service->delete($carpool, $this->viewer());
        } catch (CarpoolException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirect('/covoiturage/organiser');
        }

        FlashMessage::set('success', 'Covoiturage supprimé.');

        return $this->redirect('/covoiturage/organiser');
    }

    /**
     * GET /covoiturage/organiser/evenements?q= — the event picker's search
     * (partials/search_picker.html.twig).
     *
     * @param array<string, string> $params
     */
    public function searchEvents(Request $request, array $params): Response
    {
        return $this->json(SearchPickerResult::payload(
            $this->service->searchEvents((string) $request->getQuery('q', ''), $this->viewer())
        ));
    }

    /**
     * GET /covoiturage/organiser/lieux?ids=1,2 — the places the chosen
     * events announce, so the form can fill the address and warn when they
     * disagree.
     *
     * @param array<string, string> $params
     */
    public function eventLocations(Request $request, array $params): Response
    {
        $ids = array_values(array_filter(
            array_map('intval', explode(',', (string) $request->getQuery('ids', ''))),
            static fn(int $id): bool => $id > 0
        ));

        $viewer = $this->viewer();
        $state = $this->service->locationState(
            $ids,
            (string) $request->getQuery('address', ''),
            self::pointOrNull(
                (string) $request->getQuery('latitude', ''),
                (string) $request->getQuery('longitude', '')
            ),
            $viewer
        );

        return $this->json([
            'success' => true,
            'locations' => $state['locations'],
            // #1894: the events whose place is not the carpool's as the form
            // holds it now, which of them this organiser may not edit (and
            // the sentence that says so), and the points the events give.
            'diverging' => $state['diverging'],
            'blocked' => $state['blocked'],
            'blocked_message' => $state['blocked'] !== [] ? CarpoolService::syncRefusal($state['blocked']) : '',
            'points' => $state['points'],
            'has_point' => $state['has_point'],
            // The earliest start and the latest end, which the form puts
            // into dates still empty — never over one typed by hand (#692).
            'dates' => $this->service->eventDates($ids, $viewer),
        ]);
    }

    /**
     * GET /covoiturage/organiser/adresse?q= — the point of the address being
     * typed, so the form's map can centre on it before anything is saved
     * (issue #642). Asked once when the address field is left, never per
     * keystroke. When nothing is found the answer says why (issue #692),
     * so the form can say it under the field: `reason` is `not_found`
     * (Nominatim does not know it), `unavailable` (the lookup could not run
     * in time) or `superseded` (this person already asked for another
     * address, which is the one that answers).
     *
     * @param array<string, string> $params
     */
    public function locateAddress(Request $request, array $params): Response
    {
        $viewer = $this->viewer();
        if ($this->locator === null || !$viewer->mayCreate()) {
            return $this->json(['success' => true, 'found' => false, 'reason' => AddressLookup::UNAVAILABLE]);
        }

        $lookup = $this->locator->locate((string) $request->getQuery('q', ''), $viewer->accountId);
        if ($lookup->point === null) {
            return $this->json(['success' => true, 'found' => false, 'reason' => $lookup->status]);
        }

        return $this->json([
            'success' => true,
            'found' => true,
            'latitude' => $lookup->point->latitude,
            'longitude' => $lookup->point->longitude,
        ]);
    }

    /**
     * @param array<string, mixed> $submitted
     * @param list<string> $errors
     */
    private function renderForm(?Carpool $carpool, array $submitted, array $errors, ?\Throwable $error = null): Response
    {
        $values = $submitted !== [] ? $submitted : $this->valuesOf($carpool);
        $selectedEvents = [];
        if ($carpool !== null && $submitted === []) {
            foreach ($carpool->events as $event) {
                $selectedEvents[] = ['id' => $event->eventId, 'label' => $event->title, 'badge' => $event->sectionName];
            }
        } else {
            // A refused form posts ids only; their titles are read again
            // (issue #692), so a chip never falls back to a bare number
            // unless the event has since become invisible or gone.
            $ids = array_values(array_filter(
                array_map('intval', (array) ($submitted['event_ids'] ?? [])),
                static fn(int $id): bool => $id > 0
            ));
            $known = $this->service->chosenEvents($ids, $this->viewer());
            foreach ($ids as $id) {
                $selectedEvents[] = isset($known[$id])
                    ? ['id' => $id, 'label' => $known[$id]->title, 'badge' => $known[$id]->sectionName]
                    : ['id' => $id, 'label' => 'Évènement n° ' . $id];
            }
        }

        $duplicateOf = $error instanceof DuplicateCarpoolException ? $error->existingCarpoolId : null;

        return $this->render('@covoiturage/organize/form.html.twig', [
            'carpool' => $carpool,
            'values' => $values,
            'errors' => $errors,
            'selected_events' => $selectedEvents,
            'has_calendar' => $this->service->hasCalendar(),
            // The list the picker falls back on without JavaScript: the
            // soonest events, which is usually where the answer is.
            'event_options' => array_map(
                static fn(SearchPickerResult $row): array => ['value' => $row->id, 'label' => $row->label],
                $this->service->searchEvents('', $this->viewer())
            ),
            // Read-only, and named rather than chosen (issue #650): the
            // section comes from the creator, and on an existing carpool it
            // is the one frozen at ITS creation — which is why this asks the
            // carpool first and the viewer only for a new one.
            'managing_section' => $this->managingSectionName($carpool),
            // The way to the carpool that already exists — only for a reader
            // it would open for (#1893): to anyone else the link would lead
            // to « introuvable », so the form says why there is none.
            'duplicate_of' => $duplicateOf !== null && $this->consultableCarpool($duplicateOf) !== null
                ? $duplicateOf : null,
            'duplicate_closed' => $duplicateOf !== null && $this->consultableCarpool($duplicateOf) === null,
            'location_mismatch' => $error instanceof LocationMismatchException ? $error->locations : [],
            // #1894: the events whose place differs from the carpool's, for
            // the address and point the form shows — the save's own rule.
            'location_state' => $this->locationStateOf($values, array_column($selectedEvents, 'id')),
            // #1893: why the families no longer see it, for whoever can fix
            // it — this form is only ever drawn for someone who may.
            'audience_problem' => $carpool !== null ? $this->board->audienceProblem($carpool) : null,
            'free_trip_confirm' => $error instanceof AudienceWideningException,
            'point' => $carpool?->point,
            // Placed by a human — or given back to the address with
            // « Réinitialiser » (Core\Geo\PointSubmission, #1678).
            'point_is_manual' => PointSubmission::showsManual(
                $submitted,
                $carpool?->point,
                $carpool->pointIsManual ?? false
            ),
            'point_reset' => PointSubmission::showsReset(
                $submitted,
                $carpool?->point,
                $carpool->pointIsManual ?? false
            ) ? '1' : '0',
            'address_lookup' => $this->locator !== null,
            'breadcrumb_current' => $carpool !== null ? 'Modifier le covoiturage' : null,
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<int> $eventIds
     * @return array{diverging: list<array{id: int, title: string, location: string}>, blocked: list<string>,
     *     blocked_message: string, has_point: bool}
     */
    private function locationStateOf(array $values, array $eventIds): array
    {
        if ($eventIds === []) {
            return ['diverging' => [], 'blocked' => [], 'blocked_message' => '', 'has_point' => false];
        }
        $state = $this->service->locationState(
            array_map('intval', $eventIds),
            (string) ($values['address'] ?? ''),
            self::pointOrNull((string) ($values['latitude'] ?? ''), (string) ($values['longitude'] ?? '')),
            $this->viewer()
        );

        return [
            'diverging' => $state['diverging'],
            'blocked' => $state['blocked'],
            'blocked_message' => $state['blocked'] !== [] ? CarpoolService::syncRefusal($state['blocked']) : '',
            'has_point' => $state['has_point'],
        ];
    }

    /** What the form holds as a point — none when it is not one yet. */
    private static function pointOrNull(string $latitude, string $longitude): ?GeoPoint
    {
        try {
            return GeoPoint::fromInput($latitude, $longitude);
        } catch (GeoPointException) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function valuesOf(?Carpool $carpool): array
    {
        if ($carpool === null) {
            return ['address' => '', 'outbound_date' => '', 'return_date' => ''];
        }

        return [
            'address' => $carpool->address,
            'outbound_date' => $carpool->outboundDate,
            'return_date' => $carpool->returnDate ?? '',
            'latitude' => $carpool->point !== null ? number_format($carpool->point->latitude, 6, '.', '') : '',
            'longitude' => $carpool->point !== null ? number_format($carpool->point->longitude, 6, '.', '') : '',
        ];
    }

    /**
     * The name of the section that manages this carpool besides its events' —
     * the carpool's own for an existing one, the viewer's for a new one, and
     * null when there is none to name.
     *
     * Both branches read the SAME source as the saving does
     * (CarpoolService::creatorSectionId() and Carpool::sectionId), so the
     * sentence the form shows cannot promise a section the save would not
     * store.
     *
     * The lookup does not filter on active/visible: a frozen section may
     * since have been deactivated, and saying which one is the whole point.
     */
    private function managingSectionName(?Carpool $carpool): ?string
    {
        $sectionId = $carpool !== null
            ? $carpool->sectionId
            : $this->service->creatorSectionId($this->viewer());
        if ($sectionId === null) {
            return null;
        }

        $section = $this->sections->findByIds([$sectionId])[$sectionId] ?? null;

        return $section !== null ? ($section['name'] ?? $section['desk_code']) : null;
    }

    /**
     * The carpool behind an id, or null when it does not exist OR the
     * reader may not open it (#1893): an organiser route answers « introuvable »
     * for a carpool its reader cannot see, as the members' routes do.
     */
    private function consultableCarpool(int $id): ?Carpool
    {
        $carpool = $this->carpools->findById($id);
        if ($carpool === null || !$this->board->mayConsult($carpool, $this->viewer())) {
            return null;
        }

        return $carpool;
    }

    /**
     * Resolved once per session identity: the staffed sections cost a
     * query, and a page asks several times.
     */
    private function viewer(): CarpoolViewer
    {
        $accountId = (int) AuthSession::getUserAccountId();
        $email = (string) AuthSession::getEmail();
        $role = AuthSession::getRole();
        $key = $accountId . "\0" . $email . "\0" . $role;
        if ($this->viewer === null || $this->viewerKey !== $key) {
            $this->viewer = $this->viewers->resolve($accountId, $email, $role);
            $this->viewerKey = $key;
        }

        return $this->viewer;
    }
}
