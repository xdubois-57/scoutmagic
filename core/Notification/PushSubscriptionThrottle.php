<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

/**
 * At most LIMIT device registrations per account in WINDOW_MINUTES
 * (POST /api/push-subscription, issue #1529, SECURITY.md §17).
 *
 * A registration is not free for the server: the endpoint is resolved
 * before it is stored (Core\Security\SsrfUrlValidator), at an address the
 * member chose, and a stored endpoint is POSTed to on every notification.
 * The browser registers a device once, when somebody switches push on
 * (public/assets/js/push-subscribe.js) — never on a page load — so ten in
 * ten minutes is several devices switched on and off by hand, and nothing
 * a real member reaches. Past it the route answers 429 and nothing is
 * resolved, stored or replaced.
 *
 * The same shape as Core\Http\LinkLabelResolver::allow(): the rows of the
 * last hour, an id and an instant each, purged on every request.
 */
class PushSubscriptionThrottle
{
    public const WINDOW_MINUTES = 10;
    public const LIMIT = 10;
    private const RETENTION_MINUTES = 60;

    public function __construct(private PushSubscriptionRequestLogRepository $log)
    {
    }

    /**
     * Whether this account is still within its budget. Counted before the
     * request is recorded, and every request is recorded — refused ones
     * too — so leaning on the route keeps the window full rather than
     * reopening it.
     */
    public function allow(int $userAccountId): bool
    {
        $this->log->purgeOlderThan(self::minutesAgo(self::RETENTION_MINUTES));
        $withinLimit = $this->log->countSince($userAccountId, self::minutesAgo(self::WINDOW_MINUTES)) < self::LIMIT;
        $this->log->record($userAccountId);

        return $withinLimit;
    }

    private static function minutesAgo(int $minutes): string
    {
        return (new \DateTimeImmutable())->modify("-{$minutes} minutes")->format('Y-m-d H:i:s');
    }
}
