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
    }

    public function report(JournalService $journal, \Throwable $e): void
    {
        // Class and place, never the message: it may quote a statement or a value.
        error_log('ScoutMagic firewall let a request through: ' . $e::class . ' in '
            . basename($e->getFile()) . ':' . $e->getLine());
        try {
            if (time() - (int) $this->settings->get(self::LAST_AT, null, 0) < self::INTERVAL_SECONDS) {
                return;
            }
            $this->settings->setInternal(self::LAST_AT, (string) time());
            $journal->logWithoutClient(
                'core',
                'waf_failure',
                'warning',
                'Pare-feu en panne : les requêtes passent sans être examinées',
                ['exception' => $e::class]
            );
        } catch (\Throwable) {
            // The database itself is down; error_log() above is what is left.
        }
    }
}
