<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support\Ticket;

use Core\Statistics\StatisticsTransportResponse;

/**
 * How an answer — or the lack of one — from the support receiver is told
 * apart (issue #1493).
 *
 * The senders used to know two outcomes: « it answered 2xx » and
 * « unreachable ». A 403 (the secret no longer matches, the installation is
 * not established) and a 404 (the receiving module is not loaded) were both
 * read as « injoignable », which invites a retry that cannot work, and the
 * reason the receiver names when it refuses — it answers 200 with a
 * `reason` — was dropped on the floor.
 *
 * **Nothing here is free text.** The receiver's `reason` is mapped onto a
 * closed list (anything else becomes {@see self::REASON_OTHER}), because it
 * goes to a journal line and to a screen, and prose from a remote server
 * can quote the request, which carries what somebody wrote.
 */
final class ReceiverFailure
{
    /** The receiver never answered, or answered nothing readable. */
    public const UNREACHABLE = 'unreachable';
    /** 401/403: the credentials it was given are not the ones it knows. */
    public const ACCESS_DENIED = 'access_denied';
    /** 404: nothing listens at that address — the receiving module is not loaded. */
    public const NOT_FOUND = 'not_found';
    /** Any other non-2xx status: it answered, with an error of its own. */
    public const SERVER_ERROR = 'server_error';

    /**
     * Every reason the receiver can name when it answers « refused »
     * (`TicketIntakeResult::REJECT_*` and `TicketArchiveIntakeService::REJECT_*`
     * in the support_dashboard module; a test keeps the two in step).
     */
    public const RECEIVER_REASONS = [
        'insecure_transport',
        'payload_too_large',
        'rate_limited',
        'malformed_payload',
        'unknown_category',
        'unauthenticated',
        'unknown_ticket',
        'archive_too_large',
        'archive_empty',
        'archive_already_received',
        'archive_storage_full',
    ];

    /** A reason this version does not know: never the receiver's own words. */
    public const REASON_OTHER = 'other';

    /**
     * What a non-2xx answer (or no answer at all) comes to, or null for a
     * 2xx.
     */
    public static function fromResponse(StatisticsTransportResponse $response): ?string
    {
        if ($response->isSuccessful()) {
            return null;
        }

        return match (true) {
            $response->statusCode === null => self::UNREACHABLE,
            $response->statusCode === 401, $response->statusCode === 403 => self::ACCESS_DENIED,
            $response->statusCode === 404 => self::NOT_FOUND,
            default => self::SERVER_ERROR,
        };
    }

    /**
     * The receiver's `reason`, held to the closed list.
     */
    public static function receiverReason(mixed $answer): ?string
    {
        if (!is_array($answer) || !is_string($answer['reason'] ?? null) || $answer['reason'] === '') {
            return null;
        }

        return in_array($answer['reason'], self::RECEIVER_REASONS, true)
            ? $answer['reason']
            : self::REASON_OTHER;
    }

    /**
     * Whether trying again, unchanged, can only get the same answer: the
     * receiver refused, or the credentials or the address are wrong. A
     * server that did not answer, or answered with an error of its own, may
     * answer differently later.
     */
    public static function isDefinitive(?string $failureReason): bool
    {
        return in_array(
            $failureReason,
            [SupportTicketSender::FAILURE_REFUSED, self::ACCESS_DENIED, self::NOT_FOUND],
            true
        );
    }
}
