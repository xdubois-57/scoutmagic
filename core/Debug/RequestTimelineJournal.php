<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Debug;

use Core\Journal\JournalService;

/**
 * The one journal line a request timeline becomes (`debug_request_timeline`).
 *
 * Two ways to get a line, and they do not say the same thing about people:
 *
 * - **`?debug=1`** is an administrator measuring their own request, on
 *   purpose: the line is theirs, so it carries their account and the
 *   address the journal always records, as any administrator action does.
 * - **A measurement window** records every request of every visitor, up to
 *   its cap. A line there that carried the account and the address would
 *   be a trace of who looked at which page — what attendance statistics
 *   are designed not to keep — and nothing that reads these lines needs
 *   it (RequestTimelinesCollector reads the method, the route, the role
 *   and the steps). So such a line is written without either (#1580).
 *
 * The route is a pattern, never the URL: see JournaledRequestPath.
 */
final class RequestTimelineJournal
{
    /**
     * @param array<int|string, mixed> $entries the timeline's steps
     */
    public static function write(
        JournalService $journal,
        bool $requestedByAdministrator,
        string $method,
        string $route,
        ?string $role,
        array $entries,
        ?int $accountId
    ): void {
        $description = 'Chronologie détaillée de requête ('
            . ($requestedByAdministrator ? '?debug=1' : 'fenêtre de mesure') . ') : '
            . $method . ' ' . $route;
        $context = [
            'method' => $method,
            'route' => $route,
            'role' => $role,
            'timeline' => $entries,
        ];

        if ($requestedByAdministrator) {
            $journal->log('core', 'debug_request_timeline', 'info', $description, $context, $accountId);

            return;
        }

        $journal->logWithoutClient('core', 'debug_request_timeline', 'info', $description, $context);
    }
}
