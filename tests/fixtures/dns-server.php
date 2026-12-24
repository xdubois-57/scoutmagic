<?php

declare(strict_types=1);

/*
 * A DNS server on 127.0.0.1 for BoundedDnsClientTest: it prints its port,
 * then answers by UDP and TCP according to the first label of the name.
 * It ends when its standard input closes, so it never outlives the test.
 */

$udp = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
$port = $udp === false ? '' : substr((string) strrchr((string) stream_socket_get_name($udp, false), ':'), 1);
$tcp = stream_socket_server('tcp://127.0.0.1:' . $port, $code, $message);
if ($udp === false || $tcp === false) {
    exit(1);
}
echo $port, "\n";

/** One record whose owner is the name of the question (a pointer to it). */
$record = static fn(int $type, string $data, int $class = 1): string
    => "\xC0\x0C" . pack('nnNn', $type, $class, 300, strlen($data)) . $data;
$text = static fn(string $value): string => implode('', array_map(
    static fn(string $part): string => chr(strlen($part)) . $part,
    str_split($value, 255)
));

/**
 * As many addresses as a message can hold, each owned by a name that goes
 * through $length pointers (kept in a first record of another type), with a
 * label before each of them or not.
 *
 * @return list<string>
 */
$chain = static function (int $length, string $label, int $start) use ($record): array {
    $data = '';
    $previous = 12;
    for ($i = 0; $i < $length; $i++) {
        $at = $start + 12 + strlen($data);
        $data .= $label . pack('n', 0xC000 | $previous);
        $previous = $at;
    }
    $address = pack('nnnNn', 0xC000 | $previous, 1, 1, 300, 4) . "\xC0\x00\x02\x0A";
    $first = $record(16, $data);

    return [$first, ...array_fill(0, intdiv(65535 - $start - strlen($first), strlen($address)), $address)];
};

/** @return string|null the reply, null to stay silent */
$reply = static function (string $query, bool $overTcp) use ($record, $text, $chain): ?string {
    $end = (int) strpos($query, "\0", 12) + 5;
    $question = substr($query, 12, $end - 12);
    $label = substr($question, 1, ord($question[0]));
    $flags = 0x8180;
    $id = substr($query, 0, 2);
    $answers = match ($label) {
        // An alias first: only the address was asked for.
        'address' => [$record(5, "\x03www\xC0\x14"), $record(1, "\xC0\x00\x02\x0A")],
        'address6' => [$record(28, (string) inet_pton('2001:db8::1'))],
        'alias' => [$record(5, "\x03www\xC0\x12")],
        'mail' => [$record(15, "\x00\x0A\x02mx\xC0\x11"), $record(15, "\x00\x00\x00")],
        'servers' => [$record(2, "\x03ns1\xC0\x14")],
        'authority' => [$record(6, "\x02ns\xC0\x16\x05admin\xC0\x16" . pack('N5', 4000000000, 1, 2, 3, 4))],
        // Two root names and a serial, without the four timers.
        'halfauthority' => [$record(6, "\0\0" . pack('N', 1))],
        'forged' => [$record(16, $text("ok\n--- MX ---\n\xFF"))],
        'big', 'stalled' => $overTcp ? [$record(16, $text(str_repeat('k', 3000)))] : [],
        'pointer' => [$record(5, "\xC0" . chr($end + 12))],
        'short' => [substr($record(1, "\xC0\x00\x02\x0A"), 0, -2)],
        'overrun' => [$record(16, "\x40short")],
        'chained' => $overTcp ? $chain(8000, '', $end) : [],
        'labelled' => $overTcp ? $chain(100, "\x01\xFF", $end) : [],
        default => [],
    };
    switch ($label) {
        case 'missing':
            $flags |= 3;
            break;
        case 'broken':
            $flags |= 2;
            break;
        case 'silent':
            return null;
        case 'spoofed':
            $id = strrev($id) ^ "\x55\xAA";
            break;
        case 'other':
            $question = "\x05wrong" . substr($question, 6);
            break;
    }
    if ($label === 'cut' || (!$overTcp && in_array($label, ['big', 'stalled', 'chained', 'labelled'], true))) {
        $flags |= 0x0200;
    }

    return $id . pack('n5', $flags, 1, count($answers), 0, 0) . $question . implode('', $answers);
};

$stalled = [];
while (true) {
    $read = [STDIN, $udp, $tcp];
    $write = null;
    $except = null;
    if (stream_select($read, $write, $except, 30) < 1 || in_array(STDIN, $read, true)) {
        exit(0);
    }
    if (in_array($udp, $read, true)) {
        $query = (string) stream_socket_recvfrom($udp, 65535, 0, $peer);
        $answer = $reply($query, false);
        if ($answer !== null) {
            stream_socket_sendto($udp, $answer, 0, (string) $peer);
        }
    }
    if (in_array($tcp, $read, true) && ($client = stream_socket_accept($tcp)) !== false) {
        $length = unpack('n', (string) fread($client, 2));
        $query = (string) fread($client, (int) ($length[1] ?? 0));
        $answer = (string) $reply($query, true);
        if (str_contains($query, 'stalled')) {
            // The length and a first byte, then nothing: kept open.
            fwrite($client, pack('n', strlen($answer)) . $answer[0]);
            $stalled[] = $client;
        } else {
            fwrite($client, pack('n', strlen($answer)) . $answer);
            fclose($client);
        }
    }
}
