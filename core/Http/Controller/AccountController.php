<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\GettingStarted\GettingStartedRepository;
use Core\Help\Discovery\SeenTopicRepository;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Member\AccountSecondaryEmailService;
use Core\Member\TemporaryMemberExitJournal;
use Core\Member\TemporaryMemberSession;
use Core\Notification\NotificationService;
use Core\Photo\AccountPhotoService;
use Core\Security\AccountAccessRevoker;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\PasswordAuthMethod;
use Core\Security\PasswordPolicy;
use Core\Security\Role;
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthStatus;
use Core\Security\ProfileCompletionGate;
use Core\Security\PasskeyOfferCookie;
use Core\Security\RecentAuthentication;
use Core\Security\UserAccount;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnChallengeExpired;
use Core\Security\WebAuthnCredentialRepository;
use Core\Security\WebAuthnMalformedRequest;
use Core\Security\WebAuthnService;
use Core\Signature\PersonalSignatureService;
use Twig\Environment;

class AccountController extends AbstractController
{
    private ?TemporaryMemberExitJournal $temporaryMemberExitJournal = null;

    public function setTemporaryMemberExitJournal(TemporaryMemberExitJournal $exitJournal): void
    {
        $this->temporaryMemberExitJournal = $exitJournal;
    }

    private ?AuthenticatorAppService $authenticatorApps = null;

    private ?StrongAuthPolicy $strongAuth = null;

    /**
     * The « Application d'authentification » card (issue #2261). Unset,
     * the card is not shown.
     */
    public function setAuthenticatorApps(AuthenticatorAppService $authenticatorApps): void
    {
        $this->authenticatorApps = $authenticatorApps;
    }

    /**
     * The « Connexion renforcée » card (issue #2261, D19). Unset, the card
     * is not shown.
     */
    public function setStrongAuth(StrongAuthPolicy $strongAuth): void
    {
        $this->strongAuth = $strongAuth;
    }

    public function __construct(
        protected Environment $twig,
        private UserAccountRepository $userAccountRepo,
        private WebAuthnCredentialRepository $webAuthnCredentialRepo,
        private WebAuthnService $webAuthnService,
        // Trailing and optional, like every other late collaborator in
        // this codebase: with none, the page simply never offers to
        // remove a photo and the avatar draws initials.
        private ?AccountPhotoService $accountPhotoService = null,
        // Same rule: with none, « Revoir les astuces » is simply not
        // offered. The reset itself lives on
        // Core\Http\Controller\HelpDiscoveryController — this page only
        // needs to know whether there is anything to reset.
        private ?SeenTopicRepository $seenHelpTopics = null,
        // Same rule: with none, the « Ma signature » card is not offered.
        // Only whether there is one, and since when — never the image,
        // since this page is cached for offline reading (issue #926).
        private ?PersonalSignatureService $personalSignatures = null,
        // Same rule: with none, a password or passkey changes in silence,
        // as it did before issue #1115. Production always wires it — it is
        // what tells the holder that a stolen session just gave itself a
        // way back in.
        private ?AccountSecurityAlertService $securityAlerts = null,
        // Same rule: with none, « Déconnecter partout » still ends every
        // session but leaves passkeys and devices in place. Production
        // always wires it (issue #1115).
        private ?AccountAccessRevoker $accessRevoker = null,
        // Same rule: with none, « Déconnecter partout » lists no secondary
        // address and the page no notification device (issue #1531).
        private ?AccountSecondaryEmailService $secondaryEmails = null,
        private ?NotificationService $notifications = null,
        // Same rule: with none, « Revoir les astuces » counts the tips
        // alone (#1829) — the « Bien démarrer » card has nothing to give
        // back as far as this page knows.
        private ?GettingStartedRepository $gettingStarted = null,
        // Same rule: with none, the current password is checked without a
        // limit, as before issue #1536. Production always wires it — it is
        // what holds the check to the login's throttler.
        private ?PasswordAuthMethod $passwordAuth = null,
        // Trailing and optional: without it the calendar page is not linked.
        private bool $calendarEnabled = false
    ) {
    }

