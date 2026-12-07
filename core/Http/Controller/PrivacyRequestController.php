<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\AppClock;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestChange;
use Core\Privacy\Request\PrivacyRequestDeadline;
use Core\Privacy\Request\PrivacyRequestInputException;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Privacy\Request\PrivacyRequestStaleException;
use Core\Privacy\Request\PrivacyRequestStatus;
use Core\Privacy\Request\PrivacyRequestSubjectKind;
use Core\Privacy\Request\PrivacyRequestSubjects;
use Core\Privacy\Request\PrivacyRequestType;
use Core\Security\AuthSession;
use Core\Service\IntegerInput;
use Core\View\SearchPickerResult;
use Twig\Environment;

/**
 * Configuration › RGPD › Demandes (chantier RGPD #1672, IT-10): the
 * requests a person made by another channel to exercise a right, filed and
 * followed here. Every route is `superadmin`, like the rest of
 * Configuration › RGPD: a request names a person.
 *
 * A request is tracked here; its copy of the data and its erasure have
 * their own pages (IT-11: PrivacyRequestCopyController,
 * PrivacyRequestErasureController), and a rectification is made in the
 * existing screens and in Desk. The journal
 * names the request, its type and its status — never the person, the
 * requester, the content or a note (roadmap IT-10, « Journal »).
 *
 * A request filed by mistake may be deleted while it is « Reçue » and has
 * no note (IT-12); past that it is closed, never deleted.
 *
 * A save the service refuses re-renders the page with status 422 on what
 * was typed — never a redirect carrying the texts in the session. A
 * follow-up from a page shown before another change is refused too, and
 * then shows the request as it now stands, with what was typed beside it
 * to be copied.
 */
class PrivacyRequestController extends AbstractController
{
    public const PATH = '/config/rgpd/demandes';

    /** The create form's fields, as the page posts them. */
    private const CREATE_FIELDS = [
        'type', 'subject_kind', 'subject_member_id', 'subject_email', 'requester', 'details', 'received_on',
        'extension_notified_on',
    ];

    /** The follow-up form's fields. */
    private const FOLLOW_UP_FIELDS = ['type', 'status', 'received_on', 'extension_notified_on', 'requester', 'details'];

    public function __construct(
        protected Environment $twig,
        private readonly PrivacyRequestService $requests,
        private readonly JournalService $journal
    ) {
    }

    /**
     * GET /config/rgpd/demandes — the requests, the open ones first by
     * deadline, and the form to file one.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return $this->renderIndex(null);
    }

    /**
     * GET /config/rgpd/demandes/membres?q= — the member picker of the form.
     *
     * @param array<string, string> $params
     */
    public function searchMembers(Request $request, array $params): Response
    {
        $query = $request->getQuery('q', '');

        return $this->json(SearchPickerResult::payload(
            $this->requests->searchMembers(is_string($query) ? $query : '')
        ));
    }

