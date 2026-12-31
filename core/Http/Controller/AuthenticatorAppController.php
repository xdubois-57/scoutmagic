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
use Core\Security\AuthenticatorAppRemovalGuard;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthSession;
use Core\Security\PendingAuthenticatorEnrolment;
use Core\Security\RecentAuthentication;
use Twig\Environment;

/**
 * « Application d'authentification » on « Mon compte » (issue #2261,
 * decisions D4 and D13 steps 3 to 5): configure it, change phone, remove
 * it. Every route acts on the session's own account, never on an id from
 * the request, and every one needs a sign-in of less than ten minutes
 * (RecentAuthentication): the app decides who may sign in with a password.
 *
 * The page carries the secret being added — QR code, `otpauth://` link,
 * key to type — so it is answered `private, no-store`, like
 * « Ma signature », and is not one of the pages kept for offline reading.
 * Once the app is saved, nothing anywhere shows the secret again.
 */
class AuthenticatorAppController extends AbstractController
{
    public const PAGE = '/account/authenticator-app';

    /** Where « Mon compte » lists the app; the card's id. */
    private const ACCOUNT_CARD = '/account/security#account-authenticator-app';

    private ?AuthenticatorAppRemovalGuard $removalGuard = null;

    public function __construct(
        protected Environment $twig,
        private AuthenticatorAppService $apps
    ) {
    }

    /**
     * The connexion renforcée's refusal of a removal (decision D8): part C
     * of the chantier sets it. Unset, the holder may always remove the app.
     */
    public function setRemovalGuard(AuthenticatorAppRemovalGuard $guard): void
    {
        $this->removalGuard = $guard;
    }

    /**
     * GET /account/authenticator-app — the three steps: install an app,
     * add the account to it, type its code. « Configurer » and « Changer
     * de téléphone » both land here; nothing is written until the code.
     *
     * @param array<string, string> $params
     */
    public function setup(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        if ($userId === null || $email === null) {
            return $this->redirect('/login');
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::PAGE));
        }

        return $this->renderSetup($userId, $email, null);
    }

    /**
     * POST /account/authenticator-app — the code from the new app. Right,
     * the app is saved (replacing the previous one, if any, in the same
     * statement) and the holder told; wrong, nothing changes and the code
     * step is shown again with the same secret.
     *
     * @param array<string, string> $params
     */
    public function confirm(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        if ($userId === null || $email === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, self::PAGE)) !== null) {
            return $guard;
        }
        // Checked again, not trusted from the page: it may have been open
        // for longer than the window.
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::PAGE));
        }

        $secret = PendingAuthenticatorEnrolment::pendingFor($userId);
        if ($secret === null) {
            FlashMessage::set(
                'error',
                'Le délai est dépassé : ajoutez de nouveau votre compte dans l\'application, puis recopiez son code.'
            );
            return $this->redirect(self::PAGE);
        }

        $check = $this->apps->enrol(
            $userId,
            $secret,
            (string) $request->getBody('code', ''),
            (string) $request->getServer('REMOTE_ADDR', '')
        );
        if ($check->isLocked()) {
            return $this->renderSetup(
                $userId,
                $email,
                'Trop de tentatives. Réessayez dans ' . (int) ceil($check->lockedSeconds / 60) . ' minute(s).'
            );
        }
        if (!$check->accepted) {
            return $this->renderSetup($userId, $email, AuthController::WRONG_CODE);
        }

        PendingAuthenticatorEnrolment::forget();
        FlashMessage::set(
            'success',
            $check->replaced
                ? 'Nouveau téléphone enregistré : l\'ancienne application ne donne plus de code valable.'
                : 'Application d\'authentification configurée : son code vous sera demandé après votre mot de passe.'
        );

        return $this->redirect(self::ACCOUNT_CARD);
    }

    /**
     * POST /account/authenticator-app/delete — « Retirer ». A recent
     * sign-in too: removing the app is what a stolen session would do to
     * sign in with a password it learned.
     *
     * @param array<string, string> $params
     */
    public function remove(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }
        if (($guard = $this->guardCsrf($request, self::ACCOUNT_CARD)) !== null) {
            return $guard;
        }
        if (!RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::ACCOUNT_CARD));
        }

        $refusal = $this->removalGuard?->refusal($userId);
        if ($refusal !== null) {
            FlashMessage::set('error', $refusal);
            return $this->redirect(self::ACCOUNT_CARD);
        }

        $removed = $this->apps->remove($userId);
        FlashMessage::set(
            $removed ? 'success' : 'error',
            $removed
                ? 'Application d\'authentification retirée : aucun code ne vous sera plus demandé.'
                : 'Aucune application d\'authentification n\'est configurée sur votre compte.'
        );

        return $this->redirect(self::ACCOUNT_CARD);
    }

    private function renderSetup(int $userId, string $email, ?string $codeError): Response
    {
        $secret = PendingAuthenticatorEnrolment::secretFor($userId);

        return $this->render('account/authenticator_app.html.twig', [
            'provisioning' => $this->apps->provisioning($secret, $email),
            'replacing' => $this->apps->isConfigured($userId),
            'code_error' => $codeError,
        ])->setHeader('Cache-Control', 'private, no-store');
    }
}
