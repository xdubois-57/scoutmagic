<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

/**
 * What every outbound client must show against a server that sends its
 * headers one byte per second (#1576): it announced its own timeout to
 * the shared client, and it got the call back at most a second after
 * that timeout — capped here to {@see self::CAP} seconds so the check is
 * quick. `/drip-headers` is the case the stream wrapper could not bound:
 * it read the headers itself, each byte resetting its per-read timeout.
 */
trait HoldsToTransferBudget
{
    private const CAP = 1.0;

    private static ?SlowHttpServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SlowHttpServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    private function slowServer(): RedirectedBoundedHttpClient
    {
        $this->assertNotNull(self::$server);

        return new RedirectedBoundedHttpClient(self::$server, '/drip-headers', self::CAP);
    }

    /**
     * Runs $call, timing it, and checks the client asked for $announced
     * seconds and was held to them.
     */
    private function assertHeldToBudget(
        RedirectedBoundedHttpClient $http,
        float $announced,
        callable $call
    ): mixed {
        $started = microtime(true);
        $result = $call();
        $elapsed = microtime(true) - $started;

        $this->assertNotSame([], $http->requestedTimeouts, 'The client must go through BoundedHttpClient.');
        foreach ($http->requestedTimeouts as $timeout) {
            $this->assertSame($announced, $timeout, 'The client must announce its own timeout.');
        }
        $this->assertLessThan(self::CAP + 1.0, $elapsed, 'The call must return within a second of its deadline.');
        $this->assertGreaterThan(self::CAP * 0.8, $elapsed, 'The server must really have held the call.');

        return $result;
    }
}
