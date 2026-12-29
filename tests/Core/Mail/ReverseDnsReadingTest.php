<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Mail\ReverseDnsReading;
use Core\Mail\ReverseDnsRows;
use PHPUnit\Framework\TestCase;
use Tests\Core\Net\ScriptedReverseLookup;

/** Issue #2164: reverse name, then forward confirmation, of the local send's address. */
final class ReverseDnsReadingTest extends TestCase
{
    private const ADDRESS = '198.51.100.7';

    /**
     * @param list<string>|null $names
     * @param array<string, list<string>|null> $hosts
     * @return array<string, mixed>
     */
    private static function take(?array $names, array $hosts = [], string $address = self::ADDRESS): array
    {
        $lookup = new ScriptedReverseLookup([$address => $names], $hosts);

        return ReverseDnsReading::take($lookup, true, $address);
    }

    public function testANameThatAnswersOnTheAddressIsConfirmed(): void
    {
        $reading = self::take(['Serveur.example.be.'], ['serveur.example.be' => [self::ADDRESS]]);

        $this->assertSame(ReverseDnsReading::OK, $reading['ptr']['state']);
        $this->assertSame(['serveur.example.be'], $reading['ptr']['names']);
        $this->assertSame(ReverseDnsReading::OK, $reading['forward']['state']);
        $this->assertSame('serveur.example.be', $reading['forward']['name']);
    }

    public function testTheAddressAmongSeveralIsEnoughAndSoIsAnyOfTheNames(): void
    {
        $reading = self::take(['a.example.be', 'b.example.be'], [
            'a.example.be' => ['203.0.113.1'],
            'b.example.be' => ['203.0.113.2', self::ADDRESS],
        ]);

        $this->assertSame(ReverseDnsReading::OK, $reading['forward']['state']);
        $this->assertSame('b.example.be', $reading['forward']['name']);
    }

    public function testAnIpv6AddressIsAskedInItsFamilyAndComparedAsBytes(): void
    {
        $lookup = new ScriptedReverseLookup(
            ['2001:db8::25' => ['six.example.be']],
            ['six.example.be' => ['2001:0DB8:0000::0025']]
        );

        $reading = ReverseDnsReading::take($lookup, true, '2001:db8::25');

        $this->assertSame(ReverseDnsReading::OK, $reading['forward']['state']);
        $this->assertSame([true], $lookup->families);
    }

    public function testNoNameIsAConfirmedAbsenceAndTheForwardCheckCannotBeDone(): void
    {
        $reading = self::take([]);

        $this->assertSame(ReverseDnsReading::MISSING, $reading['ptr']['state']);
        $this->assertSame(ReverseDnsReading::UNVERIFIED, $reading['forward']['state']);
        $this->assertSame(ReverseDnsReading::NO_NAME, $reading['forward']['reason']);
    }

    public function testWhatTheZoneWritesIsOnlyKeptWhenItReadsAsAHostName(): void
    {
        $reading = self::take(['<script>alert(1)</script>', 'localhost']);

        $this->assertSame(ReverseDnsReading::MISSING, $reading['ptr']['state']);
        $this->assertSame([], $reading['ptr']['names']);
    }

    public function testANameThatAnswersElsewhereIsAMismatchShowingNoPrivateAddress(): void
    {
        $reading = self::take(['a.example.be'], ['a.example.be' => ['203.0.113.1', '10.0.0.4']]);

        $this->assertSame(ReverseDnsReading::MISMATCH, $reading['forward']['state']);
        $this->assertSame(['203.0.113.1'], $reading['forward']['addresses']);
    }

    public function testEachNameIsShownWithItsOwnAddressesOnly(): void
    {
        $reading = self::take(['a.example.be', 'b.example.be'], ['b.example.be' => ['203.0.113.9']]);

        $this->assertSame('b.example.be', $reading['forward']['name']);
        $this->assertSame(['203.0.113.9'], $reading['forward']['addresses']);
    }

