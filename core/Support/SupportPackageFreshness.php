<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support;

use Core\Service\DateInput;

/**
 * Whether the support package that exists now still describes what a
 * ticket opened now is about (issue #1481, ARCHITECTURE.md §8.48ter) — and
 * whether it may leave under the sentence the consent box shows.
 *
 * A package is kept seven days (SupportPackageService::RETENTION_DAYS), and
 * a ticket used to take whichever one was there: an archive built on
 * Monday went with Saturday's report, its journal and its measurements
 * stopping before the incident, while the page said « l'archive est partie
 * avec lui ». Three things make a package unfit for a ticket, and any one
 * is enough:
 *
 * - logs **not masked at the current LogTokenRedaction::VERSION**
 *   (SupportPackageState::LOG_REDACTION_VERSION absent or older): the
 *   consent sentence says the tokens of the copied logs are masked, and a
 *   package built before that masking — however recent — would leave
 *   carrying sign-in links and feed tokens in clear under it;
 * - its **age**, past MAX_AGE_SECONDS;
 * - a **measurement window** (Core\Debug\MeasurementWindow) that recorded
 *   after it was built — the measurements are what the window was opened
 *   for, and only a package generated after it carries them.
 *
 * Pure: the caller hands in the stamp, the window's end and the clock, all
 * as absolute instants, so no time zone is ever guessed here. The stamp is
 * the ISO 8601 UTC string SupportPackageService writes into
 * SupportPackageState::GENERATED_AT once the archive is stored; the
 * window's end is a Unix timestamp, because that is how the window itself
 * is recorded — the flag file's modification time.
 */
final class SupportPackageFreshness
{
    /**
     * One hour.
     *
     * A ticket reports something that has just happened, and the page's own
     * sequence — measure (at most MeasurementWindow::MAX_MINUTES, fifteen),
     * generate, write two lines and send — fits well inside an hour, so an
     * archive somebody generated on purpose for this ticket is still used
     * as it is. Past an hour the archive is more likely to predate the
     * incident than to follow it, and the journal, logs and timelines it
     * carries stop before what the ticket describes. Regenerating costs a
     * background task of seconds to minutes, which the ticket does not wait
     * for (Task\SendTicketArchiveHandler joins it afterwards); sending an
     * archive that misses the incident costs the maintainer the whole
     * report. Shorter would regenerate archives built on purpose minutes
     * earlier; longer is where Monday's archive came from.
     */
    public const MAX_AGE_SECONDS = 3600;

    public const REASON_AGE = 'age';
    public const REASON_MEASUREMENT_WINDOW = 'measurement_window';
    public const REASON_UNDATED = 'undated';
    public const REASON_UNMASKED_LOGS = 'unmasked_logs';

    /**
     * Why the package generated at $generatedAtUtc is too old for a ticket
     * opened at $now, or null when it may go as it is.
     *
     * @param string|null $generatedAtUtc SupportPackageState::GENERATED_AT
     * @param int|null    $measuredUntil  when the latest measurement window
     *                                    stopped recording (now while one is
     *                                    open), null when none was ever opened
     * @param mixed       $logRedactionVersion SupportPackageState::LOG_REDACTION_VERSION
     *                                    as stored — null for a package built
     *                                    before log masking existed
     */
    public static function staleReason(
        ?string $generatedAtUtc,
        ?int $measuredUntil,
        int $now,
        mixed $logRedactionVersion
    ): ?string {
        if (!SupportPackageState::logsMaskedAtCurrentVersion($logRedactionVersion)) {
            return self::REASON_UNMASKED_LOGS;
        }

        $generatedAt = self::timestamp($generatedAtUtc);
        if ($generatedAt === null) {
            // A package whose stamp cannot be read cannot be shown to be
            // recent — the same reading purgeExpired() gives it.
            return self::REASON_UNDATED;
        }

        if ($now - $generatedAt > self::MAX_AGE_SECONDS) {
            return self::REASON_AGE;
        }

        if ($measuredUntil !== null && $generatedAt < min($measuredUntil, $now)) {
            return self::REASON_MEASUREMENT_WINDOW;
        }

        return null;
    }

    /**
     * The package's age in hours, to one decimal, or null when its stamp
     * cannot be read. What the journal line says, because « 118.5 » answers
     * "how stale was it" at a glance and a pair of timestamps does not.
     */
    public static function ageHours(?string $generatedAtUtc, int $now): ?float
    {
        $generatedAt = self::timestamp($generatedAtUtc);

        return $generatedAt === null ? null : round(max(0, $now - $generatedAt) / 3600, 1);
    }

    private static function timestamp(?string $stored): ?int
    {
        return DateInput::fromStorage($stored)?->getTimestamp();
    }
}
