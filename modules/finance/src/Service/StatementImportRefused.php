<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Modules\Finance\Api\FinanceException;

/**
 * A bank statement refused before anything was written, with the reason as
 * a closed code beside the French sentence the uploader reads.
 *
 * The code is what the journal keeps (`statement_import_refused`, issue
 * #1455); the sentence stays on the screen, because it may name an account
 * or quote the file. A FinanceException the parsers throw carries no code
 * of its own: {@see reasonOf()} reads it as an invalid file, which is the
 * only thing a parser refuses.
 */
class StatementImportRefused extends FinanceException
{
    /** No format recognised the file (StatementFormatNotRecognized). */
    public const REASON_FORMAT_NOT_RECOGNIZED = 'format_not_recognized';

    /** The file could not be read, or a parser found it malformed or inconsistent. */
    public const REASON_INVALID_FILE = 'invalid_file';

    /** A date of the file falls in no scout year of the site. */
    public const REASON_DATE_OUTSIDE_SCOUT_YEAR = 'date_outside_scout_year';

    /** A date of the file falls in a scout year already out of retention (issue #2019). */
    public const REASON_DATE_BEYOND_RETENTION = 'date_beyond_retention';

    /** A known line would take a date that sends its movement back before the previous year (issue #2101). */
    public const REASON_DATE_MOVED_TOO_FAR_BACK = 'date_moved_too_far_back';

    /** The first import of an account, from a format stating no balance, without a typed one. */
    public const REASON_MISSING_OPENING_BALANCE = 'missing_opening_balance';

    /** A balance typed by hand where the file states its own, covers several accounts, or the account has one. */
    public const REASON_UNEXPECTED_BALANCE = 'unexpected_balance';

    /**
     * A new line dated on or before the account's latest reference balance, in
     * a file stating no balance and imported without a typed one (issue #2147).
     */
    public const REASON_BALANCE_REQUIRED_FOR_LATE_LINES = 'balance_required_for_late_lines';

    public const REASONS = [
        self::REASON_FORMAT_NOT_RECOGNIZED,
        self::REASON_INVALID_FILE,
        self::REASON_DATE_OUTSIDE_SCOUT_YEAR,
        self::REASON_DATE_BEYOND_RETENTION,
        self::REASON_DATE_MOVED_TOO_FAR_BACK,
        self::REASON_MISSING_OPENING_BALANCE,
        self::REASON_UNEXPECTED_BALANCE,
        self::REASON_BALANCE_REQUIRED_FOR_LATE_LINES,
    ];

    public function __construct(string $message, public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function reasonOf(FinanceException $e): string
    {
        return $e instanceof self ? $e->reason : self::REASON_INVALID_FILE;
    }
}