    /**
     * The « Mon compte » sub-pages (issue #2261, decision D18), each the
     * address a form on it comes back to. /account/signature and
     * /account/devices, the other two, have controllers of their own.
     */
    public const PROFILE_PAGE = '/account';
    public const SECURITY_PAGE = '/account/security';
    public const NOTIFICATIONS_PAGE = '/account/notifications';
    public const PREFERENCES_PAGE = '/account/preferences';

    /**
     * GET /account — « Mon compte › Profil »: the photo and the name.
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $account = $this->sessionAccount();
        if ($account === null) {
            return $this->redirect('/login');
        }

        return $this->renderPage('account/index.html.twig', $account->id, [
            'account' => $account,
            // Only to decide whether "Retirer la photo" is offered — the
            // avatar itself resolves the photo on its own
            // (person_avatar(), Core\View\TwigFactory).
            'has_account_photo' => $this->accountPhotoService?->resolveFileId($account->id) !== null,
        ]);
    }

    /**
     * GET /account/security — « Mon compte › Sécurité »: the password, the
     * passkeys and « Déconnecter partout », in decision D19's order.
     *
     * @param array<string, string> $params
     */
    public function security(Request $request, array $params): Response
    {
        $account = $this->sessionAccount();
        if ($account === null) {
            return $this->redirect('/login');
        }

        return $this->renderPage('account/security.html.twig', $account->id, [
            'has_password' => $this->userAccountRepo->hasPassword($account->id),
            'calendar_enabled' => $this->calendarEnabled,
            'passkeys' => $this->webAuthnCredentialRepo->findByUserAccountId($account->id),
            'password_changed_at' => $account->passwordChangedAt,
            // Issue #1531: the secondary addresses on the member records
            // this account reaches — a lasting access the holder could not
            // see anywhere before, beside « Déconnecter partout ».
            'secondary_emails' => $this->secondaryEmails?->listForAccount($account->email) ?? [],
            // Issue #2261: its dates only, never its secret.
            'authenticator_app_available' => $this->authenticatorApps !== null,
            'authenticator_app' => $this->authenticatorApps?->find($account->id),
        ] + $this->strongAuthContext($account->id));
    }

    /**
     * GET /account/notifications — « Mon compte › Notifications »: where
     * to choose what is received, this browser's push switch, and the
     * devices the server sends to.
     *
     * @param array<string, string> $params
     */
    public function notifications(Request $request, array $params): Response
    {
        $account = $this->sessionAccount();
        if ($account === null) {
            return $this->redirect('/login');
        }

        return $this->renderPage('account/notifications.html.twig', $account->id, [
            // Issue #1531: every device that receives this account's
            // notifications, not only this one.
            'push_devices' => $this->notifications?->devicesOf($account->id) ?? [],
        ]);
    }

    /**
     * GET /account/preferences — « Mon compte › Préférences »: the tips and
     * the cookie choice.
     *
     * @param array<string, string> $params
     */
    public function preferences(Request $request, array $params): Response
    {
        $account = $this->sessionAccount();
        if ($account === null) {
            return $this->redirect('/login');
        }

        return $this->renderPage('account/preferences.html.twig', $account->id, [
            // Only to decide whether « Revoir les astuces » is offered
            // at all (ARCHITECTURE.md §8.95) — a button proposing to undo
            // nothing is a button that reads as broken.
            'discovery_tips_seen' => $this->seenHelpTopics?->countSeen($account->id) ?? 0,
            // And whether the « Bien démarrer » card has something to give
            // back — hidden, or a step settled by hand (#1829): the same
            // button resets both, so either one is reason to offer it.
            'getting_started_resettable' => $this->gettingStarted?->hasAnythingToReset($account->id) ?? false,
        ]);
    }

