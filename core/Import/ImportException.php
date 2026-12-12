<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Import;

/**
 * A Desk CSV import that could not be read — an unreadable or empty file,
 * or missing column headers, each stated in French for the person who
 * chose the file.
 *
 * Marked {@see \Core\Exception\UserFacingException}.
 */
class ImportException extends \RuntimeException implements \Core\Exception\UserFacingException
{
    /** The header line does not carry the expected columns. */
    public const KIND_HEADERS = 'headers';
    /** The file is missing, unreadable or empty: not something to parse. */
    public const KIND_FORMAT = 'format';
    /** Anything else, such as a scout year that does not exist. */
    public const KIND_OTHER = 'other';

    /**
     * @param string $refusalKind a closed code (the KIND_* constants), what the
     *        journal records instead of the message — which may quote the file
     */
    public function __construct(string $message = '', public readonly string $refusalKind = self::KIND_OTHER)
    {
        parent::__construct($message);
    }
}
