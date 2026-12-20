<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * SSRF guard for outbound requests to a URL a user configured — a Web Push
 * subscription endpoint (any identified member), an LLM API endpoint or an
 * S3-compatible storage endpoint (superadmin). Each of these is fetched
 * server-side from inside the hosting network, so a crafted URL could
 * otherwise reach an internal service (a database, a cloud-metadata endpoint,
 * an admin panel bound to localhost) that was never meant to be reachable
 * from outside (audit M4/M5/M6).
 *
 * The IP-range logic here is the same one Modules\Gallery\Service\
 * Core\Http\UrlMetadataFetcher proved out for link scraping (SECURITY.md §17), factored
 * into one place so the two never drift. Unlike the scraper — which fetches
 * arbitrary http/https pages and pins the resolved IP for the actual
 * connection — this validator only vets an endpoint before it is stored or
 * handed to a library HTTP client (WebPush, the AWS SDK), so it enforces the
 * stricter "https only" and validates every resolved address is public. It
 * does NOT, on its own, close a DNS-rebinding window for a client that
 * re-resolves at connection time; that is why endpoints are re-validated on
 * use, not only when saved.
 *
 * **A host is judged only in the one spelling every client reads the same
 * way** (issue #1900, {@see isCanonicalHost()}). `parse_url()` hands back
 * the host as written, and cURL decodes it before using it — `%61.evil.test`
 * and `ⓐ.evil.test` are `a.evil.test` to cURL — so a name validated in one
 * reading and connected to in the other defeats both the check and the
 * address pinned on it. A host that is not already in the plain form is
 * refused here, for every caller, rather than converted: a link to a
 * domain written with accents has no preview (and an endpoint on one is
 * not accepted) until its writer gives the Punycode form.
 */
final class SsrfUrlValidator
{
    /**
     * Tests only: stand in for the two lookups, `getaddrinfo()` (what the
     * client connects through) and the DNS record queries. Null goes back
     * to asking the system.
     *
     * @internal
     * @var \Closure(string): list<string>|null
     */
    private static ?\Closure $clientLookupOverride = null;

    /** @var \Closure(string): list<string>|null */
    private static ?\Closure $dnsLookupOverride = null;

    /**
     * @internal tests only
     * @param \Closure(string): list<string>|null $client what `getaddrinfo()` answers for a name
     * @param \Closure(string): list<string>|null $dns what the DNS record queries answer
     */
    public static function overrideLookups(?\Closure $client, ?\Closure $dns): void
    {
        self::$clientLookupOverride = $client;
        self::$dnsLookupOverride = $dns;
    }

    /**
     * Whether $host is already in the form the client connects with, so
     * that the name validated here is the name it dials (issue #1900).
     *
     * Accepted: an IP literal (an IPv6 one in brackets, as `parse_url()`
     * returns it), or a name of ASCII letters, digits and hyphens in
     * dot-separated labels of 1 to 63 characters, 253 in all. Refused:
     * `%` escapes, anything that is not ASCII (accents, full-width and
     * circled letters, the ideographic full stop — cURL folds each of them
     * into something else), spaces and control characters, a label that
     * starts or ends with a hyphen, an empty label, and the trailing dot.
     * Letter case is accepted: DNS is case-blind and cURL compares names
     * the same way, so it can never make the two readings differ.
     */
    public static function isCanonicalHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }

        if ($host[0] === '[') {
            return str_ends_with($host, ']')
                && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

        return strlen($host) <= 253
            && preg_match('/^' . $label . '(?:\.' . $label . ')*$/D', $host) === 1;
    }

    public static function isPublicHttpsUrl(string $url, bool $allowCustomPort = false): bool
    {
        try {
            self::assertPublicHttpsUrl($url, $allowCustomPort);
            return true;
        } catch (SsrfValidationException) {
            return false;
        }
    }

    /**
     * @throws SsrfValidationException when the URL is not a safe, public https target
     */
    public static function assertPublicHttpsUrl(string $url, bool $allowCustomPort = false): void
    {
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            throw new SsrfValidationException('URL invalide.');
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new SsrfValidationException('L\'adresse doit être en https.');
        }

        // Embedded credentials (https://user:pass@host/) are an SSRF/auth-bypass
        // trick, refused outright.
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new SsrfValidationException('L\'adresse ne doit pas contenir d\'identifiants.');
        }

        $host = $parts['host'] ?? null;
        if (!is_string($host) || $host === '') {
            throw new SsrfValidationException('Hôte manquant.');
        }

        if (!self::isCanonicalHost($host)) {
            throw new SsrfValidationException('Le nom d\'hôte de l\'adresse n\'est pas écrit sous sa forme simple.');
        }

        $port = $parts['port'] ?? 443;
        if (!$allowCustomPort && $port !== 443) {
            throw new SsrfValidationException('Seul le port https par défaut est autorisé.');
        }

        if (self::resolveHostToPublicIp($host) === null) {
            throw new SsrfValidationException('L\'adresse cible n\'est pas une adresse publique.');
        }
    }

    /**
     * Resolves every A/AAAA record for $host (or validates it directly when it
     * is already an IP literal) and returns one public address — but ONLY when
     * every resolved record is public. A hostname resolving to a mix of public
     * and private addresses is refused entirely: which record the network
     * stack uses on a later connection is not controlled here, so a partially
     * private result is treated as fully unsafe.
     */
    public static function resolveHostToPublicIp(string $host): ?string
    {
        // Before any lookup: a host cURL would read differently is not one
        // whose answer says anything about where the client connects.
        if (!self::isCanonicalHost($host)) {
            return null;
        }

        // **Only what the client itself resolves counts as an answer**
        // (#1900): `dns_get_record()` accepts names `getaddrinfo()` refuses,
        // and an address only the first returned made a host look reachable
        // that the connection would never have been made to.
        $ips = self::addressesOf($host, true);
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }

        // Pinned in canonical form, whichever way the resolver spelled it.
        return self::canonicalIp($ips[0]) ?? $ips[0];
    }

    /**
     * That a host resolves, and resolves somewhere it must not be reached.
     *
     * **This is the half of the check above that is worth repeating before
     * every request, and the other half is not.** `resolveHostToPublicIp()`
     * answers null both for a host that points at `10.0.0.5` and for one
     * the resolver could not answer for at all, and those are not the same
     * fact: the first is the attack this guard exists to stop, while the
     * second means the connection about to be made cannot reach anything
     * either. Refusing on it buys no protection and costs an accusation —
     * a location whose address is perfectly good, recorded as « corrigez
     * l'adresse » because a resolver blinked.
     *
     * Used where a stored address is re-checked on use; the save-time
     * check stays strict, because an address nobody can resolve is not one
     * to write down.
     */
    public static function resolvesOutsideThePublicInternet(string $host): bool
    {
        // A host the client may read as another one cannot be vouched for.
        if (!self::isCanonicalHost($host)) {
            return true;
        }

        foreach (self::addressesOf($host) as $ip) {
            if (!self::isPublicIp($ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every address $host resolves to, or the literal when it is already
     * one. Empty when nothing could answer for it.
     *
     * **The brackets come off first.** `parse_url()` hands back the host
     * of `https://[fd00::1]/dav` as `[fd00::1]`, brackets included, and
     * `FILTER_VALIDATE_IP` says no to that spelling — so the literal
     * branch below was skipped, no resolver could answer for it either
     * (it is neither an address nor a name), and the empty result read as
     * « nothing resolves ». cURL, meanwhile, parses a bracketed IPv6 URL
     * and dials it with no lookup at all. The same blind spot refused
     * every *public* IPv6 literal at save time, for the same reason. The
     * codebase already strips them in `DestinationMatcher` and
     * `StatisticsSender`; this is the third place that needs it.
     *
     * **Resolve the way the client that follows will resolve.** This check
     * only means something if it sees what cURL will see, and cURL calls
     * `getaddrinfo()`. `dns_get_record()` speaks the DNS protocol and only
     * that — it never consults `/etc/hosts` or any other NSS source — so a
     * host known only to NSS answered « nothing resolves » here while the
     * request that followed connected to it perfectly well, which turns
     * the whole check into a formality for exactly the addresses it exists
     * to refuse.
     *
     * `gethostbyname()` reads NSS but is **IPv4-only**, and that gap was a
     * live hole rather than a theoretical one: a name carrying a single
     * `fd00::1` in `/etc/hosts` was invisible to both of the lookups this
     * used to do, so {@see isStoredHttpsTargetStillSafe()} called it safe
     * and the share's password travelled to a private address in an
     * `Authorization: Basic` header.
     *
     * So `socket_addrinfo_lookup()` — PHP's own `getaddrinfo()`, both
     * families — is asked first and is the one that matters; the other two
     * stay because they cost nothing and still answer when ext-sockets is
     * absent. When it IS absent we cannot see what the client will see,
     * and {@see canSeeWhatTheClientSees()} says so rather than letting
     * this pretend otherwise.
     *
     * @return list<string>
     */
    private static function addressesOf(string $host, bool $clientOnly = false): array
    {
        $host = self::unbracketed($host);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // **The address the client dials is the canonical one** (#1524):
            // `::ffff:7f00:1`, `0:0:0:0:0:ffff:127.0.0.1` and `127.0.0.1`
            // are one destination, and the verdict, the pinned address and
            // the connection have to agree on it rather than on the text
            // the caller typed.
            return [self::canonicalIp($host) ?? $host];
        }

        $ips = [];

        foreach (self::throughGetaddrinfo($host) as $ip) {
            if (!in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        }

        // `$clientOnly`: where `getaddrinfo()` can be asked, it is the only
        // lookup that vouches for a name (#1900) — the others only ever
        // add addresses to refuse, in the callers that look for those.
        if ($clientOnly && self::canSeeWhatTheClientSees()) {
            return $ips;
        }

        foreach (self::dnsAddresses($host) as $ip) {
            if (!in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        }

        // Returns the name unchanged when it cannot resolve, which is how
        // « nothing answered » is told from an address.
        $system = @gethostbyname($host);
        if (
            $system !== $host
            && filter_var($system, FILTER_VALIDATE_IP) !== false
            && !in_array($system, $ips, true)
        ) {
            $ips[] = $system;
        }

        return $ips;
    }

    /**
     * The A and AAAA records DNS itself holds for $host.
     *
     * @return list<string>
     */
    private static function dnsAddresses(string $host): array
    {
        if (self::$dnsLookupOverride !== null) {
            return (self::$dnsLookupOverride)($host);
        }

        $addresses = [];
        $records = array_merge(
            @dns_get_record($host, DNS_A) ?: [],
            @dns_get_record($host, DNS_AAAA) ?: []
        );
        foreach ($records as $record) {
            $ip = ($record['type'] ?? null) === 'AAAA' ? ($record['ipv6'] ?? null) : ($record['ip'] ?? null);
            if (is_string($ip) && $ip !== '') {
                $addresses[] = $ip;
            }
        }

        return $addresses;
    }

    /**
     * An IPv6 host literal without the brackets `parse_url()` keeps, and
     * anything else untouched.
     */
    private static function unbracketed(string $host): string
    {
        return trim($host, '[]');
    }

    /**
     * Whether this installation can resolve the way its HTTP clients do.
     *
     * Only `getaddrinfo()` answers for every source the connecting client
     * will consult. Without ext-sockets the two DNS/IPv4 lookups left are
     * strictly narrower than what cURL does, so a « nothing resolved » here
     * stops being evidence of anything — which is what
     * {@see isStoredHttpsTargetStillSafe()} reads this for.
     */
    private static function canSeeWhatTheClientSees(): bool
    {
        return self::$clientLookupOverride !== null
            || (function_exists('socket_addrinfo_lookup') && function_exists('socket_addrinfo_explain'));
    }

    /**
     * `getaddrinfo()` for both families, or nothing when ext-sockets is
     * not installed.
     *
     * The service argument is required — the lookup returns nothing at all
     * without one — and `443` is right for every caller here, all of which
     * vet an https target. The resolved address sits under a family-shaped
     * key, `sin_addr` for IPv4 and `sin6_addr` for IPv6.
     *
     * @return list<string>
     */
    private static function throughGetaddrinfo(string $host): array
    {
        if (self::$clientLookupOverride !== null) {
            return (self::$clientLookupOverride)($host);
        }

        if (!self::canSeeWhatTheClientSees()) {
            return [];
        }

        $ips = [];
        foreach ([AF_INET, AF_INET6] as $family) {
            $found = @socket_addrinfo_lookup($host, '443', [
                'ai_family' => $family,
                'ai_socktype' => SOCK_STREAM,
            ]);
            if (!is_array($found)) {
                continue;
            }

            foreach ($found as $one) {
                $explained = socket_addrinfo_explain($one);
                $address = $explained['ai_addr'] ?? null;
                if (!is_array($address)) {
                    continue;
                }

                $ip = $address['sin_addr'] ?? $address['sin6_addr'] ?? null;
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        return $ips;
    }

    /**
     * The same target check as {@see assertPublicHttpsUrl()}, minus the
     * requirement that the host resolve right now.
     *
     * For a value that was validated strictly when it was saved and is
     * being re-checked before a request goes out. Everything structural —
     * the scheme, embedded credentials, the port — is refused exactly as
     * before; only « the resolver said nothing » stops being a refusal.
     *
     * False covers two different facts, which {@see isStoredHttpsTargetKnownUnsafe()}
     * tells apart: an address shown to be unsafe, and one that could not be
     * verified at all. Refusing the request about to go out is right for
     * both; destroying the stored value is right only for the first.
     */
    public static function isStoredHttpsTargetStillSafe(string $url, bool $allowCustomPort = false): bool
    {
        return self::storedHttpsTargetVerdict($url, $allowCustomPort) === StoredTargetVerdict::Safe;
    }

    /**
     * That a stored address is **shown** to be unsafe: refused on its
     * structure, or resolving somewhere it must not be reached.
     *
     * Not true for an address this installation merely could not verify —
     * a host nothing answers for, on an installation without ext-sockets,
     * where that silence says nothing about where the client would go.
     * That case is refused by {@see isStoredHttpsTargetStillSafe()} all the
     * same, but a caller that would *delete* what it stored (a Web Push
     * subscription, #1269) must wait for proof: a resolver blink is not a
     * reason to cost a member their device.
     */
    public static function isStoredHttpsTargetKnownUnsafe(string $url, bool $allowCustomPort = false): bool
    {
        return self::storedHttpsTargetVerdict($url, $allowCustomPort) === StoredTargetVerdict::Unsafe;
    }

    /**
     * Both answers above in one resolution, for a caller that acts on
     * each — the address is looked up once, not twice.
     */
    public static function storedHttpsTargetVerdict(
        string $url,
        bool $allowCustomPort = false
    ): StoredTargetVerdict {
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return StoredTargetVerdict::Unsafe;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return StoredTargetVerdict::Unsafe;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return StoredTargetVerdict::Unsafe;
        }

        $host = $parts['host'] ?? null;
        if (!is_string($host) || $host === '') {
            return StoredTargetVerdict::Unsafe;
        }
        if (!self::isCanonicalHost($host)) {
            return StoredTargetVerdict::Unsafe;
        }
        if (!$allowCustomPort && ($parts['port'] ?? 443) !== 443) {
            return StoredTargetVerdict::Unsafe;
        }

        $addresses = self::addressesOf($host);

        // « Nothing resolved » is only an acceptable answer when we looked
        // with the resolver the request itself will use. Without it, the
        // silence says nothing about where cURL would go, and sending the
        // share's credentials on that basis is the hole this exists to
        // close — so the lenient branch is the one that goes away, not the
        // check. Unverifiable, not unsafe: nothing showed it was.
        if ($addresses === [] && !self::canSeeWhatTheClientSees()) {
            return StoredTargetVerdict::Unverifiable;
        }

        // **A filtering resolver's « blocked » is not an answer about the
        // host.** Pi-hole, AdGuard Home and most corporate filters answer a
        // blocklisted name with the unspecified address — `0.0.0.0`, `::` —
        // rather than with NXDOMAIN. Never safe to connect to (on Linux
        // `0.0.0.0` reaches this very machine), so the request is refused
        // all the same; but it says nothing about where the stored address
        // really leads, and a filter blocking one push service would
        // otherwise cost every member every subscription in a single send
        // (#1269 review). Any other off-limits address next to it is still
        // proof, and still Unsafe.
        $sinkholed = false;
        foreach ($addresses as $ip) {
            if (self::isUnspecifiedAddress($ip)) {
                $sinkholed = true;
                continue;
            }
            if (!self::isPublicIp($ip)) {
                return StoredTargetVerdict::Unsafe;
            }
        }

        return $sinkholed ? StoredTargetVerdict::Unverifiable : StoredTargetVerdict::Safe;
    }

    /** `0.0.0.0` or `::`, however spelled — what a DNS filter answers for a blocked name. */
    private static function isUnspecifiedAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);

        return $packed !== false && trim($packed, "\0") === '';
    }

    /**
     * The one canonical spelling of an IP address, or null for text that is
     * not one.
     *
     * Read through `inet_pton()`, so that every way of writing the same
     * address gives the same answer: case, leading zeros, the expanded and
     * the compressed forms. An IPv4-mapped IPv6 address (`::ffff:0:0/96`)
     * — in its dotted (`::ffff:127.0.0.1`), hexadecimal (`::ffff:7f00:1`)
     * or expanded (`0:0:0:0:0:ffff:127.0.0.1`) spelling — comes back as the
     * IPv4 address it carries, because that is the machine a connection to
     * it reaches (#1524).
     */
    public static function canonicalIp(string $ip): ?string
    {
        $packed = @inet_pton(self::unbracketed($ip));
        if ($packed === false) {
            return null;
        }

        if (
            strlen($packed) === 16
            && substr($packed, 0, 10) === str_repeat("\0", 10)
            && substr($packed, 10, 2) === "\xff\xff"
        ) {
            $packed = substr($packed, 12);
        }

        $canonical = inet_ntop($packed);

        return $canonical === false ? null : $canonical;
    }

    /**
     * Rejects loopback, private (RFC1918/RFC4193), link-local — including the
     * cloud-metadata address 169.254.169.254 — and every other range that is
     * not the public internet, for IPv4 and IPv6 alike.
     *
     * **The address is judged as what it designates, not as how it is
     * written** (#1524): it goes through {@see canonicalIp()} first, so the
     * hexadecimal and expanded spellings of an IPv4-mapped address are the
     * IPv4 address they carry. Anything that is not an address at all is not
     * public.
     *
     * **The ranges are written down here and not left to
     * `FILTER_FLAG_NO_RES_RANGE`**, whose behaviour was measured to differ
     * from its documentation (it does not class `::ffff:0:0/96` as
     * reserved, for one). IPv4 refuses what is not globally routable —
     * « this network », RFC1918, CGNAT (`100.64.0.0/10`, the metadata
     * address at a large host and the range of mesh VPNs), loopback,
     * link-local, the IETF and documentation blocks, benchmarking, multicast
     * and the reserved class E. IPv6 is the other way round, because its
     * unicast space is small and its tunnelling prefixes are many: only
     * global unicast (`2000::/3`) is public, less the blocks that embed or
     * relay an IPv4 address or are not routable (`2001::/23` with Teredo,
     * `2001:db8::/32`, `2002::/16` 6to4, `3fff::/20`). NAT64 (`64:ff9b::/96`
     * and `64:ff9b:1::/48`), the IPv4-compatible form (`::/96`), site-local
     * (`fec0::/10`) and the discard prefix (`100::/64`) all sit outside
     * `2000::/3` and fall to the same rule.
     */
    public static function isPublicIp(string $ip): bool
    {
        $canonical = self::canonicalIp($ip);
        if ($canonical === null) {
            return false;
        }

        $packed = (string) inet_pton($canonical);

        return strlen($packed) === 4
            ? self::isPublicIpv4($packed)
            : self::isPublicIpv6($packed);
    }

    /** @param string $packed the 4 bytes of an IPv4 address */
    private static function isPublicIpv4(string $packed): bool
    {
        // 64-bit PHP: ip2long() is never negative here.
        $long = (int) ip2long((string) inet_ntop($packed));

        foreach (
            [
                ['0.0.0.0', 8],        // this network
                ['10.0.0.0', 8],       // RFC1918
                ['100.64.0.0', 10],    // CGNAT, shared address space
                ['127.0.0.0', 8],      // loopback
                ['169.254.0.0', 16],   // link-local, cloud metadata
                ['172.16.0.0', 12],    // RFC1918
                ['192.0.0.0', 24],     // IETF protocol assignments
                ['192.0.2.0', 24],     // documentation (TEST-NET-1)
                ['192.168.0.0', 16],   // RFC1918
                ['198.18.0.0', 15],    // benchmarking
                ['198.51.100.0', 24],  // documentation (TEST-NET-2)
                ['203.0.113.0', 24],   // documentation (TEST-NET-3)
                ['224.0.0.0', 4],      // multicast
                ['240.0.0.0', 4],      // reserved, and the broadcast address
            ] as [$network, $bits]
        ) {
            $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
            if (($long & $mask) === ((int) ip2long($network) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /** @param string $packed the 16 bytes of an IPv6 address */
    private static function isPublicIpv6(string $packed): bool
    {
        // Only global unicast, 2000::/3.
        if ((ord($packed[0]) & 0xE0) !== 0x20) {
            return false;
        }

        foreach (
            [
                ['2001::', 23],        // IETF assignments: Teredo, ORCHID, benchmarking…
                ['2001:db8::', 32],    // documentation
                ['2002::', 16],        // 6to4, which carries an IPv4 address
                ['3fff::', 20],        // documentation
            ] as [$network, $bits]
        ) {
            if (self::sharesPrefix($packed, (string) inet_pton($network), $bits)) {
                return false;
            }
        }

        return true;
    }

    private static function sharesPrefix(string $a, string $b, int $bits): bool
    {
        $whole = intdiv($bits, 8);
        if (substr($a, 0, $whole) !== substr($b, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$whole]) & $mask) === (ord($b[$whole]) & $mask);
    }
}
