<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Cookie\CookieConsentService;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\SafeRedirect;
use Core\Member\TemporaryMemberExitJournal;
use Core\Member\TemporaryMemberSession;
use Core\Notification\NotificationService;
use Core\Privacy\PrivacyPolicyService;
use Core\ScoutYear\AuthorizationYearService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthService;
use Core\Security\AuthSession;
use Core\Security\SessionManager;
use Core\Security\CsrfGuard;
use Core\Security\HumanCheck\HumanCheckService;
use Core\Security\LastLoginMethodCookie;
use Core\Security\LoginMethod;
use Core\Security\LoginReturn;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\MagicLinkCodeMismatch;
use Core\Security\PendingAuthenticatorEnrolment;
use Core\Security\PendingMagicLink;
use Core\Security\PendingSecondFactor;
use Core\Security\StrongAuthPolicy;
use Core\Security\RecentAuthentication;
use Core\Security\Role;
use Core\Security\RoleResolver;
use Core\Security\SessionGeneration;
use Core\Security\PasskeyOffer;
use Core\Security\ProfileCompletionGate;
use Core\Security\PasskeyOfferCookie;
use Core\Security\PasskeyVerifyThrottle;
use Core\Security\WebAuthnChallengeExpired;
use Core\Security\WebAuthnMalformedRequest;
use Core\Security\WebAuthnService;
use Twig\Environment;

class AuthController extends AbstractController
{
    /**
     * Requests the magic-link form accepts from one source (an IPv4 address or
     * an IPv6 /64) in an hour, whatever addresses they name (issue #1267). The
     * « mot de passe oublié » form is held to the same figure by the HumanCheck
     * settings (5 every 10 minutes: at most 30 an hour).
     */
    public const MAGIC_LINK_MAX_PER_IP_PER_HOUR = 30;

    /** Core\Security\HumanCheck form key for the magic-link request form. */
    private const HUMAN_CHECK_FORM_KEY = 'magic_link_request';

    /**
     * The answer to a signed-in session asking for a link — sign-in or
     * password reset — for any address but its own (issue #1536).
     */
    public const OTHER_ADDRESS_WHILE_SIGNED_IN = 'Vous êtes connecté : un lien ne peut être demandé que pour '
        . 'l\'adresse de votre compte. Déconnectez-vous pour en utiliser une autre.';

    /**
     * The field of the box « J'ai pris connaissance de la politique de
     * protection des données » (chantier RGPD, IT-06), on every method. Its
     * value is the version of the policy the page showed.
     */
    public const POLICY_FIELD = 'policy_acknowledged';

    /** The answer to a login submitted without that box ticked. */
    public const POLICY_NOT_ACKNOWLEDGED = 'Cochez la case pour indiquer que vous avez pris connaissance de la '
        . 'politique de protection des données.';

    private ?PasswordAuthMethod $passwordAuth = null;
    private ?WebAuthnService $webAuthnService = null;
    private ?HumanCheckService $humanCheck = null;
    private ?PasskeyVerifyThrottle $passkeyThrottle = null;
    private ?NotificationService $notificationService = null;
    private ?PrivacyPolicyService $privacyPolicy = null;
    private ?AuthenticatorAppService $authenticatorApps = null;
    private ?StrongAuthPolicy $strongAuth = null;
    private string $installationGeneration;

    /** The answer to a wrong code from the authenticator app (issue #2261). */
    public const WRONG_CODE = 'Ce code ne correspond pas. Prenez celui qui est affiché maintenant : '
        . 'il change toutes les 30 secondes.';

    /** The answer once « mot de passe juste, code attendu » has gone: five minutes, or another page. */
    public const CODE_EXPIRED = 'Le délai est dépassé. Saisissez de nouveau votre mot de passe.';

    public function __construct(
        protected Environment $twig,
        private AuthService $authService,
        SessionGeneration $sessionGeneration,
        private ?RoleResolver $roleResolver = null,
        private ?ScoutYearResolver $scoutYearResolver = null,
        private ?CookieConsentService $cookieConsentService = null,
        /**
         * The years an access decision may be taken in — the set the
         * login gate and every later request are both judged on. Null
         * only in the same degraded wiring the two dependencies above
         * are null in (no role/member system at all), where the three
         * private helpers below already answer without asking a year.
         */
        private ?AuthorizationYearService $authorizationYearService = null
    ) {
        // Snapshot before verifying credentials: a concurrent restoration
        // must not stamp an old authentication with the new database's epoch.
        $this->installationGeneration = $sessionGeneration->current();
    }

    private ?TemporaryMemberExitJournal $temporaryMemberExitJournal = null;

    public function setTemporaryMemberExitJournal(TemporaryMemberExitJournal $exitJournal): void
    {
        $this->temporaryMemberExitJournal = $exitJournal;
    }

    public function setPasswordAuth(PasswordAuthMethod $passwordAuth): void
    {
        $this->passwordAuth = $passwordAuth;
    }

    public function setWebAuthnService(WebAuthnService $webAuthnService): void
    {
        $this->webAuthnService = $webAuthnService;
    }

    public function setHumanCheck(HumanCheckService $humanCheck): void
    {
        $this->humanCheck = $humanCheck;
    }

    /** The hourly ceiling on the passkey verification route (issue #1610). */
    public function setPasskeyThrottle(PasskeyVerifyThrottle $passkeyThrottle): void
    {
        $this->passkeyThrottle = $passkeyThrottle;
    }

    /**
     * What logout() forgets the device's push subscription through
     * (issue #1123). Unset, logout still works and forgets nothing.
     */
    public function setNotificationService(NotificationService $notificationService): void
    {
        $this->notificationService = $notificationService;
    }

