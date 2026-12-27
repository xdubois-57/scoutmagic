<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

/**
 * The three values a CrowdSec « Raw IP List » integration gives. The address
 * must be CrowdSec's own: the password is sent there, and nowhere a slip of
 * the finger could name.
 */
final readonly class CrowdSecAccess
{
    private const ENDPOINT = '#^https://admin\.api\.crowdsec\.net/v1/integrations/[A-Za-z0-9_-]{1,100}/content$#D';

    private function __construct(
        public string $url,
        public string $username,
        #[\SensitiveParameter] public string $password
    ) {
    }

    /** Null when the address is not an integration's, or a value is missing. */
    public static function of(string $url, string $username, #[\SensitiveParameter] string $password): ?self
    {
        $url = trim($url);
        $username = trim($username);

        return preg_match(self::ENDPOINT, $url) === 1 && $username !== '' && $password !== ''
            && !str_contains($username, ':')
            ? new self($url, $username, $password)
            : null;
    }

    public static function fromJson(#[\SensitiveParameter] string $json): ?self
    {
        $stored = json_decode($json, true);

        return is_array($stored)
            ? self::of(
                (string) ($stored['url'] ?? ''),
                (string) ($stored['username'] ?? ''),
                (string) ($stored['password'] ?? '')
            )
            : null;
    }

    public function toJson(): string
    {
        return json_encode(
            ['url' => $this->url, 'username' => $this->username, 'password' => $this->password],
            JSON_THROW_ON_ERROR
        );
    }
}