    public function testNamesLeftUntriedNeverMakeAMismatch(): void
    {
        $names = ['a.example.be', 'b.example.be', 'c.example.be', 'd.example.be', 'e.example.be', 'f.example.be'];

        $reading = self::take($names, ['f.example.be' => [self::ADDRESS]]);

        $this->assertSame(array_slice($names, 0, 5), $reading['ptr']['names']);
        $this->assertSame(ReverseDnsReading::UNVERIFIED, $reading['forward']['state']);
        $this->assertSame(ReverseDnsReading::TOO_MANY_NAMES, $reading['forward']['reason']);
    }

    public function testANameNoResolverIsAskedAboutIsSaidSoRatherThanReadAsSilence(): void
    {
        $lookup = new ScriptedReverseLookup([self::ADDRESS => ['mail_server.example.be']], []);

        $reading = ReverseDnsReading::take($lookup, true, self::ADDRESS);

        $this->assertSame(ReverseDnsReading::OK, $reading['ptr']['state']);
        $this->assertSame(ReverseDnsReading::UNSUPPORTED_NAME, $reading['forward']['reason']);
        $this->assertSame([], $lookup->families, 'Nothing was asked for it.');
    }

    public function testAResolverThatDoesNotAnswerIsNeverAnAbsence(): void
    {
        $silent = self::take(null);
        $halfSilent = self::take(['a.example.be', 'b.example.be'], [
            'a.example.be' => null,
            'b.example.be' => ['203.0.113.1'],
        ]);

        $this->assertSame(ReverseDnsReading::UNVERIFIED, $silent['ptr']['state']);
        $this->assertSame(ReverseDnsReading::NO_ANSWER, $silent['ptr']['reason']);
        $this->assertSame(ReverseDnsReading::UNVERIFIED, $silent['forward']['state']);
        $this->assertSame(ReverseDnsReading::UNVERIFIED, $halfSilent['forward']['state']);
        $this->assertSame(ReverseDnsReading::NO_ANSWER, $halfSilent['forward']['reason']);
    }

    public function testWithoutAKnownAddressOrALocalSendNothingIsAsked(): void
    {
        $lookup = new ScriptedReverseLookup([], []);

        $unknown = ReverseDnsReading::take($lookup, true, null);
        $lanes = ReverseDnsReading::take($lookup, null, self::ADDRESS);
        $unused = ReverseDnsReading::take($lookup, false, self::ADDRESS);

        $this->assertSame([], $lookup->asked);
        $this->assertSame(ReverseDnsReading::UNKNOWN_ADDRESS, $unknown['ptr']['reason']);
        $this->assertSame(ReverseDnsReading::UNKNOWN_LANES, $lanes['ptr']['reason']);
        $this->assertSame(ReverseDnsReading::NOT_APPLICABLE, $unused['ptr']['state']);
        $this->assertSame(ReverseDnsReading::NOT_APPLICABLE, $unused['forward']['state']);
        $this->assertNull($unused['address']);
    }

    public function testTheRowsSayWhichAddressAndWhatCameBack(): void
    {
        $rows = ReverseDnsRows::from(
            self::take(['a.example.be'], ['a.example.be' => ['203.0.113.1']]) + ['at' => '2026-12-01 08:05:00']
        );

        $this->assertSame(['DNS inverse (PTR)', 'DNS direct (A/AAAA)'], array_column($rows, 'label'));
        $this->assertSame(['En place', 'Ne correspond pas'], array_column($rows, 'status'));
        $this->assertSame(['success', 'warning'], array_column($rows, 'tone'));
        $this->assertSame(
            self::ADDRESS . ' (vérifiée le 01/12/2026 à 08:05)',
            $rows[0]['lines'][0]['value']
        );
        $this->assertSame('203.0.113.1', $rows[1]['lines'][2]['value']);
    }

    public function testAStoredValueNobodyCanReadIsNeverShownAsASuccess(): void
    {
        $this->assertSame([], ReverseDnsRows::from(null));

        $rows = ReverseDnsRows::from(['ptr' => ['state' => 'whatever']]);

        $this->assertSame(['Non vérifié', 'Non vérifié'], array_column($rows, 'status'));
        $this->assertSame([[], []], array_column($rows, 'lines'));
    }
}
