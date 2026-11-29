<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Geo;

use Core\Geo\AddressLocator;
use Core\Geo\AddressLookup;
use Core\Geo\GeocodingResult;
use Core\Geo\GeocodingService;
use Core\Geo\GeoPoint;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The carpool map's live address lookup (issue #642): what reaches
 * Nominatim, how often, and what the caller is told when there is no point
 * (issue #692). Waiting for the slot and giving way to a newer request need
 * two real connections: AddressLocatorOnMysqlTest.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AddressLocatorTest extends TestCase
{
    private \PDO $pdo;

    /** @var list<string> the lines that actually left for Nominatim */
    private array $sent = [];

    /** @var list<int> every pause the locator asked for, in microseconds */
    private array $pauses = [];

    /** @var array{latitude: float, longitude: float}|null */
    private ?array $answer = ['latitude' => 50.1234, 'longitude' => 4.5678];

    /** @var string|null set: the service answers « unavailable » with this status */
    private ?string $unavailable = null;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
    }

    public function testAFoundAddressIsReturnedAndOnlyItsFingerprintIsKept(): void
    {
        $lookup = $this->locator()->locate('  Gîte de Han,   rue des Grottes 12 ', 7);

        $this->assertSame(AddressLookup::FOUND, $lookup->status);
        $point = $lookup->point;
        $this->assertNotNull($point);
        $this->assertSame(50.1234, $point->latitude);
        $this->assertSame(4.5678, $point->longitude);
        $this->assertSame(['Gîte de Han, rue des Grottes 12'], $this->sent, 'sent once, whitespace collapsed');

        $stmt = $this->pdo->prepare('SELECT * FROM geocoding_cache');
        $stmt->execute();
        $row = $stmt->fetch();
        $this->assertSame(64, strlen((string) $row['fingerprint']));
        $this->assertStringNotContainsString('Grottes', implode(' ', array_map('strval', $row)));
    }

    public function testTheSameAddressAskedAgainIsServedFromTheCache(): void
    {
        $this->locator()->locate('Rue des Grottes 12, Han', 7);
        $again = $this->locator()->locate('rue des grottes 12,  HAN', 8);

        $this->assertSame(AddressLookup::FOUND, $again->status);
        $this->assertCount(1, $this->sent, 'the folded address is the same place');
        $this->assertSame(1, $this->rows('geocoding_lookups'), 'a cached answer is never queued');
    }

    public function testAddressesInNonLatinScriptsDoNotShareOneCacheKey(): void
    {
        // Folding to ASCII would reduce both to « 12 »: one key, one point.
        $this->locator()->locate('Οδός Αθηνάς 12', 7);
        $this->answer = ['latitude' => 40.64, 'longitude' => 22.94];
        $second = $this->locator()->locate('Οδός Εγνατίας 12', 7);

        $this->assertCount(2, $this->sent);
        $this->assertSame(40.64, $second->point?->latitude);
    }

    public function testNothingFoundIsCachedForHoursNotForMonths(): void
    {
        $this->answer = null;
        $this->assertSame(AddressLookup::NOT_FOUND, $this->locator()->locate('Le pré de Jules', 7)->status);
        $this->assertSame(AddressLookup::NOT_FOUND, $this->locator()->locate('Le pré de Jules', 7)->status);
        $this->assertCount(1, $this->sent);

        $this->ageCache('-' . (AddressLocator::NOT_FOUND_TTL_HOURS + 1) . ' hours');
        $this->answer = ['latitude' => 50.5, 'longitude' => 4.5];

        $this->assertSame(AddressLookup::FOUND, $this->locator()->locate('Le pré de Jules', 7)->status);
        $this->assertCount(2, $this->sent);
    }

    /**
     * Issue #1491: a refusal or an outage used to come back as null, was
     * cached as « not found » for six hours, and the form said
     * « introuvable » about an address the service had never looked at.
     */
    public function testAnUnavailableServiceIsSaidSoAndNeverCached(): void
    {
        foreach (['429', '503', GeocodingResult::STATUS_NETWORK] as $status) {
            $this->unavailable = $status;
            $this->assertSame(
                AddressLookup::UNAVAILABLE,
                $this->locator()->locate('Rue des Grottes 12, Han', 7)->status,
                "status {$status}"
            );
        }
        $this->assertSame(0, $this->rows('geocoding_cache'), 'an outage says nothing about the address');

        // The service is back: the very next lookup asks it again.
        $this->unavailable = null;
        $this->assertSame(AddressLookup::FOUND, $this->locator()->locate('Rue des Grottes 12, Han', 7)->status);
        $this->assertCount(4, $this->sent);
    }

    public function testAFoundPointIsServedFromTheCacheForMonths(): void
    {
        $this->locator()->locate('Rue des Grottes 12, Han', 7);
        $this->ageCache('-' . (AddressLocator::FOUND_TTL_DAYS - 1) . ' days');

        $this->assertSame(AddressLookup::FOUND, $this->locator()->locate('Rue des Grottes 12, Han', 7)->status);
        $this->assertCount(1, $this->sent);
    }

    public function testALineTooShortOrTooLongToMeanAPlaceIsNeverSent(): void
    {
        $this->assertSame(AddressLookup::NOT_FOUND, $this->locator()->locate('   ab  ', 7)->status);
        $this->assertSame(AddressLookup::NOT_FOUND, $this->locator()->locate(str_repeat('a', 256), 7)->status);

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->rows('geocoding_lookups'));
    }

    /**
     * The per-account quota is gone (issue #692): the maintainer decided a
     * quota must never be why an address is not found. An account that has
     * already looked up a hundred addresses still gets the next one.
     */
    public function testNoQuotaEverStopsAnAddressFromBeingLookedUp(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO geocoding_lookups (user_account_id, created_at) VALUES (?, ?)');
        for ($i = 0; $i < 100; $i++) {
            $stmt->execute([7, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        }

        $this->assertSame(AddressLookup::FOUND, $this->locator()->locate('Rue des Grottes 12, Han', 7)->status);
        $this->assertSame(['Rue des Grottes 12, Han'], $this->sent);
    }

    public function testADatabaseFailureIsAnswerUnavailableNotAnError(): void
    {
        $this->pdo->prepare('DROP TABLE geocoding_cache')->execute();

        $this->assertSame(AddressLookup::UNAVAILABLE, $this->locator()->locate('Rue des Grottes 12, Han', 7)->status);
        $this->assertSame([], $this->sent);
    }

    public function testTheLockIsHeldForAFullSecondAfterTheCallBegan(): void
    {
        // The clock reads 99.9 when the wait's deadline is set, 100.0 when
        // the call begins and 100.25 after it.
        $readings = [99.9, 100.0, 100.25];
        $locator = $this->locator(static function () use (&$readings): float {
            return array_shift($readings) ?? 100.25;
        });

        $locator->locate('Rue des Grottes 12, Han', 7);

        $this->assertSame([750_000], $this->pauses);
    }

    public function testASlowCallIsNotPausedFurther(): void
    {
        $readings = [99.9, 100.0, 101.5];
        $locator = $this->locator(static function () use (&$readings): float {
            return array_shift($readings) ?? 101.5;
        });

        $locator->locate('Rue des Grottes 12, Han', 7);

        $this->assertSame([], $this->pauses);
    }

    /** @param (\Closure(): float)|null $clock */
    private function locator(?\Closure $clock = null): AddressLocator
    {
        $test = $this;
        $geocoder = new class ($test) extends GeocodingService {
            public function __construct(private AddressLocatorTest $test)
            {
                parent::__construct('https://unit.test');
            }

            public function geocodeLine(?string $line): GeocodingResult
            {
                return $this->test->answer((string) $line);
            }
        };

        return new AddressLocator(
            $this->pdo,
            $geocoder,
            function (int $microseconds): void {
                $this->pauses[] = $microseconds;
            },
            $clock ?? static fn(): float => 100.0
        );
    }

    /**
     * The fake geocoder's answer, recording what was sent.
     */
    public function answer(string $line): GeocodingResult
    {
        $this->sent[] = $line;
        if ($this->unavailable !== null) {
            return GeocodingResult::unavailable($this->unavailable);
        }

        return $this->answer !== null
            ? GeocodingResult::found(new GeoPoint($this->answer['latitude'], $this->answer['longitude']))
            : GeocodingResult::unknown();
    }

    private function rows(string $table): int
    {
        $sql = [
            'geocoding_cache' => 'SELECT COUNT(*) FROM geocoding_cache',
            'geocoding_lookups' => 'SELECT COUNT(*) FROM geocoding_lookups',
        ][$table];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function ageCache(string $modifier): void
    {
        $this->pdo->prepare('UPDATE geocoding_cache SET looked_up_at = ?')
            ->execute([(new \DateTimeImmutable($modifier))->format('Y-m-d H:i:s')]);
    }
}
