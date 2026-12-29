<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Net;

/**
 * One DNS question to the system's own resolver, with a deadline that holds.
 *
 * **Why not `dns_get_record()`** (issue #2040). It takes no timeout and
 * cannot be interrupted: a name whose servers drop packets holds the
 * process for as long as the resolver's configuration allows, and an
 * answer too big for one datagram moves to a TCP read with no timeout at
 * all. A stranger who chooses the name therefore chooses the wait. Every
 * read here is non-blocking and stops at the deadline the caller gives.
 *
 * **It asks the resolver the host is configured with, and nobody else**:
 * the `nameserver` lines of `/etc/resolv.conf`, or the local machine when
 * the file names none or cannot be read — the C library's own default.
 * Never a public resolver, which would learn every name asked here.
 *
 * **The answer is a stranger's bytes.** The zone's owner writes them, so
 * every length is checked before it is read, a compression pointer may only
 * go backwards and a name through few of them, the deadline also holds while
 * the records are read, and a byte that is not printable ASCII comes out escaped as
 * `\DDD`, the way `dig` shows it: a TXT record cannot forge a line of the
 * file it is written into.
 *
 * The records have the shape `dns_get_record()` gives them, for the seven
 * types {@see DnsRecordReader} reads and the PTR
 * {@see BoundedReverseLookup} asks for.
 */
class BoundedDnsClient
{
    private const RESOLVER_CONFIGURATION = '/etc/resolv.conf';

    /** The C library reads no more than three `nameserver` lines either. */
    private const MAX_NAMESERVERS = 3;

    /** How many times the list of servers is walked: a lost datagram is ordinary. */
    private const ROUNDS = 2;

    /** How long one server has to answer one datagram. */
    private const ATTEMPT_SECONDS = 1.0;

    /** What a datagram may weigh without fragmenting; larger answers use TCP. */
    private const MAX_DATAGRAM_BYTES = 1232;

    /** A name has no more labels than this, so no use for more pointers. */
    private const MAX_POINTERS = 127;

    private const HEADER_BYTES = 12;
    private const CLASS_IN = 1;
    private const RCODE_NAME_DOES_NOT_EXIST = 3;

    /**
     * The types on the wire. PHP's `DNS_*` constants are a bit mask of its
     * own, not the numbers of the protocol.
     */
    private const WIRE_TYPES = [
        DNS_A => 1,
        DNS_NS => 2,
        DNS_CNAME => 5,
        DNS_SOA => 6,
        DNS_PTR => 12,
        DNS_MX => 15,
        DNS_TXT => 16,
        DNS_AAAA => 28,
    ];

    /**
     * @param list<string>|null $nameservers « address:port », the host's own
     *        resolvers when null. Given by the tests, which must neither
     *        depend on the runner's network nor wait for it.
     */
    public function __construct(private ?array $nameservers = null)
    {
    }

    /**
     * The records of one type for one name.
     *
     * @param int $type one of PHP's `DNS_*` constants
     * @param float $deadline as `microtime(true)` counts
     * @return array<int, array<string, mixed>>|false empty when the name or
     *         the type does not exist, false when nobody answered in time
     */
    public function query(string $host, int $type, float $deadline): array|false
    {
        $wireType = self::WIRE_TYPES[$type] ?? null;
        if ($wireType === null || !DomainName::isQueryable($host)) {
            return false;
        }

        $servers = $this->nameservers ?? self::systemNameservers();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            foreach ($servers as $server) {
                if (microtime(true) >= $deadline) {
                    return false;
                }

                $records = $this->ask($server, $host, $wireType, $deadline);
                if ($records !== null) {
                    return $records;
                }
            }
        }

