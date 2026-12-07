<?php

declare(strict_types=1);

namespace Tests\Core\Support;

use Core\Debug\MeasurementWindow;
use Core\Support\LogTokenRedaction;
use Core\Support\SupportPackageFreshness;
use Core\Support\SupportPackageService;
use PHPUnit\Framework\TestCase;

/**
 * When the archive that exists is too old to go with a ticket opened now
 * (issue #1481). Driven with an explicit clock: the boundaries are the
 * point, and a test that waits cannot sit on one.
 */
final class SupportPackageFreshnessTest extends TestCase
{
    private const NOW = 1_790_000_000;

    /** A package whose logs were masked at the current version, as the settings store it. */
    private static function masked(): string
    {
        return (string) LogTokenRedaction::VERSION;
    }

    private static function stamp(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->format(\DateTimeInterface::ATOM);
    }

    public function testATenMinuteOldArchiveMayGoAsItIs(): void
    {
        $this->assertNull(SupportPackageFreshness::staleReason(self::stamp(self::NOW - 600), null, self::NOW, self::masked()));
    }

    public function testAFiveDayOldArchiveIsTooOld(): void
    {
        $this->assertSame(
            SupportPackageFreshness::REASON_AGE,
            SupportPackageFreshness::staleReason(self::stamp(self::NOW - 5 * 86400), null, self::NOW, self::masked())
        );
    }

    public function testTheThresholdIsTheBoundary(): void
    {
        $limit = SupportPackageFreshness::MAX_AGE_SECONDS;

        $this->assertNull(SupportPackageFreshness::staleReason(self::stamp(self::NOW - $limit), null, self::NOW, self::masked()));
        $this->assertSame(
            SupportPackageFreshness::REASON_AGE,
            SupportPackageFreshness::staleReason(self::stamp(self::NOW - $limit - 1), null, self::NOW, self::masked())
        );
    }

    /**
     * Short enough to matter within the seven days an archive is kept,
     * long enough for the page's own sequence — a window of at most
     * MAX_MINUTES, then a generation, then the form — to use the archive
     * it just produced.
     */
    public function testTheThresholdSitsBetweenAWindowAndTheRetention(): void
    {
        $this->assertGreaterThan(MeasurementWindow::MAX_MINUTES * 60 * 2, SupportPackageFreshness::MAX_AGE_SECONDS);
        $this->assertLessThan(SupportPackageService::RETENTION_DAYS * 86400, SupportPackageFreshness::MAX_AGE_SECONDS);
    }

    public function testAnArchiveBuiltBeforeTheLastWindowIsTooOldWhateverItsAge(): void
    {
        $this->assertSame(
            SupportPackageFreshness::REASON_MEASUREMENT_WINDOW,
            SupportPackageFreshness::staleReason(self::stamp(self::NOW - 1200), self::NOW - 900, self::NOW, self::masked())
        );
    }

    public function testAnArchiveBuiltAfterTheLastWindowCarriesItsMeasurements(): void
    {
        $this->assertNull(SupportPackageFreshness::staleReason(self::stamp(self::NOW - 600), self::NOW - 900, self::NOW, self::masked()));
    }

    /** A window still open is recording up to now. */
    public function testAWindowStillOpenCountsUpToNow(): void
    {
        $this->assertSame(
            SupportPackageFreshness::REASON_MEASUREMENT_WINDOW,
            SupportPackageFreshness::staleReason(self::stamp(self::NOW - 60), self::NOW + 240, self::NOW, self::masked())
        );
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function unreadableStamps(): array
    {
        return ['absent' => [null], 'empty' => [''], 'prose' => ['hier soir'], 'zero date' => ['0000-00-00 00:00:00']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableStamps')]
    public function testAnArchiveWhoseStampCannotBeReadIsNeverTakenAsRecent(?string $stamp): void
    {
        $this->assertSame(
            SupportPackageFreshness::REASON_UNDATED,
            SupportPackageFreshness::staleReason($stamp, null, self::NOW, self::masked())
        );
        $this->assertNull(SupportPackageFreshness::ageHours($stamp, self::NOW));
    }

    public function testTheAgeIsInHoursToOneDecimal(): void
    {
        $this->assertSame(120.0, SupportPackageFreshness::ageHours(self::stamp(self::NOW - 5 * 86400), self::NOW));
        $this->assertSame(0.2, SupportPackageFreshness::ageHours(self::stamp(self::NOW - 600), self::NOW));
    }

    /** The stamp is UTC; the comparison must not depend on the zone it is written in. */
    public function testTheSameInstantWrittenInAnotherZoneGivesTheSameAnswer(): void
    {
        $brussels = (new \DateTimeImmutable('@' . (self::NOW - 600)))
            ->setTimezone(new \DateTimeZone('Europe/Brussels'))
            ->format(\DateTimeInterface::ATOM);

        $this->assertNull(SupportPackageFreshness::staleReason($brussels, null, self::NOW, self::masked()));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unmaskedVersions(): array
    {
        return [
            'built before the masking existed' => [null],
            'cleared' => [''],
            'an older masking' => [(string) (LogTokenRedaction::VERSION - 1)],
            'not a number' => ['v1'],
        ];
    }

    /**
     * A package built minutes ago is still refused when its logs were not
     * masked at the current version: the consent box says they are, and
     * age is not what decides that.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unmaskedVersions')]
    public function testAnArchiveWithoutTheCurrentMaskingIsNeverFreshEnoughToSend(mixed $version): void
    {
        $this->assertSame(
            SupportPackageFreshness::REASON_UNMASKED_LOGS,
            SupportPackageFreshness::staleReason(self::stamp(self::NOW - 60), null, self::NOW, $version)
        );
    }

    public function testAnArchiveMaskedAtTheCurrentOrALaterVersionMayGo(): void
    {
        $this->assertNull(SupportPackageFreshness::staleReason(self::stamp(self::NOW - 60), null, self::NOW, self::masked()));
        $this->assertNull(SupportPackageFreshness::staleReason(
            self::stamp(self::NOW - 60),
            null,
            self::NOW,
            (string) (LogTokenRedaction::VERSION + 1)
        ));
    }
}
