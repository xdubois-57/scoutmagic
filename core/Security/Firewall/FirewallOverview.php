<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Journal\JournalRepository;
use Core\Security\AuthService;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * What the superadmin's screens show of the firewall (#2108): the figures of
 * the week, and the sources held back now.
 *
 * The firewall keeps no address, only blind indexes. One is shown by reading
 * the addresses the journal already holds and hashing each: nothing more is
 * stored for the screen, and an address leaves it with its journal line.
 */
final class FirewallOverview
{
    /** `event_log.event_type` of a change of mode; not a `waf_…` one, which tells of a source. */
    public const MODE_CHANGED = 'firewall_mode_changed';

    public const DAYS = 7;
    public const SHOWN = 100;

    /** The longest tier, and the hour during which the journal repeats nothing. */
    private const ADDRESS_LOOKBACK_DAYS = 8;

    public function __construct(
        private FirewallSettings $settings,
        private FirewallSourceRepository $sources,
        private FirewallCounterRepository $counters,
        private JournalRepository $journal,
        private EncryptionService $encryption
    ) {
    }

    public function mode(): FirewallMode
    {
        return $this->settings->mode();
    }

    /** The first of the days the figures cover, today being the last. */
    public static function firstDay(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify('-' . (self::DAYS - 1) . ' days')->setTime(0, 0);
    }

    public function week(\DateTimeImmutable $now): FirewallWeek
    {
        $since = self::firstDay($now);
        $totals = $this->counters->totalsSince($since);
        $signedIn = $this->byHash($this->journal->findAddresses(
            'core',
            [AuthService::EVENT_LOGIN_SUCCESS],
            $since->format('Y-m-d H:i:s')
        ));

        return new FirewallWeek(
            $totals[FirewallCounterRepository::PROBES] ?? 0,
            $totals[FirewallCounterRepository::PARAMETERS] ?? 0,
            $totals[FirewallCounterRepository::BURSTS] ?? 0,
            $this->sources->countSeenSince($since),
            $this->sources->countSeenAmong(array_keys($signedIn), $since),
            $totals[FirewallCounterRepository::CHECKS_PASSED] ?? 0,
            $totals[FirewallCounterRepository::LIFTED] ?? 0
        );
    }

    /** What the line of Santé de l'hébergement counts: everything the detectors recognised. */
    public function requestsThisWeek(\DateTimeImmutable $now): int
    {
        $totals = $this->counters->totalsSince(self::firstDay($now));

        return ($totals[FirewallCounterRepository::PROBES] ?? 0)
            + ($totals[FirewallCounterRepository::PARAMETERS] ?? 0)
            + ($totals[FirewallCounterRepository::BURSTS] ?? 0);
    }

    /**
     * When the firewall went Active, if that is recent enough for the week's
     * figures to hold requests that were only counted. Null otherwise.
     */
    public function activeSinceThisWeek(\DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $change = $this->mode() === FirewallMode::Active
            ? $this->journal->findLatestEvent('core', self::MODE_CHANGED)
            : null;
        $at = $change === null ? null : DateInput::fromStorage($change['logged_at']);

        return $at !== null && $at >= self::firstDay($now) ? $at : null;
    }

    public function countHeldBack(\DateTimeImmutable $now): int
    {
        return $this->sources->countHeldBack($now);
    }

    /** @return list<HeldBackSource> the longest first, SHOWN at most */
    public function heldBack(\DateTimeImmutable $now): array
    {
        $held = $this->sources->findHeldBack($now, self::SHOWN);
        $addresses = $held === [] ? [] : $this->byHash($this->offenders($now));
        $lines = [];
        foreach ($held as $source) {
            if ($source->tierUntil !== null) {
                $lines[] = HeldBackSource::from(
                    $source,
                    $source->tierUntil,
                    $addresses[$source->sourceHash] ?? null
                );
            }
        }

        return $lines;
    }

    /**
     * The sources of this range, held back or not. The one it lies within
     * needs no journal: its index is computed. That is the whole /64 even for
     * a single IPv6 address — nothing finer is held back, so nothing finer
     * can be lifted, and leaving it would keep the address just exempted
     * under a line saying it is blocked. For a wider block, the addresses the
     * journal saw offend: a line already purged leaves its source to the
     * button.
     *
     * @return list<string>
     */
    public function sourcesWithin(AddressRange $range, \DateTimeImmutable $now): array
    {
        $single = $range->singleSourceAddress();
        if ($single !== null) {
            return [Firewall::sourceHash($this->encryption, $single)];
        }

        // Every address, not one per source: an IPv6 source has several.
        $hashes = [];
        foreach ($this->offenders($now) as $address) {
            if ($range->contains($address)) {
                $hashes[Firewall::sourceHash($this->encryption, $address)] = true;
            }
        }

        return array_keys($hashes);
    }

    /** @return list<string> the addresses of the offences still able to hold a source back */
    private function offenders(\DateTimeImmutable $now): array
    {
        $types = array_map(static fn(FirewallRule $rule): string => $rule->eventType(), FirewallRule::cases());

        return $this->journal->findAddresses(
            'core',
            array_values(array_unique($types)),
            $now->modify('-' . self::ADDRESS_LOOKBACK_DAYS . ' days')->format('Y-m-d H:i:s')
        );
    }

    /**
     * @param list<string> $addresses
     * @return array<string, string> source hash => address
     */
    private function byHash(array $addresses): array
    {
        $hashes = [];
        foreach ($addresses as $address) {
            $hashes[Firewall::sourceHash($this->encryption, $address)] = $address;
        }

        return $hashes;
    }
}
