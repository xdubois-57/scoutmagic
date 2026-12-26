<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What a module may add to the retention purge's own rule (issue #2103):
 * an activity of the person, recorded in the module's tables, that the
 * core's tables do not show and that keeps them out of the purge.
 *
 * Optional, implemented by a module's {@see PersonalDataProvider} beside
 * its three capabilities, and asked through
 * {@see PrivacyOrchestrator::isActiveSince()} only: the core reads its own
 * tables, and a module is the only one that knows what counts as activity
 * in its own. Asked of every module on disk, enabled or not, like the
 * provider itself — a family registering a child does not stop being
 * active because the module was switched off since.
 *
 * Asked twice for each subject: when a pass selects them, and again inside
 * their erasure's transaction, under its locks, so an activity recorded
 * meanwhile still keeps them. It reads, never writes, and keeps the
 * provider's rules: no personal data in an exception, a log or the journal.
 */
interface RetentionActivity
{
    /** Whether $subject did something here, still in progress or since $since, that keeps them. */
    public function isActiveSince(PrivacySubject $subject, \DateTimeImmutable $since): bool;
}
