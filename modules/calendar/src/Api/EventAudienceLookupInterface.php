<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Api;

/**
 * Public contract for consuming modules (ARCHITECTURE.md §7.5): who a set
 * of events concerns, as the calendar decides it — introduced for the
 * carpool module, whose carpools are seen by the accounts their events
 * concern (issue #1893).
 *
 * **« Concerns » is « Mes évènements », and nothing else.** An account is
 * concerned by an event when the event's calendar is in that account's
 * personal scope: a section calendar of a section the account is linked to
 * through one of its members AND whose visibility the account's role
 * satisfies, or a supplementary calendar that role may see
 * (Service\PersonalFeedService::resolveCalendarIdsForEmail(), the one
 * reading the personal feed and the chefs' « Mes évènements » entry share).
 * A consumer therefore never re-derives it from a role, a section id or the
 * calendar's visibility: a public section calendar is open to every
 * visitor of the calendar page, yet concerns only that section's families.
 *
 * **Batched, and keyed by the ids asked about.** One call answers for every
 * event of a page; a consumer never loops over its rows.
 *
 * **An absent event is said, never guessed.** visibilityLevels() leaves out
 * an id that matches no event; the consumer decides what an event it can no
 * longer find means — which, for an access decision, must never be « open
 * to all ».
 */
interface EventAudienceLookupInterface
{
    /** A calendar every visitor of the calendar page may see. */
    public const LEVEL_PUBLIC = 'public';

    /** A calendar reserved to the animateurs (role chief and above). */
    public const LEVEL_CHIEF = 'chief';

    /** A calendar reserved to the Staff d'U (role admin and above). */
    public const LEVEL_ADMIN = 'admin';

    /**
     * The visibility level of each event's calendar, one of the LEVEL_*
     * constants. An id matching no event — deleted, or never existing — is
     * absent from the result.
     *
     * @param list<int> $eventIds
     * @return array<int, string> keyed by event id
     */
    public function visibilityLevels(array $eventIds): array;

    /**
     * The subset of $eventIds that concerns the account behind $email in
     * $scoutYearId — see the class docblock for what « concerns » means.
     * An empty $email concerns nothing.
     *
     * @param list<int> $eventIds
     * @return list<int>
     */
    public function eventsConcerning(array $eventIds, string $email, int $scoutYearId): array;
}
