<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Dmarc;

use Core\Config\SettingService;
use Core\Mail\MailAuthenticationResults;
use Core\Mail\MailIdentity;
use Core\Service\DateInput;

/**
 * The addresses this site's own messages were SEEN leaving from (issue
 * #2016).
 *
 * {@see KnownSenders} resolves the relays' host names, which leaves two
 * sources it can never place: the local PHP send, which has no host, and a
 * relay whose outgoing address is not the one its SMTP name answers on.
 * Neither can be computed from here — the web server's own address is not
 * the mail server's, and nothing on this side knows which machine finally
 * delivered.
 *
 * **The receiving server does know, and it writes it down.** The site
 * already sends itself messages it can recognise when they come back: the
 * seed copies, stamped with a keyed tag, and the return-path checks, whose
 * random key only the site issued. Both know which relay accepted them,
 * the local send included. The address the receiving provider recorded on
 * such a message is therefore an address this site really sends from.
 *
 * **What it takes to be believed**, all of it:
 *
 * - the consumer recognised the message as the site's own, by its own rule;
 * - the relay that accepted it is known;
 * - the last receiving server recorded the connecting address AND an SPF
 *   `pass` for the site's own envelope domain
 *   ({@see MailAuthenticationResults::spfVouchedAddress()}). Without that
 *   second half, a mailbox that forwards would have the FORWARDER's address
 *   recorded as the unit's.
 *
 * Anything short of it records nothing, and the source stays « non
 * reconnue » — the safe side, for `KnownSenders`' reason. A reverse DNS
 * name is never evidence here: it says who runs a machine, not who uses it
 * ({@see SourceNames}).
 *
 * **It recognises, it does not absolve.** A shared host's server also sends
 * for its other customers, so the pass and fail counters are shown for a
 * recognised source exactly as for any other.
 */
final class ObservedSenders
{
    public const SETTING_KEY = 'mail_dmarc_observed_senders';

    /**
     * How long one sighting stands. Ninety days, the retention of the
     * reports it explains: a unit that writes once a term keeps it between
     * two mailings, and an address its host has given to somebody else does
     * not stay the unit's for ever.
     */
    public const MAX_AGE_DAYS = 90;

    /**
     * How many sightings are kept, the latest first: one per address and
     * relay. A large relay sends from dozens of addresses; at some hundred
     * bytes each this stays far inside the setting's 65 535.
     */
    public const MAX_ADDRESSES = 200;

    /**
     * @param array<string, array{address: string, relay: int, domain: string, at: \DateTimeImmutable}> $sightings
     *        by packed address and relay: a relay sharing the local send's
     *        address must not take the place of its sighting
     */
    private function __construct(private array $sightings)
    {
    }

    /**
     * The one declaration of the setting. {@see self::observe()} makes it
     * too: after an update the scheduler can run before any page does, and
     * a write to a setting nobody declared is refused.
     */
    public static function declareSetting(SettingService $settings): void
    {
        $settings->register(
            self::SETTING_KEY,
            '',
            'text',
            'Adresses d\'où partent les messages du site',
            'Adresses IP relevées sur les messages du site revenus dans ses propres boîtes, avec leur date.',
            null,
            null,
            null,
            false,
            58
        );
    }

    /**
     * What was seen for the domain the site sends under TODAY: a sighting
     * vouched for the domain it was made under, and says nothing once the
     * site writes from another.
     */
    public static function remembered(SettingService $settings): self
    {
        return self::decode(
            (string) ($settings->get(self::SETTING_KEY) ?? ''),
            MailIdentity::fromSettings($settings)->spfDomain()
        );
    }

    private static function decode(string $stored, string $domain): self
    {
        $decoded = json_decode($stored, true);
        $sightings = [];

        foreach (is_array($decoded) ? $decoded : [] as $row) {
            if (!is_array($row) || !is_string($row['a'] ?? null) || !is_int($row['r'] ?? null)) {
                continue;
            }

            $at = DateInput::fromStorage(is_string($row['at'] ?? null) ? $row['at'] : null);
            $key = self::key($row['a']);
            if ($at !== null && $key !== null && ($row['d'] ?? null) === $domain) {
                $sightings[$key . '/' . $row['r']]
                    = ['address' => $key, 'relay' => $row['r'], 'domain' => $domain, 'at' => $at];
            }
        }

        return new self($sightings);
    }

    /**
     * Delete what is past its ninety days, whether or not another message
     * ever comes back: {@see Task\PurgeDmarcReportsHandler} runs it daily.
     */
    public static function purge(SettingService $settings, ?\DateTimeImmutable $now = null): void
    {
        self::rewrite($settings, $now ?? new \DateTimeImmutable(), static function (self $observed): void {
            // Rewriting is what drops the expired ones.
        });
    }

