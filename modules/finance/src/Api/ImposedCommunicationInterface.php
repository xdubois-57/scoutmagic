<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * Public contract for a module that raises a receivable under a structured
 * communication the payer was given elsewhere (issue #2201) — on paper, by a
 * former site — instead of one the site makes up.
 */
interface ImposedCommunicationInterface
{
    /**
     * Whether $typed can be the communication of a new receivable on
     * $accountId, and the bank movements that carry it already.
     *
     * Every account's movements are listed, with no limit of age: no role
     * is checked here, so the caller must let a superadmin only in. Nothing is written or reserved —
     * ExpectedReceivableInterface::createReceivable() decides.
     */
    public function check(string $typed, int $accountId): ImposedCommunication;
}
