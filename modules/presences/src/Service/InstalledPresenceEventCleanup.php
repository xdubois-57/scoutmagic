<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Service;

use Modules\Presences\Api\PresenceEventCleanupInterface;

/**
 * The event cleanup, for as long as the module's tables exist — enabled or
 * not (issue #1731).
 *
 * A disabled module keeps its data and its schema (ARCHITECTURE.md §7), so
 * the states, the encrypted comments, the family notes and the short code
 * of an evening outlive the module's menu. When that evening is deleted
 * from the Agenda, they have to go with it: with the cleanup wired only
 * while the module is enabled, they stayed behind, readable by no screen
 * and erased by nothing, personal data kept without a purpose.
 *
 * Whether the tables exist is answered when an evening is deleted, not at
 * every request: a module never installed has no table to delete from, and
 * deleting an evening must never fail for that.
 */
final class InstalledPresenceEventCleanup implements PresenceEventCleanupInterface
{
    /**
     * @param \Closure(): bool $isInstalled whether the module has ever been
     *        installed on this site, so its tables exist
     */
    public function __construct(
        private PresenceEventCleanupInterface $cleanup,
        private \Closure $isInstalled
    ) {
    }

    public function forgetEvent(int $eventId): void
    {
        if (($this->isInstalled)()) {
            $this->cleanup->forgetEvent($eventId);
        }
    }
}
