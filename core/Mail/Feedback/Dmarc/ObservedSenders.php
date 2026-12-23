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
     * How many addresses are kept, the latest first. A large relay sends
     * from dozens; at some eighty bytes each this stays far inside the
     * setting's 65 535.
     */
    public const MAX_ADDRESSES = 200;

    /**
     * @param array<string, array{relay: int, at: \DateTimeImmutable}> $sightings
     *        by packed address, prefixed so PHP never turns a key into an int
     */
    private function __construct(private array $sightings)
    {
    }

    public static function remembered(SettingService $settings): self
    {
        $decoded = json_decode((string) ($settings->get(self::SETTING_KEY) ?? ''), true);
        $sightings = [];

        foreach (is_array($decoded) ? $decoded : [] as $row) {
            if (!is_array($row) || !is_string($row['a'] ?? null) || !is_int($row['r'] ?? null)) {
                continue;
            }

            $at = DateInput::fromStorage(is_string($row['at'] ?? null) ? $row['at'] : null);
            $key = self::key($row['a']);
            if ($at !== null && $key !== null) {
                $sightings[$key] = ['relay' => $row['r'], 'at' => $at];
            }
        }

        return new self($sightings);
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
            $address = MailAuthenticationResults::spfVouchedAddress(
                $rawHeaders,
                MailIdentity::fromSettings($settings)->spfDomain()
            );
            $key = $address === null ? null : self::key($address);
            if ($address === null || $key === null) {
                return;
            }

            $now ??= new \DateTimeImmutable();
            $observed = self::remembered($settings);
            $observed->sightings[$key] = ['relay' => $relayId, 'at' => $now];
            $observed->store($settings, $now);
        } catch (\Throwable) {
            // Not recorded: the source stays « non reconnue » until the next
            // message says it again.
        }
    }

    /** The relay this address was seen sending for, or null when it never was, or too long ago. */
    public function relayFor(string $sourceIp, ?\DateTimeImmutable $now = null): ?int
    {
        $sighting = $this->sightings[self::key($sourceIp) ?? ''] ?? null;
        if ($sighting === null || $sighting['at'] < self::cut($now ?? new \DateTimeImmutable())) {
            return null;
        }

        return $sighting['relay'];
    }

    private function store(SettingService $settings, \DateTimeImmutable $now): void
    {
        $cut = self::cut($now);
        $kept = array_filter($this->sightings, static fn(array $sighting): bool => $sighting['at'] >= $cut);
        uasort($kept, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);

        $rows = [];
        foreach (array_slice($kept, 0, self::MAX_ADDRESSES, true) as $key => $sighting) {
            $rows[] = [
                'a' => (string) inet_ntop((string) hex2bin(substr($key, 1))),
                'r' => $sighting['relay'],
                'at' => $sighting['at']->format('Y-m-d H:i:s'),
            ];
        }

        $settings->setInternal(self::SETTING_KEY, json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private static function cut(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify('-' . self::MAX_AGE_DAYS . ' days');
    }

    /** The address as bytes, so every spelling of one IPv6 address is one key. */
    private static function key(string $address): ?string
    {
        $packed = @inet_pton(trim($address));

        return $packed === false ? null : 'x' . bin2hex($packed);
    }
}