    /**
     * GET /config/rgpd/demandes/{id} — one request, its follow-up and its notes.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $id = IntegerInput::id($params['id'] ?? '');
        $privacyRequest = $id === null ? null : $this->requests->request($id);
        if ($privacyRequest === null) {
            return $this->notFound();
        }

        return $this->renderShow($privacyRequest, null);
    }

    /**
     * POST /config/rgpd/demandes/nouvelle — files a request.
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $values = $this->fields($request, self::CREATE_FIELDS);

        try {
            $change = $this->requests->create($values, AppClock::now());
        } catch (PrivacyRequestInputException $e) {
            return $this->renderIndex(['values' => $values, 'error' => $e->getMessage()])->setStatusCode(422);
        }

        $this->journal->log(
            'core',
            'privacy_request_created',
            'info',
            'Demande RGPD enregistrée',
            $change->journalContext(),
            AuthSession::getUserAccountId()
        );
        FlashMessage::set(
            'success',
            'Demande enregistrée. Son échéance est calculée à partir de la date de réception.'
        );

        return $this->redirect(self::PATH . '/' . $change->requestId);
    }

    /**
     * POST /config/rgpd/demandes/suivi — the follow-up of one request:
     * status, extension, type, reception date, requester, content. Carries
     * the revision its page showed.
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $id = IntegerInput::id($request->getBody('id', ''));
        $revision = IntegerInput::id($request->getBody('revision', ''));
        if ($id === null || $revision === null) {
            FlashMessage::set('warning', 'Cette demande n\'existe plus : rien n\'a été enregistré.');

            return $this->redirect(self::PATH);
        }
        $values = $this->fields($request, self::FOLLOW_UP_FIELDS);

        try {
            $change = $this->requests->update($id, $revision, $values, AppClock::now());
        } catch (PrivacyRequestInputException $e) {
            $current = $this->requests->request($id);
            if ($current === null) {
                FlashMessage::set('warning', 'Cette demande n\'existe plus : rien n\'a été enregistré.');

                return $this->redirect(self::PATH);
            }

            return $this->renderShow($current, [
                'form' => 'follow_up',
                'stale' => $e instanceof PrivacyRequestStaleException,
                'values' => $values,
                'revision' => $revision,
                'error' => $e->getMessage(),
            ])->setStatusCode(422);
        }

        if ($change->isEmpty()) {
            FlashMessage::set('warning', 'Rien n\'a changé.');

            return $this->redirect(self::PATH . '/' . $id);
        }
        $this->journalFollowUp($change);
        FlashMessage::set('success', $change->statusChanged
            ? 'Demande enregistrée : ' . mb_strtolower((string) $change->status?->label()) . '.'
            : 'Demande enregistrée.');

        return $this->redirect(self::PATH . '/' . $id);
    }

    /**
     * POST /config/rgpd/demandes/note — adds a follow-up note.
     *
     * @param array<string, string> $params
     */
    public function addNote(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $id = IntegerInput::id($request->getBody('id', ''));
        $note = $request->getBody('note', '');
        if ($id === null) {
            FlashMessage::set('warning', 'Cette demande n\'existe plus : la note n\'a pas été ajoutée.');

            return $this->redirect(self::PATH);
        }

        try {
            $change = $this->requests->addNote($id, $note, AppClock::now());
        } catch (PrivacyRequestInputException $e) {
            $current = $this->requests->request($id);
            if ($current === null) {
                FlashMessage::set('warning', 'Cette demande n\'existe plus : la note n\'a pas été ajoutée.');

                return $this->redirect(self::PATH);
            }

            return $this->renderShow($current, [
                'form' => 'note',
                'stale' => false,
                'values' => ['note' => is_string($note) ? $note : ''],
                'revision' => $current->revision,
                'error' => $e->getMessage(),
            ])->setStatusCode(422);
        }

        $this->journal->log(
            'core',
            'privacy_request_note_added',
            'info',
            'Note de suivi ajoutée à une demande RGPD',
            $change->journalContext(),
            AuthSession::getUserAccountId()
        );
        FlashMessage::set('success', 'Note ajoutée.');

        return $this->redirect(self::PATH . '/' . $id);
    }

