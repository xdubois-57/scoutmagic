<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Net;

use Core\Net\ReverseLookup;

/** A resolver answering from two tables, and noting what it was asked. */
final class ScriptedReverseLookup implements ReverseLookup
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<bool> */
    public array $families = [];

    /**
     * @param array<string, list<string>|null> $pointers
     * @param array<string, list<string>|null> $hosts
     */
    public function __construct(private array $pointers, private array $hosts)
    {
    }

    public function namesFor(string $address): ?array
    {
        $this->asked[] = $address;

        return array_key_exists($address, $this->pointers) ? $this->pointers[$address] : [];
    }

    public function addressesFor(string $host, bool $ipv6): ?array
    {
        $this->families[] = $ipv6;

        return array_key_exists($host, $this->hosts) ? $this->hosts[$host] : [];
    }
}
