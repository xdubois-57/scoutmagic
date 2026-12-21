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
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\HumanCheck\HumanCheckService;
use Core\Security\PasswordPolicy;
use Core\Security\PasswordResetService;
use Twig\Environment;

/**
 * @phpstan-import-type LiveAccesses from \Core\Security\AccountAccessRevoker
 */
class PasswordResetController extends AbstractController
{
    /**
     * Shared with AuthController, which renders this form's challenge on the
     * login page (the "Mot de passe oublié" mini-form lives there).
     */
    public const HUMAN_CHECK_FORM_KEY = 'password_reset_request';

    private ?HumanCheckService $humanCheck = null;

    private ?\Core\Member\TemporaryMemberExitJournal $temporaryMemberExitJournal = null;

    public function setTemporaryMemberExitJournal(\Core\Member\TemporaryMemberExitJournal $exitJournal): void
    {
        $this->temporaryMemberExitJournal = $exitJournal;
    }

    public function __construct(
        protected Environment $twig,
        private PasswordResetService $passwordResetService
    ) {
    }

    public function setHumanCheck(HumanCheckService $humanCheck): void
    {
        $this->humanCheck = $humanCheck;
    }

    /**
     * POST /password-reset/request — "Mot de passe oublié" (AJAX, form-encoded).
     * Always responds with the same generic success message — never
     * reveals whether the email matches an account.
     *
     * @param array<string, string> $params
     */
    public function request(Request $request, array $params): Response
    {
        $csrfToken = (string) $request->getBody('_csrf_token', '');
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $email = trim((string) $request->getBody('email', ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['success' => false, 'error' => 'Veuillez entrer une adresse email valide.']);
        }

        // Anti-bot barriers BEFORE the request ever reaches the service
        // (audit M3): unlike magic-link, this flow's only downstream throttle
        // is per-email, which a loop over random addresses never trips — and
        // each accepted request pays a bcrypt hash and writes a row. Honeypot
        // + minimum-delay + per-IP rate limit (enforceRateLimit: true) stop
        // that enumeration/CPU-burn loop at the front door. The generic
        // success response below is preserved so nothing here reveals whether
        // an address matches an account.
        $humanCheckResult = $this->humanCheck?->verify(
            self::HUMAN_CHECK_FORM_KEY,
            AuthSession::isAuthenticated(),
            $request->getBodyAll(),
            (string) $request->getServer('REMOTE_ADDR', ''),
            true
        );
        if ($humanCheckResult !== null && !$humanCheckResult->accepted) {
            return $this->json(['success' => true]);
        }

        // As on the magic-link form (issue #1536): a signed-in session skips
        // the barriers above, so it may ask only for its own address.
        if (AuthSession::isAuthenticated() && !AuthSession::isOwnAddress($email)) {
            return $this->json(['success' => false, 'error' => AuthController::OTHER_ADDRESS_WHILE_SIGNED_IN]);
        }

        $this->passwordResetService->requestReset($email, AuthSession::getUserAccountId());

        return $this->json(['success' => true]);
    }

    /**
     * GET /password-reset/{id} — the reset page reached via the emailed link.
     *
     * The token is in the URL fragment, which browsers never transmit, so
     * this request genuinely cannot see it — that is the point (it keeps
     * the token out of server logs and Referer headers). The page therefore
     * renders in a neutral "checking" state and its script posts the
     * fragment to check() below, which is what decides between the form and
     * the "no longer valid" message.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);

        return $this->render('auth/password_reset.html.twig', [
            'reset_id' => $id,
            'csrf_token' => CsrfGuard::generateToken(),
        ]);
    }

    /**
     * POST /password-reset/{id}/check — is this token still usable? (AJAX)
     *
     * Read-only: deliberately does NOT consume the token, so reloading the
     * page or a browser prefetching the link doesn't burn it.
     *
     * @param array<string, string> $params
     */
    public function check(Request $request, array $params): Response
    {
        if (!CsrfGuard::validateToken((string) $request->getBody('_csrf_token', ''))) {
            return $this->json(['valid' => false], 403);
        }

        $id = (int) ($params['id'] ?? 0);
        $token = (string) $request->getBody('token', '');

        $accesses = $id > 0 && $token !== ''
            ? $this->passwordResetService->liveAccessesForToken($id, $token)
            : null;

        if ($accesses === null) {
            return $this->json(['valid' => false]);
        }

        // The passkeys and devices the form offers to take back, each
        // ticked by default (issue #1115): the maintainer's decision is a
        // list the holder can untick, not a silent sweep. And the secondary
        // addresses on the account's member records, each UNticked (issue
        // #1531): an address is often the other parent's, so only one the
        // holder ticks is removed.
        $secondaryEmails = [];
        foreach ($this->passwordResetService->secondaryEmailsForToken($id, $token) ?? [] as $address) {
            $secondaryEmails[] = [
                'id' => $address['id'],
                'email' => $address['email'],
                'member_name' => $address['member_name'],
            ];
        }

        return $this->json(['valid' => true] + $accesses + ['secondary_emails' => $secondaryEmails]);
    }