    /**
     * POST /config/rgpd/demandes/supprimer — deletes a request filed by
     * mistake: only while it is « Reçue » and has no note (IT-12,
     * PrivacyRequestService::delete()). Carries the revision its page
     * showed. Journaled with the request's id and the account, nothing
     * else: what was deleted named a person.
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, self::PATH)) !== null) {
            return $guard;
        }
        $id = IntegerInput::id($request->getBody('id', ''));
        $revision = IntegerInput::id($request->getBody('revision', ''));
        if ($id === null || $revision === null) {
            FlashMessage::set('warning', 'Cette demande n\'existe plus : rien n\'a été supprimé.');

            return $this->redirect(self::PATH);
        }

        try {
            $change = $this->requests->delete($id, $revision);
        } catch (PrivacyRequestInputException $e) {
            $current = $this->requests->request($id);
            if ($current === null) {
                FlashMessage::set('warning', 'Cette demande n\'existe plus : rien n\'a été supprimé.');

                return $this->redirect(self::PATH);
            }

            return $this->renderShow($current, [
                'form' => 'delete',
                'stale' => false,
                'values' => [],
                'revision' => $current->revision,
                'error' => $e->getMessage(),
            ])->setStatusCode(422);
        }

        $this->journal->log(
            'core',
            'privacy_request_deleted',
            'security',
            'Demande RGPD supprimée',
            ['request_id' => $change->requestId],
            AuthSession::getUserAccountId()
        );
        FlashMessage::set('success', 'Demande supprimée.');

        return $this->redirect(self::PATH);
    }

    /**
     * @param array{values: array<string, string>, error: string}|null $refused
     */
    private function renderIndex(?array $refused): Response
    {
        $today = AppClock::now();

        return $this->render('config/rgpd/requests.html.twig', [
            'requests' => $this->requests->requests(),
            'today' => $today,
            'refused' => $refused,
            'chosen_member' => $refused !== null && ($refused['values']['subject_member_id'] ?? '') !== ''
                ? $this->requests->memberChoice($refused['values']['subject_member_id'])
                : null,
            'types' => PrivacyRequestType::cases(),
            'subject_kinds' => PrivacyRequestSubjectKind::cases(),
            'text_fields' => PrivacyRequest::TEXT_FIELDS,
            'requester_max_length' => PrivacyRequestService::REQUESTER_MAX_LENGTH,
            'text_max_length' => PrivacyRequestService::TEXT_MAX_LENGTH,
            'approaching_days' => PrivacyRequestDeadline::APPROACHING_DAYS,
        ]);
    }

    /**
     * @param array{
     *     form: string, stale: bool, values: array<string, string>, revision: int, error: string
     * }|null $refused
     */
    private function renderShow(PrivacyRequest $privacyRequest, ?array $refused): Response
    {
        $notes = $this->requests->notes($privacyRequest->id);

        return $this->render('config/rgpd/request.html.twig', [
            'privacy_request' => $privacyRequest,
            'notes' => $notes,
            'deletable' => PrivacyRequestService::isDeletable($privacyRequest, count($notes)),
            'member_page' => $this->requests->memberPage($privacyRequest),
            'today' => AppClock::now(),
            'refused' => $refused,
            // A stale page shows the request as it now stands, with its
            // own revision; any other refusal keeps the revision posted,
            // so that a change made meanwhile is still caught.
            'revision' => $refused !== null && !$refused['stale'] ? $refused['revision'] : $privacyRequest->revision,
            'types' => PrivacyRequestType::cases(),
            'statuses' => PrivacyRequestStatus::cases(),
            'text_fields' => PrivacyRequest::TEXT_FIELDS,
            'requester_max_length' => PrivacyRequestService::REQUESTER_MAX_LENGTH,
            'text_max_length' => PrivacyRequestService::TEXT_MAX_LENGTH,
            'extension_months' => PrivacyRequestDeadline::EXTENSION_MONTHS,
            'allows_copy' => PrivacyRequestSubjects::allowsCopy($privacyRequest),
            'allows_erasure' => PrivacyRequestSubjects::allowsErasure($privacyRequest),
        ]);
    }

    private function journalFollowUp(PrivacyRequestChange $change): void
    {
        if ($change->statusChanged) {
            $this->journal->log(
                'core',
                'privacy_request_status_changed',
                'info',
                'Statut d\'une demande RGPD modifié',
                $change->journalContext(),
                AuthSession::getUserAccountId()
            );
        }
        if ($change->fields !== []) {
            $this->journal->log(
                'core',
                'privacy_request_updated',
                'info',
                'Demande RGPD modifiée',
                $change->journalContext(true),
                AuthSession::getUserAccountId()
            );
        }
    }

    /**
     * The submitted value of each field, as text: anything else (an array
     * smuggled in a field name) reads as empty.
     *
     * @param list<string> $fields
     * @return array<string, string>
     */
    private function fields(Request $request, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $request->getBody($field, '');
            $values[$field] = is_string($value) ? $value : '';
        }

        return $values;
    }
}
