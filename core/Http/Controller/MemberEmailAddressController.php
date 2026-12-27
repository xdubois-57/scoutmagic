<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Mail\MailException;
use Core\Member\MemberEmailAdditionOutcome;
use Core\Member\MemberEmailException;
use Core\Member\MemberEmailService;
use Core\Member\MemberNotFoundException;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\RecentAuthentication;
use Twig\Environment;

/**
 * Member page "Adresses email" management — add/delete/resend/reactivate,
 * plus the public confirmation-link target. Deliberately self-only, no
 * chief/admin bypass (module addendum: "a member manages ONLY their own
 * secondary emails") — every mutating action re-verifies that the requesting
 * account is one of the member's CURRENT addresses (the Desk address of the
 * member's latest record, or a confirmed secondary address — never the
 * address printed on the record id in the URL, issue #1101), through the
 * same canAccess(..., 'identified') idiom Core\Http\Controller\
 * MemberController uses for its own $isSelf, never the route's role_min
 * alone.
 */
class MemberEmailAddressController extends AbstractController
{
    /**
     * The self-only rule above, said to whoever ran into it. Every
     * one of these four writes is posted from a member's own page, so
     * the ordinary way to land here is a page left open while the
     * session changed hands — a reader who needs the reason rather
     * than the bare word "Forbidden" the site used to answer.
     */
    private const SELF_ONLY_MESSAGE = 'Vous ne pouvez gérer que vos propres adresses e-mail.';

    public function __construct(
        protected Environment $twig,
        private MemberEmailService $memberEmailService,
        private MemberService $memberService
    ) {
    }

    /**
     * POST /members/{id}/emails — add a secondary address.
     *
     * Needs a recent login (issue #1531, SECURITY.md §2), like a passkey:
     * once confirmed, the address is a login identity of its own with the
     * member's role, on an account « Déconnecter partout » and a password
     * reset of this one do not touch. A thirty-day-old session — possibly
     * a copied cookie — is sent to confirm who it is first.
     *
     * @param array<string, string> $params
     */
    public function add(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $memberId = $this->requireOwnMemberId($request, $memberYearId);
        if ($memberId === null) {
            return $this->forbidden(self::SELF_ONLY_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/members/' . $memberYearId)) !== null) {
            return $guard;
        }

        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl('/members/' . $memberYearId));
        }

        try {
            $addition = $this->memberEmailService->addEmail(
                $memberId,
                (string) $request->getBody('email', ''),
                AuthSession::getUserAccountId()
            );
            $this->flashAddition($addition->outcome);
        } catch (MemberEmailException $e) {
            FlashMessage::set('error', $e->getMessage());
        } catch (MailException) {
            FlashMessage::set(
                'error',
                "L'adresse a été enregistrée, mais l'email de confirmation n'a pas pu être "
                    . "envoyé. Réessayez avec « Renvoyer »."
            );
        }

