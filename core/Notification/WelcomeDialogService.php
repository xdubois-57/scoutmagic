<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Security\PasskeyInvitationRepository;
use Core\Security\WebAuthnCredentialRepository;

/**
 * Which proposals of « Bienvenue dans votre application ! » — the welcome
 * dialog the installed application offers (ARCHITECTURE.md §8.111, #1810)
 * — may be put in a page at all.
 *
 * **The server decides which markup ships; the browser decides whether it
 * opens.** Everything this class can see is account-shaped — is somebody
 * signed in, did they already refuse, does the account already have a
 * digital key, is Web Push configured at all — and none of it answers the
 * question the feature is actually about: *is this page being read inside
 * the installed application?* `display-mode: standalone` is a media query
 * and a per-device fact, so only `public/assets/js/welcome-dialog.js` can
 * answer it, and it also drops a proposal this device cannot carry out.
 *
 * Two proposals, decided separately and never one on behalf of the other
 * (#1810): configuring a key is neither an acceptance nor a refusal of the
 * notifications, and the reverse.
 *
 * - **Notifications push**: a VAPID key pair is configured and the account
 *   never answered « Plus tard » to them.
 * - **Connexion simplifiée** (a passkey): the account has NO key yet, never
 *   answered « Plus tard » to this proposal, and signed in less than ten
 *   minutes ago. The count is the maintainer's rule: a key count does not
 *   prove a key is usable on this device (passkeys sync), and the site
 *   does not pretend to know — it encourages the account's FIRST key and
 *   leaves the next ones to « Mon compte ». The recent sign-in is because
 *   registering a key requires one (`RecentAuthentication`, issue #1115):
 *   offering the button outside that window would send the reader through
 *   a re-authentication the dialog has no business starting. Outside it
 *   the proposal is simply not shown and nothing is recorded — the next
 *   sign-in brings it back.
 *
 * There is deliberately no « welcome seen » marker. The dialog comes back
 * for as long as one proposal is eligible and undecided, which is what
 * covers accounts that existed long before the dialog did; an answer —
 * any close — records the refusal of what was presented and not
 * configured, and that is what stops it.
 *
 * No unit-wide switch, unlike « Le saviez-vous ? » (§8.95): a tip comes
 * back at every interval forever, which is what a switch exists to stop;
 * each proposal here is answered once per account.
 */
class WelcomeDialogService
{
    /**
     * Pages the dialog never ships on, as path prefixes — the whole path,
     * or the whole path plus a `/` and more.
     *
     * `/account` is the one that is not about the request being unsuitable:
     * the « Clés numériques » and « Notifications push » controls the
     * dialog talks about are ON that page, and a modal backdrop over it
     * would cover the controls it is sending the reader to. The others are
     * §8.95's reasons unchanged — `/api/` answers JSON to a script with no
     * dialog to draw, `/cookies` is a page where consent is given or
     * withdrawn and carries nothing on top of it, `/login` is somebody not
     * signed in yet, and the offline page is somebody with no network,
     * where neither proposal can succeed.
     *
     * @var string[]
     */
    // `/connexion/cle-numerique` proposes the same key itself (issue #2261, D15).
    private const NEVER_ON = ['/account', '/api', '/connexion/cle-numerique', '/cookies', '/login', '/offline'];

    public function __construct(
        private readonly PushInvitationRepository $pushInvitations,
        private readonly PasskeyInvitationRepository $passkeyInvitations,
        private readonly WebAuthnCredentialRepository $passkeys,
        private readonly string $vapidPublicKey,
    ) {
    }

    /**
     * Which proposals this request's page carries.
     *
     * Cheapest first, and deliberately: this runs on every request of the
     * site, and every gate but the last two answers "nothing" without
     * touching the database at all.
     *
     * @param bool $cookieBannerAnswered whether this visitor has already
     *        accepted or refused cookies — NOT whether they accepted. The
     *        banner sits at z-index 1035 and a Bootstrap modal's backdrop
     *        at 1050, so a dialog shown over it would swallow every click
     *        aimed at the decision the site is asking for, and the reader's
     *        only way out is a dismissal that answers « Plus tard » for
     *        good.
     * @param bool $profileComplete whether the account has given its first
     *        and last name (`ProfileCompletionGate::isComplete()`). Until it
     *        has, every non-public page is a redirect to the completion
     *        form, so the dialog's answer — a request to `/api/...` — would
     *        come back as HTML and its permanent « Plus tard » could not be
     *        recorded (#1777).
     * @param bool $recentlyAuthenticated `RecentAuthentication::isRecent()`
     *        — read by the caller so this class stays free of the session.
     */
    public function offersForRequest(
        ?int $accountId,
        string $method,
        string $path,
        bool $cookieBannerAnswered,
        bool $profileComplete,
        bool $recentlyAuthenticated
    ): WelcomeOffers {
        if ($accountId === null || !$cookieBannerAnswered || !$profileComplete) {
            return WelcomeOffers::none();
        }
        if (strtoupper($method) !== 'GET' || !$this->isOfferablePath($path)) {
            return WelcomeOffers::none();
        }

        $push = $this->vapidPublicKey !== ''
            && $this->pushInvitations->dismissedAt($accountId) === null;

        $passkey = $recentlyAuthenticated
            && $this->passkeyInvitations->dismissedAt($accountId) === null
            && $this->passkeys->countByUserAccountId($accountId) === 0;

        return new WelcomeOffers(push: $push, passkey: $passkey);
    }

    /**
     * Prefix, then boundary: `/account` and `/account/passkeys` are the
     * account, `/accounts-something` would not be.
     */
    private function isOfferablePath(string $path): bool
    {
        foreach (self::NEVER_ON as $excluded) {
            if ($path === $excluded || str_starts_with($path, $excluded . '/')) {
                return false;
            }
        }

        return true;
    }
}