    private function sessionAccount(): ?UserAccount
    {
        $userId = AuthSession::getUserAccountId();

        return $userId === null ? null : $this->userAccountRepo->findById($userId);
    }

    /**
     * The switch's state for the session's own account and current role,
     * and the sentence under it when the role requires it (D8).
     *
     * @return array{strong_auth: StrongAuthStatus|null, strong_auth_reason: string|null}
     */
    private function strongAuthContext(int $userAccountId): array
    {
        $status = $this->strongAuth?->statusOf($userAccountId, Role::fromString(AuthSession::getRole()));

        return [
            'strong_auth' => $status,
            'strong_auth_reason' => $status?->requiredBy !== null
                ? StrongAuthPolicy::requirementReason($status->requiredBy)
                : null,
        ];
    }

    /**
     * Renders one sub-page with what account/_header.html.twig needs to
     * draw the rail: whether the « Signature » tab is offered. Only whether
     * there is one — never the image, since /account is cached for offline
     * reading (issue #926).
     *
     * @param array<string, mixed> $context
     */
    private function renderPage(string $template, int $userId, array $context): Response
    {
        $shared = ['account_has_signature' => $this->personalSignatures?->has($userId) ?? false];

        return $this->render($template, $context + $shared);
    }

    /**
     * POST /account/push-devices/delete — stop sending notifications to
     * one of the account's devices (issue #1531). The device is named by
     * its id among the account's own; any other id removes nothing.
     *
     * Not gated on a recent login: it only takes access away.
     *
     * @param array<string, string> $params
     */
    public function removePushDevice(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, self::NOTIFICATIONS_PAGE)) !== null) {
            return $guard;
        }

        $removed = $this->notifications?->removeDevice($userId, (int) $request->getBody('id', '0')) ?? false;
        FlashMessage::set(
            $removed ? 'success' : 'error',
            $removed
                ? 'Cet appareil ne recevra plus vos notifications.'
                : 'Cet appareil n\'est plus enregistré pour vos notifications.'
        );

        return $this->redirect(self::NOTIFICATIONS_PAGE);
    }

    /**
     * POST /account/secondary-emails/delete — remove a secondary address
     * from one of the member records this account reaches (issue #1531),
     * the same removal as on the member's own page. Only an address
     * AccountSecondaryEmailService lists for this account can go.
     *
     * Not gated on a recent login: it only takes access away.
     *
     * @param array<string, string> $params
     */
    public function removeSecondaryEmail(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        if ($userId === null || $email === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, self::SECURITY_PAGE)) !== null) {
            return $guard;
        }

        $removed = $this->secondaryEmails?->removeForAccount(
            $email,
            [(int) $request->getBody('member_email_id', '0')],
            $userId
        ) ?? 0;
        FlashMessage::set(
            $removed > 0 ? 'success' : 'error',
            $removed > 0
                ? 'Adresse retirée : elle ne permet plus de se connecter pour ce membre.'
                : 'Cette adresse n\'est plus sur vos fiches.'
        );

        return $this->redirect(self::SECURITY_PAGE);
    }

    /**
     * POST /account/photo/delete — remove my own account photo.
     *
     * Scoped to the session's own account and nothing else: there is no
     * id in the request to get wrong, and no page anywhere that removes
     * somebody else's (Controller\UploadController applies the same rule
     * to setting one).
     *
     * @param array<string, string> $params
     */
    public function deletePhoto(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, self::PROFILE_PAGE)) !== null) {
            return $guard;
        }

        $this->accountPhotoService?->removePhoto($userId);
        FlashMessage::set('success', 'Photo retirée.');

        return $this->redirect(self::PROFILE_PAGE);
    }

    /**
     * POST /account/profile — update name and surname.
     *
     * Both are mandatory now, so this refuses to empty either one rather
     * than storing NULL: the name is what the site proposes as the
     * signatory of an official document (specifications.md §44), and an
     * account that could blank it would meet Core\Security\
     * ProfileCompletionGate's screen on its very next click anyway.
     *
     * @param array<string, string> $params
     */
    public function updateProfile(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, self::PROFILE_PAGE)) !== null) {
            return $guard;
        }

        $firstName = trim((string) $request->getBody('first_name', ''));
        $lastName = trim((string) $request->getBody('last_name', ''));

        if ($firstName === '' || $lastName === '') {
            FlashMessage::set('error', 'Votre prénom et votre nom sont obligatoires.');
            return $this->redirect(self::PROFILE_PAGE);
        }

        $this->userAccountRepo->updateProfile($userId, $firstName, $lastName);

        FlashMessage::set('success', 'Profil mis à jour.');
        return $this->redirect(self::PROFILE_PAGE);
    }

    /**
     * GET /account/complete-profile — the interstitial screen an identified
     * account meets while its first or last name is missing.
     *
     * Rendered rather than redirected-to from nowhere: Core\Security\
     * ProfileCompletionGate sends every other route here, so this action is
     * the one place the screen exists. A profile that is already complete
     * has nothing to answer and goes to the home page — otherwise a
     * bookmarked URL would be a dead end.
     *
     * @param array<string, string> $params
     */
    public function completeProfile(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        $account = $this->userAccountRepo->findById($userId);
        if ($account === null) {
            return $this->redirect('/login');
        }

        if (ProfileCompletionGate::isComplete($account)) {
            return $this->redirect('/');
        }

        return $this->renderCompleteProfile($account->firstName ?? '', $account->lastName ?? '', null);
    }

    /**
     * POST /account/complete-profile — save the two names and let the
     * session through.
     *
     * A refusal re-renders the same screen with what was typed and a
     * sentence saying what is missing, never a redirect: there is nowhere
     * to redirect to that is not this screen, and a round trip through the
     * gate would lose the other field.
     *
     * @param array<string, string> $params
     */
    public function saveCompleteProfile(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, ProfileCompletionGate::PATH)) !== null) {
            return $guard;
        }

        $firstName = trim((string) $request->getBody('first_name', ''));
        $lastName = trim((string) $request->getBody('last_name', ''));

        if ($firstName === '' || $lastName === '') {
            return $this->renderCompleteProfile(
                $firstName,
                $lastName,
                'Indiquez votre prénom et votre nom pour continuer.'
            );
        }

        $this->userAccountRepo->updateProfile($userId, $firstName, $lastName);

        FlashMessage::set('success', 'Merci, votre profil est complet.');
        return $this->redirect('/');
    }

    private function renderCompleteProfile(string $firstName, string $lastName, ?string $error): Response
    {
        return $this->render('account/complete_profile.html.twig', [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'submit_error' => $error,
        ]);
    }

    /**
     * POST /account/password — set or change password.
     *
     * @param array<string, string> $params
     */
    public function updatePassword(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, self::SECURITY_PAGE)) !== null) {
            return $guard;
        }

        $hasPassword = $this->userAccountRepo->hasPassword($userId);

        // A FIRST password is a new way in that proves nothing by itself,
        // so it needs a recent login (issue #1115). A change is not gated:
        // the current password it checks below is that proof.
        if (!$hasPassword && !RecentAuthentication::isRecent()) {
            return $this->redirect(RecentAuthentication::loginUrl(self::SECURITY_PAGE));
        }

        $currentPassword = (string) $request->getBody('current_password', '');
        $newPassword = (string) $request->getBody('new_password', '');
        $confirmPassword = (string) $request->getBody('confirm_password', '');

        // The new password is checked first (issue #1536): checked after the
        // current one, its own refusal told a guesser that the current
        // password they tried was right, without changing anything.
        if (!PasswordPolicy::isValid($newPassword)) {
            FlashMessage::set('error', 'Le mot de passe ne respecte pas les critères de sécurité requis.');
            return $this->redirect(self::SECURITY_PAGE);
        }

        if ($newPassword !== $confirmPassword) {
            FlashMessage::set('error', 'Les mots de passe ne correspondent pas.');
            return $this->redirect(self::SECURITY_PAGE);
        }

        if ($hasPassword && ($refusal = $this->refuseCurrentPassword($userId, $currentPassword)) !== null) {
            FlashMessage::set('error', $refusal);
            return $this->redirect(self::SECURITY_PAGE);
        }

        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        // Revokes every session for this account (see updatePasswordHash())...
        // unless THIS session was revoked while the request was running —
        // « Déconnecter partout » from another tab — in which case the write
        // is refused: a password must not survive a sign-out everywhere that
        // ran first (review of #1374).
        $stampedAt = $this->userAccountRepo->updatePasswordHashFromSession($userId, $hash, AuthSession::getIssuedAt());
        if ($stampedAt === null) {
            $this->endTemporaryMember(TemporaryMemberExitJournal::CAUSE_SESSION_REVOKED);
            AuthSession::logout();
            FlashMessage::set(
                'error',
                'Votre session a été fermée pendant cette opération : le mot de passe n\'a pas été modifié. '
                    . 'Reconnectez-vous avec le lien envoyé par e-mail.'
            );
            return $this->redirect('/login');
        }
        // ...including this one, so re-stamp the tab the member is actually
        // using: they stay signed in here, everywhere else is signed out.
        // At the write's own stamp, not at « now »: a sign-out everywhere that
        // ran in between must still revoke this tab (review of #1374).
        AuthSession::refreshIssuedAt($stampedAt);
        // Typing the current password is as good a proof as a login; setting
        // a first one is not, and leaves the last login's time where it was.
        if ($hasPassword) {
            AuthSession::markAuthenticatedNow();
        }

        $this->securityAlerts?->report(
            $userId,
            $hasPassword ? AccountSecurityChange::PasswordChanged : AccountSecurityChange::PasswordSet
        );

        FlashMessage::set('success', $hasPassword ? 'Mot de passe mis à jour.' : 'Mot de passe défini.');
        return $this->redirect(self::SECURITY_PAGE);
    }

    /**
     * Why the current password typed on « Mon compte » is refused, or null
     * when it is right. Through the login's throttler when it is wired
     * (issue #1536), with the login form's own words on a lockout.
     */
    private function refuseCurrentPassword(int $userId, string $currentPassword): ?string
    {
        $wrong = 'Le mot de passe actuel est incorrect.';
        $account = $this->userAccountRepo->findById($userId);
        if ($account === null) {
            return $wrong;
        }

        if ($this->passwordAuth === null) {
            return $account->passwordHash !== null && password_verify($currentPassword, $account->passwordHash)
                ? null
                : $wrong;
        }

        $result = $this->passwordAuth->verifyCurrentPassword($account, $currentPassword);
        if ($result['locked_seconds'] > 0) {
            return 'Trop de tentatives. Réessayez dans ' . (int) ceil($result['locked_seconds'] / 60) . ' minute(s).';
        }

        return $result['verified'] ? null : $wrong;
    }

    /**
     * GET /account/passkey/register-options — get WebAuthn registration options (AJAX).
     *
     * @param array<string, string> $params
     */
    public function passkeyRegisterOptions(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();

        if ($userId === null || $email === null) {
            return $this->json(['error' => 'Non authentifié.'], 401);
        }

        // A new passkey is a new way in: a recent login first (issue #1115).
        // Gated here too, since this is what starts the ceremony.
        if (!RecentAuthentication::isRecent()) {
            return $this->json(RecentAuthentication::jsonRefusal(self::SECURITY_PAGE), 403);
        }

        $options = $this->webAuthnService->generateRegistrationOptions($userId, $email);
        return $this->json($options);
    }

    /**
     * POST /account/passkey/register — complete passkey registration (AJAX).
     *
     * @param array<string, string> $params
     */
    public function passkeyRegister(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->json(['error' => 'Non authentifié.'], 401);
        }

        // Checked again, not trusted from the options request: the ceremony
        // may have started a minute before the window closed.
        if (!RecentAuthentication::isRecent()) {
            return $this->json(RecentAuthentication::jsonRefusal(self::SECURITY_PAGE), 403);
        }

        // A body that cannot be read is a 400, never a 500 (issue #1131).
        $body = json_decode((string) $request->getRawBody(), true);
        if (!is_array($body)) {
            return $this->malformedPasskeyRequest();
        }

        // CSRF: the client sends the token in the X-CSRF-Token header (fallback to body).
        $bodyToken = is_string($body['_csrf_token'] ?? null) ? $body['_csrf_token'] : '';
        $csrfToken = (string) ($request->getServer('HTTP_X_CSRF_TOKEN', '') ?: $bodyToken);
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $deviceLabel = $body['device_label'] ?? '';
        if (!is_string($deviceLabel)) {
            return $this->malformedPasskeyRequest();
        }
        // The name is required (#2110), here as in both forms: it is how the
        // holder tells a key they did not add from their own.
        // Something must show: a letter, a digit, a sign or a symbol. Spaces
        // and zero-width characters alone would list the key as nothing.
        if (preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $deviceLabel) !== 1) {
            return $this->json(['success' => false, 'error' => 'Donnez un nom à cette clé.'], 400);
        }
        $deviceLabel = trim($deviceLabel);

        try {
            $credentialId = $this->webAuthnService->verifyRegistration($userId, $body, $deviceLabel);
        } catch (WebAuthnMalformedRequest) {
            return $this->malformedPasskeyRequest();
        } catch (WebAuthnChallengeExpired) {
            return $this->json(['success' => false, 'error' => WebAuthnChallengeExpired::USER_MESSAGE]);
        } catch (\RuntimeException $e) {
            return $this->json(['success' => false, 'error' => 'L\'enregistrement a échoué.']);
        }

        $this->securityAlerts?->report($userId, AccountSecurityChange::PasskeyAdded, $credentialId, $deviceLabel);
        // A key was made from this browser, whichever surface asked: neither
        // the offer after sign-in nor the assistant's first step proposes
        // one here again (issue #2261, D13, D15).
        PasskeyOfferCookie::markKeyCreated();

        return $this->json(['success' => true]);
    }

    private function malformedPasskeyRequest(): Response
    {
        return $this->json(['success' => false, 'error' => WebAuthnMalformedRequest::USER_MESSAGE], 400);
    }

    /**
     * POST /account/sign-out-everywhere — « Déconnecter partout » (issues
     * #1115 and #1257): every session of the account ends, this one
     * included, every passkey is removed, every device credential revoked,
     * every notification device removed (issue #1531) **and the password
     * taken away**, in one gesture.
     *
     * The secondary addresses on the account's member records are NOT
     * removed (issue #1531): they are often the other parent's. The card
     * lists them above the button, each with its own « Retirer »
     * (removeSecondaryEmail()), so the holder removes what they do not
     * recognise before signing out. What a holder does
     * on an alert about an access they did not add.
     *
     * The password goes because it is one of those accesses: the alert
     * « un mot de passe a été défini sur votre compte » is exactly the case
     * where an attacker chose it, and a gesture that kept it let him sign
     * straight back in. Nobody is locked out — the e-mail login link always
     * works, and the holder can set a new password once back in.
     *
     * **What is kept is named, never what is removed** — the rule of
     * Core\Security\AccountAccessRevoker. The form's `keep_password` box,
     * unticked by default, is the one way to keep it; a request that names
     * nothing (no JavaScript, a tampered form) removes it, the safe answer.
     *
     * Deliberately not gated on a recent login
     * (Core\Security\RecentAuthentication): it only ever takes access
     * away, and an attacker running it achieves nothing the holder cannot
     * undo by signing back in with the e-mail link.
     *
     * @param array<string, string> $params
     */
    public function signOutEverywhere(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->redirect('/login');
        }

        if (($guard = $this->guardCsrf($request, self::SECURITY_PAGE)) !== null) {
            return $guard;
        }

        $keepPassword = (string) $request->getBody('keep_password', '') === '1';
        // Sessions first, password second: another session of the account that
        // is setting a password right now either wrote it before this stamp —
        // and the removal below finds it — or is refused by it
        // (UserAccountRepository::updatePasswordHashFromSession()). Reading
        // « has a password? » first and removing afterwards left a window in
        // which a password written in between survived (review of #1374).
        $this->userAccountRepo->revokeSessions($userId);
        $removePassword = !$keepPassword && $this->userAccountRepo->clearPassword($userId);

        $this->accessRevoker?->revoke(
            $userId,
            [],
            [],
            AccountAccessRevoker::REASON_SIGN_OUT_EVERYWHERE,
            $userId,
            $removePassword
        );
        // Issue #2261: an authenticator app and a connexion renforcée turned
        // on by an intruder would otherwise outlive the gesture — the holder
        // back with the e-mail link would pair a new password with the
        // intruder's app. Both go; a requirement of the unit stays, by role.
        $this->strongAuth?->retire($userId);
        $this->userAccountRepo->revokeSessions($userId);
        $this->endTemporaryMember(TemporaryMemberExitJournal::CAUSE_SIGN_OUT_EVERYWHERE);
        AuthSession::logout();

        FlashMessage::set(
            'success',
            'Déconnexion partout effectuée : sessions fermées, clés numériques retirées'
                . ($removePassword ? ', mot de passe retiré' : '')
                . ($this->strongAuth !== null ? ', application d\'authentification retirée' : '')
                . ', appareils synchronisés et appareils de notification déconnectés. '
                . 'Le lien de votre calendrier personnel reste valable : renouvelez-le depuis la page '
                . 'Calendrier. '
                . 'Reconnectez-vous avec le lien envoyé par e-mail'
                . ($removePassword ? ' (vous pourrez ensuite définir un nouveau mot de passe)' : '')
                . '.'
        );

        return $this->redirect('/login');
    }

    /**
     * POST /account/passkey/delete — remove a passkey (AJAX).
     *
     * @param array<string, string> $params
     */
    public function passkeyDelete(Request $request, array $params): Response
    {
        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->json(['error' => 'Non authentifié.'], 401);
        }

        $body = json_decode((string) $request->getRawBody(), true);
        if (!is_array($body)) {
            return $this->json(['success' => false, 'error' => 'Données invalides.']);
        }

        // CSRF: the client sends the token in the X-CSRF-Token header (fallback to body).
        $csrfToken = (string) ($request->getServer('HTTP_X_CSRF_TOKEN', '') ?: ($body['_csrf_token'] ?? ''));
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $id = (int) ($body['id'] ?? 0);

        if ($id === 0) {
            return $this->json(['success' => false, 'error' => 'ID invalide.']);
        }

        // Verify the credential belongs to this user
        $credentials = $this->webAuthnCredentialRepo->findByUserAccountId($userId);
        $found = null;
        foreach ($credentials as $cred) {
            if ((int) $cred['id'] === $id) {
                $found = $cred;
                break;
            }
        }

        if ($found === null) {
            return $this->json(['success' => false, 'error' => 'Clé introuvable.']);
        }

        $this->webAuthnCredentialRepo->delete($id);

        $this->securityAlerts?->report(
            $userId,
            AccountSecurityChange::PasskeyRemoved,
            $id,
            (string) ($found['device_label'] ?? '')
        );

        return $this->json(['success' => true]);
    }

    /**
     * A session this controller is about to end takes the temporary member
     * (ARCHITECTURE.md §8.42) with it: journaled while the account is still
     * known, then dropped — AuthSession::logout() leaves it in the session,
     * where the next sign-in would find it again (issue #1932).
     */
    private function endTemporaryMember(string $cause): void
    {
        $this->temporaryMemberExitJournal?->record($cause, AuthSession::getUserAccountId());
        TemporaryMemberSession::clear();
    }
}
