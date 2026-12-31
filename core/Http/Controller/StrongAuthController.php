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
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthSession;
use Core\Security\StrongAuthReturn;
use Core\Security\PasswordPolicy;
use Core\Security\PendingAuthenticatorEnrolment;
use Core\Security\RecentAuthentication;
use Core\Security\Role;
use Core\Security\StrongAuthGate;
use Core\Security\PasskeyOfferCookie;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
use Core\Security\StrongAuthStatus;
use Core\Security\UserAccountRepository;
use Twig\Environment;

/**
 * The « connexion renforcée » of the session's own account (issue #2261,
 * decisions D6, D8, D13, D14): the switch of « Mon compte › Sécurité » and
 * the assistant « Protégez votre compte ».
 *
 * **One assistant, two entries.** Chosen from « Mon compte » (the switch,
 * when a piece is missing), or imposed at sign-in on an account the unit
 * requires it of (StrongAuthGate sends every other route here). The steps
 * are the missing pieces only: an optional digital key first (registered
 * at once by the usual endpoints, and kept whatever follows), a password
 * when there is none, then the three steps of the authenticator app. The
 * password and the app are written **together**, once the app's code is
 * right; abandoning anywhere before changes nothing.
 *
 * Every route acts on the session's own account and needs a sign-in of
 * less than ten minutes (RecentAuthentication). The assistant carries the
 * secret being added, so it is answered `private, no-store`, like
 * AuthenticatorAppController's page.
 */
class StrongAuthController extends AbstractController
{
    private const SECURITY_CARD = '/account/security#account-strong-auth';

    /** « C'est fait », with the entry it was reached from. */
    private const DONE = StrongAuthGate::PATH . '?fait=';

    /** After a refused code, when the password typed with it was not kept. */
    private const RETYPE_PASSWORD
        = 'Saisissez de nouveau votre mot de passe, deux fois : il n\'a pas été enregistré.';

    public function __construct(
        protected Environment $twig,
        private StrongAuthPolicy $policy,
        private StrongAuthRepository $choices,
        private AuthenticatorAppService $apps,
        private UserAccountRepository $accounts,
        private ?AccountSecurityAlertService $alerts = null
    ) {
    }

    /**
     * GET /account/strong-auth — « Protégez votre compte », or « C'est
     * fait » once completed.
     *
     * @param array<string, string> $params
     */
    public function wizard(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        if ($userId === null || $email === null) {
            return $this->redirect('/login');
        }
        $status = $this->statusOf($userId);

        $done = $request->getQuery('fait');
        if (is_string($done) && $status->isEnforced()) {
            return $this->renderPage('done', $status, [
                // Imposed at sign-in: on to the page asked for at the start,
                // which the gate kept. Chosen: back to « Mon compte ».
                'continue_to' => $done === 'required' ? StrongAuthReturn::consume() : self::SECURITY_CARD,
            ]);
        }

        // Nothing is missing: switching it on is one POST from « Mon
        // compte », and there is nothing to guide.
        if ($status->hasPassword && $status->hasApp) {
            return $this->redirect(self::SECURITY_CARD);
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(StrongAuthGate::PATH));
        }

