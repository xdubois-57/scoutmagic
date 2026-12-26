<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Task;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #2103: the retention of unlinked messages read `0.5`, `-1` or a
 * word as one day, and the next night deleted every message nothing links.
 * The default applies instead, and the journal says so.
 */
final class UnlinkedRetentionSettingTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function invalidValues(): iterable
    {
        yield 'zero' => ['0'];
        yield 'a fraction' => ['0.5'];
        yield 'negative' => ['-1'];
        yield 'a word' => ['nonante'];
    }

    #[DataProvider('invalidValues')]
    public function testAnInvalidValueIsTheDefaultAndSaidInTheJournal(string $value): void
    {
        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'inbound_mail',
            'inbound_mail_retention_setting_invalid',
            'warning',
            $this->anything(),
            ['fallback_days' => PurgeUnlinkedMessagesHandler::DEFAULT_RETENTION_DAYS]
        );

        $days = (new PurgeUnlinkedMessagesHandler())->retentionDays($this->settingsHolding($value), $journal);

        $this->assertSame(PurgeUnlinkedMessagesHandler::DEFAULT_RETENTION_DAYS, $days);
    }

    public function testAWholeNumberOfDaysIsReadAsWrittenWithoutAWarning(): void
    {
        $journal = $this->createMock(JournalService::class);
        $journal->expects($this->never())->method('log');

        $this->assertSame(180, (new PurgeUnlinkedMessagesHandler())->retentionDays($this->settingsHolding('180'), $journal));
        $this->assertSame(
            PurgeUnlinkedMessagesHandler::DEFAULT_RETENTION_DAYS,
            (new PurgeUnlinkedMessagesHandler())->retentionDays($this->settingsHolding(''), $journal),
            'An empty setting is the default, silently.'
        );
    }

    private function settingsHolding(string $value): SettingService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturn($value);

        return $settings;
    }
}
