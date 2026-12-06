<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * A module whose rows cite a version of the privacy policy (chantier RGPD
 * #1672, IT-06) — the rental module's bookings, which record the version
 * the renter took note of. Implemented by the module's
 * {@see PersonalDataProvider}, the class the core already reaches every
 * module through, so the core never reads a module's table (§7.4).
 *
 * A version stays archived while something cites it
 * (Core\Privacy\Task\PurgePolicyAcknowledgementsHandler).
 */
interface CitesPolicyVersions
{
    /**
     * Every version this module's rows cite, as they wrote it — a value
     * that names no archived version (a booking from before IT-06) is
     * harmless.
     *
     * @return list<string>
     */
    public function citedPolicyVersions(): array;
}