        return $this->renderWizard($userId, $email, $status, 'intro', null);
    }

    /**
     * POST /account/strong-auth — the last step: the password chosen, if
     * one was missing, and the code of the new app, if one was missing.
     * Written together, or not at all.
     *
     * @param array<string, string> $params
     */
    public function complete(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        if ($userId === null || $email === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, StrongAuthGate::PATH)) !== null) {
            return $guard;
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(StrongAuthGate::PATH));
        }

        $status = $this->statusOf($userId);
        $entry = $this->entryOf($status);
        $needsPassword = !$status->hasPassword;
        $needsApp = !$status->hasApp;
        if (!$needsPassword && !$needsApp) {
            return $this->finish($userId, $status, $entry);
        }

        // The password is checked first and written last: a wrong code must
        // leave the account exactly as it was.
        $password = (string) $request->getBody('new_password', '');
        if ($needsPassword) {
            if (!PasswordPolicy::isValid($password)) {
                return $this->renderWizard(
                    $userId,
                    $email,
                    $status,
                    'password',
                    'Le mot de passe ne respecte pas les critères : au moins 12 caractères, '
                        . 'avec une majuscule, une minuscule, un chiffre et un caractère spécial.'
                );
            }
            if ($password !== (string) $request->getBody('confirm_password', '')) {
                return $this->renderWizard($userId, $email, $status, 'password', 'Les deux mots de passe diffèrent.');
            }
        }

        if ($needsApp) {
            $secret = PendingAuthenticatorEnrolment::pendingFor($userId);
            if ($secret === null) {
                FlashMessage::set(
                    'error',
                    'Le délai est dépassé : ajoutez de nouveau votre compte dans l\'application, '
                    . 'puis recopiez son code.'
                );
                return $this->redirect(StrongAuthGate::PATH);
            }
            // The password, if one is missing, is written in the app's own
            // transaction: a session closed meanwhile undoes the app too.
            $stampedAt = null;
            $check = $this->apps->enrolAlongside(
                $userId,
                $secret,
                (string) $request->getBody('code', ''),
                (string) $request->getServer('REMOTE_ADDR', ''),
                function () use ($needsPassword, $userId, $password, &$stampedAt): bool {
                    if (!$needsPassword) {
                        return true;
                    }
                    $stampedAt = $this->stampPassword($userId, $password);

                    return $stampedAt !== null;
                }
            );
            if ($check === null) {
                return $this->sessionClosed();
            }
            if ($check->isLocked() || !$check->accepted) {
                $error = $check->isLocked()
                    ? 'Trop de tentatives. Réessayez dans ' . (int) ceil($check->lockedSeconds / 60) . ' minute(s).'
                    : AuthController::WRONG_CODE;
                // The password typed is never sent back: when one is missing,
                // the page reopens on it, for it to be typed again, rather
                // than on a code step whose form its empty fields would block.
                return $needsPassword
                    ? $this->renderWizard($userId, $email, $status, 'password', $error . ' ' . self::RETYPE_PASSWORD)
                    : $this->renderWizard($userId, $email, $status, 'code', $error);
            }
            PendingAuthenticatorEnrolment::forget();
            if ($stampedAt !== null) {
                $this->passwordWritten($userId, $stampedAt);
            }
        } elseif ($needsPassword) {
            $stampedAt = $this->stampPassword($userId, $password);
            if ($stampedAt === null) {
                return $this->sessionClosed();
            }
            $this->passwordWritten($userId, $stampedAt);
        }

        return $this->finish($userId, $this->statusOf($userId), $entry);
    }

    /**
     * POST /account/strong-auth/enable — the switch, when nothing is
     * missing; otherwise the assistant, for the missing pieces.
     *
     * @param array<string, string> $params
     */
    public function enable(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, self::SECURITY_CARD)) !== null) {
            return $guard;
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::SECURITY_CARD));
        }

        $status = $this->statusOf($userId);
        if ($status->chosen) {
            return $this->redirect(self::SECURITY_CARD);
        }
        if (!$status->hasPassword || !$status->hasApp) {
            return $this->redirect(StrongAuthGate::PATH);
        }
        if ($status->isRequired()) {
            // Already on, by the role (D9): a choice written now would keep it
            // on once the unit unticks the role. Only a hand-made POST gets here.
            return $this->redirect(self::SECURITY_CARD);
        }

        $this->choose($userId);
        FlashMessage::set(
            'success',
            'Connexion renforcée activée : votre mot de passe puis le code de votre application, '
            . 'ou une clé numérique.'
        );

        return $this->redirect(self::SECURITY_CARD);
    }

    /**
     * POST /account/strong-auth/disable — after the confirmation dialog.
     * Refused while the role requires it (D8). The password, the app and
     * the keys stay: the code is still asked after the password (D4).
     *
     * @param array<string, string> $params
     */
    public function disable(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, self::SECURITY_CARD)) !== null) {
            return $guard;
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::SECURITY_CARD));
        }

        $status = $this->statusOf($userId);
        if ($status->requiredBy !== null) {
            FlashMessage::set(
                'error',
                StrongAuthPolicy::requirementReason($status->requiredBy) . ' Elle ne peut pas être désactivée.'
            );
            return $this->redirect(self::SECURITY_CARD);
        }

        if ($this->choices->unchoose($userId)) {
            $this->alerts?->report($userId, AccountSecurityChange::StrongAuthDisabled);
        }
        FlashMessage::set(
            'success',
            'Connexion renforcée désactivée : le lien de connexion par e-mail fonctionne de nouveau.'
        );

        return $this->redirect(self::SECURITY_CARD);
    }

    private function statusOf(int $userId): StrongAuthStatus
    {
        return $this->policy->statusOf($userId, Role::fromString(AuthSession::getRole()));
    }

    /** `required` when the session is limited (imposed at sign-in), `self` when chosen from « Mon compte ». */
    private function entryOf(StrongAuthStatus $status): string
    {
        return $status->isIncomplete() ? 'required' : 'self';
    }

    private function finish(int $userId, StrongAuthStatus $status, string $entry): Response
    {
        // Chosen from « Mon compte »: the choice is recorded now, once both
        // pieces exist. Imposed by the role: nothing to record, the role is
        // the reason — unticking it will give the magic link back (D9).
        if ($entry === 'self' && !$status->isRequired()) {
            $this->choose($userId);
        }

        return $this->redirect(self::DONE . $entry);
    }

    private function choose(int $userId): void
    {
        if ($this->choices->choose($userId, new \DateTimeImmutable())) {
            $this->alerts?->report($userId, AccountSecurityChange::StrongAuthEnabled);
        }
    }

    /**
     * The first password, written like « Mon compte » writes one: every
     * other session of the account is closed, this one is re-stamped. False
     * when this very session was closed meanwhile.
     */
    /** The password's row, written; null when this session was closed meanwhile. */
    private function stampPassword(int $userId, string $password): ?int
    {
        return $this->accounts->updatePasswordHashFromSession(
            $userId,
            password_hash($password, PASSWORD_DEFAULT),
            AuthSession::getIssuedAt()
        );
    }

    /** After the write is committed: this session follows it, and the alert goes. */
    private function passwordWritten(int $userId, int $stampedAt): void
    {
        AuthSession::refreshIssuedAt($stampedAt);
        $this->alerts?->report($userId, AccountSecurityChange::PasswordSet);
    }

    private function sessionClosed(): Response
    {
        AuthSession::logout();
        FlashMessage::set(
            'error',
            'Votre session a été fermée pendant cette opération : rien n\'a été enregistré.'
        );

        return $this->redirect('/login');
    }

    private function renderWizard(
        int $userId,
        string $email,
        StrongAuthStatus $status,
        string $startStep,
        ?string $error
    ): Response {
        $needsApp = !$status->hasApp;

        return $this->renderPage($startStep, $status, [
            'needs_password' => !$status->hasPassword,
            'needs_app' => $needsApp,
            'provisioning' => $needsApp
                ? $this->apps->provisioning(PendingAuthenticatorEnrolment::secretFor($userId), $email)
                : null,
            'error' => $error,
        ]);
    }

    /** @param array<string, mixed> $context */
    private function renderPage(string $startStep, StrongAuthStatus $status, array $context): Response
    {
        return $this->render('account/strong_auth.html.twig', $context + [
            'start_step' => $startStep,
            'entry' => $this->entryOf($status),
            'required_by' => $status->requiredBy !== null
                ? StrongAuthPolicy::REQUIRABLE_ROLES[$status->requiredBy->value]
                : null,
            // D13: the first, optional step is left out where a key was
            // already created from this browser (PasskeyOfferCookie).
            'key_created_here' => PasskeyOfferCookie::keyCreatedHere(PasskeyOfferCookie::read()),
        ])->setHeader('Cache-Control', 'private, no-store');
    }
}
