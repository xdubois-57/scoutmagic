<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * « Jamais freinées » (#2108, D6): adding an address or a block, and taking
 * one out.
 */
final class FirewallAllowlist
{
    public const NOTE_MAX = 80;
    public const MAX_ENTRIES = 100;

    /** A block wider than this is a slip of the keyboard: `/0` would switch the firewall off in silence. */
    private const WIDEST_IPV4 = 8;
    private const WIDEST_IPV6 = 16;

    public function __construct(
        private FirewallSettings $settings,
        private FirewallOverview $overview,
        private SourceLedger $ledger
    ) {
    }

    /**
     * Adds the entry, and lifts what already held back an address of it: it
     * is no longer examined, and a line saying it is blocked would be false.
     *
     * @throws FirewallAllowlistException
     */
    public function add(string $text, string $note, \DateTimeImmutable $now): AddressRange
    {
        $range = AddressRange::parse($text);
        if ($range === null) {
            $shown = mb_strimwidth(mb_scrub(trim($text), 'UTF-8'), 0, 60, '…', 'UTF-8');
            throw new FirewallAllowlistException(
                "« {$shown} » n'est pas une adresse IP ni un bloc valide. Exemples : 192.0.2.15, 192.0.2.0/24 "
                    . 'ou 2001:db8::/48.'
            );
        }
        if ($range->prefix < ($range->isIpv6() ? self::WIDEST_IPV6 : self::WIDEST_IPV4)) {
            throw new FirewallAllowlistException(
                'Ce bloc est trop large : il couvrirait une bonne partie d\'Internet. Le plus large accepté est /'
                    . self::WIDEST_IPV4 . ' en IPv4 et /' . self::WIDEST_IPV6 . ' en IPv6.'
            );
        }

        $note = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($note, 'UTF-8')));
        $entry = ['range' => $range, 'note' => mb_substr($note, 0, self::NOTE_MAX, 'UTF-8')];
        $this->settings->transactionally(function () use ($range, $entry, $now): void {
            $entries = $this->settings->allowlistForUpdate();
            self::assertHasRoomFor($range, $entries);
            $this->settings->setAllowlist([...$entries, $entry]);
            foreach ($this->overview->sourcesWithin($range, $now) as $sourceHash) {
                $this->ledger->lift($sourceHash, $now);
            }
        });

        return $range;
    }

    /**
     * @param list<array{range: AddressRange, note: string}> $entries
     * @throws FirewallAllowlistException
     */
    private static function assertHasRoomFor(AddressRange $range, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry['range']->toString() === $range->toString()) {
                throw new FirewallAllowlistException($range->toString() . ' est déjà dans la liste.');
            }
        }
        if (count($entries) >= self::MAX_ENTRIES) {
            throw new FirewallAllowlistException(
                'La liste est pleine (' . self::MAX_ENTRIES . ' entrées). Retirez une entrée, ou regroupez des '
                    . 'adresses voisines en un bloc.'
            );
        }
    }

    /** False when the list does not hold it any more. */
    public function remove(string $text): bool
    {
        $range = AddressRange::parse($text)?->toString();
        $isRemoved = false;
        $this->settings->transactionally(function () use ($range, &$isRemoved): void {
            $entries = $this->settings->allowlistForUpdate();
            $kept = array_values(array_filter(
                $entries,
                static fn(array $entry): bool => $entry['range']->toString() !== $range
            ));
            $isRemoved = count($kept) !== count($entries);
            if ($isRemoved) {
                $this->settings->setAllowlist($kept);
            }
        });

        return $isRemoved;
    }
}