    /**
     * POST /password-reset/{id} — set the new password.
     *
     * @param array<string, string> $params
     */
    public function submit(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);

        if (($guard = $this->guardCsrf(
            $request,
            '/password-reset/' . $id . '#' . rawurlencode((string) $request->getBody('token', ''))
        )) !== null) {
            return $guard;
        }

        $token = (string) $request->getBody('token', '');
        $newPassword = (string) $request->getBody('new_password', '');
        $confirmPassword = (string) $request->getBody('confirm_password', '');

        $backUrl = '/password-reset/' . $id . '#' . rawurlencode($token);

        if ($newPassword !== $confirmPassword) {
            FlashMessage::set('error', 'Les mots de passe ne correspondent pas.');
            return $this->redirect($backUrl);
        }

        if (!PasswordPolicy::isValid($newPassword)) {
            FlashMessage::set('error', 'Le mot de passe ne respecte pas les critères de sécurité requis.');
            return $this->redirect($backUrl);
        }

        $keepPasskeyIds = $this->keptIds($request, 'passkeys');
        $keepDeviceIds = $this->keptIds($request, 'devices');
        $before = $this->passwordResetService->liveAccessesForToken($id, $token);

        $removeSecondaryEmailIds = $this->intList($request->getBody('remove_secondary_emails', []));

        if (!$this->passwordResetService->resetPassword(
            $id,
            $token,
            $newPassword,
            $keepPasskeyIds,
            $keepDeviceIds,
            $removeSecondaryEmailIds
        )) {
            FlashMessage::set(
                'error',
                'Ce lien de réinitialisation n\'est plus valide. Veuillez en demander un nouveau.'
            );
            return $this->redirect('/login');
        }

        // The session a reset ends takes the temporary member with it (issue #1932).
        $this->temporaryMemberExitJournal?->record(
            \Core\Member\TemporaryMemberExitJournal::CAUSE_PASSWORD_RESET,
            AuthSession::getUserAccountId()
        );
        \Core\Member\TemporaryMemberSession::clear();
        AuthSession::logout();
        $message = $this->successMessage($before, $keepPasskeyIds, $keepDeviceIds);
        if ($removeSecondaryEmailIds !== [] && $this->passwordResetService->secondaryEmailRemovalFailed()) {
            $message .= ' Les adresses secondaires que vous avez cochées n\'ont toutefois pas pu être retirées : '
                . 'reconnectez-vous et retirez-les depuis « Mon compte », carte « Déconnecter partout ».';
        } elseif ($removeSecondaryEmailIds !== []) {
            $message .= ' Les adresses secondaires que vous avez cochées ont été retirées de vos fiches.';
        }
        FlashMessage::set(
            $removeSecondaryEmailIds !== [] && $this->passwordResetService->secondaryEmailRemovalFailed()
                ? 'warning'
                : 'success',
            $message
        );
        return $this->redirect('/login');
    }

    /**
     * What the holder chose to keep: the identifiers the form listed
     * (`listed_<kind>[]`) whose « révoquer » box came back unticked
     * (`revoke_<kind>[]`). Named this way round so that a form arriving
     * without its list — no JavaScript, a tampered request — keeps nothing
     * (Core\Security\AccountAccessRevoker).
     *
     * @return list<int>
     */
    private function keptIds(Request $request, string $kind): array
    {
        $listed = $this->intList($request->getBody('listed_' . $kind, []));
        $revoked = $this->intList($request->getBody('revoke_' . $kind, []));

        return array_values(array_diff($listed, $revoked));
    }

    /**
     * @return list<int>
     */
    private function intList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            if (is_string($item) && ctype_digit($item) && (int) $item > 0) {
                $ids[] = (int) $item;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param LiveAccesses|null $before
     * @param list<int> $keepPasskeyIds
     * @param list<int> $keepDeviceIds
     */
    private function successMessage(?array $before, array $keepPasskeyIds, array $keepDeviceIds): string
    {
        $message = 'Votre mot de passe a été réinitialisé. Vous pouvez maintenant vous connecter.';

        $revokedPasskeys = array_diff(array_column($before['passkeys'] ?? [], 'id'), $keepPasskeyIds);
        $revokedDevices = array_diff(array_column($before['devices'] ?? [], 'id'), $keepDeviceIds);

        if ($revokedPasskeys !== [] || $revokedDevices !== []) {
            $message .= ' Pour votre sécurité, les clés numériques et appareils synchronisés que vous n\'avez pas'
                . ' gardés ont été déconnectés ; vous pouvez les réenregistrer depuis « Mon compte ».';
        }

        return $message;
    }
}
