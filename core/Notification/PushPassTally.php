<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * What one push pass (NotificationService::sendPushForNotifications())
 * did, counted per outcome so the journal can say it in one line instead
 * of one per device (issue #1496).
 *
 * Counts only — never an endpoint, a device id or a word of what was
 * pushed: the line it feeds is read by an administrator asking « pourquoi
 * je n'ai pas reçu la notification ? », and must answer without exposing
 * anybody's device.
 *
 * `refused` is a device the push service turned away or could not reach.
 * A subscription the service reports as gone (404/410) is not a refusal —
 * it is `removed`, with the ones dropped for an unsafe address or for
 * having reached the failure threshold.
 */
final class PushPassTally
{
    public int $delivered = 0;

    public int $refused = 0;

    /** Every subscription the pass cost, whatever the reason. */
    public int $removed = 0;

    /** Devices the push service reported gone: attempted, and removed. */
    private int $gone = 0;

    /** @var array<int, int> HTTP status => how many refusals carried it */
    private array $refusalStatuses = [];

    public function delivered(): void
    {
        $this->delivered++;
    }

    /**
     * @param int|null $status the push service's HTTP status when it
     *        answered, null when nothing answered (network error)
     */
    public function refused(?int $status): void
    {
        $this->refused++;
        if ($status !== null) {
            $this->refusalStatuses[$status] = ($this->refusalStatuses[$status] ?? 0) + 1;
        }
    }

    /** A device the push service says no longer exists (404/410): attempted, and removed. */
    public function gone(): void
    {
        $this->gone++;
        $this->removed++;
    }

    /**
     * A subscription removed without the service having said so: an unsafe
     * stored address, or the refusal that reached the failure threshold
     * (that device is already counted as refused).
     */
    public function removed(): void
    {
        $this->removed++;
    }

    /** Every device the pass sent to or tried to, whatever came of it. */
    public function attempted(): int
    {
        return $this->delivered + $this->refused + $this->gone;
    }

    /** True when the pass had nothing to send and removed nothing — nothing worth a line. */
    public function isEmpty(): bool
    {
        return $this->attempted() === 0 && $this->removed === 0;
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