        return false;
    }

    /**
     * The resolvers a `resolv.conf` names, as « address:port ».
     *
     * @return list<string>
     */
    public static function nameserversIn(string $configuration): array
    {
        $servers = [];
        preg_match_all('/^[ \t]*nameserver[ \t]+(\S+)/m', $configuration, $matches);
        foreach ($matches[1] as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $servers[] = $address . ':53';
            } elseif (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $servers[] = '[' . $address . ']:53';
            }
        }

        return $servers === [] ? ['127.0.0.1:53'] : array_slice($servers, 0, self::MAX_NAMESERVERS);
    }

    /** @return list<string> */
    private static function systemNameservers(): array
    {
        // Silenced: a host whose open_basedir hides /etc is ordinary, and
        // reads as one that names no server.
        return self::nameserversIn((string) @file_get_contents(self::RESOLVER_CONFIGURATION));
    }

    /**
     * One question to one server: by datagram, then over TCP when the
     * server says the answer did not fit.
     *
     * @return array<int, array<string, mixed>>|null null when this server gave no usable answer
     */
    private function ask(string $server, string $host, int $wireType, float $deadline): ?array
    {
        $id = random_int(0, 0xFFFF);
        $question = self::encodeName($host) . pack('nn', $wireType, self::CLASS_IN);
        // One question, recursion desired, and an OPT record that says how
        // large a datagram this side accepts.
        $packet = pack('n6', $id, 0x0100, 1, 0, 0, 1) . $question
            . "\0" . pack('nnNn', 41, self::MAX_DATAGRAM_BYTES, 0, 0);

        $answer = $this->overUdp($server, $packet, min($deadline, microtime(true) + self::ATTEMPT_SECONDS));
        if ($answer !== null && self::isTruncated($answer) && self::answers($answer, $id, $question)) {
            $answer = $this->overTcp($server, $packet, $deadline);
        }

        // Still cut short over TCP: what is missing is unknown, and an empty
        // answer would read as a domain that has nothing.
        if ($answer === null || !self::answers($answer, $id, $question) || self::isTruncated($answer)) {
            return null;
        }

        $code = ord($answer[3]) & 0x0F;
        if ($code === self::RCODE_NAME_DOES_NOT_EXIST) {
            return [];
        }

        return $code === 0 ? self::recordsIn($answer, $wireType, $deadline) : null;
    }

    private function overUdp(string $server, string $packet, float $deadline): ?string
    {
        $socket = self::connect('udp://' . $server, $deadline);
        if ($socket === null) {
            return null;
        }

        try {
            if (@fwrite($socket, $packet) !== strlen($packet) || !self::isReadable($socket, $deadline)) {
                return null;
            }
            $answer = @fread($socket, 65535);

            return is_string($answer) && strlen($answer) >= self::HEADER_BYTES ? $answer : null;
        } finally {
            fclose($socket);
        }
    }

    private function overTcp(string $server, string $packet, float $deadline): ?string
    {
        $socket = self::connect('tcp://' . $server, $deadline);
        if ($socket === null) {
            return null;
        }

        try {
            $framed = pack('n', strlen($packet)) . $packet;
            if (@fwrite($socket, $framed) !== strlen($framed)) {
                return null;
            }

            $received = '';
            $expected = null;
            while ($expected === null || strlen($received) < $expected) {
                if (!self::isReadable($socket, $deadline)) {
                    return null;
                }
                $chunk = @fread($socket, 8192);
                if ($chunk === false || ($chunk === '' && feof($socket))) {
                    return null;
                }
                $received .= $chunk;
                if ($expected === null && strlen($received) >= 2) {
                    $expected = 2 + self::uint16($received, 0);
                }
            }

            return $expected >= 2 + self::HEADER_BYTES ? substr($received, 2, $expected - 2) : null;
        } finally {
            fclose($socket);
        }
    }

    /** @return resource|null */
    private static function connect(string $address, float $deadline)
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return null;
        }

        $socket = @stream_socket_client($address, $errorCode, $errorMessage, $remaining);
        if ($socket === false) {
            return null;
        }
        stream_set_blocking($socket, false);

        return $socket;
    }

    /**
     * Whether $socket has something to read before $deadline.
     *
     * @param resource $socket
     */
    private static function isReadable($socket, float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return false;
        }

        $read = [$socket];
        $write = null;
        $except = null;

        $microseconds = (int) (fmod($remaining, 1.0) * 1_000_000);

        return @stream_select($read, $write, $except, (int) $remaining, $microseconds) === 1;
    }

    private static function isTruncated(string $answer): bool
    {
        return (ord($answer[2]) & 0x02) !== 0;
    }

    /** Whether $answer replies to this very question: its id, its response bit, its question. */
    private static function answers(string $answer, int $id, string $question): bool
    {
        return strlen($answer) >= self::HEADER_BYTES + strlen($question)
            && self::uint16($answer, 0) === $id
            && (ord($answer[2]) & 0x80) !== 0
            && self::uint16($answer, 4) === 1
            && strcasecmp(substr($answer, self::HEADER_BYTES, strlen($question)), $question) === 0;
    }

    /**
     * The records of $wireType in the answer section, or null when the
     * message is malformed or $deadline passes: thousands of records may
     * each have a long name to follow.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private static function recordsIn(string $message, int $wireType, float $deadline): ?array
    {
        $offset = self::HEADER_BYTES;
        if (self::readName($message, $offset) === null) {
            return null;
        }
        $offset += 4;

        $records = [];
        for ($left = self::uint16($message, 6); $left > 0; $left--) {
            if (microtime(true) >= $deadline) {
                return null;
            }
            if (self::readName($message, $offset) === null || strlen($message) < $offset + 10) {
                return null;
            }
            $type = self::uint16($message, $offset);
            $class = self::uint16($message, $offset + 2);
            $ttl = self::uint32($message, $offset + 4);
            $length = self::uint16($message, $offset + 8);
            $offset += 10;
            if (strlen($message) < $offset + $length) {
                return null;
            }

            // The aliases a name goes through come with the answer; only
            // the type asked for is one.
            if ($type === $wireType && $class === self::CLASS_IN) {
                $data = self::decode($message, $offset, $length, $type);
                if ($data === null) {
                    return null;
                }
                $records[] = $data + ['ttl' => $ttl];
            }
            $offset += $length;
        }

        return $records;
    }

    /** @return array<string, mixed>|null null when the data does not fit its type */
    private static function decode(string $message, int $offset, int $length, int $type): ?array
    {
        $end = $offset + $length;
        switch ($type) {
            case self::WIRE_TYPES[DNS_A]:
                return $length === 4
                    ? ['type' => 'A', 'ip' => (string) inet_ntop(substr($message, $offset, 4))]
                    : null;
            case self::WIRE_TYPES[DNS_AAAA]:
                return $length === 16
                    ? ['type' => 'AAAA', 'ipv6' => (string) inet_ntop(substr($message, $offset, 16))]
                    : null;
            case self::WIRE_TYPES[DNS_CNAME]:
            case self::WIRE_TYPES[DNS_NS]:
            case self::WIRE_TYPES[DNS_PTR]:
                $target = self::readName($message, $offset);

                $kind = match ($type) {
                    self::WIRE_TYPES[DNS_NS] => 'NS',
                    self::WIRE_TYPES[DNS_PTR] => 'PTR',
                    default => 'CNAME',
                };

                return $target === null || $offset > $end ? null : ['type' => $kind, 'target' => $target];
            case self::WIRE_TYPES[DNS_MX]:
                if ($length < 3) {
                    return null;
                }
                $priority = self::uint16($message, $offset);
                $offset += 2;
                $target = self::readName($message, $offset);

                return $target === null || $offset > $end
                    ? null
                    : ['type' => 'MX', 'pri' => $priority, 'target' => $target];
            case self::WIRE_TYPES[DNS_SOA]:
                $primary = self::readName($message, $offset);
                $contact = $primary === null ? null : self::readName($message, $offset);

                // The serial and the four timers that follow it.
                return $contact === null || $offset + 20 > $end
                    ? null
                    : [
                        'type' => 'SOA',
                        'mname' => $primary,
                        'rname' => $contact,
                        'serial' => self::uint32($message, $offset),
                    ];
            default:
                return self::decodeText($message, $offset, $end);
        }
    }

    /** @return array<string, mixed>|null */
    private static function decodeText(string $message, int $offset, int $end): ?array
    {
        $text = '';
        while ($offset < $end) {
            $length = ord($message[$offset]);
            if ($offset + 1 + $length > $end) {
                return null;
            }
            $text .= substr($message, $offset + 1, $length);
            $offset += 1 + $length;
        }

        return ['type' => 'TXT', 'txt' => self::printable($text)];
    }

    /**
     * The name at $offset, which moves past it — null when it is malformed.
     *
     * A pointer must go backwards, strictly: that is what a compressed name
     * is, and what keeps two pointers from chasing each other for ever.
     */
    private static function readName(string $message, int &$offset): ?string
    {
        $labels = [];
        $size = 0;
        $position = $offset;
        $limit = $offset;
        $pointers = 0;
        $after = null;

        while (true) {
            if ($position >= strlen($message)) {
                return null;
            }
            $length = ord($message[$position]);

            if (($length & 0xC0) === 0xC0) {
                if ($position + 1 >= strlen($message)) {
                    return null;
                }
                $target = self::uint16($message, $position) & 0x3FFF;
                if ($target >= $limit || ++$pointers > self::MAX_POINTERS) {
                    return null;
                }
                $after ??= $position + 2;
                $position = $target;
                $limit = $target;
                continue;
            }

            if ($length === 0) {
                $offset = $after ?? $position + 1;

                return $labels === [] ? '.' : implode('.', $labels);
            }

            $size += $length + 1;
            if ($length > DomainName::MAX_LABEL_LENGTH
                || $size > DomainName::MAX_LENGTH + 1
                || $position + 1 + $length > strlen($message)
            ) {
                return null;
            }
            $labels[] = self::printable(substr($message, $position + 1, $length));
            $position += 1 + $length;
        }
    }

    /** The bytes as printable ASCII, anything else as `\DDD`. */
    private static function printable(string $bytes): string
    {
        return (string) preg_replace_callback(
            '/[^\x20-\x7E]/',
            static fn(array $match): string => sprintf('\\%03d', ord($match[0])),
            $bytes
        );
    }

    private static function encodeName(string $host): string
    {
        $encoded = '';
        foreach (explode('.', $host) as $label) {
            $encoded .= chr(strlen($label)) . $label;
        }

        return $encoded . "\0";
    }

    private static function uint16(string $bytes, int $offset): int
    {
        return (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);
    }

    private static function uint32(string $bytes, int $offset): int
    {
        return (self::uint16($bytes, $offset) << 16) | self::uint16($bytes, $offset + 2);
    }
}
