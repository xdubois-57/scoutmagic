<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\BoundedHttpClient;

/**
 * The real BoundedHttpClient — cURL, its deadline, its byte cap — with two
 * things changed for a test (#1576): every request goes to one path of a
 * local SlowHttpServer, whatever URL the client under test built, and the
 * deadline is capped so a client announcing minutes is checked in a
 * second or two.
 *
 * It records what each client asked for, so a test can show both halves
 * of « returns at most a second after its announced timeout »: the client
 * announced that timeout to the shared client, and the shared client held
 * to it against a server dripping one byte at a time.
 */
final class RedirectedBoundedHttpClient extends BoundedHttpClient
{
    /** @var list<float> the timeouts the client under test asked for */
    public array $requestedTimeouts = [];

    /** @var list<string> the URLs the client under test built */
    public array $requestedUrls = [];

    public function __construct(
        private readonly SlowHttpServer $server,
        private readonly string $path,
        private readonly float $cap = 1.0
    ) {
    }

    protected function destination(string $url): string
    {
        $this->requestedUrls[] = $url;

        return 'http://127.0.0.1:' . $this->server->port . $this->path;
    }

    protected function budget(float $timeoutSeconds): float
    {
        $this->requestedTimeouts[] = $timeoutSeconds;

        return min($timeoutSeconds, $this->cap);
    }
}
