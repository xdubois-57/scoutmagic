<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Controller;

use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\RecentAuthentication;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Service\RegistrationException;
use Modules\Registration\Service\RequestStatusService;
use Modules\Registration\Service\SecondaryEmailService;
use Modules\Registration\Service\TrackingService;
use Twig\Environment;

/**
 * Two distinct display modes for the same underlying request, matching the
 * module spec's "vue minimale par token" vs "vue complète si identifié et
 * rattaché": showByToken() never reveals more than status + child first
 * name + received date, showLinked() adds contact fields, siblings, and
 * secondary-email management (Service\SecondaryEmailService) — data the
 * token alone was never meant to expose.
 *
 * BOTH modes show Service\RequestStatusService::visibleStatus(), never the
 * raw `status` column: the module spec's own rule is that a parent must not
 * discover an acceptance or a refusal before the corresponding email has
 * actually gone out (a chief deciding on Friday and sending on Monday). The
 * two templates used to render `registration_request.status` directly,
 * which bypassed that rule entirely — the staff fiche was the only surface
 * calling visibleStatus() at all.
 */
class TrackingController extends AbstractController
{
    /**
     * Why the full view is refused, said to the parent who is signed
     * in but under another address than the one the request was
     * filed with — which is the ordinary way to land here, and a
     * thing they can act on. It names no request and nobody, so it
     * reads the same whether or not the id exists.
     */
    private const NOT_LINKED_MESSAGE = "Cette demande d'inscription n'est associée à aucune "
        . "des adresses e-mail de votre compte.";

    public function __construct(
        protected Environment $twig,
        private TrackingService $trackingService,
        private SecondaryEmailService $secondaryEmailService,
        private RegistrationRequestRepository $requestRepository,
        private RequestStatusService $statusService
    ) {
    }

    /**
     * GET /inscriptions/suivi/{id}/{token} — public, minimal view.
     *
     * @param array<string, string> $params
     */
    public function showByToken(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $token = (string) ($params['token'] ?? '');
        $registrationRequest = $id > 0 && $token !== '' ? $this->trackingService->findByToken($id, $token) : null;

        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }

        return $this->render('@registration/tracking_minimal.html.twig', [
            'registration_request' => $registrationRequest,
            'visible_status' => $this->statusService->visibleStatus($registrationRequest),
        ]);
    }

    /**
     * GET /inscriptions/suivi/demande/{id} — identified session, full view,
     * only when the session's own email is linked (Service\TrackingService::
     * isLinkedByEmail — primary or a confirmed secondary address).
     *
     * @param array<string, string> $params
     */
    public function showLinked(Request $request, array $params): Response
    {
        $registrationRequest = $this->requireLinkedRequest($params);
        if ($registrationRequest === null) {
            return $this->forbidden(self::NOT_LINKED_MESSAGE, $request);
        }

        return $this->render('@registration/tracking_full.html.twig', [
            'registration_request' => $registrationRequest,
            'visible_status' => $this->statusService->visibleStatus($registrationRequest),
            'sibling_member_ids' => $this->requestRepository->findSiblingMemberIds($registrationRequest->id),
            'secondary_emails' => $this->secondaryEmailService->listForRequest($registrationRequest->id),
            'csrf_token' => CsrfGuard::generateToken(),
        ]);
    }

    /**
     * POST /inscriptions/suivi/demande/{id}/emails
     *
     * @param array<string, string> $params
     */
    public function addEmail(Request $request, array $params): Response
    {
        $registrationRequest = $this->requireLinkedRequest($params);
        if ($registrationRequest === null) {
            return $this->forbidden(self::NOT_LINKED_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/inscriptions/suivi/demande/' . $registrationRequest->id)) !== null) {
            return $guard;
        }

        // Issue #1915, the rule of the member page (#1531): a new address
        // signs in as the child once the request is encoded, so a session
        // older than a few minutes confirms who it is first.
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(
                '/inscriptions/suivi/demande/' . $registrationRequest->id
            ));
        }

        try {
            $added = $this->secondaryEmailService->addEmailReporting(
                $registrationRequest->id,
                (string) $request->getBody('email', ''),
                $registrationRequest->childFirstName,
                AuthSession::getUserAccountId()
            );
            // The address is added either way; what the family is told about
            // the e-mail is what happened to it (#1236).
            $message = $added->confirmationSent === false
                ? 'Adresse ajoutée, mais l\'email de confirmation n\'a pas pu partir — réessayez plus tard.'
                : 'Adresse ajoutée — un email de confirmation vient d\'être envoyé.';
            FlashMessage::set('success', $message);
        } catch (RegistrationException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/inscriptions/suivi/demande/' . $registrationRequest->id);
    }

    /**
     * POST /inscriptions/suivi/demande/{id}/emails/{email_id}/remove
     *
     * @param array<string, string> $params
     */
    public function removeEmail(Request $request, array $params): Response
    {
        $registrationRequest = $this->requireLinkedRequest($params);
        if ($registrationRequest === null) {
            return $this->forbidden(self::NOT_LINKED_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/inscriptions/suivi/demande/' . $registrationRequest->id)) !== null) {
            return $guard;
        }

        try {
            $this->secondaryEmailService->removeEmail($registrationRequest->id, (int) ($params['email_id'] ?? 0));
            FlashMessage::set('success', 'Adresse supprimée.');
        } catch (RegistrationException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/inscriptions/suivi/demande/' . $registrationRequest->id);
    }

    /**
     * GET /inscriptions/suivi/emails/confirm/{id}?token=... — same
     * fail-quietly contract as Core\Http\Controller\
     * MemberEmailAddressController::confirm(): never a stack trace or an
     * account-enumeration hint. Read-only by design (mail scanners
     * prefetch every GET in an email) — shows a confirm button whose
     * POST, confirmEmailPost(), is what acts; the bearer token is the
     * authentication, re-verified there.
     *
     * @param array<string, string> $params
     */
    public function confirmEmail(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $token = (string) $request->getQuery('token', '');

        $valid = $id > 0 && $token !== '' && $this->secondaryEmailService->canConfirmEmail($id, $token);

        return $this->render('@registration/email_confirmed.html.twig', [
            'state' => $valid ? 'confirm' : 'invalid',
            'email_id' => $id,
            'token' => $token,
        ]);
    }

    /**
     * POST /inscriptions/suivi/emails/confirm/{id} — the confirm page's
     * submit, the only action that mutates (token in a hidden field).
     *
     * @param array<string, string> $params
     */
    public function confirmEmailPost(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $token = (string) $request->getBody('token', '');

        $confirmed = $id > 0 && $token !== '' && $this->secondaryEmailService->confirmEmail($id, $token);

        return $this->render('@registration/email_confirmed.html.twig', [
            'state' => $confirmed ? 'done' : 'invalid',
        ]);
    }

    /**
     * Re-derives the link from the identified session's own email on every
     * call (never a persisted session-to-request link, per the module
     * spec's own "rattachement... par l'email" rule and TrackingService's
     * docblock) and returns the request only when it's genuinely linked.
     *
     * @param array<string, string> $params
     */
    private function requireLinkedRequest(array $params): ?RegistrationRequest
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        $email = AuthSession::getEmail();
        if ($email === null || !$this->trackingService->isLinkedByEmail($id, $email)) {
            return null;
        }

        return $this->requestRepository->findById($id);
    }
}
