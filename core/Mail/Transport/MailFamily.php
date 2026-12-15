<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * A family of mailboxes a routing exception can name (issue #1831) — the
 * five providers `Core\Mail\Feedback\Seed\MxProviderMap` recognises, and no
 * other.
 *
 * **Two ways for a domain to belong to a family, both exact.** Its public
 * aliases, written here, so that « hotmail.com » follows the Microsoft rule
 * from the very first message rather than after the daily MX task has read
 * it (finding C1 of the analysis); or the MX cache, which is how a personal
 * domain hosted at Microsoft 365 or Google Workspace joins. Never a suffix
 * or a substring: « hotmail.com.example » is nobody's Hotmail.
 *
 * **The provider key is the vocabulary the seed boxes already use**
 * (`gmail.com`, `outlook.com`…). It is what `MailboxProviderRepository`
 * stores and what the seed results are counted under, so a family is
 * mapped onto it rather than the other way round.
 */
enum MailFamily: string
{
    case Microsoft = 'microsoft';
    case Google = 'google';
    case Apple = 'apple';
    case Yahoo = 'yahoo';
    case Proton = 'proton';

    /** The name a volunteer knows it by. */
    public function label(): string
    {
        return match ($this) {
            self::Microsoft => 'Microsoft',
            self::Google => 'Google',
            self::Apple => 'Apple',
            self::Yahoo => 'Yahoo',
            self::Proton => 'Proton',
        };
    }

    /** What the family covers, in the words the screen uses (issue #1831, mock-up). */
    public function brands(): string
    {
        return match ($this) {
            self::Microsoft => 'Outlook, Hotmail, Live, MSN et domaines hébergés reconnus',
            self::Google => 'Gmail, Google Workspace',
            self::Apple => 'iCloud, me.com, mac.com',
            self::Yahoo => 'Yahoo, AOL',
            self::Proton => 'Proton Mail',
        };
    }

    /** The key `MxProviderMap` and the seed results use for this family. */
    public function providerKey(): string
    {
        return match ($this) {
            self::Microsoft => 'outlook.com',
            self::Google => 'gmail.com',
            self::Apple => 'icloud.com',
            self::Yahoo => 'yahoo.com',
            self::Proton => 'proton.me',
        };
    }

    /**
     * The public domains of this family, matched exactly.
     *
     * AOL is under Yahoo because its mailboxes are served by Yahoo's MX
     * (`yahoodns.net`) — the same answer the cache would give.
     *
     * @return list<string>
     */
    public function aliases(): array
    {
        return match ($this) {
            self::Microsoft => [
                'outlook.com', 'outlook.be', 'outlook.fr',
                'hotmail.com', 'hotmail.be', 'hotmail.fr',
                'live.com', 'live.be', 'live.fr',
                'msn.com', 'windowslive.com',
            ],
            self::Google => ['gmail.com', 'googlemail.com'],
            self::Apple => ['icloud.com', 'me.com', 'mac.com'],
            self::Yahoo => ['yahoo.com', 'yahoo.fr', 'yahoo.be', 'ymail.com', 'rocketmail.com', 'aol.com'],
            self::Proton => ['proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me'],
        };
    }

    /** The family whose public aliases include this exact domain, or null. */
    public static function ofAlias(string $domain): ?self
    {
        foreach (self::cases() as $family) {
            if (in_array($domain, $family->aliases(), true)) {
                return $family;
            }
        }

        return null;
    }

    /** The family behind a provider key of the MX cache, or null. */
    public static function fromProviderKey(?string $key): ?self
    {
        if ($key === null) {
            return null;
        }

        foreach (self::cases() as $family) {
            if ($family->providerKey() === $key) {
                return $family;
            }
        }

        return null;
    }
}
