<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * Public contract for consuming modules (ARCHITECTURE.md §7.5).
 * Generates Belgian structured communications for payment reconciliation.
 */
interface StructuredCommunicationInterface
{
    /**
     * Generates a unique, valid Belgian structured communication in the
     * "+++NNN/NNNN/NNNNN+++" format (mod-97 check digits).
     */
    public function generate(): string;

    /**
     * Raises a receivable under a communication the site makes up (issue
     * #2201). generate() proposes a free one and createReceivable() takes
     * it; between the two, another request may have taken the same. Whoever
     * comes second is given another here instead of an error.
     *
     * @template T
     * @param callable(string): T $create raises the receivable under the
     *        communication it is given; called again with another one when
     *        it throws CommunicationAlreadyIssued, and for no other refusal
     * @return array{0: string, 1: T} the communication used, and what
     *         $create returned
     * @throws CommunicationAlreadyIssued when every attempt lost the race
     */
    public function issue(callable $create): array;
}
