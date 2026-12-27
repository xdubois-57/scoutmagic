<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Config\SettingService;
use Core\Journal\JournalService;

/**
 * Says once an hour that the firewall could not do its work. The request it
 * was looking at went through (#2108): without this line nobody would know
 * the site is unwatched, and with one per request the journal would drown.
 */
final class FailureNotice
{
    public const LAST_AT = 'firewall_failure_last_at';
    public const OPINION_LAST_AT = 'firewall_opinion_failure_last_at';
    private const INTERVAL_SECONDS = 3600;

    public function __construct(private SettingService $settings)
    {
    }

    public static function declare(SettingService $settings): void
    {
        $settings->register(
            self::LAST_AT,
            '0',
            'number',
            'Dernière panne du pare-feu',
            'Instant de la dernière panne du pare-feu inscrite au journal.',
            null,
            null,
            null,
            false
        );
        $settings->register(
            self::OPINION_LAST_AT,
            '0',
            'number',
            'Dernière panne du second avis du pare-feu',
            'Instant de la dernière panne du second avis inscrite au journal.',
            null,
            null,
            null,
            false
        );
    }

    public function report(JournalService $journal, \Throwable $e): void
    {
        // Class and place, never the message: it may quote a statement or a value.
        error_log('ScoutMagic firewall let a request through: ' . $e::class . ' in '
            . basename($e->getFile()) . ':' . $e->getLine());
        $this->onceAnHour(self::LAST_AT, static function () use ($journal, $e): void {
            $journal->logWithoutClient(
                'core',
                'waf_failure',
                'warning',
                'Pare-feu en panne : les requêtes passent sans être examinées',
                ['exception' => $e::class]
            );
        });
    }

    /**
     * The second opinion gave none: the firewall went on without it.
     *
     * @param string $source the service, or `site` when it is this site that failed
     * @param string $reason a ReputationProblem, `daily_quota`, or an exception class
     */
    public function reportOpinion(JournalService $journal, string $source, string $reason): void
    {
        $this->onceAnHour(self::OPINION_LAST_AT, static function () use ($journal, $source, $reason): void {
            $journal->logWithoutClient(
                'core',
                'waf_opinion_failed',
                'warning',
                'Pare-feu : pas de second avis, les requêtes suspectes sont jugées sans lui',
                ['source' => $source, 'reason' => $reason]
            );
        });
    }

    /** @param \Closure(): void $write */
    private function onceAnHour(string $setting, \Closure $write): void
    {
        try {
            $last = (string) $this->settings->get($setting, null, '0');
            $now = (string) time();
            // Of the requests failing together, the one that moves the date writes the line.
            if ((int) $now - (int) $last < self::INTERVAL_SECONDS
                || !$this->settings->replaceIfUnchanged($setting, $last, $now)
            ) {
                return;
            }
            $this->write($setting, $write, $last, $now);
        } catch (\Throwable) {
            // The database itself is down; error_log() above is what is left.
        }
    }

    /**
     * A line that could not be written gives its hour back: the next failure tries again.
     *
     * @param \Closure(): void $write
     */
    private function write(string $setting, \Closure $write, string $last, string $now): void
    {
        try {
            $write();
        } catch (\Throwable $failure) {
            $this->settings->replaceIfUnchanged($setting, $now, $last);

            throw $failure;
        }
    }
}
