<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Security\Firewall\AddressRange;
use Core\Security\Firewall\FirewallSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[Group('database')]
final class AddressRangeTest extends TestCase
{
    public function testTheBoundsOfABlockAreItsFirstAndLastAddress(): void
    {
        foreach ([
            '198.51.100.77/25' => ['::ffff:198.51.100.0', '::ffff:198.51.100.127'],
            '192.0.2.7' => ['::ffff:192.0.2.7', '::ffff:192.0.2.7'],
            '2001:db8:a::/47' => ['2001:db8:a::', '2001:db8:b:ffff:ffff:ffff:ffff:ffff'],
        ] as $range => $expected) {
            $this->assertSame(
                array_map(inet_pton(...), $expected),
                AddressRange::parse($range)?->bounds(),
                $range
            );
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function lookups(): iterable
    {
        yield 'one address' => ['192.0.2.7', '192.0.2.7', true];
        yield 'its neighbour' => ['192.0.2.7', '192.0.2.8', false];
        yield 'a block' => ['198.51.100.0/25', '198.51.100.127', true];
        yield 'past the block' => ['198.51.100.0/25', '198.51.100.128', false];
        yield 'host bits written' => ['198.51.100.77/24', '198.51.100.1', true];
        yield 'everything' => ['0.0.0.0/0', '203.0.113.1', true];
        yield 'IPv6, written otherwise' => ['2001:DB8:0::1', '2001:db8::1', true];
        yield 'an IPv6 block' => ['2001:db8:a::/47', '2001:db8:b:ffff::1', true];
        yield 'past the IPv6 block' => ['2001:db8:a::/47', '2001:db8:c::1', false];
        yield 'IPv4 inside IPv6' => ['192.0.2.0/24', '::ffff:192.0.2.9', true];
        yield 'an IPv4 block inside IPv6' => ['::ffff:192.0.2.0/120', '192.0.2.200', true];
        yield 'past it' => ['::ffff:192.0.2.0/120', '192.0.3.1', false];
        yield 'one family against the other' => ['0.0.0.0/0', '2001:db8::1', false];
        yield 'not an address' => ['192.0.2.0/24', 'unknown', false];
    }

    #[DataProvider('lookups')]
    public function testLookup(string $range, string $address, bool $expected): void
    {
        $this->assertSame($expected, AddressRange::parse($range)?->contains($address));
    }

    public function testWhatIsNotARangeIsRefused(): void
    {
        foreach ([
            '', 'exemple', '192.0.2', '192.0.2.0/33', '192.0.2.0/', '192.0.2.0/-1', '192.0.2.0/8/8',
            "192.0.2.0/24\n1", '2001:db8::/129', '192.0.2.1-192.0.2.9', '192.0.2.0/255.255.255.0',
            '::ffff:192.0.2.0/95', '::ffff:192.0.2.0/129',
        ] as $text) {
            $this->assertNull(AddressRange::parse($text), $text);
        }
    }

    public function testItIsWrittenInOneWay(): void
    {
        $this->assertSame('198.51.100.0/24', AddressRange::parse(' 198.51.100.77/24 ')?->toString());
        $this->assertSame('192.0.2.0/24', AddressRange::parse('::ffff:192.0.2.0/120')?->toString());
        $this->assertSame('192.0.2.7', AddressRange::parse('192.0.2.7/32')?->toString());
        $this->assertSame('2001:db8::/48', AddressRange::parse('2001:0DB8:0:0::9/48')?->toString());
        $this->assertTrue(AddressRange::parse('2001:db8::')?->isIpv6());
        $this->assertFalse(AddressRange::parse('192.0.2.7')?->isIpv6());
    }

    public function testTheListIsKeptWithItsNotesAndADamagedEntryIsDropped(): void
    {
        $service = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        FirewallSettings::declare($service);
        $settings = new FirewallSettings($service);
        $this->assertSame([], $settings->allowlist());

        $range = AddressRange::parse('198.51.100.0/24');
        $this->assertNotNull($range);
        $settings->setAllowlist([['range' => $range, 'note' => 'Local « été »']]);
        $this->assertSame('198.51.100.0/24', $settings->allowlist()[0]['range']->toString());
        $this->assertSame('Local « été »', $settings->allowlist()[0]['note']);

        $service->setInternal(FirewallSettings::ALLOWLIST, '[{"range":"nope"},{"range":"192.0.2.1"},7]');
        $this->assertCount(1, $settings->allowlist());
        $service->setInternal(FirewallSettings::ALLOWLIST, 'not JSON');
        $this->assertSame([], $settings->allowlist());
    }
}
