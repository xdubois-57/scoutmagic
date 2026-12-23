<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Dmarc;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Mail\Feedback\Dmarc\SourceNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Net\ScriptedReverseLookup;
use Tests\DatabaseTestHelper;

/**
 * Who runs a sending server, when the DNS confirms it (issue #2016) — every
 * case through the stored reading, the only road the page has.
 */
#[Group('database')]
final class SourceNamesTest extends TestCase
{
    private const IP = '203.0.113.42';

    private SettingService $settings;

    protected function setUp(): void
    {
        $this->settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        $this->settings->register(SourceNames::SETTING_KEY, '', 'text', 'Noms', '', null, null, null, false, 58);
    }

    private function refresh(
        ScriptedReverseLookup $lookup,
        array $addresses = [self::IP],
        string $at = '2026-12-01 08:00:00',
        float $budget = 5.0
    ): array {
        return SourceNames::refresh($this->settings, $addresses, $lookup, $budget, new \DateTimeImmutable($at));
    }

    private function assertReading(?string $state, ?string $name, string $at, string $address = self::IP): void
    {
        $names = SourceNames::remembered($this->settings);
        $now = new \DateTimeImmutable($at);
        $this->assertSame($state, $names->stateFor($address, $now));
        $this->assertSame($name, $names->nameFor($address, $now));
    }

    /**
     * @return array<string, array{list<string>|null, array<string, list<string>|null>, string, ?string}>
     */
    public static function answers(): array
    {
        $named = 'mail7.hebergeur.example';

        return [
            'confirmed, whatever its case and final dot' => [
                ['Mail7.Hebergeur.example.'], [$named => [self::IP]], SourceNames::NAMED, $named,
            ],
            'no PTR' => [[], [], SourceNames::NONE, null],
            'a name that answers with another address' => [
                ['smtp.google.example'], ['smtp.google.example' => ['198.51.100.1']], SourceNames::UNCONFIRMED, null,
            ],
            'a name that publishes nothing' => [[$named], [], SourceNames::UNCONFIRMED, null],
            'several names, the confirmed one wins' => [
                ['z.example', 'b.example', 'a.example'],
                ['a.example' => ['198.51.100.1'], 'b.example' => [self::IP], 'z.example' => [self::IP]],
                SourceNames::NAMED,
                'b.example',
            ],
            'the resolver did not answer' => [null, [], SourceNames::FAILED, null],
            'the confirmation did not answer' => [[$named], [$named => null], SourceNames::FAILED, null],
            'a name that is not a host name' => [
                ['<script>alert(1)</script>', '203.0.113.42', 'seul'], [], SourceNames::UNCONFIRMED, null,
            ],
            'a name too long to keep' => [
                [str_repeat('a.', 80) . 'example'], [], SourceNames::UNCONFIRMED, null,
            ],
        ];
    }

    /**
     * @param list<string>|null $pointers
     * @param array<string, list<string>|null> $hosts
     */
    #[DataProvider('answers')]
    public function testWhatEachAnswerBecomes(?array $pointers, array $hosts, string $state, ?string $name): void
    {
        $this->refresh(new ScriptedReverseLookup([self::IP => $pointers], $hosts));

        $this->assertReading($state, $name, '2026-12-01 09:00:00');
    }

    public function testAnIpv6SourceIsConfirmedInItsOwnFamilyAndAnySpelling(): void
    {
        $lookup = new ScriptedReverseLookup(
            ['2a01:0111:0f40::0007' => ['six.example']],
            ['six.example' => ['2a01:111:f40::7']]
        );

        $this->refresh($lookup, ['2a01:0111:0f40::0007']);

        $this->assertReading(SourceNames::NAMED, 'six.example', '2026-12-01 09:00:00', '2a01:111:f40:0::7');
        $this->assertSame([true], $lookup->families);
    }

    /** @return array<string, array{list<string>|null, array<string, list<string>>, int}> */
    public static function validities(): array
    {
        return [
            'a name' => [['a.example'], ['a.example' => [self::IP]], 30],
            'an absence' => [[], [], 7],
            'a failure' => [null, [], 1],
        ];
    }

    /**
     * An answer is asked again once expired, and not a day before; expired,
     * it says nothing on the page.
     *
     * @param list<string>|null $pointers
     * @param array<string, list<string>> $hosts
     */
    #[DataProvider('validities')]
    public function testEachAnswerStandsForItsOwnTime(?array $pointers, array $hosts, int $days): void
    {
        $lookup = new ScriptedReverseLookup([self::IP => $pointers], $hosts);
        $taken = new \DateTimeImmutable('2026-12-01 08:00:00');
        $this->refresh($lookup);

        $this->refresh($lookup, at: $taken->modify("+{$days} days -1 minute")->format('Y-m-d H:i:s'));
        $this->assertCount(1, $lookup->asked);

        $expired = $taken->modify("+{$days} days")->format('Y-m-d H:i:s');
        $this->assertReading(null, null, $expired);
        $this->refresh($lookup, at: $expired);
        $this->assertCount(2, $lookup->asked);
    }

