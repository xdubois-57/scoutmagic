<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * A receivable raised under a communication the site makes up (issue #2201).
 *
 * `generate()` proposes a free communication and `createReceivable()` takes
 * it; between the two, another request may have taken the same one. The
 * registry's unique key decides, so nobody ever shares a communication, and
 * the one who came second is given another here instead of an error.
 */
final class NewCommunication
{
    private const MAX_ATTEMPTS = 5;

    /**
     * @template T
     * @param callable(string): T $create raises the receivable under the
     *        communication it is given
     * @return array{0: string, 1: T} the communication used, and what
     *         $create returned
     * @throws CommunicationAlreadyIssued when every attempt lost the race
     */
    public static function issue(StructuredCommunicationInterface $communications, callable $create): array
    {
        for ($attempt = 1; true; $attempt++) {
            $communication = $communications->generate();
            try {
                return [$communication, $create($communication)];
            } catch (CommunicationAlreadyIssued $e) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }
}
