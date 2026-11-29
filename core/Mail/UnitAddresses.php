<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

use Core\Config\SettingService;

/**
 * Whether an address is one of the unit's own (issues #1106, #1253, #1519).
 *
 * A module that files the mail of an address it was given — a renter's
 * other address, a camp's contact — must never be given one of the
 * unit's: matched as « the correspondent », it would file the unit's whole
 * correspondence on one booking or one stay, and that object's readers
 * would read it.
 *
 * The unit's own are **the site's sending, reply and contact addresses and
 * the boxes the module reads**, `+tag` ignored on both sides, and **any
 * address on the domain the site sends from** — the one it signs for:
 * `tresorier@<the unit's domain>` is a colleague, not a correspondent. The
 * domain of a box proves nothing by itself — a box is as often on a webmail
 * as on the unit's own domain —, and a domain everybody shares
 * (`gmail.com`, `skynet.be`…) is never the unit's even when the site sends
 * from it: there only the exact addresses count.
 */
final class UnitAddresses
{
    /**
     * Domains shared by people who have nothing to do with each other — the
     * public webmails and the Belgian and French access providers a unit's
     * box or a correspondent is most likely on. A unit whose box is on one
     * of them does not own the domain, and excluding it would refuse every
     * correspondent who writes from it.
     */
    private const SHARED_DOMAINS = [
        'gmail.com', 'googlemail.com',
        'outlook.com', 'outlook.be', 'outlook.fr', 'hotmail.com', 'hotmail.be', 'hotmail.fr',
        'live.com', 'live.be', 'live.fr', 'msn.com',
        'yahoo.com', 'yahoo.be', 'yahoo.fr', 'ymail.com',
        'icloud.com', 'me.com', 'mac.com',
        'proton.me', 'protonmail.com', 'pm.me',
        'gmx.com', 'gmx.net', 'gmx.fr', 'gmx.de', 'aol.com',
        'mail.com', 'email.com', 'usa.com', 'post.com', 'europe.com', 'zoho.com', 'zohomail.eu',
        'tutanota.com', 'tuta.io', 'yandex.com', 'mailo.com',
        'ik.me', 'ikmail.com', 'etik.com',
        'skynet.be', 'proximus.be', 'telenet.be', 'voo.be', 'scarlet.be', 'base.be', 'swing.be',
        'orange.fr', 'wanadoo.fr', 'free.fr', 'laposte.net', 'sfr.fr',
    ];

    /** @var list<string>|null the unit's own addresses, read once */
    private ?array $addresses = null;

    /** @var list<string>|null the unit's own domains, read once */
    private ?array $domains = null;

    /**
     * @param SettingService|null $settings the site's sending, reply and contact addresses; null: none known
     * @param (\Closure(): list<string>)|null $readBoxes the boxes the module reads, asked once, when first needed
     */
    public function __construct(
        private ?SettingService $settings,
        private ?\Closure $readBoxes = null
    ) {
    }

    public function contains(string $address): bool
    {
        $address = self::normalize($address);
        if ($address === '') {
            return false;
        }
        $this->load();

        return in_array(self::withoutTag($address), $this->addresses ?? [], true)
            || in_array(self::domainOf($address), $this->domains ?? [], true);
    }

    /** Lower-cased and trimmed, the form every comparison here is made in. */
    public static function normalize(string $address): string
    {
        return mb_strtolower(trim($address), 'UTF-8');
    }

    /** `location+LOC-K7Q2M4@unite.be` → `location@unite.be`. */
    public static function withoutTag(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) {
            return $address;
        }
        $local = substr($address, 0, $at);
        $plus = strpos($local, '+');

        return ($plus === false ? $local : substr($local, 0, $plus)) . substr($address, $at);
    }

    private function load(): void
    {
        if ($this->addresses !== null) {
            return;
        }

        $addresses = [];
        $owned = [];
        if ($this->settings !== null) {
            $identity = MailIdentity::fromSettings($this->settings);
            $addresses = [
                $identity->fromAddress,
                $identity->replyAddress(),
                (string) ($this->settings->get('contact_email') ?? ''),
            ];
            // The domain the site sends from is the one it signs for, and
            // the only one taken as the unit's. Neither the contact address
            // nor a box the module reads is: either is often on a webmail,
            // or on a provider too small for the list above, and owning its
            // domain would refuse every correspondent on it.
            $owned[] = $identity->fromAddress;
        }
        foreach ($this->readBoxes !== null ? ($this->readBoxes)() : [] as $box) {
            $addresses[] = $box;
        }

        $this->addresses = array_values(array_filter(array_map(
            static fn(string $unit): string => self::withoutTag(self::normalize($unit)),
            $addresses
        )));
        $this->domains = array_values(array_unique(array_filter(
            array_map(static fn(string $unit): string => self::domainOf(self::normalize($unit)), $owned),
            static fn(string $domain): bool => $domain !== '' && !in_array($domain, self::SHARED_DOMAINS, true)
        )));
    }

    /** `tresorier@unite.be` → `unite.be`; '' when there is no `@`. */
    private static function domainOf(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : substr($address, $at + 1);
    }
}