        return $this->redirect('/members/' . $memberYearId);
    }

    /** One sentence per outcome, announcing an e-mail only when one left (issue #2143). */
    private function flashAddition(MemberEmailAdditionOutcome $outcome): void
    {
        [$type, $message] = match ($outcome) {
            MemberEmailAdditionOutcome::Added => [
                'success', 'Adresse ajoutée — un email de confirmation vient de vous être envoyé.',
            ],
            MemberEmailAdditionOutcome::ConfirmationResent => [
                'success', 'Un nouvel email de confirmation vient de vous être envoyé.',
            ],
            MemberEmailAdditionOutcome::AwaitingConfirmation => [
                'warning', 'Cette adresse attend déjà sa confirmation. Vérifiez votre boîte de réception.',
            ],
            MemberEmailAdditionOutcome::AlreadyConfirmed => ['warning', 'Cette adresse est déjà confirmée.'],
            MemberEmailAdditionOutcome::Deactivated => [
                'warning', 'Cette adresse est désactivée. Réactivez-la dans la liste.',
            ],
        };
        FlashMessage::set($type, $message);
    }

    /**
     * POST /members/{id}/emails/{email_id}/resend
     *
     * @param array<string, string> $params
     */
    public function resend(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $memberId = $this->requireOwnMemberId($request, $memberYearId);
        if ($memberId === null) {
            return $this->forbidden(self::SELF_ONLY_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/members/' . $memberYearId)) !== null) {
            return $guard;
        }

        try {
            $this->memberEmailService->resendConfirmation(
                $memberId,
                (int) $params['email_id'],
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Email de confirmation renvoyé.');
        } catch (MemberEmailException $e) {
            FlashMessage::set('error', $e->getMessage());
        } catch (MailException) {
            FlashMessage::set('error', "L'email de confirmation n'a pas pu être envoyé. Réessayez plus tard.");
        }

        return $this->redirect('/members/' . $memberYearId);
    }

    /**
     * POST /members/{id}/emails/{email_id}/delete
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $memberId = $this->requireOwnMemberId($request, $memberYearId);
        if ($memberId === null) {
            return $this->forbidden(self::SELF_ONLY_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/members/' . $memberYearId)) !== null) {
            return $guard;
        }

        try {
            $this->memberEmailService->deleteEmail(
                $memberId,
                (int) $params['email_id'],
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Adresse supprimée.');
        } catch (MemberEmailException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/members/' . $memberYearId);
    }

    /**
     * POST /members/{id}/emails/{email_id}/reactivate
     *
     * Gated like add() (issue #1531): reactivating gives an inactive
     * address its login back.
     *
     * @param array<string, string> $params
     */
    public function reactivate(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $memberId = $this->requireOwnMemberId($request, $memberYearId);
        if ($memberId === null) {
            return $this->forbidden(self::SELF_ONLY_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/members/' . $memberYearId)) !== null) {
            return $guard;
        }

        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl('/members/' . $memberYearId));
        }

        try {
            $this->memberEmailService->reactivateEmail(
                $memberId,
                (int) $params['email_id'],
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Adresse réactivée.');
        } catch (MemberEmailException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/members/' . $memberYearId);
    }

    /**
     * POST /members/{id}/emails/{email_id}/restore-group-mail
     *
     * @param array<string, string> $params
     */
    public function restoreGroupMail(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $memberId = $this->requireOwnMemberId($request, $memberYearId);
        if ($memberId === null) {
            return $this->forbidden(self::SELF_ONLY_MESSAGE, $request);
        }
        if (($guard = $this->guardCsrf($request, '/members/' . $memberYearId)) !== null) {
            return $guard;
        }

        try {
            $emailId = (int) $params['email_id'];
            $restored = $this->memberEmailService->restoreGroupMail(
                $memberId,
                $emailId,
                $emailId === 0 ? $this->deskEmailFor($memberYearId, $memberId) : null,
                AuthSession::getUserAccountId()
            );
            FlashMessage::set(
                $restored ? 'success' : 'info',
                $restored
                    ? 'Les e-mails groupés sont rétablis pour cette adresse.'
                    : 'Cette adresse n’était plus désinscrite des e-mails groupés.'
            );
        } catch (MemberEmailException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/members/' . $memberYearId);
    }

    /**
     * POST .../emails/{email_id}/bounce-unblock — the member lifts a
     * block the SITE placed (roadmap IT-05, D19).
     *
     * **Deliberately separate from restoring group-mail consent**. These are two
     * different decisions by two different deciders, and one button doing
     * both would let a parent silently undo their own unsubscribe while
     * meaning to empty their mailbox.
     *
     * The self-access check is the same one every other action here runs,
     * unchanged: a block belongs to a mailbox rather than to a person,
     * but reaching it still goes through an address the member owns.
     *
     * @param array<string, string> $params
     */
    public function unblockBounce(Request $request, array $params): Response
    {
        $memberYearId = (int) $params['id'];
        $memberId = $this->requireOwnMemberId($request, $memberYearId);
        if ($memberId === null) {
            return $this->forbidden(self::SELF_ONLY_MESSAGE, $request);
        }

        if (($guard = $this->guardCsrf($request, '/members/' . $memberYearId)) !== null) {
            return $guard;
        }

        try {
            // The Desk address travels with the call only for id 0, the
            // synthesised Desk row that has no `member_emails` entry yet
            // (the common case). It is read off the member's own profile
            // here, never off the request. Any other id names its own row
            // and the service ignores the Desk address, so the profile is
            // not read a second time for nothing (issue #586).
            $emailId = (int) $params['email_id'];
            $lifted = $this->memberEmailService->unblockBounce(
                $memberId,
                $emailId,
                $emailId === 0 ? $this->deskEmailFor($memberYearId, $memberId) : null
            );

            // Mirrors the admin path: a no-op is said out loud rather than
            // dressed as a success. Reachable without any bad intent — a
            // double-submit, a back-button resubmit, a second guardian's
            // stale tab, or a super-admin who lifted it first.
            FlashMessage::set(
                $lifted ? 'success' : 'error',
                $lifted
                    ? 'Adresse réactivée. Si elle refuse à nouveau nos messages, elle sera suspendue de nouveau.'
                    : 'Cette adresse n’était plus suspendue : il n’y avait rien à réactiver.'
            );
        } catch (MemberEmailException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect('/members/' . $memberYearId);
    }

    /**
     * GET /members/emails/confirm/{id}?token=... — the confirmation
     * link's target. Public, unauthenticated (the visitor may be on a
     * different device than the one they're logged in on, or not logged
     * in at all) — fails gracefully with a plain message, never a stack
     * trace or account-enumeration hint, same contract as
     * auth/password_reset.html.twig's own invalid-token state.
     *
     * Read-only by design: mail scanners and link prefetchers follow
     * every GET in an email, so this only shows a confirm button —
     * confirmPost() is what acts (same shape as Modules\MassMail\
     * Controller\UnsubscribeController; the bearer token, re-verified on
     * the POST, is the authentication — an anonymous visitor has no
     * session to bind a CSRF token to).
     *
     * @param array<string, string> $params
     */
    public function confirm(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $token = (string) $request->getQuery('token', '');

        $valid = $id > 0 && $token !== '' && $this->memberEmailService->canConfirmEmail($id, $token);

        return $this->render('members/email_confirmed.html.twig', [
            'state' => $valid ? 'confirm' : 'invalid',
            'email_id' => $id,
            'token' => $token,
        ]);
    }

    /**
     * POST /members/emails/confirm/{id} — the confirm page's submit, the
     * only action that mutates (token carried as a hidden field).
     *
     * @param array<string, string> $params
     */
    public function confirmPost(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $token = (string) $request->getBody('token', '');

        $confirmed = $id > 0 && $token !== '' && $this->memberEmailService->confirmEmail($id, $token);

        return $this->render('members/email_confirmed.html.twig', [
            'state' => $confirmed ? 'done' : 'invalid',
        ]);
    }

    /**
     * The member's Desk address, or null when they have none. Read here
     * rather than taken from the request: an address the browser supplied
     * would let somebody name a mailbox that is not theirs.
     *
     * **The address the member has NOW** — their latest record's, as
     * MemberService::isCurrentAddressOf() reads it (issue #1539). A
     * record of a past year still prints the address Desk gave that
     * year, and the record id in the URL used to decide which mailbox
     * these two actions touched: a parent Desk had put in place of
     * another, opening last year's record, undid the other parent's
     * unsubscribe or lifted the block on their failing mailbox. So when
     * the record's address is not the current one, id 0 is refused with
     * a sentence rather than silently pointed at another address than
     * the one the page showed. When the two are the same — any record of
     * a member whose address never changed — nothing differs from before.
     * A positive id naming a Desk-sourced row of a former address is the
     * same situation reached another way, and MemberEmailService refuses
     * it itself, with the same sentence.
     *
     * A profile that has gone between this read and the one
     * requireOwnMemberId() already made is a member deleted mid-request:
     * null is the right answer there too, and it keeps the block liftable
     * by its own row instead of answering 500.
     *
     * @throws MemberEmailException when the record's address is a former one
     */
    private function deskEmailFor(int $memberYearId, int $memberId): ?string
    {
        try {
            $onRecord = $this->memberService->getMemberProfile($memberYearId)->email;
        } catch (MemberNotFoundException) {
            return null;
        }

        $current = $this->memberService->currentDeskEmailOf($memberId);
        if (!MemberService::isSameDeskAddress($onRecord, $current)) {
            throw new MemberEmailException(MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE);
        }

        return $current;
    }

    /**
     * Re-verifies the requesting account is linked (blind-index email
     * match) to this exact member_year id, mirroring MemberController::
     * show()'s own $isSelf computation — deliberately never a chief/admin
     * bypass, per this feature's spec. The one way staff reach this is an
     * active temporary member override (ARCHITECTURE.md §8.42), which
     * canAccess() honours precisely so an admin can act on the member's
     * behalf. Returns the persistent member id on success, null when
     * access must be denied.
     */
    private function requireOwnMemberId(Request $request, int $memberYearId): ?int
    {
        $userEmail = AuthSession::getEmail() ?? '';
        if (!$this->memberService->canAccess($userEmail, $memberYearId, 'identified')) {
            return null;
        }

        try {
            return $this->memberService->getMemberProfile($memberYearId)->memberId;
        } catch (MemberNotFoundException) {
            return null;
        }
    }
}
