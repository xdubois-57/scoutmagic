<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Notification\PushDeviceRegistration;
use Core\Notification\PushSubscriptionKeys;
use Core\Notification\PushSubscriptionThrottle;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Twig\Environment;

/**
 * Core routes (not module-specific) for a device's Web Push subscription —
 * see Core\Notification\NotificationService and public/assets/js/
 * push-notifications.js (the "Mon compte" notification toggle).
 */
class PushSubscriptionController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private NotificationService $notificationService,
        private JournalService $journalService,
        private PushSubscriptionThrottle $throttle,
        // Optional: with none, a new device registers in silence and
        // unserialised, as it did before issue #1531.
        private ?PushDeviceRegistration $registration = null
    ) {
    }

    /**
     * POST /api/push-subscription — registers this device.
     *
     * Throttled per account (PushSubscriptionThrottle, issue #1529) before
     * the endpoint is resolved: the resolution is the first thing this
     * route costs the server, at an address the member chose. The ceiling
     * of NotificationService::MAX_DEVICES_PER_ACCOUNT devices applies
     * whichever path registers the device: PushDeviceRegistration goes
     * through NotificationService::subscribe() too.
     *
     * **A new device is announced to its holder** (issue #1531): every
     * notification's title and excerpt goes to whatever endpoint is
     * registered here, and an endpoint that is not a browser never runs
     * the service worker's recipient check (SECURITY.md §19). An endpoint
     * this account already holds — the same browser turning the switch
     * on again — is not new, and says nothing. At most
     * AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW alerts
     * per account a day: past that the device is still registered and
     * journaled, and the withheld alert is journaled instead.
     *
     * **Deliberately NOT gated on a recent login** (issue #1531, decision
     * left to the maintainer): the server cannot tell a new device from a
     * browser whose push service handed it a new endpoint. An endpoint is
     * opaque and a renewal shares nothing with the old one; the browser's
     * `pushsubscriptionchange` event, the one moment a renewal could carry
     * its old endpoint as proof, is not fired by every browser, and this
     * site does not handle it. Gating would therefore also gate the
     * holder's own browser re-registering after a renewal.
     *
     * @param array<string, string> $params
     */
    public function subscribe(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $endpoint = trim((string) ($data['endpoint'] ?? ''));
        $authKey = (string) ($data['auth_key'] ?? '');
        $p256dhKey = (string) ($data['p256dh_key'] ?? '');

        if ($endpoint === '' || $authKey === '' || $p256dhKey === '') {
            return $this->json(['success' => false, 'error' => 'Données de souscription incomplètes.'], 400);
        }

        // Keys the library could not decode would not fail this device: it
        // prepares a whole batch before sending any request of it, so they
        // would fail every notification sent alongside (issue #1313).
        if (!PushSubscriptionKeys::areUsable($authKey, $p256dhKey)) {
            return $this->json(['success' => false, 'error' => 'Clés de notification invalides.'], 400);
        }

        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->json(['success' => false, 'error' => 'Non authentifié.'], 401);
        }

        if (!$this->throttle->allow($userId)) {
            return $this->json([
                'success' => false,
                'error' => 'Trop de demandes d\'activation des notifications en peu de temps. '
                    . 'Réessayez dans quelques minutes.',
            ], 429);
        }

        // The push endpoint is POSTed to server-side later (NotificationService::
        // pushToAccount), so a member must not be able to store an internal
        // URL and use the delete-on-404/410 behaviour as a port/path oracle
        // (audit M4). Only a genuine public https push endpoint is accepted.
        if (!\Core\Security\SsrfUrlValidator::isPublicHttpsUrl($endpoint)) {
            return $this->json(['success' => false, 'error' => 'Point de terminaison de notification invalide.'], 400);
        }

        $deviceLabel = $this->deviceLabelFromUserAgent($request);

        // Registration, journal line (`security` for a device new to the
        // account) and the bounded alert, serialised per account (issue
        // #1531): see Core\Notification\PushDeviceRegistration.
        if ($this->registration !== null) {
            $this->registration->register($userId, $endpoint, $authKey, $p256dhKey, $deviceLabel);
        } else {
            $this->notificationService->subscribe($userId, $endpoint, $authKey, $p256dhKey, $deviceLabel);
            $this->journalService->log(
                'core',
                'push_subscription_created',
                'info',
                'Souscription aux notifications push activée',
                [],
                $userId
            );
        }

        return $this->json(['success' => true]);
    }

    /**
     * DELETE /api/push-subscription — removes this device.
     *
     * @param array<string, string> $params
     */
    public function unsubscribe(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data) || !CsrfGuard::validateToken((string) ($data['_csrf_token'] ?? ''))) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $endpoint = trim((string) ($data['endpoint'] ?? ''));
        if ($endpoint === '') {
            return $this->json(['success' => false, 'error' => 'Endpoint manquant.'], 400);
        }

        $userId = AuthSession::getUserAccountId();
        if ($userId === null) {
            return $this->json(['success' => false, 'error' => 'Non authentifié.'], 401);
        }

        $this->notificationService->unsubscribe($userId, $endpoint);

        $this->journalService->log(
            'core',
            'push_subscription_deleted',
            'info',
            'Souscription aux notifications push désactivée',
            [],
            $userId
        );

        return $this->json(['success' => true]);
    }

    /**
     * Best-effort "browser sur OS" label from User-Agent (e.g. "Chrome sur
     * Android") — display-only, so a member can tell their devices apart
     * in « Mon compte »'s list of notification devices
     * (push_subscriptions.device_label, issue #1531).
     * Never parsed for anything security- or logic-relevant.
     */
    private function deviceLabelFromUserAgent(Request $request): ?string
    {
        $userAgent = (string) $request->getServer('HTTP_USER_AGENT', '');
        if ($userAgent === '') {
            return null;
        }

        $os = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };

        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'CriOS/'), str_contains($userAgent, 'Chrome/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => null,
        };

        if ($browser === null && $os === null) {
            return null;
        }

        return trim(($browser ?? 'Navigateur') . ($os !== null ? " sur {$os}" : ''));
    }
}
