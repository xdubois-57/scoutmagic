<?php

declare(strict_types=1);

/*
 * The two sockets of the fake DNS server (dns-server.php): a UDP one and a
 * TCP one on the same port of 127.0.0.1.
 */

/**
 * The system picks the UDP port, and the same number may already be taken in
 * TCP: another one is drawn then (issue #2080). The refused UDP sockets stay
 * open until the end, so the same number is not drawn twice.
 *
 * Failures are silenced: a warning printed here would be read as the port.
 *
 * @param (callable(string): (resource|false))|null $openTcp
 * @return array{resource, resource, string}|null the UDP socket, the TCP one and the port
 */
function dnsServerSockets(?callable $openTcp = null, int $attempts = 50): ?array
{
    $openTcp ??= static fn(string $address) => @stream_socket_server($address);
    $refused = [];
    for ($i = 0; $i < $attempts; $i++) {
        $udp = @stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
        if ($udp === false) {
            continue;
        }
        $port = substr((string) strrchr((string) stream_socket_get_name($udp, false), ':'), 1);
        $tcp = $openTcp('tcp://127.0.0.1:' . $port);
        if ($tcp !== false) {
            return [$udp, $tcp, $port];
        }
        $refused[] = $udp;
    }

    return null;
}
