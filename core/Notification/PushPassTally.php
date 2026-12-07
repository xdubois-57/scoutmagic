<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * What one push pass (NotificationService::sendPushForNotifications()) did,
 * counted per DEVICE and per outcome so the journal can say it in one line
 * instead of one per device (issue #1496).
 *
 * **Devices, not reports.** A pass sends several notifications, and one
 * device is reported once for each. Counting reports would let a single
 * phone that refuses three notifications pass for three refused devices —
 * and for the site being refused (`push_refused_widely`). Each outcome is
 * therefore a set of subscription ids.
 *
 * Counts only — never an endpoint or a word of what was pushed: the line it
 * feeds is read by an administrator asking « pourquoi je n'ai pas reçu la
 * notification ? », and must answer without exposing anybody's device.
 *
 * `refused` is a device the push service turned away or could not reach. A
 * subscription the service reports as gone (404/410) is not a refusal — it
 * is `removed`, with the ones dropped for an unsafe address or for having
 * reached the failure threshold.
 */
final class PushPassTally
{
    /** @var array<int, true> */
    private array $delivered = [];

    /** @var array<int, true> */
    private array $refused = [];

    /** @var array<int, true> devices the push service reported gone */
    private array $gone = [];

    /** @var array<int, true> */
    private array $removed = [];

    /** @var array<int, int> HTTP status => how many refusals carried it */
    private array $refusalStatuses = [];

    public function delivered(int $subscriptionId): void
    {
        $this->delivered[$subscriptionId] = true;
    }

    /**
     * @param int|null $status the push service's HTTP status when it
     *        answered, null when nothing answered (network error)
     */
    public function refused(int $subscriptionId, ?int $status): void
    {
        $this->refused[$subscriptionId] = true;
        if ($status !== null) {
            $this->refusalStatuses[$status] = ($this->refusalStatuses[$status] ?? 0) + 1;
        }
    }

    /**
     * A device the push service says no longer exists (404/410): attempted,
     * and removed — unless another request had already taken the row away.
     */
    public function gone(int $subscriptionId, bool $removedByThisPass): void
    {
        $this->gone[$subscriptionId] = true;
        if ($removedByThisPass) {
            $this->removed[$subscriptionId] = true;
        }
    }

    /**
     * A subscription removed without the service having said so: an unsafe
     * stored address, or the refusal that reached the failure threshold
     * (that device is already counted as refused).
     */
    public function removed(int $subscriptionId): void
    {
        $this->removed[$subscriptionId] = true;
    }

    public function deliveredCount(): int
    {
        return count($this->delivered);
    }

    public function refusedCount(): int
    {
        return count($this->refused);
    }

    public function removedCount(): int
    {
        return count($this->removed);
    }

    /** Every distinct device the pass sent to or tried to, whatever came of it. */
    public function attempted(): int
    {
        return count($this->delivered + $this->refused + $this->gone);
    }

    /** True when the pass had nothing to send and removed nothing — nothing worth a line. */
    public function isEmpty(): bool
    {
        return $this->attempted() === 0 && $this->removed === [];
    }

    /** The status most refusals carried, or null when none answered. */
    public function dominantStatus(): ?int
    {
        if ($this->refusalStatuses === []) {
            return null;
        }
        arsort($this->refusalStatuses);

        return array_key_first($this->refusalStatuses);
    }
}