    /**
     * Where the box's version is read and the acknowledgement recorded
     * when the session opens (chantier RGPD, IT-06). Unset, the box is
     * still required and nothing is recorded.
     */
    public function setPrivacyPolicy(PrivacyPolicyService $privacyPolicy): void
    {
        $this->privacyPolicy = $privacyPolicy;
    }

    /**
     * The authenticator app asked after a right password (issue #2261,
     * decision D10). Unset, a right password signs in at once, as before.
     */
    public function setAuthenticatorApps(AuthenticatorAppService $authenticatorApps): void
    {
        $this->authenticatorApps = $authenticatorApps;
    }

    /**
     * The connexion renforcée (issue #2261, decisions D2, D11): a magic
     * link never opens — nor reconfirms — a session of an account in it.
     * Unset, every link works, as before.
     */
    public function setStrongAuth(StrongAuthPolicy $strongAuth): void
    {
        $this->strongAuth = $strongAuth;
    }

    /**
     * GET /login — render the login page.
     *
     * `?return=<path>` is where the visitor goes once logged in
     * (Core\Security\LoginReturn, issue #833). A visitor already logged
     * in goes there at once — unless `?reauth=1` asks them to confirm
     * their identity (Core\Security\RecentAuthentication, issue #1115):
     * then the page shows as usual, any of its methods signs them in
     * afresh, and they land back on `return`.
     *
     * @param array<string, string> $params
     */
    public function login(Request $request, array $params): Response
    {
        $return = (string) $request->getQuery('return', '');
        $reauth = AuthSession::isAuthenticated()
            && (string) $request->getQuery(RecentAuthentication::QUERY_FLAG, '') === '1';
        if (AuthSession::isAuthenticated() && !$reauth) {
            LoginReturn::forget();
            return $this->redirect(SafeRedirect::loginReturnPath($return));
        }

        LoginReturn::remember($return);

        $csrfToken = CsrfGuard::generateToken();

        return $this->render('auth/login.html.twig', [
            'csrf_token' => $csrfToken,
            'default_login_method' => LastLoginMethodCookie::read() ?? 'magic-link',
            'human_check' => $this->humanCheck?->generateChallenge(self::HUMAN_CHECK_FORM_KEY),
            // The "Mot de passe oublié" mini-form on this page posts to
            // PasswordResetController::request(), which now applies its own
            // HumanCheck (audit M3) — render its challenge here (a distinct
            // form key, so the two challenges are not interchangeable).
            'human_check_reset' => $this->humanCheck?->generateChallenge(PasswordResetController::HUMAN_CHECK_FORM_KEY),
            // « Confirmez votre identité »: the notice above the form, and
            // the address already typed — it is the account being confirmed.
            'reauth_notice' => $reauth ? RecentAuthentication::LOGIN_NOTICE : null,
            'prefill_email' => $reauth ? (string) AuthSession::getEmail() : '',
            // The value of the three boxes: the version this page shows,
            // which the session records once it opens.
            'policy_version' => $this->shownPolicyVersion(),
        ]);
    }

