<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Help\Discovery\DiscoveryService;
use Core\Http\Request;
use Core\Http\Response;
use Core\Notification\PushInvitationRepository;
use Core\Security\AuthSession;
use Core\Security\PasskeyInvitationRepository;
use Twig\Environment;

/**
 * What the installed application's welcome dialog — « Bienvenue dans
 * votre application ! » — writes back when it closes (ARCHITECTURE.md
 * §8.111, #1810).
 *
 * **Neither the key nor the subscription is created here.** A key goes
 * through `POST /account/passkey/register` and a subscription through
 * `POST /api/push-subscription`, exactly as from « Mon compte », so there
 * is no second way to add either and every protection of those routes —
 * recent sign-in, WebAuthn verification, security alert, journal — holds
 * unchanged. What this endpoint records is the *answer*, and the answer
 * has two consequences and no third: each proposal declined is remembered
 * for good against the account, and the day's tips step aside either way.
 *
 * **`declined` lists only what the reader turned down.** The browser
 * sends the proposals it presented and that were neither configured nor
 * stopped by a technical failure: a key registered or a device subscribed
 * is not a refusal, a network error or a stale sign-in is not a choice,
 * and a permission the device itself refused is remembered by the device
 * — so none of those is in the list. An empty list is valid: everything
 * was configured, and only the tips are held back.
 *
 * **No journaling.** The answer to a dialog is a display preference, read
 * nowhere but on the account it belongs to — the same reading as §8.95's
 * `help_topics_seen`.
 */
class WelcomeDialogController extends AbstractController
{
    /**
     * The proposals a close can decline. Dismissing the dialog any way —
     * « Plus tard », the close cross, Escape, a click on the backdrop —
     * means the same thing and arrives here the same way.
     */
    private const PROPOSALS = ['push', 'passkey'];

    public function __construct(
        Environment $twig,
        private readonly PushInvitationRepository $pushInvitations,
        private readonly PasskeyInvitationRepository $passkeyInvitations,
        private readonly DiscoveryService $discovery,
    ) {
        parent::__construct($twig);
    }

    /**
     * POST /api/welcome/answer — the dialog closing.
     *
     * @param array<string, string> $params
     */
    public function answer(Request $request, array $params): Response
    {
        $body = json_decode((string) $request->getRawBody(), true);
        $body = is_array($body) ? $body : [];

        // The payload is JSON (public/assets/js/api.js's postJson), so the
        // token is read out of it as well as out of the header — the same
        // shape as every other JSON endpoint here. SECURITY.md §4: the
        // GitHub webhook is the site's only tokenless POST.
        $token = isset($body['_csrf_token']) && is_string($body['_csrf_token']) ? $body['_csrf_token'] : null;
        if (($guard = $this->guardCsrfJson($request, $token)) !== null) {
            return $guard;
        }

        $accountId = AuthSession::getUserAccountId();
        if ($accountId === null) {
            // The route is role_min: identified, so the guard has already
            // run — this is the belt to its braces, and the one case where
            // there is no account to record anything against.
            return $this->json(['success' => false, 'error' => self::SESSION_EXPIRED_MESSAGE], 403);
        }

        $declined = $this->declinedProposals((string) $request->getRawBody());
        if ($declined === null) {
            // Nothing is recorded, not even the tips' delay: a payload this
            // endpoint cannot read is not an answer to the dialog.
            return $this->json([
                'success' => false,
                'error' => "Cette réponse n'a pas pu être lue. Rechargez la page et réessayez.",
            ], 400);
        }

        if (in_array('push', $declined, true)) {
            $this->pushInvitations->dismiss($accountId);
        }
        if (in_array('passkey', $declined, true)) {
            $this->passkeyInvitations->dismiss($accountId);
        }

        // The tips step aside after the dialog, whatever was answered and
        // whichever proposals it carried — a key alone included (#1810).
        // While it is still on screen the browser holds them back on its
        // own (public/assets/js/help-discovery.js); this is what carries
        // that across the rest of the day's page loads.
        $this->discovery->holdBack($accountId);

        return $this->json(['success' => true]);
    }

    /**
     * The `declined` list, or null when it is missing, not a JSON array,
     * or names something that is not a proposal of this dialog. Duplicates
     * are harmless and kept as they are.
     *
     * Decoded again, objects as objects: the associative decoding above
     * turns `{}` into `[]` and `{"0":"passkey"}` into a list, so it cannot
     * tell a JSON array from an object — and only an array is an answer.
     *
     * @return list<string>|null
     */
    private function declinedProposals(string $rawBody): ?array
    {
        $body = json_decode($rawBody, false);
        $declined = $body instanceof \stdClass ? ($body->declined ?? null) : null;
        if (!is_array($declined) || !array_is_list($declined)) {
            return null;
        }

        $proposals = [];
        foreach ($declined as $proposal) {
            if (!is_string($proposal) || !in_array($proposal, self::PROPOSALS, true)) {
                return null;
            }
            $proposals[] = $proposal;
        }

        return $proposals;
    }
}
