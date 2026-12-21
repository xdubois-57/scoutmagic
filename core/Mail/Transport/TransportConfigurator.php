<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Point an already-assembled message at one provider
 * (ARCHITECTURE.md §8.106).
 *
 * This is the only place a relay's password is read, and the only place
 * the chain touches the PHPMailer instance at all. Everything else about
 * the message — the From, the envelope Sender, the DKIM block, the
 * prefixed subject, both body halves — was built by `MailService` and is
 * left exactly as it found it: a message the second provider receives is
 * byte for byte the message the first one refused.
 *
 * It is applied AFTER `MailService` has configured its own legacy mode,
 * and overrides it. That ordering is what let this whole mechanism land
 * without touching `MailService::send()` at all: the chain is a
 * transport, transports run last, and the last word on which server to
 * talk to is the one that counts.
 */
final class TransportConfigurator
{
    /**
     * The DKIM settings `MailService` gave each message, kept aside while
     * an attempt through a delegating relay has them cleared — see
     * {@see applySignature()}.
     *
     * @var \WeakMap<PHPMailer, array{domain: string, selector: string, private: string,
     *     private_string: string, passphrase: string, identity: string}>|null
     */
    private static ?\WeakMap $siteSignatures = null;

    public function __construct(private ProviderConnections $connections)
    {
    }

    public function apply(PHPMailer $mail, MailProvider $provider): void
    {
        // A previous attempt in this same chain may have left a socket
        // open on another relay. PHPMailer reuses the connection it holds
        // whatever Host now says, so an unclosed one would send the
        // fallback's message through the provider that just failed.
        $mail->smtpClose();

        self::applySignature($mail, $provider);

        if ($provider->isLocal()) {
            $mail->isMail();
            $mail->Host = '';
            $mail->Username = '';
            $mail->Password = '';
            $mail->SMTPAuth = false;

            return;
        }

        $mail->isSMTP();
        $mail->Host = $provider->host;
        $mail->Port = $provider->port;
        $mail->Username = $provider->username;
        $mail->Password = $this->connections->password($provider->secretPrefix);
        // A relay with no user is a relay that takes no credentials —
        // an internal smarthost, a submission service authenticating on
        // the IP. Forcing SMTPAuth on would fail it before the first
        // RCPT, which reads as « le relais refuse » rather than as a
        // configuration nobody filled in.
        $mail->SMTPAuth = $provider->username !== '';
        $mail->SMTPSecure = $provider->port === 465
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
    }

    /**
     * Sign this attempt or not, by the relay that will carry it (issue
     * #1962).
     *
     * A relay that delegates gets the message with no DKIM settings, so
     * PHPMailer's `preSend()` adds no signature of the site's; every other
     * relay, and the local send, gets back exactly what `MailService` set.
     * Decided per attempt and from scratch each time, because a chain
     * steps from one relay to the next on the same PHPMailer instance: a
     * fallback in either direction must neither keep a signature the
     * previous relay was spared nor lose one the previous relay did not
     * want. `preSend()` builds the headers again on every attempt, so no
     * signature computed for one attempt survives into the next.
     *
     * The site's settings are read from the message whenever it arrives
     * with them, and kept beside it rather than on it: they are the only
     * copy once a delegating attempt has cleared them. A message
     * `MailService` left unsigned (no key) has nothing to keep and stays
     * unsigned through every relay.
     */
    private static function applySignature(PHPMailer $mail, MailProvider $provider): void
    {
        self::$siteSignatures ??= new \WeakMap();

        if ($mail->DKIM_domain !== '') {
            self::$siteSignatures[$mail] = [
                'domain' => $mail->DKIM_domain,
                'selector' => $mail->DKIM_selector,
                'private' => $mail->DKIM_private,
                'private_string' => $mail->DKIM_private_string,
                'passphrase' => $mail->DKIM_passphrase,
                'identity' => $mail->DKIM_identity,
            ];
        }

        $signature = self::$siteSignatures[$mail] ?? null;
        if ($signature === null) {
            return;
        }

        $delegated = $provider->delegatesDkim && !$provider->isLocal();

        $mail->DKIM_domain = $delegated ? '' : $signature['domain'];
        $mail->DKIM_selector = $delegated ? '' : $signature['selector'];
        $mail->DKIM_private = $delegated ? '' : $signature['private'];
        $mail->DKIM_private_string = $delegated ? '' : $signature['private_string'];
        $mail->DKIM_passphrase = $delegated ? '' : $signature['passphrase'];
        $mail->DKIM_identity = $delegated ? '' : $signature['identity'];
    }
}
