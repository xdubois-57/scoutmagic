<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Ics;

use Modules\DataMigration\Ics\CurrentZoneNameFinder;
use Modules\DataMigration\Ics\IcsEventReader;
use Modules\DataMigration\Ics\IcsUnreadableException;
use PHPUnit\Framework\TestCase;

/**
 * The ICS files under tests/fixtures/data-migration/ics/, read the way the
 * import reads them: one line per VEVENT, in file order, already in the
 * calendar module's terms.
 */
final class IcsEventReaderTest extends TestCase
{
    private string $out;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/ics_reader_' . bin2hex(random_bytes(6)) . '.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->out);
    }

    public function testTheValidFixtureGivesEveryEventInBrusselsTime(): void
    {
        $events = $this->convert('valide.ics');

        $this->assertCount(8, $events);
        foreach ($events as $event) {
            $this->assertSame(IcsEventReader::STATE_EVENT, $event['state'], (string) $event['uid']);
        }

        // A TZID of Brussels, its VTIMEZONE in the file.
        $this->assertSame(['2025-03-15', null, '14:00', '17:30'], self::when($events[0]));
        $this->assertSame('Réunion du samedi', $events[0]['title']);
        $this->assertSame('Local de l\'unité, rue des Exemples 1', $events[0]['location']);
        $this->assertSame("Apporter un pique-nique.\nPrévoir des bottes.", $events[0]['description']);
        // UTC in June: two hours later in Brussels (summer time).
        $this->assertSame(['2025-06-20', null, '20:00', '22:00'], self::when($events[1]));
        // A floating time is read as Brussels time; a DURATION gives the end.
        $this->assertSame(['2025-07-04', null, '20:00', '22:30'], self::when($events[2]));
        // A DATE is « toute la journée »: no time at all.
        $this->assertSame(['2025-09-13', null, null, null], self::when($events[3]));
        // RFC 5545's exclusive end date becomes the module's inclusive one.
        $this->assertSame(['2025-07-20', '2025-07-30', null, null], self::when($events[4]));
        // Past midnight: the end lands on the next day.
        $this->assertSame(['2025-11-22', '2025-11-23', '19:00', '01:00'], self::when($events[5]));
        // A Windows zone name (Outlook) is understood.
        $this->assertSame(['2026-04-10', null, '09:00', '16:00'], self::when($events[6]));
        $this->assertSame(['2020-10-03', null, null, null], self::when($events[7]));
    }

    public function testAnHtmlDescriptionBecomesPlainTextWithItsLineBreaks(): void
    {
        $events = $this->convert('valide.ics');

        $this->assertSame("Inscriptions avant le 15/11.\nMenu & boissons", $events[5]['description']);
    }

    /**
     * Every VEVENT carrying RRULE, RDATE, EXDATE or RECURRENCE-ID is
     * excluded — the series, its moved occurrence, a list of dates, an
     * emptied series — and the plain event beside them is not.
     */
    public function testEveryRecurringEventIsExcludedWithoutException(): void
    {
        $events = $this->convert('recurrences.ics');

        $this->assertSame(
            [...array_fill(0, 4, IcsEventReader::STATE_RECURRING), IcsEventReader::STATE_EVENT],
            array_column($events, 'state')
        );
        $this->assertSame('simple@exemple.test', $events[4]['uid']);
    }

    public function testAnUnparseableRecurringEventIsStillExcludedAsRecurring(): void
    {
        $record = (new IcsEventReader())->read(
            "BEGIN:VEVENT\r\nUID:x\r\nRRULE:FREQ=WEEKLY\r\nDTSTART:pas une date\r\n"
        );

        $this->assertSame(IcsEventReader::STATE_RECURRING, $record['state']);
    }

    /**
     * Each incomplete event is one line with its reason; the others are
     * read as usual, and the second event of a UID is not imported.
     */
    public function testIncompleteEventsAreReportedOneByOne(): void
    {
        $events = $this->convert('incomplets.ics');

        $this->assertSame([
            ['unreadable', 'pas d\'identifiant (UID)'],
            ['unreadable', 'pas de date de début'],
            ['unreadable', 'fuseau horaire inconnu'],
            ['unreadable', 'la fin précède le début'],
            ['unreadable', 'pas de titre'],
            ['unreadable', 'date ou heure invalide'],
            ['cancelled', null],
            ['event', null],
            ['unreadable', 'UID en double dans le fichier'],
        ], array_map(static fn (array $e): array => [$e['state'], $e['reason'] ?? null], $events));
    }

    /**
     * The night summer time ends the clock repeats 02:00–03:00 (issue
     * #1623). An event that starts in the first pass and ends in the second
     * is in order as instants and reads 02:45 then 02:15 the same day,
     * which the calendar refuses on write: the preview lists it as
     * unreadable instead of counting it to import.
     */
    public function testAnEventEndingInTheRepeatedHourBeforeItsStartOnTheClockIsUnreadable(): void
    {
        $events = $this->convert('heure-repetee.ics');

        $this->assertSame(IcsEventReader::STATE_UNREADABLE, $events[0]['state']);
        $this->assertSame(
            'la fin précède le début à l\'heure de Bruxelles (heure répétée du passage à l\'heure d\'hiver)',
            $events[0]['reason']
        );
    }

    /** What the check must leave alone: the same day in the normal order, and an end on another day. */
    public function testEventsAroundTheChangeOfHourKeepBeingRead(): void
    {
        $events = $this->convert('heure-repetee.ics');

        $this->assertSame(IcsEventReader::STATE_EVENT, $events[1]['state']);
        $this->assertSame(['2026-10-25', null, '09:00', '10:00'], self::when($events[1]));
        // 23:00 (summer time) to 02:00 (winter time) the next day: another
        // day, so no same-day comparison applies.
        $this->assertSame(IcsEventReader::STATE_EVENT, $events[2]['state']);
        $this->assertSame(['2026-10-24', '2026-10-25', '23:00', '02:00'], self::when($events[2]));
    }

    /** The same hour in March goes forward: nothing is repeated, nothing changes. */
    public function testTheSpringChangeOfHourIsNotConcerned(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:printemps\nDTSTART:20260329T003000Z\nDTEND:20260329T013000Z\n"
            . "SUMMARY:Printemps\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame(IcsEventReader::STATE_EVENT, $lines[0]['state']);
        $this->assertSame(['2026-03-29', null, '01:30', '03:30'], self::when($lines[0]));
    }

    /** The two passes can read the same time on the clock: that is not « before », and the calendar accepts it. */
    public function testAnEventWhoseEndReadsTheSameTimeAsItsStartIsStillAnEvent(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:egal\nDTSTART:20261025T003000Z\nDTEND:20261025T013000Z\n"
            . "SUMMARY:Une heure pile\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame(IcsEventReader::STATE_EVENT, $lines[0]['state']);
    }

    /**
     * A line that is no property at all makes the event unparseable even
     * in vobject's forgiving mode: that event is reported, the next one is
     * still read.
     */
    public function testAnEventWithALineThatIsNoPropertyIsReportedAndTheNextOneRead(): void
    {
        $events = $this->convertText(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n"
            . "BEGIN:VEVENT\r\nUID:casse-1\r\nSUMMARY:Réunion\r\nDTSTART:20250315T130000Z\r\n"
            . "UNE LIGNE SANS DEUX-POINTS\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:bon-1\r\nSUMMARY:Sortie\r\nDTSTART:20250322T130000Z\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n"
        );

        $this->assertSame(
            [['unreadable', 'syntaxe ICS invalide'], ['event', null]],
            array_map(static fn (array $e): array => [$e['state'], $e['reason'] ?? null], $events)
        );
        $this->assertSame('Sortie', $events[1]['title']);
    }

    /**
     * Exchange names a zone by a number (X-MICROSOFT-CDO-TZID). vobject
     * maps 23, 60 and 61 to names a PHP without the time zone database's
     * legacy links refuses (#1238): they are read under their current
     * names, so the same calendar imports the same events on every host.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('renamedExchangeZones')]
    public function testAnExchangeZoneVobjectCallsByAnOldNameIsPlaced(int $cdoId, string $zone, string $offset): void
    {
        $default = date_default_timezone_get();

        $events = $this->convertText(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:Zone Exchange\r\nX-MICROSOFT-CDO-TZID:{$cdoId}\r\n"
            . "BEGIN:STANDARD\r\nDTSTART:16010101T000000\r\nTZOFFSETFROM:{$offset}\r\nTZOFFSETTO:{$offset}\r\n"
            . "END:STANDARD\r\nEND:VTIMEZONE\r\n"
            . "BEGIN:VEVENT\r\nUID:exchange-1\r\nSUMMARY:Jamboree\r\n"
            . "DTSTART;TZID=Zone Exchange:20250310T090000\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n"
        );

        $expected = (new \DateTimeImmutable('2025-03-10 09:00:00', new \DateTimeZone($zone)))
            ->setTimezone(new \DateTimeZone(IcsEventReader::TIME_ZONE));
        $this->assertCount(1, $events);
        $this->assertSame(IcsEventReader::STATE_EVENT, $events[0]['state'], (string) ($events[0]['reason'] ?? ''));
        $this->assertSame(
            [$expected->format('Y-m-d'), $expected->format('H:i')],
            [$events[0]['start_date'], $events[0]['start_time']]
        );
        $this->assertSame($default, date_default_timezone_get());
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function renamedExchangeZones(): array
    {
        return [
            'India (23)' => [23, 'Asia/Kolkata', '+0530'],
            'Greenland (60)' => [60, 'America/Nuuk', '-0200'],
            'Myanmar (61)' => [61, 'Asia/Yangon', '+0630'],
        ];
    }

    /** The other numbers stay vobject's answer: 3 is Paris, an hour after UTC in March. */
    public function testAnExchangeZoneVobjectNamesRightIsLeftToIt(): void
    {
        $events = $this->convertText(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:Zone Exchange\r\nX-MICROSOFT-CDO-TZID:3\r\n"
            . "BEGIN:STANDARD\r\nDTSTART:16010101T000000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0100\r\n"
            . "END:STANDARD\r\nEND:VTIMEZONE\r\n"
            . "BEGIN:VEVENT\r\nUID:exchange-3\r\nSUMMARY:Réunion\r\n"
            . "DTSTART;TZID=Zone Exchange:20250310T090000\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n"
        );

        $this->assertCount(1, $events);
        $this->assertSame(IcsEventReader::STATE_EVENT, $events[0]['state']);
        $this->assertSame('09:00', $events[0]['start_time']);
    }

    /**
     * The same three zones under their old names — in a TZID, or in the
     * X-LIC-LOCATION some generators add — are looked up under the current
     * ones, which every host knows (#1238).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('renamedZoneNames')]
    public function testARenamedZoneNameIsLookedUpUnderItsCurrentName(string $old, string $current, bool $inLic): void
    {
        $zone = $inLic
            ? "BEGIN:VTIMEZONE\r\nTZID:Zone locale\r\nX-LIC-LOCATION:{$old}\r\n"
                . "BEGIN:STANDARD\r\nDTSTART:16010101T000000\r\nTZOFFSETFROM:+0000\r\nTZOFFSETTO:+0000\r\n"
                . "END:STANDARD\r\nEND:VTIMEZONE\r\n"
            : '';
        $tzid = $inLic ? 'Zone locale' : $old;

        $events = $this->convertText(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n" . $zone
            . "BEGIN:VEVENT\r\nUID:legacy-1\r\nSUMMARY:Jamboree\r\n"
            . "DTSTART;TZID={$tzid}:20250310T090000\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n"
        );

        $expected = (new \DateTimeImmutable('2025-03-10 09:00:00', new \DateTimeZone($current)))
            ->setTimezone(new \DateTimeZone(IcsEventReader::TIME_ZONE));
        $this->assertCount(1, $events);
        $this->assertSame(IcsEventReader::STATE_EVENT, $events[0]['state'], (string) ($events[0]['reason'] ?? ''));
        $this->assertSame($expected->format('H:i'), $events[0]['start_time']);
    }

    /**
     * Outlook's Windows names for the same three zones: vobject's own map
     * already gives their current names. Pinned, so that an update of it
     * going back to the old ones would be seen (#1238).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('windowsNamesOfRenamedZones')]
    public function testAWindowsNameOfARenamedZoneIsPlaced(string $windows, string $current): void
    {
        $events = $this->convertText(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n"
            . "BEGIN:VEVENT\r\nUID:windows-1\r\nSUMMARY:Jamboree\r\n"
            . "DTSTART;TZID={$windows}:20250310T090000\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n"
        );

        $expected = (new \DateTimeImmutable('2025-03-10 09:00:00', new \DateTimeZone($current)))
            ->setTimezone(new \DateTimeZone(IcsEventReader::TIME_ZONE));
        $this->assertCount(1, $events);
        $this->assertSame(IcsEventReader::STATE_EVENT, $events[0]['state'], (string) ($events[0]['reason'] ?? ''));
        $this->assertSame($expected->format('H:i'), $events[0]['start_time']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function windowsNamesOfRenamedZones(): array
    {
        return [
            'India' => ['India Standard Time', 'Asia/Kolkata'],
            'Greenland' => ['Greenland Standard Time', 'America/Nuuk'],
            'Myanmar' => ['Myanmar Standard Time', 'Asia/Yangon'],
        ];
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function renamedZoneNames(): array
    {
        $cases = [];
        foreach (CurrentZoneNameFinder::RENAMED as $old => $current) {
            $cases[$old . ' as TZID'] = [$old, $current, false];
            $cases[$old . ' as X-LIC-LOCATION'] = [$old, $current, true];
        }

        return $cases;
    }

    /**
     * A zone vobject cannot resolve without throwing is an event the
     * import cannot place, said as such — and PHP's default zone is left
     * as it was.
     */
    public function testAZoneWhoseLookupThrowsIsAnUnknownZone(): void
    {
        $default = date_default_timezone_get();
        $throwing = new class implements \Sabre\VObject\TimezoneGuesser\TimezoneGuesser {
            public function guess(\Sabre\VObject\Component\VTimeZone $vtimezone, ?bool $failIfUncertain = false): ?\DateTimeZone
            {
                throw new \RuntimeException('Unknown or bad timezone');
            }
        };
        // Ahead of vobject's own guessers, for this test only.
        \Sabre\VObject\TimeZoneUtil::addTimezoneGuesser('lic', $throwing);

        try {
            $events = $this->convertText(
                "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n"
                . "BEGIN:VTIMEZONE\r\nTZID:Zone cassée\r\n"
                . "BEGIN:STANDARD\r\nDTSTART:16010101T000000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0100\r\n"
                . "END:STANDARD\r\nEND:VTIMEZONE\r\n"
                . "BEGIN:VEVENT\r\nUID:broken-1\r\nSUMMARY:Jamboree\r\n"
                . "DTSTART;TZID=Zone cassée:20250310T090000\r\nEND:VEVENT\r\n"
                . "END:VCALENDAR\r\n"
            );
        } finally {
            \Sabre\VObject\TimeZoneUtil::clean();
        }

        $this->assertCount(1, $events);
        $this->assertSame(
            ['unreadable', 'fuseau horaire inconnu', 'broken-1'],
            [$events[0]['state'], $events[0]['reason'] ?? null, $events[0]['uid']]
        );
        $this->assertSame($default, date_default_timezone_get());
    }

    public function testAFileThatIsNotACalendarIsRefusedAsAWhole(): void
    {
        $this->expectException(IcsUnreadableException::class);
        $this->convert('illisible.ics');
    }

    public function testACalendarWithoutAnyEventIsRefused(): void
    {
        $file = sys_get_temp_dir() . '/ics_empty_' . bin2hex(random_bytes(4)) . '.ics';
        file_put_contents($file, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n");

        try {
            $this->expectException(IcsUnreadableException::class);
            (new IcsEventReader())->convert($file, $this->out);
        } finally {
            @unlink($file);
        }
    }

    /**
     * A file cut in the middle of an event — a download truncated
     * somewhere — keeps the events before the cut and reports the last.
     */
    public function testAFileEndingInsideAnEventKeepsTheEventsBefore(): void
    {
        $file = sys_get_temp_dir() . '/ics_cut_' . bin2hex(random_bytes(4)) . '.ics';
        file_put_contents(
            $file,
            "\xEF\xBB\xBFBEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:a\nDTSTART;VALUE=DATE:20250101\nSUMMARY:Un\n"
            . "END:VEVENT\nBEGIN:VEVENT\nUID:b\nDTSTART"
        );

        try {
            $events = (new IcsEventReader())->convert($file, $this->out);
            $lines = array_map(
                static fn (string $l): array => json_decode($l, true),
                file($this->out, FILE_IGNORE_NEW_LINES) ?: []
            );
        } finally {
            @unlink($file);
        }

        $this->assertSame(2, $events);
        $this->assertSame('event', $lines[0]['state']);
        $this->assertSame(
            ['unreadable', 'fichier coupé au milieu de cet événement'],
            [$lines[1]['state'], $lines[1]['reason']]
        );
    }

    /**
     * A malformed file loses one event at most: a stray END closes
     * nothing, an event whose VALARM never ended still ends at END:VEVENT,
     * and an event that never ended is reported, not merged with the next.
     */
    public function testUnbalancedComponentsLoseNoOtherEvent(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nEND:VTODO\n"
            . "BEGIN:VEVENT\nUID:a\nDTSTART;VALUE=DATE:20250101\nSUMMARY:Un\nBEGIN:VALARM\nTRIGGER:-PT1H\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:b\nDTSTART;VALUE=DATE:20250102\nSUMMARY:Deux\n"
            . "BEGIN:VEVENT\nUID:c\nDTSTART;VALUE=DATE:20250103\nSUMMARY:Trois\nEND:VEVENT\n"
            . "END:VCALENDAR\nBEGIN:VEVENT\nUID:d\nDTSTART;VALUE=DATE:20250104\nSUMMARY:Quatre\nEND:VEVENT\n"
        );

        $this->assertSame(
            [['event', 'a'], ['unreadable', null], ['event', 'c'], ['event', 'd']],
            array_map(static fn (array $l): array => [$l['state'], $l['uid'] !== '' ? $l['uid'] : null], $lines)
        );
        $this->assertSame('événement non terminé', $lines[1]['reason']);
    }

    /**
     * Two components left open inside one event are closed innermost
     * first, so the event is still read rather than lost.
     */
    public function testTwoNestedComponentsLeftOpenAreClosedInnermostFirst(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:n\nDTSTART;VALUE=DATE:20250101\nSUMMARY:Imbriqué\n"
            . "BEGIN:VALARM\nTRIGGER:-PT1H\nBEGIN:X-SOUS\nX-A:1\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame([['event', 'n']], array_map(
            static fn (array $l): array => [$l['state'], $l['uid']],
            $lines
        ));
    }

    /**
     * Words between angle brackets in a plain-text description are text,
     * not tags to strip: only the tags an HTML export uses mark it as HTML.
     */
    public function testAnglesInAPlainTextDescriptionAreKept(): void
    {
        $record = (new IcsEventReader())->read(
            "BEGIN:VEVENT\r\nUID:t\r\nDTSTART;VALUE=DATE:20250101\r\nSUMMARY:Sortie\r\n"
            . "DESCRIPTION:Apporter <sa> gourde\\, rendez-vous <devant> l'église\r\nEND:VEVENT\r\n"
        );

        $this->assertSame("Apporter <sa> gourde, rendez-vous <devant> l'église", $record['description']);
    }

    /**
     * A recurring event from an old ISO-8859-1 export is still counted as
     * recurring: its non-UTF-8 UID is dropped rather than breaking the
     * JSON record.
     */
    public function testARecurringEventWithANonUtf8UidIsStillRecurring(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:r\xe9union\nDTSTART;VALUE=DATE:20250101\nRRULE:FREQ=WEEKLY\n"
            . "SUMMARY:Hebdo\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame([['recurring', '']], array_map(
            static fn (array $l): array => [$l['state'], $l['uid']],
            $lines
        ));
    }

    public function testAnOversizedEventIsReportedAsSuch(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:gros\nDTSTART;VALUE=DATE:20250101\nSUMMARY:Gros\n"
            . str_repeat("X-PADDING:" . str_repeat('x', 1000) . "\n", 300)
            . "END:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame(['unreadable', 'événement trop volumineux'], [$lines[0]['state'], $lines[0]['reason']]);
    }

    /**
     * One VTIMEZONE is handed to vobject with every event that names it:
     * an enormous one is dropped, and its events are « fuseau inconnu »
     * rather than each parsed with megabytes of definition.
     */
    public function testAnEnormousTimeZoneIsNotKept(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VTIMEZONE\nTZID:Zone/Enorme\n"
            . str_repeat("X-PADDING:" . str_repeat('x', 1000) . "\n", 100)
            . "END:VTIMEZONE\n"
            . "BEGIN:VEVENT\nUID:z\nDTSTART;TZID=Zone/Enorme:20250101T100000\nSUMMARY:Zone\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame(['unreadable', 'fuseau horaire inconnu'], [$lines[0]['state'], $lines[0]['reason']]);
    }

    /**
     * An event that opens hundreds of thousands of components and closes
     * none is dropped as too large, in linear time.
     */
    public function testAnEventOpeningEndlessComponentsIsDroppedQuickly(): void
    {
        $started = microtime(true);
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:x\nDTSTART;VALUE=DATE:20250101\nSUMMARY:X\n"
            . str_repeat("BEGIN:X\n", 200000)
            . "END:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame(['unreadable', 'événement trop volumineux'], [$lines[0]['state'], $lines[0]['reason']]);
        $this->assertLessThan(3.0, microtime(true) - $started);
    }

    /**
     * A component that never closed before the events (a VTIMEZONE cut
     * short) hides none of them.
     */
    public function testAnUnterminatedComponentBeforeTheEventsHidesNone(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VTIMEZONE\nTZID:Coupe\n"
            . "BEGIN:VEVENT\nUID:a\nDTSTART;VALUE=DATE:20250101\nSUMMARY:Un\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:b\nDTSTART;VALUE=DATE:20250102\nSUMMARY:Deux\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertSame(['a', 'b'], array_column($lines, 'uid'));
        $this->assertSame(['event', 'event'], array_column($lines, 'state'));
    }

    /**
     * A TZID that reads as an integer is an int array key in PHP: the
     * event is still judged on its own, never a TypeError for the file.
     */
    public function testANumericTimeZoneNameDoesNotStopTheFile(): void
    {
        $lines = $this->convertText(
            "BEGIN:VCALENDAR\nBEGIN:VTIMEZONE\nTZID:1\nEND:VTIMEZONE\n"
            . "BEGIN:VEVENT\nUID:n\nDTSTART;TZID=1:20250101T100000\nSUMMARY:Numérique\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:ok\nDTSTART;VALUE=DATE:20250102\nSUMMARY:Après\nEND:VEVENT\nEND:VCALENDAR\n"
        );

        $this->assertCount(2, $lines);
        $this->assertSame('ok', $lines[1]['uid']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function convertText(string $ics): array
    {
        $file = sys_get_temp_dir() . '/ics_text_' . bin2hex(random_bytes(4)) . '.ics';
        file_put_contents($file, $ics);
        try {
            (new IcsEventReader())->convert($file, $this->out);
        } finally {
            @unlink($file);
        }

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($this->out, FILE_IGNORE_NEW_LINES) ?: []
        );
    }

    public function testATitleIsKeptOnOneLineAndCutToTheColumn(): void
    {
        $record = (new IcsEventReader())->read(
            "BEGIN:VEVENT\r\nUID:long\r\nDTSTART;VALUE=DATE:20250101\r\nSUMMARY:"
            . str_repeat('é', 250) . "\r\nEND:VEVENT\r\n"
        );

        $this->assertSame(IcsEventReader::MAX_TITLE_CHARS, mb_strlen($record['title']));
        $this->assertStringContainsString('…', $record['title']);
    }

    /**
     * A big calendar is read event by event, not as one document: 5 Mo
     * read whole by vobject took 146 MiB, over the hosting's 128.
     */
    public function testAFiveMegabyteCalendarStaysFarUnderTheMemoryLimit(): void
    {
        $file = sys_get_temp_dir() . '/ics_big_' . bin2hex(random_bytes(4)) . '.ics';
        $handle = fopen($file, 'wb');
        fwrite($handle, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n");
        $i = 0;
        while (ftell($handle) < 5 * 1024 * 1024 - 400) {
            $i++;
            fwrite($handle, "BEGIN:VEVENT\r\nUID:evt-$i@exemple.test\r\n"
                . "DTSTART;TZID=Europe/Brussels:20250101T140000\r\nDTEND;TZID=Europe/Brussels:20250101T170000\r\n"
                . "SUMMARY:Réunion $i\r\nDESCRIPTION:Une description pour remplir le fichier $i\r\nEND:VEVENT\r\n");
        }
        fwrite($handle, "END:VCALENDAR\r\n");
        fclose($handle);

        $before = memory_get_usage();
        memory_reset_peak_usage();
        try {
            $count = (new IcsEventReader())->convert($file, $this->out);
        } finally {
            @unlink($file);
        }

        $this->assertSame($i, $count);
        $this->assertLessThanOrEqual(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function convert(string $fixture): array
    {
        (new IcsEventReader())->convert(dirname(__DIR__, 3) . '/fixtures/data-migration/ics/' . $fixture, $this->out);

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($this->out, FILE_IGNORE_NEW_LINES) ?: []
        );
    }

    /**
     * @param array<string, mixed> $event
     * @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed}
     */
    private static function when(array $event): array
    {
        return [$event['start_date'], $event['end_date'], $event['start_time'], $event['end_time']];
    }
}
