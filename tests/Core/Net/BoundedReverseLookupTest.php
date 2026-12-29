<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Net;

use Core\Net\BoundedDnsClient;
use Core\Net\BoundedReverseLookup;
use PHPUnit\Framework\TestCase;

/** The reverse questions of a request: asked to the right zone, and never « absent » when nobody answered. */
final class BoundedReverseLookupTest extends TestCase
{
    /** A client answering from a table, and noting what it was asked. */
    private static function client(): BoundedDnsClient
    {
        return new class () extends BoundedDnsClient {
            /** @var list<array{string, int}> */
            public array $asked = [];

            public function query(string $host, int $type, float $deadline): array|false
            {
                $this->asked[] = [$host, $type];

                return match ([$host, $type]) {
                    ['7.100.51.198.in-addr.arpa', DNS_PTR] => [['target' => 'mail.example.be']],
                    ['mail.example.be', DNS_A] => [['ip' => '198.51.100.7']],
                    ['mail.example.be', DNS_AAAA] => [['ipv6' => '2001:db8::1']],
                    ['silent.example.be', DNS_A] => false,
                    default => [],
                };
            }
        };
    }

    public function testEachQuestionAsksItsOwnRecord(): void
    {
        $client = self::client();
        $lookup = new BoundedReverseLookup($client);

        $this->assertSame(['mail.example.be'], $lookup->namesFor('198.51.100.7'));
        $this->assertSame(['198.51.100.7'], $lookup->addressesFor('mail.example.be', false));
        $this->assertSame(['2001:db8::1'], $lookup->addressesFor('mail.example.be', true));
        $this->assertSame([], $lookup->namesFor('198.51.100.8'), 'Nothing published is a fact.');
        $this->assertNull($lookup->addressesFor('silent.example.be', false), 'No answer is a gap.');
        $this->assertSame([], $lookup->namesFor('not an address'));
    }
}
