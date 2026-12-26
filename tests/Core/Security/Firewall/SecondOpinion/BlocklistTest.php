<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall\SecondOpinion;

use Core\Security\Firewall\AddressRange;
use Core\Security\Firewall\SecondOpinion\Blocklist;
use PHPUnit\Framework\TestCase;

final class BlocklistTest extends TestCase
{
    private string $directory;
    private Blocklist $list;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/blocklist_' . bin2hex(random_bytes(6));
        $this->list = new Blocklist($this->directory);
        $this->now = new \DateTimeImmutable('2027-01-10 03:14:00');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testItFindsAddressesAndBlocksOfBothFamilies(): void
    {
        $this->put('203.0.113.200', '198.51.100.16/28', '2001:db8:5::/48', '2001:db8::7', '192.0.2.1');

        foreach ([
            '203.0.113.200' => true, '203.0.113.199' => false, '203.0.113.201' => false,
            '198.51.100.15' => false, '198.51.100.16' => true, '198.51.100.31' => true, '198.51.100.32' => false,
            '192.0.2.1' => true, '192.0.2.0' => false, '255.255.255.255' => false, '0.0.0.0' => false,
            '2001:db8:5:ffff::1' => true, '2001:db8:6::' => false, '2001:db8::7' => true, '2001:db8::8' => false,
            // The same address, written inside an IPv6 one.
            '::ffff:192.0.2.1' => true,
            // The 32 bits of a listed IPv4 address, at the end of an unrelated IPv6 one.
            '2001:db8::c000:201' => false,
        ] as $address => $expected) {
            $this->assertSame($expected, $this->list->contains($address, $this->now), $address);
        }
    }

    public function testOverlappingEntriesAreOneRangeAndStillCountedAsReceived(): void
    {
        $this->put('198.51.100.0/24', '198.51.100.7', '198.51.100.0/28', '198.51.100.7');

        $this->assertTrue($this->list->contains('198.51.100.200', $this->now), 'past the narrower entry inside it');
        $header = $this->list->header();
        $this->assertSame([4, 1], [$header['entries'] ?? 0, $header['ranges'] ?? 0]);
        $this->assertEquals($this->now, $header['at'] ?? null);
    }

    public function testEveryEntryOfALongListIsFound(): void
    {
        $entries = [];
        for ($i = 0; $i < 254; $i += 2) {
            $entries[] = '203.0.113.' . $i;
            $entries[] = '2001:db8::' . dechex($i);
        }
        shuffle($entries);
        $this->put(...$entries);
        foreach ($entries as $entry) {
            $this->assertTrue($this->list->contains($entry, $this->now), $entry);
        }
        $this->assertFalse($this->list->contains('203.0.113.101', $this->now));
    }

    public function testNoListADamagedOneOrNoAddressIsNoAnswer(): void
    {
        $this->assertNull($this->list->contains('192.0.2.1', $this->now));
        $this->put('192.0.2.1', '192.0.2.9');
        $this->assertNull($this->list->contains('not an address', $this->now));

        $file = $this->directory . '/crowdsec.bin';
        file_put_contents($file, substr((string) file_get_contents($file), 0, -5));
        $this->assertNull($this->list->contains('192.0.2.1', $this->now), 'cut short');
        file_put_contents($file, '<html>');
        $this->assertNull($this->list->header());
    }

    public function testANewListReplacesTheOldOneAndLeavesNothingBehind(): void
    {
        $this->put('192.0.2.1');
        $this->put('192.0.2.2');

        $this->assertFalse($this->list->contains('192.0.2.1', $this->now));
        $this->assertCount(1, glob($this->directory . '/*') ?: []);
        $this->assertTrue($this->list->remove());
        $this->assertNull($this->list->header());
        $this->assertTrue($this->list->remove(), 'nothing left to delete');
    }

    /** The count of one list with the ranges of the next would miss an address both hold. */
    public function testAListReplacedWhileItIsReadIsStillReadWhole(): void
    {
        $this->put('203.0.113.1');
        $open = (new \ReflectionMethod(Blocklist::class, 'open'))->invoke($this->list);
        $this->put('192.0.2.1', '198.51.100.1', '203.0.113.1');

        $header = (new \ReflectionMethod(Blocklist::class, 'readHeader'))->invoke(null, $open);
        $this->assertSame(1, $header['ranges']);
        $address = AddressRange::parse('203.0.113.1')?->bounds()[0];
        $this->assertTrue((new \ReflectionMethod(Blocklist::class, 'search'))->invoke(null, $open, 1, $address));
        fclose($open);
        $this->assertTrue($this->list->contains('203.0.113.1', $this->now));
    }

    private function put(string ...$entries): void
    {
        $this->list->replace(array_map(static function (string $entry): string {
            $range = AddressRange::parse($entry);
            self::assertNotNull($range);

            return Blocklist::record($range);
        }, array_values($entries)), $this->now);
    }
}
