<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Database\AdvisoryLock;
use Core\Journal\JournalService;
use Core\Security\AccountSecurityAlertService;

/**
 * Registering a device for push, its journal line and the decision to tell
 * the holder, as one step per account (issue #1531).
 *
 * **Serialised per account.** The alert about a new device is bounded
 * (AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW), and the
 * bound is counted on the journal. Two registrations of one account
 * running side by side would each read the count before the other wrote
 * its own decision — a burst could then be announced in full, or, under
 * a rule that withholds, not at all. So the whole sequence runs under an
 * advisory lock named after the account (Core\Database\AdvisoryLock),
 * waited for a little rather than given up at once: the section takes a
 * few milliseconds, and the holder's own browser re-registering while a
 * flood is under way must still get through. If the lock cannot be had
 * within LOCK_WAIT_MS, the device is registered all the same and the
 * alert decides on what it can see (`serialised: false`, see
 * reportNewPushDevice()).
 *
 * **The alert never depends on the journal line.** The registration is
 * journaled first (`push_subscription_created`, `security` for a device
 * new to the account, `info` for the same browser again); a journal that
 * throws there is swallowed, since the device is registered by then and a
 * later re-registration of it would no longer be « new » — the alert would
 * otherwise never be sent at all.
 */
final class PushDeviceRegistration
{
    /** How long a registration waits for the account's lock. */
    public const LOCK_WAIT_MS = 3000;
    private const LOCK_RETRY_MS = 50;

    /** Whether the last register() ran under the account's lock. */
    private bool $lastSerialised = false;

    public function __construct(
        private NotificationService $notifications,
        private JournalService $journal,
        private \PDO $pdo,
        private ?AccountSecurityAlertService $securityAlerts = null
    ) {
    }

    /**
     * @return bool whether the endpoint was new to the account
     */
    public function register(
        int $userAccountId,
        string $endpoint,
        string $authKey,
        string $p256dhKey,
        ?string $deviceLabel
    ): bool {
        $lockName = 'push_device_registration:' . $userAccountId;
        $serialised = $this->acquire($lockName);
        $this->lastSerialised = $serialised;
        try {
            $isNewDevice = !$this->notifications->isRegisteredDevice($userAccountId, $endpoint);
            $this->notifications->subscribe($userAccountId, $endpoint, $authKey, $p256dhKey, $deviceLabel);

            try {
                $this->journal->log(
                    'core',
                    'push_subscription_created',
                    $isNewDevice ? 'security' : 'info',
                    'Souscription aux notifications push activée',
                    ['new_device' => $isNewDevice],
                    $userAccountId
                );
            } catch (\Throwable) {
                // Registered already: the alert below must not depend on it.
            }

            if ($isNewDevice) {
                $this->securityAlerts?->reportNewPushDevice($userAccountId, $deviceLabel, $serialised);
            }

            return $isNewDevice;
        } finally {
            if ($serialised) {
                AdvisoryLock::release($this->pdo, $lockName);
            }
        }
    }

    /**
     * Whether the last register() held the account's lock — what the
     * concurrency test reads to prove its registrations raced unlocked.
     */
    public function lastRegistrationWasSerialised(): bool
    {
        return $this->lastSerialised;
    }

    private function acquire(string $name): bool
    {
        $deadline = microtime(true) + self::LOCK_WAIT_MS / 1000;
        do {
            if (AdvisoryLock::acquire($this->pdo, $name)) {
                return true;
            }
            usleep(self::LOCK_RETRY_MS * 1000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
