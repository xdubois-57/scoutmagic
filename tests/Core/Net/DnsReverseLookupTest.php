<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Net;

use Core\Net\DnsReverseLookup;
use PHPUnit\Framework\TestCase;

/**
 * The question asked and the answer read, without a resolver (issue #2016).
 */
final class DnsReverseLookupTest extends TestCase
{
    /** @param array<int, array<string, mixed>>|false $answer */
    private function lookup(array|false $answer): DnsReverseLookup
    {
        return new class ($answer) extends DnsReverseLookup {
            /** @var list<array{string, int}> */
            public array $asked = [];

            /** @param array<int, array<string, mixed>>|false $answer */
            public function __construct(private array|false $answer)
            {
            }

            protected function query(string $name, int $type): array|false
            {
                $this->asked[] = [$name, $type];

                return $this->answer;
            }
        };
    }

    public function testTheReverseZoneOfBothFamilies(): void
    {
        $this->assertSame('7.100.51.198.in-addr.arpa', DnsReverseLookup::reverseZone('198.51.100.7'));
        $this->assertSame(
            '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            DnsReverseLookup::reverseZone('2001:db8::1')
        );
        $this->assertNull(DnsReverseLookup::reverseZone('pas une adresse'));
    }

    public function testNamesAreReadFromThePtrRecords(): void
    {
        $lookup = $this->lookup([
            ['target' => 'a.example'],
            ['target' => ''],
            ['autre' => 'x'],
            ['target' => 'b.example'],
        ]);

        $this->assertSame(['a.example', 'b.example'], $lookup->namesFor('198.51.100.7'));
        $this->assertSame([['7.100.51.198.in-addr.arpa', DNS_PTR]], $lookup->asked);
        $this->assertSame([], $lookup->namesFor('pas une adresse'), 'And no question asked.');
        $this->assertCount(1, $lookup->asked);
    }

    public function testEachFamilyAsksItsOwnRecord(): void
    {
        $four = $this->lookup([['ip' => '198.51.100.7']]);
        $this->assertSame(['198.51.100.7'], $four->addressesFor('a.example', false));
        $this->assertSame([['a.example', DNS_A]], $four->asked);

        $six = $this->lookup([['ipv6' => '2001:db8::1']]);
        $this->assertSame(['2001:db8::1'], $six->addressesFor('a.example', true));
        $this->assertSame([['a.example', DNS_AAAA]], $six->asked);
    }

    public function testNothingPublishedIsNotNobodyAnswered(): void
    {
        $this->assertSame([], $this->lookup([])->namesFor('198.51.100.7'));
        $this->assertNull($this->lookup(false)->namesFor('198.51.100.7'));
        $this->assertNull($this->lookup(false)->addressesFor('a.example', false));
    }
}
