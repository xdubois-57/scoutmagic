<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Journal;

use Core\Config\SettingService;

/**
 * Removes, once, the call arguments that a failed RGPD generation wrote into
 * the journal (issue #2020).
 *
 * `rgpd_generation_failed` carried the first frames of the raw stack. On a
 * host that keeps arguments in traces, those are the HTTP transport's: the
 * AI provider's key and the whole prompt, readable by every admin and copied
 * into the support package for the journal's whole retention.
 *
 * Each frame is rewritten as Core\Http\ErrorHandler::sanitizeTrace() writes
 * it today — class, method, file, line — so the line keeps what a diagnosis
 * needs. A context that cannot be read back is replaced whole. Idempotent by
 * content as well as by its flag, so a restored backup is simply cleaned
 * again. Backups and support packages already made keep what they held: the
 * release notes ask a unit that had this failure to renew its key.
 */
final class RgpdFailureTraceScrub
{
    public const DONE_FLAG = 'rgpd_failure_traces_scrubbed';

    public const CATEGORY = 'core';

    public const EVENT_TYPE = 'rgpd_generation_failed';

    /** What replaces a context that is not readable JSON any more. */
    private const UNREADABLE_CONTEXT = '{"trace_removed":true}';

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
            $rows = $this->journal->findEntriesOfTypesAfter(self::CATEGORY, [self::EVENT_TYPE], $afterId, self::BATCH);
            foreach ($rows as $row) {
                $afterId = $row['id'];
                $context = $row['context'];
                if ($context === null) {
                    continue;
                }
                $scrubbed = self::scrub($context);
                if ($scrubbed === null) {
                    continue;
                }
                $this->journal->redactEntry($row['id'], $row['description'], $scrubbed);
                $rewritten++;
            }
        } while (count($rows) === self::BATCH);

        $this->settings->register(
            self::DONE_FLAG,
            '0',
            'boolean',
            'Arguments des échecs de génération RGPD effacés',
            'Indique si les arguments de la pile d\'appels enregistrés lors d\'un échec de génération RGPD '
                . 'ont été retirés du journal.',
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
                'rgpd_failure_traces_scrubbed',
                'info',
                'Arguments retirés des échecs de génération RGPD déjà enregistrés : ' . $rewritten . ' ligne(s).',
                ['count' => $rewritten]
            );
        }

        return $rewritten;
    }

    /**
     * The context as it should read, or null when it holds no raw frame
     * (written since, or already scrubbed).
     */
    public static function scrub(string $contextJson): ?string
    {
        $context = json_decode($contextJson, true);
        if (!is_array($context)) {
            return self::UNREADABLE_CONTEXT;
        }

        $trace = $context['trace_preview'] ?? null;
        if (!is_array($trace) || array_filter($trace, 'is_array') === []) {
            return null;
        }

        $context['trace_preview'] = array_values(array_map(self::frame(...), $trace));
        $encoded = json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded === false ? self::UNREADABLE_CONTEXT : $encoded;
    }

    /** One raw frame as sanitizeTrace() writes it, its arguments left behind. */
    private static function frame(mixed $frame): string
    {
        if (!is_array($frame)) {
            return is_string($frame) ? $frame : '?';
        }

        $text = static fn (string $key): string => is_scalar($frame[$key] ?? null) ? (string) $frame[$key] : '';
        $where = $text('file') === '' ? '[internal]' : $text('file') . ':' . (int) $text('line');

        return $text('class') . $text('type') . $text('function') . '() ' . $where;
    }
}
