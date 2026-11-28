<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * How far one NotificationService::sendPushForNotifications() call got
 * (issue #1529).
 *
 * A time budget used to stop the batch only between two notifications,
 * so a notification counted as attempted or not as a whole. It now also
 * stops between two devices of the same account, which leaves a third
 * state: a notification some of whose devices were sent to and the others
 * not yet. That notification is NOT in $attempted — it is still owed —
 * and $unsentDevices names the devices it is still owed to, by endpoint
 * (OwedDevices), so the follow-up sends to those and only those. Resending it to every device
 * would push twice to the ones already reached and, with a budget that
 * runs out at the same device every time, would never get past it.
 */
final readonly class PushSendProgress
{
    /**
     * @param int[] $attempted notification ids fully taken on, in order
     * @param array<int, OwedDevices> $unsentDevices notification id => the
     *        devices it was not sent to because the budget ran out — at
     *        most one entry, the notification being sent then
     */
    public function __construct(
        public array $attempted,
        public array $unsentDevices = []
    ) {
    }
}