    public function testAnExhaustedBudgetKeepsWhatWasKnownAndAsksNothing(): void
    {
        $this->refresh(new ScriptedReverseLookup([self::IP => ['a.example']], ['a.example' => [self::IP]]));
        $late = new ScriptedReverseLookup([], []);

        $counts = $this->refresh($late, [self::IP, '203.0.113.43'], '2027-02-01 08:00:00', 0.0);

        $this->assertSame([], $late->asked);
        $this->assertSame(['asked' => 0, 'named' => 0, 'failed' => 0, 'postponed' => 2], $counts);
        $this->assertReading(SourceNames::NAMED, 'a.example', '2026-12-02 08:00:00');
        $this->assertReading(null, null, '2027-02-01 08:00:00');
    }

    /** Addresses whose zone never answers must not be first in line every day. */
    public function testTheOnesThatFailedAreAskedLast(): void
    {
        $this->refresh(new ScriptedReverseLookup(['203.0.113.1' => null], []), ['203.0.113.1']);
        $next = new ScriptedReverseLookup([], []);

        $this->refresh($next, ['203.0.113.1', '203.0.113.2', '203.0.113.3'], '2026-12-03 08:00:00');

        $this->assertSame(['203.0.113.2', '203.0.113.3', '203.0.113.1'], $next->asked);
    }

    /** An answer that ate the whole budget is filed as a failure, not asked first again. */
    public function testAnAnswerThatOutlastsTheBudgetIsAFailure(): void
    {
        $slow = $this->createStub(\Core\Net\ReverseLookup::class);
        $slow->method('namesFor')->willReturnCallback(static function (): array {
            usleep(60_000);

            return ['lent.example'];
        });

        $counts = SourceNames::refresh($this->settings, [self::IP, '203.0.113.43'], $slow, 0.05);

        $this->assertSame(['asked' => 1, 'named' => 0, 'failed' => 1, 'postponed' => 1], $counts);
        $this->assertSame(SourceNames::FAILED, SourceNames::remembered($this->settings)->stateFor(self::IP));
    }

    public function testAPrivateAddressIsNeverAsked(): void
    {
        $lookup = new ScriptedReverseLookup([], []);

        $this->refresh($lookup, ['10.0.0.4', 'pas une adresse', '127.0.0.1']);

        $this->assertSame([], $lookup->asked);
        $this->assertReading(SourceNames::NONE, null, '2026-12-01 09:00:00', '10.0.0.4');
    }

    /** The list is bounded, and what it stores always fits the setting's TEXT column. */
    public function testTheReadingIsBounded(): void
    {
        $longest = str_repeat(str_repeat('a', 60) . '.', 2) . 'exemple.example';
        $addresses = $hosts = $pointers = [];
        for ($i = 0; $i < SourceNames::MAX_ADDRESSES + 5; $i++) {
            $addresses[] = $address = sprintf('2a01:1111:2222:3333:4444:5555:6666:%x', 0x1000 + $i);
            $pointers[$address] = [$longest];
        }
        $hosts[$longest] = $addresses;
        $lookup = new ScriptedReverseLookup($pointers, $hosts);

        $this->refresh($lookup, $addresses);

        $this->assertCount(SourceNames::MAX_ADDRESSES, $lookup->asked);
        $this->assertLessThan(65535, strlen((string) $this->settings->get(SourceNames::SETTING_KEY)));
        $this->assertReading(null, null, '2026-12-01 09:00:00', end($addresses));
    }

    public function testAnUnreadableReadingNamesNobody(): void
    {
        $good = ['a' => self::IP, 's' => 'named', 'n' => 'a.example', 'at' => '2026-12-01 08:00:00'];
        foreach (
            [
                'pas du JSON',
                '"texte"',
                json_encode(['x']),
                json_encode([['n' => '<b>'] + $good]),
                json_encode([['s' => 'inconnu'] + $good]),
                json_encode([['at' => 'hier'] + $good]),
                json_encode([['a' => 'x'] + $good]),
            ] as $stored
        ) {
            $this->settings->setInternal(SourceNames::SETTING_KEY, (string) $stored);
            $this->assertReading(null, null, '2026-12-01 09:00:00');
        }
    }
}