    /**
     * POST /login/magic-link — request a magic link (AJAX, returns JSON).
     *
     * @param array<string, string> $params
     */
    public function requestMagicLink(Request $request, array $params): Response
    {
        // Validate CSRF
        $csrfToken = (string) $request->getBody('_csrf_token', '');
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $policyShown = $this->acknowledgedPolicy($request);
        if ($policyShown === null) {
            return $this->json(['success' => false, 'error' => self::POLICY_NOT_ACKNOWLEDGED]);
        }

        // Core\Security\HumanCheck: honeypot, minimum delay, and — since issue
        // #1267 — a per-IP ceiling of MAGIC_LINK_MAX_PER_IP_PER_HOUR requests an
        // hour. AuthService::requestMagicLink() still limits per address
        // (SECURITY.md §8, MAX_REQUESTS_PER_HOUR), and that limit alone could
        // not stop one source typing a different address each time to find out
        // which have an account. The ceiling is wide on purpose: a household,
        // a school or a scout hall behind one connection shares one address
        // (SECURITY.md §16), and a refusal here reads as « Une erreur est
        // survenue » to somebody who did nothing wrong. A refusal does not say
        // which barrier stopped the request.
        $humanCheckResult = $this->humanCheck?->verify(
            self::HUMAN_CHECK_FORM_KEY,
            AuthSession::isAuthenticated(),
            $request->getBodyAll(),
            (string) $request->getServer('REMOTE_ADDR', ''),
            true,
            HumanCheckService::LONGEST_WINDOW_MINUTES,
            self::MAGIC_LINK_MAX_PER_IP_PER_HOUR
        );
        if ($humanCheckResult !== null && !$humanCheckResult->accepted) {
            return $this->json(['success' => false, 'error' => 'Une erreur est survenue. Veuillez réessayer.']);
        }

        $email = trim((string) $request->getBody('email', ''));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['success' => false, 'error' => 'Veuillez entrer une adresse email valide.']);
        }

        // A signed-in session skips every HumanCheck barrier, so it could ask
        // for links for every family's address without limit, locking each
        // out of its own e-mail sign-in (issue #1536). It reaches this form
        // only through `/login?reauth=1`, pre-filled with its own address:
        // that address, and no other.
        if (AuthSession::isAuthenticated() && !AuthSession::isOwnAddress($email)) {
            return $this->json(['success' => false, 'error' => self::OTHER_ADDRESS_WHILE_SIGNED_IN]);
        }

        // The version travels in the link's row until the session opens.
        $result = $this->authService->requestMagicLink(
            $email,
            $this->privacyPolicy?->acknowledgedVersion($policyShown),
            AuthSession::getUserAccountId()
        );

        if (!$result->success) {
            return $this->json(['success' => false, 'error' => $result->error]);
        }

        $this->rememberLoginMethod('magic-link');

        // Only this session may later collect the session created by
        // confirming that link (see Core\Security\PendingMagicLink).
        $pollToken = PendingMagicLink::remember((int) $result->magicLinkId, $this->installationGeneration);

        // The code this window shows, to be typed if the link is opened in
        // another browser (issue #1099), and the poll token only this page
        // holds (issue #1115). Sent to this window only.
        return $this->json([
            'success' => true,
            'poll_id' => $result->magicLinkId,
            'poll_token' => $pollToken,
            'match_code' => $result->matchCode,
        ]);
    }

    /**
     * GET /auth/verify — the link in the e-mail was OPENED.
     *
     * **Opening a link confirms nothing** (issue #1099, SECURITY.md §31).
     * A GET is what a mail scanner performs on every URL before the human
     * ever sees the message, and it used to be enough: the scanner
     * confirmed the link, and the window that ASKED for it — anybody's,
     * typing anybody's address — was logged in as the owner of the
     * mailbox. This request only checks the token, spends nothing, and
     * shows a page whose button POSTs to confirmLink() below.
     *
     * The page differs by who is looking. The session that asked for the
     * link (PendingMagicLink::matches()) has nothing to prove: one button.
     * Any other browser must type the code the asking window shows — the
     * one thing a person who did not ask, or a scanner, cannot know.
     *
     * @param array<string, string> $params
     */
    public function verifyMagicLink(Request $request, array $params): Response
    {
        $token = (string) $request->getQuery('token', '');
        $id = (int) $request->getQuery('id', '0');

        if ($token === '' || $id === 0) {
            return $this->render('auth/verify.html.twig', ['valid' => false]);
        }

        $record = $this->authService->checkMagicLink($id, $token);
        if ($record === null) {
            return $this->render('auth/verify.html.twig', ['valid' => false]);
        }

        return $this->renderConfirmation($id, $token, $record->createdAt);
    }

    /**
     * POST /auth/verify — the visitor confirms the link (issue #1099).
     *
     * **Confirming a link is not logging in, except in the window that
     * asked.** The session is created there — by pollMagicLink(), which
     * that window is running — and nowhere else: the browser the link
     * happened to open in stays exactly as anonymous as it was, unless it
     * IS that session (the ordinary "asked on my phone, opened the mail
     * app on my phone" flow, where the polling tab may have been
     * discarded meanwhile).
     *
     * From any other browser the code the asking window shows is
     * required, and checked by AuthService::verifyMagicLink(): a wrong
     * one confirms nothing and counts against the link. Without it,
     * whoever typed somebody else's address at the login form was
     * identified as them the moment their mailbox — or its scanner —
     * opened the mail.
     *
     * @param array<string, string> $params
     */
    public function confirmLink(Request $request, array $params): Response
    {
        $token = (string) $request->getBody('token', '');
        $id = (int) $request->getBody('id', '0');

        if ($token === '' || $id === 0) {
            return $this->render('auth/verify.html.twig', ['valid' => false]);
        }

        $retry = '/auth/verify?' . http_build_query(['token' => $token, 'id' => $id]);
        if (($guard = $this->guardCsrf($request, $retry)) !== null) {
            return $guard;
        }

        $isRequestingSession = PendingMagicLink::matches($id, $this->installationGeneration);
        $code = (string) $request->getBody('match_code', '');
        $needsCode = $this->confirmationNeedsCode($id);

        if ($needsCode && trim($code) === '') {
            $record = $this->authService->checkMagicLink($id, $token);
            if ($record === null) {
                return $this->render('auth/verify.html.twig', ['valid' => false]);
            }

            return $this->renderConfirmation(
                $id,
                $token,
                $record->createdAt,
                "Saisissez le code affiché sur l'écran où vous avez demandé la connexion."
            );
        }

        try {
            // The session that asked is signed in below, by this request:
            // the link is collected in the statement that confirms it, so
            // no poll — not even one that loaded this session before
            // login() renewed its id — can open a second session with it
            // (issue #1530).
            $verified = $this->authService->verifyMagicLink(
                $id,
                $token,
                $needsCode ? $code : null,
                $isRequestingSession
            );
        } catch (MagicLinkCodeMismatch $e) {
            if ($e->linkSpent) {
                return $this->render('auth/verify.html.twig', ['valid' => false, 'code_spent' => true]);
            }
            $record = $this->authService->checkMagicLink($id, $token);
            if ($record === null) {
                return $this->render('auth/verify.html.twig', ['valid' => false]);
            }

            return $this->renderConfirmation(
                $id,
                $token,
                $record->createdAt,
                'Ce code ne correspond pas. Vérifiez le code affiché sur '
                    . "l'écran où vous avez demandé la connexion."
            );
        }

        if ($verified === null) {
            return $this->render('auth/verify.html.twig', ['valid' => false]);
        }

        // A link asked for before the connexion renforcée was turned on, or
        // a role made it required since (D11): spent, and refused. Whoever
        // holds it read the mailbox, so this page may say why.
        if ($this->refusesMagicLink($verified->userAccountId, $verified->email)) {
            return $this->render('auth/verify.html.twig', ['valid' => false, 'strong_auth' => true]);
        }

        if ($isRequestingSession) {
            if (!$this->admit(
                $verified->userAccountId,
                $verified->email,
                LoginMethod::MagicLink,
                policyShown: $this->linkPolicyVersion($id)
            )) {
                return $this->render('auth/verify.html.twig', ['valid' => false, 'not_a_member' => true]);
            }
            // AND THE PENDING LINK IS LEFT ALONE, deliberately. On a phone
            // the mail's link opens in a new tab of the same browser, which
            // carries the same session cookie as the tab still showing
            // "En attente de confirmation…". Forgetting it here spent the
            // one thing that tab has: its next poll got `{confirmed: false}`
            // for ever, over a session that was already authenticated
            // (issue #263). pollMagicLink() forgets it, once the window
            // that asked has been told.
        } elseif (!$this->isMemberAuthorized($verified->email)) {
            // The page only: nobody is signed in here. The window that asked
            // is refused — and the refusal journaled, once — by the poll that
            // collects the link (admit()).
            return $this->render('auth/verify.html.twig', ['valid' => false, 'not_a_member' => true]);
        }

        return $this->render('auth/verify.html.twig', [
            'valid' => true,
            'confirmed' => true,
            'email' => $verified->email,
            // Drives what the page tells the visitor to do next: carry on
            // here, or go back to the window where they asked — which is
            // the one that is about to be identified.
            'signed_in_here' => $isRequestingSession,
            // Read, not spent: the tab polling for this link is in the
            // same session and is the one that consumes it.
            'continue_to' => $isRequestingSession
                ? (PasskeyOffer::isArmed() ? PasskeyOffer::PATH : LoginReturn::target())
                : '/',
            // The global was read before the sign-in this request may have
            // made: login() sent a new 30-day cookie and dropped the
            // installed application's extension (issue #2261).
            'push_recipient_expires_at' => AuthSession::isAuthenticated()
                ? SessionManager::cookieExpiresAt(
                    AuthSession::cookieIssuedAt(),
                    time(),
                    AuthSession::cookieExtendedAt()
                ) * 1000
                : 0,
        ]);
    }

    /**
     * Whether confirming this link takes the code the asking window shows.
     *
     * Any browser but the one that asked: yes (#1099). **And the one that
     * asked, when it is already signed in** (#1256): a signed-in session
     * asking for a link is reconfirming itself, which wins it a fresh
     * « connexion récente » window, and a copy of its cookie — a shared
     * computer, a stolen session — is exactly what that window must keep
     * out. The copy and the person share a browser, so « same browser » is
     * not evidence of anything here; the code on the asking screen is. The
     * single button stays for a session that asked while signed out, which
     * only collects, through its own poll, what it was about to be given.
     */
    private function confirmationNeedsCode(int $id): bool
    {
        return !PendingMagicLink::matches($id, $this->installationGeneration)
            || AuthSession::isAuthenticated();
    }

    /**
     * The page that asks for the confirmation: one button for a session that
     * asked while signed out, the code field for any other browser and for a
     * session that is already signed in.
     */
    private function renderConfirmation(
        int $id,
        string $token,
        \DateTimeImmutable $requestedAt,
        ?string $error = null
    ): Response {
        return $this->render('auth/verify.html.twig', [
            'valid' => true,
            'confirmed' => false,
            'token' => $token,
            'link_id' => $id,
            'needs_code' => $this->confirmationNeedsCode($id),
            'requested_at' => $requestedAt,
            'error' => $error,
        ]);
    }

    /**
     * GET /auth/poll/{id} — check if magic link has been confirmed (AJAX).
     *
     * @param array<string, string> $params
     */
    public function pollMagicLink(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);

        // The id is a sequential AUTO_INCREMENT integer, not a secret, so it
        // is never on its own enough to collect a session — only the session
        // that actually requested this link may poll it. Answering the
        // uniform "not confirmed yet" for every other id also keeps this
        // endpoint from confirming that some id exists or was clicked.
        // Nor is the session cookie: a copy of it would race the page that
        // asked for the link. Only that page holds the poll token
        // (PendingMagicLink, issue #1115); any other poller gets the same
        // uniform answer.
        $pollToken = $request->getServer(PendingMagicLink::POLL_TOKEN_HEADER);
        if (
            !PendingMagicLink::matches($id)
            || !PendingMagicLink::pollTokenMatches(is_string($pollToken) ? $pollToken : null)
        ) {
            return $this->json(['confirmed' => false]);
        }
        if (!PendingMagicLink::matches($id, $this->installationGeneration)) {
            PendingMagicLink::forget();
            return $this->json(['confirmed' => false, 'expired' => true]);
        }

        $confirmed = $this->authService->isMagicLinkConfirmed($id);

        if (!$confirmed) {
            return $this->json(['confirmed' => false]);
        }

        // If this device (Device A) is not yet authenticated, create the
        // session. It already is in the same-browser case — verifyMagicLink()
        // signed this very session in when the mail's link opened in another
        // tab of it — and then there is nothing left to do but say so, which
        // is what stops the "En attente de confirmation…" screen (issue #263).
        if (!AuthSession::isAuthenticated()) {
            // One session per confirmed link (issue #1530). A link confirmed
            // in the session that asked was collected there, by the button
            // that signed it in; any other is taken here, once, by a
            // conditional UPDATE. This request read its session when it
            // began, so it may hold a copy that is already gone — a poll
            // suspended while that button renewed the id. Losing the link
            // writes nothing: the page stops waiting, and a browser signed
            // in by the button is already signed in.
            $user = $this->authService->collectConfirmedLink($id);
            if ($user === null) {
                return $this->json(['confirmed' => true, 'redirect' => '/']);
            }
            // Read the session again, as stored, before writing an identity
            // into it: login() is the one writer that does not compare what
            // it overwrites (AuthSession::reopenedIdentity()), so the
            // pending link and the poll token are checked against what is
            // stored now rather than against this request's snapshot.
            if (!PendingMagicLink::stillPendingFor(
                $id,
                $this->installationGeneration,
                is_string($pollToken) ? $pollToken : null
            )) {
                return $this->json(['confirmed' => false]);
            }
            $this->admit($user->id, $user->email, LoginMethod::MagicLink, policyShown: $this->linkPolicyVersion($id));
        } else {
            // A signed-in session that asked for a link for its OWN account
            // — « confirmez votre identité » (issue #1115) — has just proved
            // it again, from wherever the link was opened. A link for some
            // other account changes nothing here: the session stays who it
            // was, and no fresher than it was.
            //
            // The poll that collects the link is the one that records the
            // reconfirmation (issue #1458). A link the session confirmed in
            // this very browser was collected by that button, which signed it
            // in through admit() and journaled it there: the stamp is renewed
            // as before, and nothing is written twice.
            $user = $this->authService->getUserForConfirmedLink($id);
            if ($user !== null && $user->id === AuthSession::getUserAccountId()) {
                if ($this->authService->collectConfirmedLink($id) !== null) {
                    $this->admit(
                        $user->id,
                        $user->email,
                        LoginMethod::MagicLink,
                        reconfirmation: true,
                        policyShown: $this->linkPolicyVersion($id)
                    );
                } elseif (!$this->refusesMagicLink($user->id, $user->email)) {
                    AuthSession::markAuthenticatedNow();
                }
            }
        }

        PendingMagicLink::forget();

        return $this->json([
            'confirmed' => true,
            'redirect' => AuthSession::isAuthenticated() ? $this->afterSignIn() : '/',
        ]);
    }

    /**
     * POST /login/password — authenticate with email + password (AJAX, JSON).
     *
     * @param array<string, string> $params
     */
    public function loginWithPassword(Request $request, array $params): Response
    {
        if ($this->passwordAuth === null) {
            return $this->json(['success' => false, 'error' => 'Méthode non disponible.']);
        }

        $body = json_decode((string) $request->getRawBody(), true);
        if (!is_array($body)) {
            return $this->json(['success' => false, 'error' => 'Données invalides.']);
        }

        // Validate CSRF
        $csrfToken = (string) ($body['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $policyShown = $this->acknowledgedPolicy($request, $body);
        if ($policyShown === null) {
            return $this->json(['success' => false, 'error' => self::POLICY_NOT_ACKNOWLEDGED]);
        }

        $email = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['success' => false, 'error' => 'Identifiants invalides.']);
        }

        if ($password === '') {
            return $this->json(['success' => false, 'error' => 'Identifiants invalides.']);
        }

        $result = $this->passwordAuth->attempt(['email' => $email, 'password' => $password]);

        if ($result['locked_seconds'] > 0) {
            return $this->json([
                'success' => false,
                'error' => 'Trop de tentatives.',
                'locked_seconds' => $result['locked_seconds'],
            ]);
        }

        if ($result['account'] === null) {
            return $this->json(['success' => false, 'error' => 'Identifiants invalides.']);
        }

        $account = $result['account'];

        // An account with an authenticator app is not signed in by its
        // password (issue #2261, D10): the session only remembers, for five
        // minutes and for this page, that the password was right. The answer
        // is sent only now, after a right password, so a wrong one never
        // reveals that the account has an app.
        if ($this->authenticatorApps?->isConfigured($account->id) === true) {
            $codeToken = PendingSecondFactor::remember(
                $account->id,
                $account->email,
                $this->installationGeneration,
                $policyShown,
                $result['credentials_read_at'] ?? null
            );

            return $this->json(['success' => false, 'code_required' => true, 'code_token' => $codeToken]);
        }

        $admitted = $this->admit(
            $account->id,
            $account->email,
            LoginMethod::Password,
            policyShown: $policyShown,
            credentialsReadAt: $result['credentials_read_at'] ?? null
        );
        if (!$admitted) {
            return $this->json(['success' => false, 'error' => 'Aucun membre actif n\'est associé à cette adresse '
                . 'email. Contactez un(e) responsable de l\'unité.']);
        }

        $this->rememberLoginMethod('password');

        return $this->json(['success' => true, 'redirect' => $this->afterSignIn()]);
    }

    /**
     * POST /login/password/code — the code of the authenticator app, after
     * a right password (issue #2261, JSON). The session is opened here, by
     * admit(), and only on a right code: the password alone opened nothing.
     *
     * The pending state must be this session's, carry the token the page
     * was handed, and be less than five minutes old
     * (Core\Security\PendingSecondFactor); otherwise the password is asked
     * again (`code_expired`). Each code is counted before it is compared,
     * and accepted once (Core\Security\AuthenticatorAppService).
     *
     * @param array<string, string> $params
     */
    public function loginWithCode(Request $request, array $params): Response
    {
        if ($this->authenticatorApps === null) {
            return $this->json(['success' => false, 'error' => 'Méthode non disponible.']);
        }

        $body = json_decode((string) $request->getRawBody(), true);
        if (!is_array($body)) {
            return $this->json(['success' => false, 'error' => 'Données invalides.']);
        }

        $csrfToken = (string) ($body['_csrf_token'] ?? '');
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $token = $body['code_token'] ?? null;
        $pending = PendingSecondFactor::find(is_string($token) ? $token : null, $this->installationGeneration);
        if ($pending === null) {
            return $this->json(['success' => false, 'code_expired' => true, 'error' => self::CODE_EXPIRED]);
        }

        $code = $body['code'] ?? '';
        $check = $this->authenticatorApps->verifyLoginCode(
            $pending['user_account_id'],
            is_string($code) ? $code : '',
            (string) $request->getServer('REMOTE_ADDR', '')
        );
        if ($check->isLocked()) {
            return $this->json([
                'success' => false,
                'error' => 'Trop de tentatives.',
                'locked_seconds' => $check->lockedSeconds,
            ]);
        }
        if (!$check->accepted) {
            return $this->json(['success' => false, 'error' => self::WRONG_CODE]);
        }

        PendingSecondFactor::forget();
        $admitted = $this->admit(
            $pending['user_account_id'],
            $pending['email'],
            LoginMethod::Password,
            policyShown: $pending['policy_shown'],
            credentialsReadAt: $pending['credentials_read_at']
        );
        if (!$admitted) {
            return $this->json(['success' => false, 'error' => 'Aucun membre actif n\'est associé à cette adresse '
                . 'email. Contactez un(e) responsable de l\'unité.']);
        }

        $this->rememberLoginMethod('password');

        return $this->json(['success' => true, 'redirect' => $this->afterSignIn()]);
    }

    /**
     * GET /login/passkey/options — get WebAuthn authentication options (AJAX, JSON).
     *
     * @param array<string, string> $params
     */
    public function passkeyOptions(Request $request, array $params): Response
    {
        if ($this->webAuthnService === null) {
            return $this->json(['error' => 'Méthode non disponible.'], 500);
        }

        // Before the challenge is written: past the ceiling the request
        // leaves nothing in the session (issue #2043).
        if ($this->passkeyThrottle !== null
            && !$this->passkeyThrottle->admitOptions((string) $request->getServer('REMOTE_ADDR', ''))) {
            return $this->json(['error' => PasskeyVerifyThrottle::REFUSAL_MESSAGE], 429);
        }

        $options = $this->webAuthnService->generateAuthenticationOptions();
        return $this->json($options);
    }

    /**
     * POST /login/passkey/verify — verify WebAuthn authentication (AJAX, JSON).
     *
     * @param array<string, string> $params
     */
    public function passkeyVerify(Request $request, array $params): Response
    {
        if ($this->webAuthnService === null) {
            return $this->json(['success' => false, 'error' => 'Méthode non disponible.']);
        }

        // **Asked before anything is read** (issue #1610): the flood this
        // limit exists for is made of bodies that cannot be read and of
        // answers to no challenge, and each of those writes a journal line
        // of its own. Past the ceiling the request reaches neither the
        // service nor its rejection line; the refusal is journaled once an
        // hour per source by the throttle itself.
        if ($this->passkeyThrottle !== null
            && !$this->passkeyThrottle->admit((string) $request->getServer('REMOTE_ADDR', ''))) {
            return $this->json(['success' => false, 'error' => PasskeyVerifyThrottle::REFUSAL_MESSAGE], 429);
        }

        // A body that cannot be read is a 400, never a 500 (issue #1131).
        $body = json_decode((string) $request->getRawBody(), true);
        if (!is_array($body)) {
            // Journaled like any other unreadable assertion (issue #1458),
            // without the body.
            $this->webAuthnService->recordUnreadableAssertion();

            return $this->json(['success' => false, 'error' => WebAuthnMalformedRequest::USER_MESSAGE], 400);
        }

        $policyShown = $this->acknowledgedPolicy($request, $body);
        if ($policyShown === null) {
            return $this->json(['success' => false, 'error' => self::POLICY_NOT_ACKNOWLEDGED]);
        }

        try {
            $account = $this->webAuthnService->verifyAuthentication($body);
        } catch (WebAuthnMalformedRequest) {
            return $this->json(['success' => false, 'error' => WebAuthnMalformedRequest::USER_MESSAGE], 400);
        } catch (WebAuthnChallengeExpired) {
            return $this->json(['success' => false, 'error' => WebAuthnChallengeExpired::USER_MESSAGE]);
        }

        if ($account === null) {
            return $this->json(['success' => false, 'error' => 'L\'authentification a échoué.']);
        }

        if (!$this->admit($account->id, $account->email, LoginMethod::Passkey, policyShown: $policyShown)) {
            return $this->json(['success' => false, 'error' => 'Aucun membre actif n\'est associé à cette adresse '
                . 'email. Contactez un(e) responsable de l\'unité.']);
        }

        $this->rememberLoginMethod('passkey');

        return $this->json(['success' => true, 'redirect' => $this->afterSignIn()]);
    }

    /**
     * POST /logout — destroy session, redirect to home.
     *
     * @param array<string, string> $params
     */
    public function logout(Request $request, array $params): Response
    {
        // Validate CSRF
        $csrfToken = (string) $request->getBody('_csrf_token', '');
        if (($guard = $this->guardCsrf($request, '/', $csrfToken)) !== null) {
            return $guard;
        }

        $this->forgetPushDevice($request);
        // Before the session is emptied: the line names the account.
        $this->temporaryMemberExitJournal?->record(
            TemporaryMemberExitJournal::CAUSE_LOGOUT,
            AuthSession::getUserAccountId()
        );
        AuthSession::logout();
        PendingMagicLink::forget();
        PendingSecondFactor::forget();
        PendingAuthenticatorEnrolment::forget();
        LoginReturn::forget();
        ScoutYearSession::clear();
        TemporaryMemberSession::clear();
        // The help assistant's conversation dies here too: it lives only
        // in the session (locked decision, ARCHITECTURE.md §8.87), and a
        // shared computer must not hand the next person the previous
        // one's questions.
        \Core\Help\Assistant\AssistantSession::clear();
        FlashMessage::set('success', 'Vous avez été déconnecté.');

        return $this->redirect('/');
    }

    /**
     * The device logging out stops receiving notifications (issue #1123).
     * public/assets/js/push-logout.js has just unsubscribed it in the
     * browser and put its endpoint in the form's `push_endpoint` field;
     * every row for that endpoint goes, whichever account it was
     * registered for. A missing or malformed field forgets nothing, and
     * nothing here can stand between the visitor and being logged out.
     */
    private function forgetPushDevice(Request $request): void
    {
        $endpoint = $request->getBody('push_endpoint', '');
        if ($this->notificationService === null || !is_string($endpoint) || $endpoint === '') {
            return;
        }

        try {
            $this->notificationService->forgetDevice($endpoint);
        } catch (\Throwable) {
            // A database hiccup costs a stale row the next send prunes
            // (404/410), never the logout itself.
        }
    }

    /**
     * **The one door every login goes through** (issue #1458): the
     * active-member gate, then the session, then the record of it — for the
     * magic link (its confirming button and its poll), the password and the
     * passkey alike. A credential proves who is asking; access is granted
     * here, so the `login_success` line and the last-login stamp the usage
     * statistics count (AuthService::recordLogin()) are written here and
     * nowhere else. A refusal writes `login_refused_no_active_member`
     * instead, and grants nothing. Each answers its visitor exactly as it
     * did before.
     *
     * $reconfirmation is a signed-in session proving itself again with a
     * magic link for its own account (« confirmez votre identité », issue
     * #1115): its identity stays, only its proof is renewed
     * (AuthSession::markAuthenticatedNow()). The password and the passkey
     * re-open the session through login() as any login does. A
     * reconfirmation whose session was signed out or renewed meanwhile
     * stamps nothing (markAuthenticatedNow() says so), and is recorded as
     * nothing.
     *
     * **The record is best-effort; the decision is not.** Once the session
     * is open the login stands: a journal or last-login write that fails is
     * reported to the PHP error log (the class only) and the visitor is
     * answered as usual — a sign-in never fails on a journal hiccup, and an
     * error page over a session that is in fact open would be worse than a
     * missing line. The refusal's line is best-effort in the same way.
     *
     * **The acknowledgement of the privacy policy is recorded here too**
     * (chantier RGPD, IT-06), when the session opens, for every method and
     * best-effort like the rest: $policyShown is the version the ticked box
     * carried — through the link's row for a magic link — and a stale one
     * blocks nothing; it is what the person read, and what is recorded.
     *
     * @return bool whether access was granted
     */
    private function admit(
        int $accountId,
        string $email,
        LoginMethod $method,
        bool $reconfirmation = false,
        ?string $policyShown = null,
        ?int $credentialsReadAt = null
    ): bool {
        if (!$this->isMemberAuthorized($email)) {
            $this->bestEffort(fn() => $this->authService->recordLoginRefused($accountId, $method), 'login refusal');

            return false;
        }
        if ($method === LoginMethod::MagicLink && $this->refusesMagicLink($accountId, $email)) {
            return false;
        }

        if ($reconfirmation) {
            if (!AuthSession::markAuthenticatedNow()) {
                return false;
            }
        } else {
            $role = $this->resolveRole($email, $accountId);
            AuthSession::login($accountId, $email, $role, $this->installationGeneration, $credentialsReadAt);
            $this->storeLinkedMembers($email);
            $this->armPasskeyOffer($accountId, $method);
        }

        $this->bestEffort(fn() => $this->authService->recordLogin($accountId, $method), 'login');
        $this->bestEffort(
            fn() => $this->privacyPolicy?->acknowledge($accountId, $email, $policyShown),
            'privacy policy acknowledgement'
        );

        return true;
    }

    /**
     * « Connectez-vous d'un geste » (issue #2261, decision D15): offered
     * after a sign-in by link or password — never by a key, which already
     * is one —, when passkeys are on, when this browser has not answered
     * (PasskeyOfferCookie), once the profile is complete, and never during a
     * session limited to « Protégez votre compte », whose assistant proposes
     * a key itself (D13, D14).
     * Whether the device can create one is asked by the page.
     */
    private function armPasskeyOffer(int $accountId, LoginMethod $method): void
    {
        PasskeyOffer::forget();
        if ($method === LoginMethod::Passkey || $this->webAuthnService === null) {
            return;
        }
        if (!PasskeyOfferCookie::allowsOffer(PasskeyOfferCookie::read(), time())) {
            return;
        }
        // Optional: a lookup that fails leaves the offer out, never the
        // sign-in that is already established.
        try {
            if ($this->strongAuth?->statusOf($accountId, Role::fromString(AuthSession::getRole()))->isIncomplete()) {
                return;
            }
            // The mandatory steps first (D15): an account that has not given
            // its name yet meets « Complétez votre profil », never this.
            $account = $this->authService->getUserById($accountId);
            if ($account !== null && !ProfileCompletionGate::isComplete($account)) {
                return;
            }
        } catch (\Throwable $error) {
            error_log('ScoutMagic: the passkey offer was left out after a failed lookup (' . $error::class . ').');
            return;
        }
        PasskeyOffer::arm();
    }

    /**
     * Where a sign-in goes next: the key's offer when it is due, else the
     * page asked for. A magic link's polling window that answers after the
     * link's own tab has shown the offer finds the target moved there: it
     * goes on to it too, unless a newer one was asked since (a
     * reconfirmation keeps the offer's state, so its target comes first).
     */
    private function afterSignIn(): string
    {
        if (PasskeyOffer::isArmed()) {
            return PasskeyOffer::PATH;
        }
        if (LoginReturn::target() !== '/') {
            return LoginReturn::consume();
        }

        return PasskeyOffer::keptTarget() ?? '/';
    }

    /**
     * Run a write whose failure must not change the answer: report the
     * failure to the PHP error log — a fixed sentence and the class, never
     * the message, which can carry an address — and carry on.
     */
    private function bestEffort(\Closure $write, string $what): void
    {
        try {
            $write();
        } catch (\Throwable $e) {
            error_log('ScoutMagic: the ' . $what . ' could not be recorded (' . $e::class . ').');
        }
    }

    /**
     * Whether a magic link may not sign this account in: the connexion
     * renforcée is on with both its pieces (StrongAuthStatus::isEnforced()).
     * On but incomplete, the link still opens a session — limited to
     * « Protégez votre compte » — or nobody could ever complete it.
     */
    private function refusesMagicLink(int $accountId, string $email): bool
    {
        if ($this->strongAuth === null) {
            return false;
        }

        return $this->strongAuth
            ->statusOf($accountId, Role::fromString($this->resolveRole($email, $accountId)))
            ->isEnforced();
    }

    /**
     * Resolve role using RoleResolver if available, fallback to is_super_admin check.
     *
     * The ladder below is deliberate, and the order of its rungs is a
     * security property rather than a style — see isMemberAuthorized(),
     * which walks the same one for the same reason.
     */
    private function resolveRole(string $email, ?int $userAccountId = null): string
    {
        if ($this->roleResolver !== null && $this->authorizationYearService !== null) {
            return $this->roleResolver->resolveAcrossYears(
                $email,
                $this->authorizationYearService->resolve()
            );
        }

        // A role system with no year SET still resolves, in the one year it
        // has. Falling through to the crude super-admin check here would
        // quietly downgrade a real chief to `identified`.
        if ($this->roleResolver !== null && $this->scoutYearResolver !== null) {
            return $this->roleResolver->resolve(
                $email,
                (int) $this->scoutYearResolver->getCurrentPublicYear()['id']
            );
        }

        // Fallback for cases without role resolver
        if ($userAccountId !== null) {
            $user = $this->authService->getUserById($userAccountId);
            return ($user !== null && $user->isSuperAdmin) ? 'superadmin' : 'identified';
        }

        return 'identified';
    }

    /**
     * Store linked member years in session.
     *
     * **One year, never the set** (see RoleResolver::getLinkedMemberYears()):
     * this is the list of member records the address reaches, and merging
     * two years of it would show the same child twice and offer a section
     * that no longer exists. The year is the one this person is actually
     * SERVED — their effective year — which under the transition rules is
     * the single year where they really have members. Resolving it against
     * the public year instead left the animateur recruited for the year
     * being prepared with an empty list on a site that had just let them in.
     *
     * The role has already been written to the session by the caller, so
     * getEffectiveYear() is asked with the role this login just granted.
     * The preview is passed as null rather than read from the session: a
     * login is not the moment to honour one, and clearing it is what
     * logging out already does.
     */
    private function storeLinkedMembers(string $email): void
    {
        if ($this->roleResolver !== null && $this->scoutYearResolver !== null) {
            $effective = $this->scoutYearResolver->getEffectiveYear(
                null,
                Role::fromString(AuthSession::getRole())
            );
            $linked = $this->roleResolver->getLinkedMemberYears($email, $effective->id);
            AuthSession::setLinkedMembers($linked);
        }
    }

    /**
     * The box « J'ai pris connaissance de la politique de protection des
     * données » is mandatory on every login submission, every method
     * (chantier RGPD, IT-06). $jsonBody is passed for the two methods whose
     * payload is raw JSON rather than a form body.
     *
     * @param array<string, mixed>|null $jsonBody
     * @return string|null null when the box was not ticked; otherwise what it
     *         carried — the version the page showed, or, from a page older
     *         than the versions, any other true value, which
     *         PrivacyPolicyService::acknowledgedVersion() reads as the
     *         version in force
     */
    private function acknowledgedPolicy(Request $request, ?array $jsonBody = null): ?string
    {
        $value = $jsonBody !== null ? ($jsonBody[self::POLICY_FIELD] ?? null) : $request->getBody(self::POLICY_FIELD);
        if ($value === true || $value === 1) {
            return '1';
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' || $value === '0' || $value === 'false' ? null : $value;
    }

    /** The version the login page shows, or null when it cannot be read — the box then carries « 1 ». */
    private function shownPolicyVersion(): ?string
    {
        try {
            return $this->privacyPolicy?->current()->version;
        } catch (\Throwable $e) {
            error_log('ScoutMagic: the privacy policy version could not be read (' . $e::class . ').');

            return null;
        }
    }

    /** The version that travelled in the magic link's row; null when it cannot be read. */
    private function linkPolicyVersion(int $id): ?string
    {
        try {
            return $this->authService->policyVersionOfLink($id);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Module addendum: a user_accounts row alone (password/passkey/magic
     * link) is not sufficient — the email must also match a real member,
     * unless the account is a super-admin. Degrades to "allow" when no
     * role/member system is configured (mirrors resolveRole()'s own
     * fallback), since there's nothing to check against.
     *
     * **`$roleResolver === null` is the whole of that condition, and
     * widening it is how this gate gets switched off by accident.** It is
     * the one dependency whose absence really means "this installation has
     * no role/member system"; a missing YEAR source means only that the
     * question must be asked in one year instead of a set, and the gate
     * still has to be asked. Keying the fail-open on the year source
     * instead would hand a free pass to any composition that omits an
     * optional constructor argument — and this gate is also where a
     * DEACTIVATED account is refused (`RoleResolver::
     * isEmailAuthorizedToLogin*()` checks `is_active` before the
     * super-admin short-circuit), so the pass would be wider than it
     * looks.
     */
    private function isMemberAuthorized(string $email): bool
    {
        if ($this->roleResolver === null) {
            return true;
        }

        if ($this->authorizationYearService !== null) {
            return $this->roleResolver->isEmailAuthorizedToLoginAcrossYears(
                $email,
                $this->authorizationYearService->resolve()
            );
        }

        if ($this->scoutYearResolver !== null) {
            return $this->roleResolver->isEmailAuthorizedToLogin(
                $email,
                (int) $this->scoutYearResolver->getCurrentPublicYear()['id']
            );
        }

        return true;
    }

    /**
     * Best-effort — never blocks a login over this (see
     * Core\Security\LastLoginMethodCookie).
     */
    private function rememberLoginMethod(string $method): void
    {
        if ($this->cookieConsentService !== null) {
            LastLoginMethodCookie::remember($method, $this->cookieConsentService);
        }
    }
}
