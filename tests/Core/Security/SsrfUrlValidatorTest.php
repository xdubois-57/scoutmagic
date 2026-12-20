<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\SsrfUrlValidator;
use Core\Security\StoredTargetVerdict;
use Core\Security\SsrfValidationException;
use PHPUnit\Framework\TestCase;

class SsrfUrlValidatorTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function unsafeIpLiterals(): array
    {
        return [
            'loopback v4' => ['https://127.0.0.1/x'],
            'loopback v6' => ['https://[::1]/x'],
            'rfc1918 10/8' => ['https://10.0.0.5/x'],
            'rfc1918 192.168' => ['https://192.168.1.1/x'],
            'rfc1918 172.16' => ['https://172.16.0.1/x'],
            'link-local' => ['https://169.254.169.254/latest/meta-data'],
            'ipv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/x'],
            'multicast v4' => ['https://239.0.0.1/x'],
            'unique-local v6' => ['https://[fd00::1]/x'],
        ];
    }

    /**
     * @dataProvider unsafeIpLiterals
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeIpLiterals')]
    public function testRejectsNonPublicHosts(string $url): void
    {
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl($url));
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl($url, true));
    }

    public function testRejectsNonHttpsSchemes(): void
    {
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('http://93.184.216.34/x'));
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('ftp://93.184.216.34/x'));
    }

    public function testRejectsEmbeddedCredentials(): void
    {
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('https://user:pass@93.184.216.34/x'));
    }

    public function testRejectsANonDefaultPortUnlessAllowed(): void
    {
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('https://93.184.216.34:9000/x'));
        // S3-compatible providers vary — a custom port on a public host is
        // allowed when the caller opts in, but the host must still be public.
        $this->assertTrue(SsrfUrlValidator::isPublicHttpsUrl('https://93.184.216.34:9000/x', true));
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('https://127.0.0.1:9000/x', true));
    }

    public function testAcceptsAPublicHttpsIpLiteral(): void
    {
        // A documentation/public address — no DNS lookup needed for a literal.
        $this->assertTrue(SsrfUrlValidator::isPublicHttpsUrl('https://93.184.216.34/x'));
    }

    public function testIsPublicIpMatchesTheRangeRules(): void
    {
        $this->assertTrue(SsrfUrlValidator::isPublicIp('93.184.216.34'));
        $this->assertTrue(SsrfUrlValidator::isPublicIp('2606:2800:220:1::1'));
        $this->assertFalse(SsrfUrlValidator::isPublicIp('127.0.0.1'));
        $this->assertFalse(SsrfUrlValidator::isPublicIp('169.254.169.254'));
        $this->assertFalse(SsrfUrlValidator::isPublicIp('::ffff:10.0.0.1'));
    }

    /**
     * Every spelling of an internal address, which the guard has to read as
     * what it designates and not as the text it was typed in (#1524): the
     * hexadecimal and expanded forms of an IPv4-mapped address, the
     * IPv4-compatible form, NAT64, 6to4, Teredo, and the IPv4 ranges PHP's
     * filter flags leave out.
     *
     * @return array<string, array{string}>
     */
    public static function internalAddressSpellings(): array
    {
        return [
            'mapped loopback, hexadecimal' => ['::ffff:7f00:1'],
            'mapped loopback, expanded' => ['0:0:0:0:0:ffff:127.0.0.1'],
            'mapped loopback, expanded hexadecimal' => ['0000:0000:0000:0000:0000:ffff:7f00:0001'],
            'mapped loopback, upper case' => ['::FFFF:7F00:1'],
            'mapped cloud metadata' => ['::ffff:a9fe:a9fe'],
            'mapped private 192.168' => ['::ffff:c0a8:0101'],
            'mapped private 10/8' => ['::ffff:a00:5'],
            'mapped CGNAT' => ['::ffff:6464:64c8'],
            'IPv4-compatible, dotted' => ['::127.0.0.1'],
            'IPv4-compatible, hexadecimal' => ['::7f00:1'],
            'NAT64 to loopback' => ['64:ff9b::7f00:1'],
            'NAT64 local-use prefix' => ['64:ff9b:1::a9fe:a9fe'],
            '6to4 to loopback' => ['2002:7f00:1::'],
            'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'],
            'site-local' => ['fec0::1'],
            'discard prefix' => ['100::1'],
            'documentation v6' => ['2001:db8::1'],
            'CGNAT, cloud metadata at a large host' => ['100.100.100.200'],
            'CGNAT lower bound' => ['100.64.0.1'],
            'CGNAT upper bound' => ['100.127.255.254'],
            'IETF protocol assignments' => ['192.0.0.1'],
            'benchmarking' => ['198.18.0.1'],
            'benchmarking upper bound' => ['198.19.255.254'],
            'documentation TEST-NET-1' => ['192.0.2.1'],
            'documentation TEST-NET-2' => ['198.51.100.7'],
            'documentation TEST-NET-3' => ['203.0.113.9'],
            'this network' => ['0.1.2.3'],
            'reserved class E' => ['240.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            'link-local v6' => ['fe80::1'],
            'unique-local v6' => ['fd00::1'],
            'loopback v6' => ['::1'],
            'unspecified v6' => ['::'],
            'multicast v6' => ['ff02::1'],
            'not an address at all' => ['not-an-ip'],
            'zone identifier' => ['fe80::1%eth0'],
        ];
    }

    /**
     * The spellings that can stand as the host of a URL: not text that is no
     * address at all, nor a zone identifier, which a URL cannot carry.
     *
     * @return array<string, array{string}>
     */
    public static function internalAddressUrlHosts(): array
    {
        return array_diff_key(
            self::internalAddressSpellings(),
            ['not an address at all' => 0, 'zone identifier' => 0]
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('internalAddressSpellings')]
    public function testIsPublicIpRefusesEverySpellingOfAnInternalAddress(string $ip): void
    {
        $this->assertFalse(SsrfUrlValidator::isPublicIp($ip), $ip . ' must not be judged public');
    }

    /**
     * The other half of the contract: refusing too much costs a legitimate
     * share or link preview, so the public neighbours of every refused
     * range stay public.
     *
     * @return array<string, array{string}>
     */
    public static function publicAddressSpellings(): array
    {
        return [
            'public v4' => ['8.8.8.8'],
            'example.com' => ['93.184.216.34'],
            'just below CGNAT' => ['100.63.255.255'],
            'just above CGNAT' => ['100.128.0.1'],
            'just below benchmarking' => ['198.17.255.255'],
            'just above benchmarking' => ['198.20.0.1'],
            'public v6' => ['2001:4860:4860::8888'],
            'public v6, Cloudflare' => ['2606:4700:10::6814:1a88'],
            'public v6, expanded' => ['2606:4700:0010:0000:0000:0000:6814:1a88'],
            'public v6, 2a00 block' => ['2a00:1450:4007:80d::200e'],
            'mapped public v4' => ['::ffff:8.8.8.8'],
            'mapped public v4, hexadecimal' => ['::ffff:808:808'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicAddressSpellings')]
    public function testIsPublicIpKeepsAcceptingPublicAddresses(string $ip): void
    {
        $this->assertTrue(SsrfUrlValidator::isPublicIp($ip), $ip . ' must stay public');
    }

    /**
     * The address the client dials is the canonical one, never the text the
     * caller typed: `::ffff:808:808` and `8.8.8.8` are one destination, and
     * the verdict, the pinned address and the connection must agree on it.
     */
    public function testALiteralIsPinnedInItsCanonicalForm(): void
    {
        $this->assertSame('8.8.8.8', SsrfUrlValidator::resolveHostToPublicIp('::ffff:808:808'));
        $this->assertSame('8.8.8.8', SsrfUrlValidator::resolveHostToPublicIp('[::ffff:8.8.8.8]'));
        $this->assertSame(
            '2606:4700:10::6814:1a88',
            SsrfUrlValidator::resolveHostToPublicIp('[2606:4700:0010:0000:0000:0000:6814:1A88]')
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('internalAddressSpellings')]
    public function testNoInternalSpellingIsPinnedAsAConnectionTarget(string $ip): void
    {
        $this->assertNull(SsrfUrlValidator::resolveHostToPublicIp('[' . $ip . ']'));
    }

    /**
     * Through the URL entry points, which is how the spellings reach the
     * guard: at save time and at the stored re-check (#1269), which rests
     * on the same predicate.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('internalAddressUrlHosts')]
    public function testAnInternalSpellingInAUrlIsRefusedAtSaveTimeAndOnTheStoredCheck(string $ip): void
    {
        $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $url = 'https://' . $host . '/dav';

        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl($url), $url);
        $this->assertFalse(SsrfUrlValidator::isStoredHttpsTargetStillSafe($url), $url);
        // `::` is what a filtering resolver answers for a blocked name: refused
        // all the same, but read as « could not verify », never as proof.
        $this->assertSame(
            $ip === '::' ? StoredTargetVerdict::Unverifiable : StoredTargetVerdict::Unsafe,
            SsrfUrlValidator::storedHttpsTargetVerdict($url),
            $url
        );
    }

    public function testAssertThrowsWithAReason(): void
    {
        $this->expectException(SsrfValidationException::class);
        SsrfUrlValidator::assertPublicHttpsUrl('http://127.0.0.1/x');
    }

    /**
     * **`dns_get_record()` speaks DNS and nothing else**, while the
     * clients that make the actual request go through `getaddrinfo()` and
     * therefore `/etc/hosts`. A name known only to the system resolver —
     * `localhost`, a container alias — used to answer « nothing resolves »
     * here while the request that followed connected to it, which is
     * precisely the address this guard exists to refuse. Under the stored
     * check, where an unresolvable host is deliberately not a refusal,
     * that gap is what let it through.
     */
    public function testAHostOnlyTheSystemResolverKnowsIsStillRefused(): void
    {
        // Nothing answers for this in DNS; every machine's /etc/hosts
        // answers 127.0.0.1.
        $this->assertTrue(SsrfUrlValidator::resolvesOutsideThePublicInternet('localhost'));
        $this->assertFalse(SsrfUrlValidator::isStoredHttpsTargetStillSafe('https://localhost/dav'));
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('https://localhost/dav'));
    }

    /**
     * And a name nothing at all can answer for stays « unresolved » rather
     * than becoming a refusal, which is the whole point of the stored
     * check being softer than the save-time one: the request it runs
     * before cannot reach anything either.
     *
     * **That leniency is conditional, and the condition is stated here
     * rather than left to the machine.** « Nothing resolved » is only
     * evidence when the lookup was the one the request will make, i.e.
     * `getaddrinfo()` through ext-sockets. Without that extension the two
     * remaining lookups are narrower than cURL's, the silence means
     * nothing, and the stored check refuses instead of guessing.
     */
    public function testAHostNothingCanAnswerForIsNotCalledPrivate(): void
    {
        $this->assertFalse(
            SsrfUrlValidator::resolvesOutsideThePublicInternet('partage-inexistant.example.org')
        );
        $this->assertSame(
            extension_loaded('sockets'),
            SsrfUrlValidator::isStoredHttpsTargetStillSafe('https://partage-inexistant.example.org/dav'),
            'an unresolvable host is tolerated only where we resolve as the client does'
        );

        // The save-time check stays strict about it: an address nobody can
        // resolve is not one to write down.
        $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('https://partage-inexistant.example.org/dav'));
    }

    /**
     * **« Not safe » is two facts, and only one of them is proof** (#1269).
     * A Web Push subscription is deleted on a refusal, so a refusal that
     * only means « nothing answered, and we cannot resolve as the client
     * does » must not read as one that showed the address unsafe. Where
     * ext-sockets is missing, a host nothing answers for is Unverifiable:
     * refused for this request, never called unsafe.
     */
    public function testAnAddressThatCouldNotBeVerifiedIsNeverCalledUnsafe(): void
    {
        $url = 'https://push-inexistant.example.org/device';

        $this->assertSame(
            function_exists('socket_addrinfo_lookup') && function_exists('socket_addrinfo_explain')
                ? StoredTargetVerdict::Safe
                : StoredTargetVerdict::Unverifiable,
            SsrfUrlValidator::storedHttpsTargetVerdict($url)
        );
        $this->assertFalse(SsrfUrlValidator::isStoredHttpsTargetKnownUnsafe($url));
    }

    /** @return array<string, array{string, StoredTargetVerdict}> */
    public static function storedVerdicts(): array
    {
        return [
            'a public literal' => ['https://93.184.216.34/device', StoredTargetVerdict::Safe],
            'plain http' => ['http://93.184.216.34/device', StoredTargetVerdict::Unsafe],
            'embedded credentials' => ['https://u:p@93.184.216.34/device', StoredTargetVerdict::Unsafe],
            'a custom port' => ['https://93.184.216.34:8443/device', StoredTargetVerdict::Unsafe],
            'the loopback interface' => ['https://127.0.0.1/device', StoredTargetVerdict::Unsafe],
            'a private range' => ['https://10.0.0.5/device', StoredTargetVerdict::Unsafe],
            'the cloud metadata address' => ['https://169.254.169.254/device', StoredTargetVerdict::Unsafe],
            'nothing at all' => ['', StoredTargetVerdict::Unsafe],
            // A DNS filter's « blocked »: refused, never proof (#1269 review).
            'the unspecified IPv4 address' => ['https://0.0.0.0/device', StoredTargetVerdict::Unverifiable],
            'the unspecified IPv6 address' => ['https://[::]/device', StoredTargetVerdict::Unverifiable],
            'the unspecified IPv6 address, long form' => ['https://[0:0:0:0:0:0:0:0]/device', StoredTargetVerdict::Unverifiable],
            'the rest of 0.0.0.0/8 is not a filter answer' => ['https://0.1.2.3/device', StoredTargetVerdict::Unsafe],
        ];
    }

    /** And the two booleans read the same verdict, never a second opinion. */
    #[\PHPUnit\Framework\Attributes\DataProvider('storedVerdicts')]
    public function testTheStoredVerdictAndItsTwoReadingsAgree(string $url, StoredTargetVerdict $expected): void
    {
        $this->assertSame($expected, SsrfUrlValidator::storedHttpsTargetVerdict($url));
        $this->assertSame($expected === StoredTargetVerdict::Safe, SsrfUrlValidator::isStoredHttpsTargetStillSafe($url));
        $this->assertSame($expected === StoredTargetVerdict::Unsafe, SsrfUrlValidator::isStoredHttpsTargetKnownUnsafe($url));
    }

    /**
     * **The IPv6 half of the same gap, which was a live hole.**
     *
     * `gethostbyname()` closed the NSS gap for IPv4 only. A name carrying
     * nothing but an IPv6 address in `/etc/hosts` was invisible to it AND
     * to `dns_get_record()`, so the stored check saw no address at all,
     * called that « unresolved », and returned safe — after which cURL
     * resolved the same name through `getaddrinfo()` and sent the share's
     * password to it in an `Authorization: Basic` header. Reproduced with
     * `fd00::1` before the fix.
     *
     * Only `getaddrinfo()` sees every source the client will, so that is
     * what the validator asks now.
     */
    public function testANameCarryingOnlyAPrivateIpv6InNssIsRefused(): void
    {
        $name = self::aNameOnlyReachableAsPrivateIpv6();
        if ($name === null) {
            self::markTestSkipped(
                'no IPv6-only NSS name on this machine to exercise it with '
                . '(the fix is in addressesOf(); this asserts it end to end)'
            );
        }

        $this->assertTrue(SsrfUrlValidator::resolvesOutsideThePublicInternet($name));
        $this->assertFalse(SsrfUrlValidator::isStoredHttpsTargetStillSafe('https://' . $name . '/dav'));
    }

    /**
     * **A bracketed IPv6 literal is an address, not a name.**
     *
     * `parse_url()` keeps the brackets, `FILTER_VALIDATE_IP` refuses that
     * spelling, and no resolver can answer for `[fd00::1]` either — so the
     * host fell through every branch and arrived at « nothing resolves »,
     * which the stored check reads as permission. cURL needs no lookup for
     * a bracketed URL: it dials the address. A row carrying
     * `https://[::1]/dav` — a restore from another installation, a
     * hand-edited column, exactly what the request-time re-check exists
     * for — therefore sent the share's password to loopback.
     *
     * @param string $literal the host as it appears inside the brackets
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('privateIpv6Literals')]
    public function testABracketedPrivateIpv6LiteralIsRefusedByBothChecks(string $literal): void
    {
        $url = 'https://[' . $literal . ']/dav';

        $this->assertFalse(
            SsrfUrlValidator::isStoredHttpsTargetStillSafe($url),
            $url . ' must not pass the stored re-check'
        );
        $this->assertFalse(
            SsrfUrlValidator::isPublicHttpsUrl($url),
            $url . ' must not pass the save-time check'
        );
    }

    /** @return array<string, array{string}> */
    public static function privateIpv6Literals(): array
    {
        return [
            'unique local' => ['fd00::1'],
            'loopback' => ['::1'],
            'link-local' => ['fe80::1'],
            'IPv4-mapped loopback' => ['::ffff:127.0.0.1'],
        ];
    }

    /**
     * And the same blind spot refused every **public** IPv6 literal, which
     * is the half that cost availability rather than safety: a share
     * legitimately addressed by IPv6 could not be saved at all.
     */
    public function testABracketedPublicIpv6LiteralIsAccepted(): void
    {
        $url = 'https://[2606:4700:10::6814:1a88]/dav';

        $this->assertTrue(SsrfUrlValidator::isPublicHttpsUrl($url));
        $this->assertTrue(SsrfUrlValidator::isStoredHttpsTargetStillSafe($url));
    }

    /**
     * A host this machine resolves ONLY to a non-public IPv6 address, and
     * only through the system resolver — the exact shape the bug needed.
     * Null when this machine has none, which is the ordinary case.
     */
    private static function aNameOnlyReachableAsPrivateIpv6(): ?string
    {
        if (!(function_exists('socket_addrinfo_lookup') && function_exists('socket_addrinfo_explain'))) {
            return null;
        }

        foreach (['ip6-localhost', 'ip6-loopback'] as $candidate) {
            if (@dns_get_record($candidate, DNS_A) || @dns_get_record($candidate, DNS_AAAA)) {
                continue;
            }
            if (@gethostbyname($candidate) !== $candidate) {
                continue;
            }

            $found = @socket_addrinfo_lookup($candidate, '443', [
                'ai_family' => AF_INET6,
                'ai_socktype' => SOCK_STREAM,
            ]);
            foreach (is_array($found) ? $found : [] as $one) {
                $address = socket_addrinfo_explain($one)['ai_addr'] ?? null;
                $ip = is_array($address) ? ($address['sin6_addr'] ?? null) : null;
                if (is_string($ip) && $ip !== '' && !SsrfUrlValidator::isPublicIp($ip)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /** The structural refusals are the same on both checks. */
    public function testTheStoredCheckRefusesEverythingStructuralThatTheStrictOneDoes(): void
    {
        foreach ([
            'http://example.org/dav',
            'https://user:pass@example.org/dav',
            'https://10.0.0.5/dav',
            'https://169.254.169.254/dav',
            '',
            'pas-une-adresse',
        ] as $url) {
            $this->assertFalse(
                SsrfUrlValidator::isStoredHttpsTargetStillSafe($url, true),
                $url . ' must be refused by the stored check too'
            );
        }
    }

    /**
     * Issue #1900: hosts cURL reads differently from PHP. The two readings
     * apart, the address pinned for the name PHP validated matches nothing
     * and cURL resolves its own — so none of these is judged at all.
     *
     * @return array<string, array{string}>
     */
    public static function hostsWrittenAnotherWayThanTheClientReadsThem(): array
    {
        return [
            'percent-escaped letter' => ['%61.evil.test'],
            'escaped dot' => ['a%2eevil.test'],
            'circled letter' => ['ⓐ.evil.test'],
            'full-width letter' => ['ａ.evil.test'],
            'ideographic full stop' => ['a。evil.test'],
            'accented name' => ['société.be'],
            'a space' => ['a b.evil.test'],
            'a control character' => ["a\x01.evil.test"],
            'a NUL byte' => ["a\0.evil.test"],
            'trailing dot' => ['evil.test.'],
            'leading dot' => ['.evil.test'],
            'empty label' => ['a..evil.test'],
            'hyphen first' => ['-a.evil.test'],
            'hyphen last' => ['a-.evil.test'],
            'underscore' => ['a_b.evil.test'],
            'label of 64 characters' => [str_repeat('a', 64) . '.evil.test'],
            'name of 254 characters' => [str_repeat('abcdefghi.', 25) . 'abcd'],
            'unbracketed zone id' => ['fe80::1%eth0'],
            'bracketed non-address' => ['[a.evil.test]'],
            'unclosed bracket' => ['[::1'],
            'empty host' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostsWrittenAnotherWayThanTheClientReadsThem')]
    public function testAHostWrittenAnotherWayThanTheClientReadsItIsNotCanonical(string $host): void
    {
        $this->assertFalse(SsrfUrlValidator::isCanonicalHost($host));
    }

    /** @return array<string, array{string}> */
    public static function plainHosts(): array
    {
        return [
            'a name' => ['example.org'],
            'mixed case, which cURL and DNS read alike' => ['Api.Example.ORG'],
            'a Punycode name' => ['xn--socit-esa.be'],
            'a name with digits and hyphens' => ['s3-eu-west-1.example.org'],
            'a single label' => ['localhost'],
            'an IPv4 literal' => ['93.184.216.34'],
            'a bracketed IPv6 literal' => ['[2606:2800:220:1::1]'],
            'the longest label' => [str_repeat('a', 63) . '.example.org'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('plainHosts')]
    public function testAHostInThePlainFormIsCanonical(string $host): void
    {
        $this->assertTrue(SsrfUrlValidator::isCanonicalHost($host));
    }

    /**
     * The three spellings of the issue, on every check that can be asked,
     * whatever the name resolves to: the refusal comes before any lookup.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostsWrittenAnotherWayThanTheClientReadsThem')]
    public function testNoCheckVouchesForAHostWrittenAnotherWay(string $host): void
    {
        SsrfUrlValidator::overrideLookups(
            static fn(string $name): array => ['93.184.216.34'],
            static fn(string $name): array => ['93.184.216.34']
        );
        try {
            $url = 'https://' . $host . '/push';
            $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl($url), 'save-time check');
            $this->assertNull(SsrfUrlValidator::resolveHostToPublicIp($host), 'the address to pin');
            $this->assertTrue(SsrfUrlValidator::resolvesOutsideThePublicInternet($host));
            $this->assertNotSame(StoredTargetVerdict::Safe, SsrfUrlValidator::storedHttpsTargetVerdict($url));
        } finally {
            SsrfUrlValidator::overrideLookups(null, null);
        }
    }

    /** The stored check calls it unsafe, which is what lets a stored subscription of the kind be dropped. */
    public function testAStoredAddressWithAHostWrittenAnotherWayIsKnownUnsafe(): void
    {
        $this->assertTrue(SsrfUrlValidator::isStoredHttpsTargetKnownUnsafe('https://%61.evil.test/push'));
        $this->assertFalse(SsrfUrlValidator::isStoredHttpsTargetStillSafe('https://ⓐ.evil.test/push'));
    }

    /** What was accepted before is still accepted: a plain public name that resolves. */
    public function testAPlainPublicNameThatTheClientResolvesIsStillAccepted(): void
    {
        SsrfUrlValidator::overrideLookups(
            static fn(string $name): array => $name === 'Push.Example.org' ? ['93.184.216.34'] : [],
            static fn(string $name): array => []
        );
        try {
            $this->assertSame('93.184.216.34', SsrfUrlValidator::resolveHostToPublicIp('Push.Example.org'));
            $this->assertTrue(SsrfUrlValidator::isPublicHttpsUrl('https://Push.Example.org/device'));
            $this->assertSame(
                StoredTargetVerdict::Safe,
                SsrfUrlValidator::storedHttpsTargetVerdict('https://Push.Example.org/device')
            );
        } finally {
            SsrfUrlValidator::overrideLookups(null, null);
        }
    }

    /**
     * **Only `getaddrinfo()` vouches for a name** (issue #1900): the client
     * connects through it, so an address only `dns_get_record()` returned
     * is not an answer — and it is still looked at when it is private.
     */
    public function testAnAddressOnlyTheDnsQueryReturnedDoesNotMakeAHostAcceptable(): void
    {
        SsrfUrlValidator::overrideLookups(
            static fn(string $name): array => [],
            static fn(string $name): array => ['93.184.216.34']
        );
        try {
            $this->assertNull(SsrfUrlValidator::resolveHostToPublicIp('only-dns.example.org'));
            $this->assertFalse(SsrfUrlValidator::isPublicHttpsUrl('https://only-dns.example.org/push'));
        } finally {
            SsrfUrlValidator::overrideLookups(null, null);
        }
    }

    /** The other lookups still only ever add addresses to refuse. */
    public function testAPrivateAddressOnlyTheDnsQueryReturnedIsStillRefused(): void
    {
        SsrfUrlValidator::overrideLookups(
            static fn(string $name): array => ['93.184.216.34'],
            static fn(string $name): array => ['10.0.0.5']
        );
        try {
            $this->assertTrue(SsrfUrlValidator::resolvesOutsideThePublicInternet('mixed.example.org'));
            $this->assertSame(
                StoredTargetVerdict::Unsafe,
                SsrfUrlValidator::storedHttpsTargetVerdict('https://mixed.example.org/push')
            );
        } finally {
            SsrfUrlValidator::overrideLookups(null, null);
        }
    }

    protected function tearDown(): void
    {
        SsrfUrlValidator::overrideLookups(null, null);
    }
}
