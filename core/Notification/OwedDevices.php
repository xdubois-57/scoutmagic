<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * The devices of one account a notification is still owed to, once a
 * send budget ran out between two of them (issue #1529).
 *
 * **A device is named by its endpoint, not by its row.** subscribe()
 * replaces the push_subscriptions row of an endpoint that registers again
 * — a browser does so whenever it rotates its keys, or simply on the next
 * page load — so a row id written into a follow-up task may name nothing
 * by the time the task runs, and the device it meant would never receive
 * what it was owed (review of #1577). The name kept here is the
 * endpoint's blind index (PushSubscription::$endpointBlindIndex, an HMAC
 * under the installation's blind-index key): never the endpoint itself,
 * which is a capability — whoever holds it can push to the device — and
 * which a scheduler payload stores in clear.
 *
 * A device whose endpoint CHANGED (the push service rotated it, the
 * browser's pushsubscriptionchange) is a different device as far as this
 * is concerned, and is not sent the notification owed to the old one: the
 * new row cannot be told apart from another device of the same account
 * that was already reached, and pushing twice is worse than not pushing
 * once — the notification stays in the member's centre either way. The
 * old endpoint has stopped answering anyway.
 *
 * $legacyIds reads what the previous version wrote (row ids only), so a
 * follow-up queued before a deploy still reaches the devices it names —
 * those that did not register again in between.
 */
final readonly class OwedDevices
{
    /**
     * @param list<string> $endpointBlindIndexes the owed devices, by endpoint
     * @param list<int> $legacyIds the owed devices, by push_subscriptions
     *        id, as a payload written before the endpoints were named
     */
    public function __construct(
        public array $endpointBlindIndexes,
        public array $legacyIds = []
    ) {
    }

    public function includes(PushSubscription $subscription): bool
    {
        return in_array($subscription->endpointBlindIndex, $this->endpointBlindIndexes, true)
            || in_array($subscription->id, $this->legacyIds, true);
    }
}
