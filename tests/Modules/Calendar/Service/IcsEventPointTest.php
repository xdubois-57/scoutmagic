<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Service;

use Core\Geo\GeoPoint;
use Modules\Calendar\Repository\CalendarEvent;
use Modules\Calendar\Service\IcsBuilder;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * The location's point in the ICS feed (#1894): GEO for the clients that
 * read the standard, X-APPLE-STRUCTURED-LOCATION for Apple Calendar — and
 * nothing at all for an event without a point. Read back with sabre/vobject,
 * a parser of its own, so a quoting or folding mistake shows as a value
 * that does not round-trip rather than as a string that merely matches.
 */
final class IcsEventPointTest extends TestCase
{
    private function event(?string $location, ?GeoPoint $point): CalendarEvent
    {
        return new CalendarEvent(
            7,
            10,
            'Sortie',
            '2026-03-15',
            null,
            '14:00:00',
            '17:00:00',
            $location,
            null,
            2,
            false,
            null,
            '2026-03-01 10:00:00',
            $point,
            true
        );
    }

    private function parse(CalendarEvent $event): VCalendar
    {
        $calendar = Reader::read((new IcsBuilder())->build('Test', [$event]));
        \assert($calendar instanceof VCalendar);

        return $calendar;
    }

    public function testAnEventWithoutAPointCarriesTheTextAlone(): void
    {
        $ics = (new IcsBuilder())->build('Test', [$this->event('Local', null)]);

        $this->assertStringContainsString('LOCATION:Local', $ics);
        $this->assertStringNotContainsString('GEO:', $ics);
        $this->assertStringNotContainsString('X-APPLE-STRUCTURED-LOCATION', $ics);
    }

    public function testAPointIsWrittenAsGeoAndAsAnAppleStructuredLocation(): void
    {
        $vevent = $this->parse($this->event('Rue des Grottes 12, Han-sur-Lesse', new GeoPoint(50.125, 5.1875)))
            ->VEVENT;

        $this->assertSame([50.125, 5.1875], $vevent->GEO?->getParts());
        $this->assertSame('Rue des Grottes 12, Han-sur-Lesse', (string) $vevent->LOCATION);
        $apple = $vevent->{'X-APPLE-STRUCTURED-LOCATION'};
        $this->assertSame('geo:50.125000,5.187500', (string) $apple);
        $this->assertSame('URI', (string) $apple['VALUE']);
        $this->assertSame('Rue des Grottes 12, Han-sur-Lesse', (string) $apple['X-TITLE']);
        $this->assertSame('Rue des Grottes 12, Han-sur-Lesse', (string) $apple['X-ADDRESS']);
        $this->assertSame('70', (string) $apple['X-APPLE-RADIUS']);
        $this->assertSame([], $this->parse($this->event('Local', new GeoPoint(50.0, 4.0)))->validate());
    }

    /**
     * A location is free text: quotes, semicolons, colons and a caret must
     * all survive the parameter, and a long one must fold without breaking
     * it (RFC 6868 carets inside a quoted value).
     */
    public function testAnAwkwardLocationSurvivesTheParameterQuoting(): void
    {
        $text = 'Ferme « Le Chêne » ; entrée "B" : chemin^2, ' . str_repeat('très long ', 8);
        $ics = (new IcsBuilder())->build('Test', [$this->event($text, new GeoPoint(-33.8, 151.2))]);

        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $calendar = Reader::read($ics, Reader::OPTION_FORGIVING);
        \assert($calendar instanceof VCalendar);
        $apple = $calendar->VEVENT->{'X-APPLE-STRUCTURED-LOCATION'};
        $this->assertSame(trim($text), (string) $apple['X-TITLE']);
        $this->assertSame('geo:-33.800000,151.200000', (string) $apple);
        $this->assertStringContainsString("\r\nGEO:-33.800000;151.200000\r\n", $ics);
    }

    public function testAPointWithoutAnyTextStillGivesThePin(): void
    {
        $apple = $this->parse($this->event(null, new GeoPoint(50.0, 4.0)))->VEVENT->{'X-APPLE-STRUCTURED-LOCATION'};

        $this->assertSame('geo:50.000000,4.000000', (string) $apple);
        $this->assertNull($apple['X-TITLE']);
    }
}
