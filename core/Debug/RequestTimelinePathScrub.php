<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Debug;

use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;

/**
 * Removes, once, the concrete request paths that request timelines wrote
 * into the journal before they were limited to the route pattern
 * (Core\Debug\JournaledRequestPath).
 *
 * Until then `debug_request_timeline` (every request of a measurement
 * window, or an admin's `?debug=1`) and `debug_request_hit` carried the
 * path the visitor asked for — in the description, in the context's
 * `path`, and again in the `request_parsed` checkpoint of the timeline —
 * and a path can be a capability: a personal calendar feed, a shared
 * document, a sign-in link. Those lines stay in the journal for its whole
 * retention, readable by every admin and copied into the support package.
 *
 * What this does to each such line, and only to the lines still holding
 * a path:
 * - the context's `path` becomes `route`, cut to its first segment
 *   (JournaledRequestPath::prefixOf()) — the pattern the router would have
 *   matched cannot be recovered reliably for a line written in the past;
 * - every checkpoint of `timeline` / `timeline_so_far` loses its `path`;
 * - the description's path is cut the same way.
 * Timings, method, role, account and date are untouched.
 *
 * Idempotent by content as well as by its flag: a line written since
 * carries `route` and no `path`, so it is left alone, and a backup
 * restored with an older flag simply runs it again. Backups already taken
 * keep what they held until they are rotated out; nothing here can reach
 * them.
 *
 * Read through SettingService's per-request cache, the flag makes every
 * run after the first one array lookup and no query — the shape of
 * Modules\Finance\Service\CampaignWorkbookOwnership.
 */
final class RequestTimelinePathScrub
{
    public const DONE_FLAG = 'request_timeline_paths_scrubbed';

    public const CATEGORY = 'core';

    /** @var list<string> */
    public const EVENT_TYPES = ['debug_request_timeline', 'debug_request_hit'];

    /** The checkpoint lists a timeline line carries. */
    private const TIMELINE_KEYS = ['timeline', 'timeline_so_far'];

    private const BATCH = 200;

    public function __construct(
        private JournalRepository $journal,
        private SettingService $settings,
        private ?JournalService $journalService = null
    ) {
    }

    /** @return int how many lines were rewritten — 0 on every run after the first */
    public function ensure(): int
    {
        if ($this->settings->get(self::DONE_FLAG, null, '0') === '1') {
            return 0;
        }

        $rewritten = 0;
        $afterId = 0;
        do {
            $rows = $this->journal->findEntriesOfTypesAfter(self::CATEGORY, self::EVENT_TYPES, $afterId, self::BATCH);
            foreach ($rows as $row) {
                $afterId = $row['id'];
                $scrubbed = self::scrub($row['description'], $row['context']);
                if ($scrubbed === null) {
                    continue;
                }
                $this->journal->redactEntry($row['id'], $scrubbed['description'], $scrubbed['context']);
                $rewritten++;
            }
        } while (count($rows) === self::BATCH);

        $this->settings->register(
            self::DONE_FLAG,
            '0',
            'boolean',
            'Chemins des chronologies de requêtes effacés',
            'Indique si les adresses complètes enregistrées par les chronologies de requêtes '
                . 'ont été retirées du journal.',
            null,
            null,
            null,
            false,
            999
        );
        $this->settings->setInternal(self::DONE_FLAG, '1');

        if ($rewritten > 0) {
            $this->journalService?->log(
                self::CATEGORY,
                'request_timeline_paths_scrubbed',
                'info',
                'Adresses complètes retirées des chronologies de requêtes déjà enregistrées : ' . $rewritten
                    . ' ligne(s).',
                ['count' => $rewritten]
            );
        }

        return $rewritten;
    }

    /**
     * The line as it should read, or null when it holds no path any more
     * (written since, or already scrubbed).
     *
     * @return array{description: string, context: ?string}|null
     */
    public static function scrub(string $description, ?string $contextJson): ?array
    {
        $decoded = $contextJson === null ? null : json_decode($contextJson, true);

        if (is_array($decoded)) {
            $changed = false;
            if (array_key_exists('path', $decoded)) {
                $path = is_string($decoded['path']) ? $decoded['path'] : '';
                unset($decoded['path']);
                $decoded['route'] ??= JournaledRequestPath::prefixOf($path);
                $changed = true;
            }
            foreach (self::TIMELINE_KEYS as $key) {
                if (!is_array($decoded[$key] ?? null)) {
                    continue;
                }
                foreach ($decoded[$key] as $index => $entry) {
                    if (is_array($entry) && array_key_exists('path', $entry)) {
                        unset($entry['path']);
                        $decoded[$key][$index] = $entry;
                        $changed = true;
                    }
                }
            }
            if (!$changed) {
                return null;
            }
            $encoded = json_encode($decoded, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $contextJson = $encoded === false ? null : $encoded;
        }

        $scrubbedDescription = self::scrubDescription($description);
        if (!is_array($decoded) && $scrubbedDescription === $description) {
            return null;
        }

        return ['description' => $scrubbedDescription, 'context' => $contextJson];
    }

    /**
     * « … : GET /calendar/feed/personal/x.ics » → « … : GET /calendar/… ».
     * Everything after the method is the path, as public/index.php wrote it.
     */
    private static function scrubDescription(string $description): string
    {
        $result = preg_replace_callback(
            '#^(.*? : [A-Z]+ )(/.*)$#su',
            static fn(array $m): string => $m[1] . JournaledRequestPath::prefixOf($m[2]),
            $description
        );

        return $result ?? $description;
    }
}
