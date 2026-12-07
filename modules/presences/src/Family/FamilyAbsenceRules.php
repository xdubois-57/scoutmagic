<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Family;

use Core\Config\SettingService;

/**
 * What a family may still do about one meeting, at one moment (#1713, D5
 * and D7). The server applies these; the page greys out the same
 * controls only for comfort.
 *
 * - **Excuse**: until X hours before the start when the limit is on,
 *   otherwise until the start.
 * - **Withdraw an excuse**: always, until the start — even past the
 *   deadline: a child who turns out to be coming is good news, never a
 *   rule to enforce.
 * - **The word**: until the end of the meeting.
 * - After the end, everything is read-only.
 *
 * Built from the three settings of `modules/presences/module.json`, read
 * once per request; a value outside its declared range falls back to the
 * default rather than opening the door wider.
 */
final class FamilyAbsenceRules
{
    public const MODULE_ID = 'presences';
    public const LIMIT_ENABLED = 'family_excuse_limit_enabled';
    public const DEADLINE_HOURS = 'family_excuse_deadline_hours';
    public const NOTIFY_HOURS = 'family_late_change_notify_hours';

    private const DEFAULT_HOURS = 24;
    private const MAX_HOURS = 168;

    public function __construct(
        public readonly bool $limitEnabled = true,
        public readonly int $deadlineHours = self::DEFAULT_HOURS,
        public readonly int $notifyHours = self::DEFAULT_HOURS
    ) {
    }

    public static function fromSettings(SettingService $settings): self
    {
        $limit = (string) $settings->get(self::LIMIT_ENABLED, self::MODULE_ID, '1') !== '0';
        $deadline = self::hours($settings->get(self::DEADLINE_HOURS, self::MODULE_ID), 1);
        $notify = self::hours($settings->get(self::NOTIFY_HOURS, self::MODULE_ID), 0);

        return new self($limit, $deadline, $notify);
    }

    /** The last moment an excuse can be given online. */
    public function excuseDeadline(MeetingWindow $window): \DateTimeImmutable
    {
        return $this->limitEnabled
            ? $window->start->modify('-' . $this->deadlineHours . ' hours')
            : $window->start;
    }

    public function mayExcuse(MeetingWindow $window, \DateTimeImmutable $now): bool
    {
        return $now < $this->excuseDeadline($window) && !$window->hasStarted($now);
    }

    public function mayWithdrawExcuse(MeetingWindow $window, \DateTimeImmutable $now): bool
    {
        return !$window->hasStarted($now);
    }

    public function mayWriteComment(MeetingWindow $window, \DateTimeImmutable $now): bool
    {
        return !$window->isOver($now);
    }

    /**
     * Whether a change made now is late enough to tell the staff (D14):
     * less than `family_late_change_notify_hours` before the start, 0
     * meaning never. A change after the start is late by definition.
     */
    public function isLateChange(MeetingWindow $window, \DateTimeImmutable $now): bool
    {
        if ($this->notifyHours === 0) {
            return false;
        }

        return $now >= $window->start->modify('-' . $this->notifyHours . ' hours');
    }

    private static function hours(mixed $value, int $min): int
    {
        if (!is_numeric($value)) {
            return self::DEFAULT_HOURS;
        }
        $hours = (int) $value;

        return $hours >= $min && $hours <= self::MAX_HOURS && (string) $hours === trim((string) $value)
            ? $hours
            : self::DEFAULT_HOURS;
    }
}
