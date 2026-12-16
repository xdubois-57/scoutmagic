<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * Where a stored password may go when a form leaves its field blank
 * (#1542).
 *
 * Every credential form of this site keeps the stored password when its
 * field is left empty — the page cannot show what it would ask to be
 * retyped. That convenience has one condition, and it is the whole of
 * this class: **the stored password is only ever sent to the server, and
 * for the account, it was typed for.** Change the host, the port, the
 * encryption or the identifier, and an empty field no longer means
 * « keep »: the form asks for the password again. Otherwise a session
 * with the configuration right, or a slip of the finger, sends the
 * mailbox's or the relay's password to a server nobody chose for it.
 *
 * The comparisons are the forgiving ones a form needs — a host in
 * capitals or with a stray space is the same host — and nothing more.
 */
final class StoredCredentialDestination
{
    public const PASSWORD_REQUIRED = 'Le mot de passe enregistré n\'est envoyé qu\'au serveur '
        . 'pour lequel il a été saisi. Le serveur, le port, le chiffrement ou l\'identifiant a changé : '
        . 'saisissez de nouveau le mot de passe.';

    private function __construct()
    {
    }

    public static function sameHost(string $stored, string $submitted): bool
    {
        return strtolower(trim($stored)) === strtolower(trim($submitted));
    }

    /**
     * The scheme, host and port of a URL, lowercased and with the
     * scheme's default port filled in, or '' when it has no host.
     *
     * The path is left out on purpose: another folder of the same server
     * is the same destination for a password.
     */
    public static function origin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
            return '';
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');
        $port = $parts['port'] ?? match ($scheme) {
            'http' => 80,
            default => 443,
        };

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }

    public static function sameOrigin(string $stored, string $submitted): bool
    {
        $origin = self::origin($stored);

        return $origin !== '' && $origin === self::origin($submitted);
    }
}
