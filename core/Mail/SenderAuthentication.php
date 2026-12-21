<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

/**
 * What the receiving server said about a message's sender, in the terms a
 * person reading the message needs (issue #1964).
 *
 * **A reading kept next to the trust decision, never in place of it.**
 * `MailAuthenticationResults::senderVerified()` stays the one boolean every
 * business decision asks (filing, address learning, automation); this only
 * says WHY a sender is not verified, so a screen can tell « the server gave
 * no verdict » from « the server said it failed ». Whatever the case, only
 * {@see self::Verified} is trusted: every other one is « not verified » for
 * every decision.
 *
 * {@see self::Unknown} is never stored: it is what a message carries when it
 * was stored before the reading existed (or whose reading is missing), and
 * the headers it came from are gone — the cause is not deduced from the old
 * boolean.
 */
enum SenderAuthentication: string
{
    /** The receiving server vouched for the `From:` address. */
    case Verified = 'verified';
    /** No usable SPF, DKIM or DMARC verdict: none written, or none the site can read. */
    case Unreported = 'unreported';
    /** Verdicts were written, and none proves the `From:` address (neutral, unaligned, temporary error…). */
    case Inconclusive = 'inconclusive';
    /** An explicit failure, and no sufficient proof beside it. */
    case Failed = 'failed';
    /** A message stored before the reading existed: nothing is known beyond « not verified ». */
    case Unknown = 'unknown';

    /** What the badge says. */
    public function label(): string
    {
        return match ($this) {
            self::Verified => 'Expéditeur vérifié',
            self::Unreported => 'Authentification non renseignée',
            self::Inconclusive => 'Authentification non concluante',
            self::Failed => 'Échec d\'authentification',
            self::Unknown => 'Expéditeur non vérifié',
        };
    }

    /** The tooltip: what the state means, and what it does not. */
    public function explanation(): string
    {
        $anyone = 'N\'importe qui peut écrire une adresse d\'expéditeur.';

        return match ($this) {
            self::Verified => 'Le serveur de réception a confirmé que ce message vient bien de cette adresse.',
            self::Unreported => 'Le serveur de réception n\'a fourni aucun verdict SPF, DKIM ou DMARC exploitable : '
                . 'on ne peut pas dire si ce message vient bien de cette adresse. ' . $anyone,
            self::Inconclusive => 'Le serveur de réception a fourni des résultats, mais aucun ne prouve que ce '
                . 'message vient bien de cette adresse (résultat neutre, sans lien avec le domaine de '
                . 'l\'expéditeur, ou erreur temporaire). ' . $anyone,
            self::Failed => 'Le serveur de réception a signalé un échec de la vérification de l\'expéditeur '
                . '(SPF, DKIM ou DMARC) : ce message ne vient peut-être pas de cette adresse.',
            self::Unknown => 'Le serveur de réception n\'a pas confirmé que ce message vient bien de cette '
                . 'adresse. Il a été reçu avant que le site retienne la cause : on ne sait pas si le serveur '
                . 'n\'a rien indiqué ou a signalé un échec. ' . $anyone,
        };
    }

    /** The badge's Bootstrap colour: red only for an explicit failure. */
    public function badgeClass(): string
    {
        return $this === self::Failed ? 'text-bg-danger' : 'text-bg-warning';
    }

    /**
     * The state a stored row stands for. `sender_verified` is the source of
     * truth for trust: a row never reads as verified unless that flag says
     * so, and a flag set with no reading beside it reads as verified.
     */
    public static function fromStorage(bool $senderVerified, ?string $stored): self
    {
        if ($senderVerified) {
            return self::Verified;
        }
        $state = $stored === null ? null : self::tryFrom($stored);

        return $state === null || $state === self::Verified ? self::Unknown : $state;
    }
}
