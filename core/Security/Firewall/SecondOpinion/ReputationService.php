<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/**
 * A service that gives an address a score from 0 to 100 (#2108, D4). It is
 * sent the address and the key, and nothing else about the request.
 *
 * Each talks to one fixed host and never follows a redirect: the key goes
 * nowhere else.
 */
interface ReputationService
{
    /** Kept with a score, in the settings and as the name of its key. */
    public function id(): string;

    public function label(): string;

    /** Its name and location as the privacy notice states them. */
    public function processorName(): string;

    /** Where it is, as the list of choices says it. */
    public function country(): string;

    public function transfersOutsideEea(): bool;

    /** The free account's lookups per day, which the site never goes past. */
    public function dailyQuota(): int;

    public function score(string $address, #[\SensitiveParameter] string $key): ReputationReply;

    /** Whether the service accepts the key. No visitor's address is sent. */
    public function testKey(#[\SensitiveParameter] string $key): ReputationReply;

    /** Whether testKey() counts as one of the day's lookups. */
    public function testCostsALookup(): bool;
}
