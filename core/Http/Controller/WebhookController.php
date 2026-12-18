<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Journal\JournalService;
use Core\Maintenance\GitHubWebhookService;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\SecretManager;
use Twig\Environment;

/**
 * POST /api/webhook/github — the only public (role_min: public), CSRF-free
 * route in the whole codebase: GitHub is a machine caller with no session,
 * so it can't carry a CSRF token, and CSRF protection isn't the right tool
 * here anyway — the HMAC-SHA256 signature (verified against the secret
 * generated on the Maintenance page, Http\Controller\MaintenanceController::
 * generateWebhookSecret()) is what actually authenticates the request.
 *
 * Always responds 200 (even for an ignored/unhandled event) except for an
 * invalid/missing signature (403) — GitHub retries on any non-2xx status,
 * and there is nothing to retry for an event this site simply doesn't act
 * on.
 */
class WebhookController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private GitHubWebhookService $webhookService,
        private SecretManager $secretManager,
        private JournalService $journalService
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function github(Request $request, array $params): Response
    {
        $rawBody = $request->getRawBody();
        $signature = (string) $request->getServer('HTTP_X_HUB_SIGNATURE_256', '');
        $event = (string) $request->getServer('HTTP_X_GITHUB_EVENT', '');

        $secret = $this->webhookSecret();

        if (!$this->webhookService->verifySignature($rawBody, $signature, $secret)) {
            $this->journalService->log(
                'core',
                'github_webhook_signature_invalid',
                'security',
                'Signature de webhook GitHub invalide',
                // Already event_log.ip_address (JournalService::log()).
                [],
                null
            );

            return $this->json(['status' => 'forbidden'], 403);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return $this->json(['status' => 'ignored', 'reason' => 'invalid_payload']);
        }

        // A delivery already handled is answered, not acted on again
        // (issue #1873) — GitHub's retries and « Redeliver ». After the
        // signature check, so an unsigned request can never plant an
        // identifier; not a defence against a deliberate replay, whose
        // sender picks the (unsigned) header — see isRepeatedDelivery().
        // 200, not an error: GitHub retries anything else.
        $deliveryId = (string) $request->getServer('HTTP_X_GITHUB_DELIVERY', '');
        if ($this->webhookService->isRepeatedDelivery($deliveryId)) {
            $this->journalService->log(
                'core',
                'github_webhook_delivery_repeated',
                'info',
                'Livraison de webhook GitHub déjà traitée : ignorée',
                ['event' => $event, 'delivery' => $deliveryId]
            );

            return $this->json(['status' => 'ignored', 'reason' => 'duplicate_delivery']);
        }

        // The identifier was only RESERVED before acting on the event (issue
        // #1878): confirmed once acting succeeded, taken back if it throws —
        // GitHub then sees a 500 and retries, and that retry must not be
        // refused as a repeat of a delivery that was never handled. Should
        // taking it back fail too, the reservation lapses by itself.
        try {
            $result = match ($event) {
                'release' => $this->webhookService->handleReleaseEvent($payload),
                'push' => $this->webhookService->handlePushEvent($payload),
                'ping' => ['status' => 'ok'],
                default => ['status' => 'ignored', 'reason' => 'unhandled_event'],
            };
        } catch (\Throwable $e) {
            $this->webhookService->forgetDelivery($deliveryId);
            throw $e;
        }

        $this->webhookService->confirmDelivery($deliveryId);

        return $this->json($result);
    }

    private function webhookSecret(): string
    {
        try {
            $secrets = $this->secretManager->readSecrets();
        } catch (\Throwable) {
            return '';
        }

        return (string) ($secrets['github_webhook_secret'] ?? '');
    }
}
