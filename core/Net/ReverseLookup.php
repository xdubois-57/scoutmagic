<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Net;

/**
 * The two questions a confirmed reverse name takes: which names an address
 * points to, and which addresses a name answers on.
 *
 * An interface for {@see MxLookup}'s reason: a test must never reach the
 * network.
 *
 * **Three answers, never two**, on both methods: a list; `[]`, « nothing is
 * published », which is a fact; and `null`, « the question could not be
 * asked », which is a gap and must never be stored as a fact.
 */
interface ReverseLookup
{
    /**
     * The names the address's PTR records give, as published: whoever holds
     * the address writes them, so they are untrusted text.
     *
     * @return list<string>|null
     */
    public function namesFor(string $address): ?array;

    /**
     * The addresses a name answers on, in one family: a source seen over
     * IPv6 can only be confirmed by an AAAA record.
     *
     * @return list<string>|null
     */
    public function addressesFor(string $host, bool $ipv6): ?array;
}
