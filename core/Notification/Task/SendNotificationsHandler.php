<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification\Task;

use Core\Notification\OwedDevices;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;

/**
 * Fan-out for Core\Notification\NotificationService::dispatch()'s push
 * work — never sent synchronously within the request that triggered a
 * notification (module spec: "200 members × 2 devices is 400 HTTPS
 * calls"). $payload['notification_ids'] is the batch dispatch() computed
 * for one (quiet-hours-adjusted) target time; a time budget bounds how
 * much of it this run sends. The push library sends one request per
 * device, one after the other, so the budget is polled before each
 * notification and between two devices of one account (issue #1529):
 * a run overshoots it by at most one device's request, whatever the
 * number of devices or how slowly they answer.
 *
 * What the budget did not reach is rescheduled immediately (delay 0) for
 * the scheduler's next tick rather than lost: the notifications not
 * started, and — under $payload['devices'] — the devices still owed by
 * the one the budget cut off midway, so the follow-up sends to those
 * alone instead of pushing a second time to the devices already reached.
 * Those devices are named by their endpoint's blind index, not by their
 * row id: a device that registers again between two runs gets a new row,
 * and is still the device owed the notification (Core\Notification\
 * OwedDevices, review of #1577).
 */
class SendNotificationsHandler implements TaskHandlerInterface
{
    private const TIME_BUDGET_SECONDS = 20;

    /** @var \Closure(): float */
    private \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock seconds, as microtime(true) —
     *        replaced by the tests, which simulate slow devices without
     *        waiting for them
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function handle(array $payload, TaskContext $context): void
    {
        // VAPID keys not provisioned yet (e.g. cron running before the
        // site has ever been reached over HTTP, where they're self-
        // healed) — same degrade-silently precedent as every other
        // handler using TaskContext::$notifications.
        if ($context->notifications === null) {
            return;
        }

        $notificationIds = array_map('intval', (array) ($payload['notification_ids'] ?? []));
        if ($notificationIds === []) {
            return;
        }
        $onlyDevices = self::devicesFrom($payload['devices'] ?? null);

        $clock = $this->clock;
        $deadline = $clock() + self::TIME_BUDGET_SECONDS;
        $progress = $context->notifications->sendPushForNotifications(
            $notificationIds,
            static fn (): bool => $clock() < $deadline,
            $onlyDevices
        );

        $remaining = array_values(array_diff($notificationIds, $progress->attempted));
        if ($remaining === []) {
            return;
        }

        // A restriction still applies to a notification not reached this
        // time; the one cut off midway gets its new, shorter list.
        $devices = array_replace(
            array_intersect_key($onlyDevices, array_flip($remaining)),
            $progress->unsentDevices
        );
        $followUp = ['notification_ids' => $remaining];
        if ($devices !== []) {
            $followUp['devices'] = self::devicesPayload($devices);
        }

        $schedulerService = new SchedulerService(new SchedulerRepository($context->connection->getPdo()));
        $schedulerService->scheduleAfter('core', 'send_notifications', 0, $followUp);
    }

    /**
     * A list of pairs rather than an object keyed by notification id: a
     * JSON object's keys come back as strings, and a list reads back the
     * way it was written. `endpoints` holds blind indexes, never an
     * endpoint (OwedDevices); `subscription_ids` is only ever written back
     * as it was read, for a payload of the previous version whose
     * notification this run did not reach.
     *
     * @param array<int, OwedDevices> $devices
     * @return list<array{notification_id: int, endpoints: list<string>, subscription_ids?: list<int>}>
     */
    private static function devicesPayload(array $devices): array
    {
        $pairs = [];
        foreach ($devices as $notificationId => $owed) {
            $pair = ['notification_id' => $notificationId, 'endpoints' => $owed->endpointBlindIndexes];
            if ($owed->legacyIds !== []) {
                $pair['subscription_ids'] = $owed->legacyIds;
            }
            $pairs[] = $pair;
        }

        return $pairs;
    }

    /**
     * Reads both shapes: `endpoints` (this version) and `subscription_ids`
     * (the previous one, which named devices by row id — a follow-up it
     * queued may still be waiting when this version is deployed).
     *
     * @return array<int, OwedDevices>
     */
    private static function devicesFrom(mixed $pairs): array
    {
        if (!is_array($pairs)) {
            return [];
        }

        $devices = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !isset($pair['notification_id'])) {
                continue;
            }
            $endpoints = is_array($pair['endpoints'] ?? null) ? $pair['endpoints'] : [];
            $ids = is_array($pair['subscription_ids'] ?? null) ? $pair['subscription_ids'] : [];
            // Kept even when it names no device: left out, the
            // notification would go to every device, which is exactly the
            // second push this list exists to prevent.
            $devices[(int) $pair['notification_id']] = new OwedDevices(
                array_values(array_map('strval', array_filter($endpoints, 'is_string'))),
                array_values(array_map('intval', $ids))
            );
        }

        return $devices;
    }
}
