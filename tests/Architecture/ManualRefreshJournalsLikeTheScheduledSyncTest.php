<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * « Relever le courrier maintenant » and the scheduled relève assemble the
 * same synchronisation service (issues #1406 and #1489).
 *
 * They once built their own, in two composition roots, and each optional
 * dependency the service grew could be filled on one path and left `null`
 * on the other: the analysis journal (#1406), the storage quota (#1489).
 * Nothing in the service can tell the difference — the omission is in the
 * wiring — so the wiring is what is pinned: both paths go through
 * `MailboxSyncServiceFactory::create()`, and nothing else outside the tests
 * calls `new MailboxSyncService(`.
 */
class ManualRefreshJournalsLikeTheScheduledSyncTest extends TestCase
{
    private const FACTORY_CALL = 'MailboxSyncServiceFactory::create(';

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function source(string $relative): string
    {
        return (string) file_get_contents(self::root() . '/' . $relative);
    }

    public function testTheManualRefreshBuildsItsSyncServiceThroughTheSharedFactory(): void
    {
        $source = self::source('public/index.php');

        $start = strpos($source, '$inboundManualRefresh = new \\Modules\\InboundMail\\Service\\ManualRefreshService(');
        $this->assertNotFalse($start, 'public/index.php no longer builds the manual refresh where this test expects.');

        $end = strpos($source, '$settingService,', (int) $start);
        $this->assertNotFalse($end);
        $construction = substr($source, (int) $start, (int) $end - (int) $start);

        $this->assertStringContainsString(
            self::FACTORY_CALL,
            $construction,
            'The manual refresh must assemble its sync service as the scheduled relève does.'
        );
    }

    public function testTheScheduledSyncBuildsItsSyncServiceThroughTheSharedFactory(): void
    {
        $this->assertStringContainsString(
            self::FACTORY_CALL,
            self::source('modules/inbound_mail/src/Task/SyncMailboxesHandler.php'),
            'The scheduled relève is the reference the manual one is held to.'
        );
    }

    /**
     * The guard that makes a third, divergent construction fail here rather
     * than in production: only the factory may instantiate the service.
     */
    public function testNothingButTheFactoryInstantiatesTheSyncService(): void
    {
        $offenders = [];
        foreach (['core', 'modules', 'public'] as $top) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::root() . '/' . $top, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $instantiation = '/new\s+\\\\?(?:Modules\\\\InboundMail\\\\Service\\\\)?MailboxSyncService\s*\(/';
                if (preg_match($instantiation, $source) === 1) {
                    $offenders[] = substr($file->getPathname(), strlen(self::root()) + 1);
                }
            }
        }

        $this->assertSame(
            ['modules/inbound_mail/src/Service/MailboxSyncServiceFactory.php'],
            $offenders,
            'MailboxSyncService is assembled in one place, MailboxSyncServiceFactory (issue #1489).'
        );
    }

    /**
     * What the factory fills is what makes the two paths equal, so the
     * dependencies that used to diverge are pinned in it.
     */
    public function testTheFactoryFillsTheDependenciesThatUsedToDiverge(): void
    {
        $source = self::source('modules/inbound_mail/src/Service/MailboxSyncServiceFactory.php');

        $this->assertStringContainsString('new AnalysisJournal($journal)', $source);
        $this->assertStringContainsString('self::quota(', $source);
        $this->assertStringContainsString('journal: $journal', $source);
    }
}