    /**
     * Read, change and write back under the row's lock, never through the
     * settings cache: two passes recording different messages at once must
     * not lose each other's address.
     *
     * @param callable(self): void $change
     */
    private static function rewrite(SettingService $settings, \DateTimeImmutable $now, callable $change): void
    {
        $domain = MailIdentity::fromSettings($settings)->spfDomain();

        $settings->transactionally(static function () use ($settings, $now, $change, $domain): void {
            $stored = $settings->lockedValue(self::SETTING_KEY);
            $observed = self::decode($stored, $domain);
            $change($observed);
            $kept = $observed->encode($now);

            if ($kept !== $stored) {
                $settings->setInternal(self::SETTING_KEY, $kept);
            }
        });
    }

    /**
     * Write down where a message of the site's own was seen coming from.
     *
     * Called by the consumer that recognised the message, never before, and
     * **it cannot fail its caller**: what that consumer measures matters
     * more than this by-product of it.
     *
     * @param ?int $relayId the relay that accepted it, 0 being the local
     *                      send; null when nobody knows, which records
     *                      nothing
     */
    public static function observe(
        SettingService $settings,
        ?string $rawHeaders,
        ?int $relayId,
        ?\DateTimeImmutable $now = null
    ): void {
        if ($relayId === null) {
            return;
        }

        try {
            $domain = MailIdentity::fromSettings($settings)->spfDomain();
            $address = MailAuthenticationResults::spfVouchedAddress($rawHeaders, $domain);
            $key = $address === null ? null : self::key($address);
            if ($address === null || $key === null) {
                return;
            }

            $now ??= new \DateTimeImmutable();
            self::declareSetting($settings);
            self::rewrite($settings, $now, static function (self $observed) use ($key, $relayId, $domain, $now): void {
                $observed->sightings[$key . '/' . $relayId]
                    = ['address' => $key, 'relay' => $relayId, 'domain' => $domain, 'at' => $now];
            });
        } catch (\Throwable) {
            // Not recorded: the source stays « non reconnue » until the next
            // message says it again.
        }
    }

    /**
     * The relay this address was last seen sending for, or null when it never
     * was, or too long ago.
     */
    public function relayFor(string $sourceIp, ?\DateTimeImmutable $now = null): ?int
    {
        $wanted = self::key($sourceIp);
        $latest = null;

        foreach ($this->current($now) as $sighting) {
            if ($sighting['address'] === $wanted && ($latest === null || $sighting['at'] > $latest['at'])) {
                $latest = $sighting;
            }
        }

        return $latest['relay'] ?? null;
    }

    /**
     * The public address this relay was LAST seen sending from, or null.
     *
     * The latest and no other: an older sighting still within its ninety
     * days may be a server the site has since left. A private or reserved
     * address has no public name to check and is never shown.
     */
    public function latestPublicAddressFor(int $relayId, ?\DateTimeImmutable $now = null): ?string
    {
        $latest = null;
        $address = null;

        foreach ($this->current($now) as $sighting) {
            $public = filter_var(
                self::address($sighting['address']),
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($sighting['relay'] === $relayId && $public !== false
                && ($latest === null || $sighting['at'] > $latest)
            ) {
                $latest = $sighting['at'];
                $address = $public;
            }
        }

        return $address;
    }

    /**
     * The sightings still within their ninety days.
     *
     * @return array<string, array{address: string, relay: int, domain: string, at: \DateTimeImmutable}>
     */
    private function current(?\DateTimeImmutable $now): array
    {
        $cut = self::cut($now ?? new \DateTimeImmutable());

        return array_filter($this->sightings, static fn(array $sighting): bool => $sighting['at'] >= $cut);
    }

    private function encode(\DateTimeImmutable $now): string
    {
        $kept = $this->current($now);
        uasort($kept, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);

        $rows = [];
        foreach (array_slice($kept, 0, self::MAX_ADDRESSES, true) as $sighting) {
            $rows[] = [
                'a' => self::address($sighting['address']),
                'r' => $sighting['relay'],
                'd' => $sighting['domain'],
                'at' => $sighting['at']->format('Y-m-d H:i:s'),
            ];
        }

        return $rows === [] ? '' : json_encode($rows, JSON_THROW_ON_ERROR);
    }

    private static function cut(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify('-' . self::MAX_AGE_DAYS . ' days');
    }

    /** A key back in the one spelling the address is stored and shown in. */
    private static function address(string $key): string
    {
        return (string) inet_ntop((string) hex2bin(substr($key, 1)));
    }

    /** The address as bytes, so every spelling of one IPv6 address is one key. */
    private static function key(string $address): ?string
    {
        $packed = @inet_pton(trim($address));

        return $packed === false ? null : 'x' . bin2hex($packed);
    }
}
