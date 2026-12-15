<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Seed;

use Core\Config\SettingService;
use Core\Mail\Transport\DomainPreferences;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailboxProviderRepository;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailRoutingTarget;

/**
 * What the seed results suggest about which relay should carry which
 * provider's mail — **a recommendation, not an automatism** (D13,
 * roadmap IT-07).
 *
 * **Why it is a recommendation, spelled out because the code reads as if
 * it should just act.** With three to five seed boxes and a few mailings
 * a year, routing on two observations is routing on noise: one campaign
 * whose wording happened to trip a filter would move a whole provider's
 * traffic to another relay on the strength of a single data point.
 *
 * **And splitting a sender's volume has a cost of its own.** A relay's
 * reputation is built on regular, predictable traffic; sending half of it
 * elsewhere gives each relay less of exactly what its standing depends
 * on. So the remedy can be worse than the fault it answers, which is why
 * a person decides.
 *
 * The automatism therefore exists behind **two** locks: an explicit
 * switch, and a minimum sample. Neither alone is enough, and with the
 * switch off — which is how every installation starts — this class only
 * ever answers a question the screen asked.
 */
final class DomainRouting
{
    /** Registered `editable: false`: the switch is a page, not a text field. */
    public const SETTING_AUTOMATIC = 'mail_seed_routing_automatic';

    /**
     * How many measured mailings a provider needs before its figures mean
     * anything.
     *
     * **Five, and the number is the whole guard.** Below it, one unlucky
     * campaign is a majority of the evidence. It is deliberately counted
     * in MAILINGS rather than in copies: five copies of one mailing to
     * five boxes say one thing five times, and a sample that counts them
     * as five would be the noise this constant exists to refuse.
     */
    public const MINIMUM_RUNS = 5;

    /**
     * The share of copies that must miss the inbox before a provider is
     * worth mentioning at all.
     *
     * A third: below that, a provider filing the occasional mailing as
     * spam is ordinary, and a screen flagging it would train its reader
     * to ignore the flag.
     */
    public const TROUBLE_RATIO = 0.34;

    /**
     * The mailing chain, read once. Null is « not read yet », which is
     * why it is not simply an empty array: a unit with no chain at all is
     * a real state and must not be re-read on every row.
     *
     * @var list<MailProvider>|null
     */
    private ?array $bulkChain = null;

    public function __construct(
        private SeedCopyRepository $copies,
        private SettingService $settings,
        /**
         * Where a decision is written down. Null is « this reading is
         * only being displayed » — the screen's first job, and the one
         * that needs no transport at all.
         */
        private ?DomainPreferences $preferences = null,
        private ?LaneChainRepository $chains = null,
        private ?MailProviderDirectory $directory = null,
        /**
         * The MX cache (issue #422), for the two questions the screen asks
         * of it: which column a box's domain is counted in, and how many
         * domains the MX records moved. The results themselves are folded
         * by `SeedCopyRepository` and need nothing from here.
         */
        private ?MailboxProviderRepository $mailboxProviders = null
    ) {
    }

    /**
     * The column a domain is counted in: the provider its MX records name,
     * or the domain itself when they name nobody known, have not been
     * read yet, or cannot be read.
     */
    public function providerOf(string $domain): string
    {
        $domain = strtolower(trim($domain));

        try {
            return $this->mailboxProviders?->providerOf($domain) ?? $domain;
        } catch (\Throwable) {
            return $domain;
        }
    }

    /**
     * How many recipient domains are counted under a provider other than
     * their own name. A count, never the list: a personal domain can name
     * a family, and the screen needs to say « this happens », not to whom.
     */
    public function attributedDomains(): int
    {
        try {
            return $this->mailboxProviders?->countAttributed() ?? 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Whether the unit has asked for the recommendation to be applied by
     * itself. **False everywhere until somebody says otherwise.**
     */
    public function isAutomatic(): bool
    {
        return (string) ($this->settings->get(self::SETTING_AUTOMATIC) ?? '0') === '1';
    }

    /**
     * What the results say, provider by provider.
     *
     * Every provider measured is returned, including the ones that are
     * fine: a screen that only listed problems would leave a reader unable
     * to tell « nothing wrong » from « nothing measured », which are very
     * different answers and the second is the one that needs acting on.
     *
     * @return list<array{provider: string, measured: bool, runs: int, inbox: int, spam: int,
     *     missing: int, elsewhere: int, enough: bool, troubled: bool, routed_to: ?string,
     *     routing_readable: bool, alternative: ?string, manual_rule: bool, verdict: string,
     *     relays: list<array{name: string, copies: int}>}>
     */
    public function readings(\DateTimeImmutable $since): array
    {
        $readings = [];
        $relayMix = $this->relayMix($since);

        foreach ($this->copies->tallyByProviderSince($since) as $row) {
            // Answered copies only: a `pending` one is not evidence yet,
            // and counting it either way would make the ratio move as the
            // sweep runs rather than as delivery changes.
            // `elsewhere` counts as answered — the copy arrived, we saw
            // it — but never as trouble below: a folder the site could
            // not classify is not evidence that a provider is filtering,
            // and routing a whole domain away on it would be exactly the
            // noise D13 refuses. It is on the screen, with its folder
            // name, for a person to judge.
            $answered = $row['inbox'] + $row['spam'] + $row['missing'] + $row['elsewhere'];
            // **The sample is the number of MAILINGS**, never the number
            // of copies: five boxes at one provider on one mailing are one
            // observation repeated five times, and counting them as five
            // would cross this threshold on a single campaign. A test
            // caught the first version doing exactly that.
            $enough = $row['runs'] >= self::MINIMUM_RUNS;
            $offInbox = $row['spam'] + $row['missing'];
            // `$enough` means at least MINIMUM_RUNS distinct mailings were
            // answered, so there is at least one answered copy and the
            // division is safe.
            $troubled = $enough && $answered > 0 && ($offInbox / $answered) >= self::TROUBLE_RATIO;

            // The same posture as `unmeasuredDecisions()`: a settings table
            // that cannot be read degrades the row, it does not end the
            // page. Not a silent « no relay chosen », though — that is a
            // claim, and `routing_readable` is what lets the screen say it
            // could not read the choice instead.
            try {
                $current = $this->preferences?->forDomain($row['provider']);
                $alternative = $this->alternativeFor($row['provider']);
                $manual = $this->hasManualRule($row['provider']);
                $readable = true;
            } catch (\Throwable) {
                $current = null;
                $alternative = null;
                $manual = false;
                $readable = false;
            }

            $readings[] = [
                'provider' => $row['provider'],
                'measured' => true,
                'runs' => $row['runs'],
                'inbox' => $row['inbox'],
                'spam' => $row['spam'],
                'missing' => $row['missing'],
                'elsewhere' => $row['elsewhere'],
                'enough' => $enough,
                'troubled' => $troubled,
                // What is decided today, and what applying would decide
                // instead. Both are names rather than ids: the screen
                // shows them, and an id on a screen is a number nobody
                // can check against anything.
                'routed_to' => $current === null ? null : $this->nameOf($current),
                'routing_readable' => $readable,
                'alternative' => $alternative?->name,
                // A person's exception on this provider outranks whatever
                // the boxes propose (#1831, D2): the page says so and
                // points at « Acheminement » instead of offering a button.
                'manual_rule' => $manual,
                'verdict' => match (true) {
                    !$enough => 'Pas assez d’envois mesurés pour conclure',
                    $troubled => 'Ce fournisseur écarte une part notable de vos envois',
                    default => 'Rien à signaler',
                },
                // Which relays carried the copies measured here (#1831,
                // C4): the row stays one per mailbox provider, and says
                // when its figures blend two relays.
                'relays' => $relayMix[$row['provider']] ?? [],
            ];
        }

        return [...$readings, ...$this->unmeasuredDecisions($readings)];
    }

    /**
     * The decisions still in force that no measured row carries — each as
     * a row of its own, so it can be read and cleared.
     *
     * **A decision the screen does not show is a decision nobody can
     * undo, and the send path still obeys it.** `DomainPreferences`
     * tries the recipient's own domain before its provider, so a choice
     * written under « hotmail.com » — the column name before issue #422
     * folded that box under « outlook.com » — goes on rerouting that
     * domain's mail while the « outlook.com » row says no relay was
     * chosen. The same holds for a provider no box has measured in the
     * window. Nothing here is counted or concluded — `measured` is false
     * so a reader can tell the row from a measurement of zero — and the
     * row only says what is decided and offers the button that takes it
     * back.
     *
     * @param list<array{provider: string}> $measured
     * @return list<array{provider: string, measured: bool, runs: int, inbox: int, spam: int,
     *     missing: int, elsewhere: int, enough: bool, troubled: bool, routed_to: ?string,
     *     routing_readable: bool, alternative: ?string, manual_rule: bool, verdict: string,
     *     relays: list<array{name: string, copies: int}>}>
     */
    private function unmeasuredDecisions(array $measured): array
    {
        try {
            $decisions = $this->preferences?->all() ?? [];
        } catch (\Throwable) {
            return [];
        }

        $shown = array_fill_keys(array_column($measured, 'provider'), true);
        $rows = [];
        foreach ($decisions as $domain => $providerId) {
            if (isset($shown[$domain])) {
                continue;
            }

            $counted = $this->providerOf($domain);
            // A person's exception on the same target outranks this
            // proposal (#1831, D2): the row must not offer to « undo » a
            // choice the send path is not following.
            try {
                $manual = $this->hasManualRule($domain);
            } catch (\Throwable) {
                $manual = false;
            }
            $rows[] = [
                'provider' => $domain,
                'measured' => false,
                'runs' => 0,
                'inbox' => 0,
                'spam' => 0,
                'missing' => 0,
                'elsewhere' => 0,
                'enough' => false,
                'troubled' => false,
                'routed_to' => $this->nameOf($providerId),
                'routing_readable' => true,
                'alternative' => null,
                'manual_rule' => $manual,
                'verdict' => $counted !== $domain
                    ? 'Choix toujours appliqué ; ses envois sont désormais comptés sous ' . $counted
                    : 'Choix toujours appliqué, sans envoi mesuré sous ce nom',
                'relays' => [],
            ];
        }

        return $rows;
    }

    /**
     * The relay applying would move this domain's mailings to, or null
     * when there is nowhere to move them.
     *
     * **Null is a real and common answer**, and the screen has to say so
     * rather than offer a button that does nothing: a unit with one relay
     * on the mailing lane — which is most units — has no alternative at
     * all, and its answer to a provider filtering its mail is to fix what
     * it sends, not where it sends it from.
     *
     * The alternative is the next enabled entry of the mailing chain
     * after whichever relay this domain would use today. Lane order is
     * the operator's own stated preference order, so « the next one » is
     * the choice they have already expressed rather than a second ranking
     * invented here.
     */
    public function alternativeFor(string $domain): ?MailProvider
    {
        $chain = $this->bulkChain();
        if (count($chain) < 2) {
            return null;
        }

        $currentId = $this->preferences?->forDomain($domain);
        $index = 0;
        if ($currentId !== null) {
            foreach ($chain as $position => $provider) {
                if ($provider->id === $currentId) {
                    $index = $position;
                    break;
                }
            }
        }

        // Wrapping rather than stopping at the end: a unit with two
        // relays that applied once must be able to apply again and come
        // back, otherwise the button is a one-way door.
        return $chain[($index + 1) % count($chain)];
    }

    /**
     * Route this domain's mailings to the alternative, and say which one
     * it was.
     *
     * Null when nothing happened — no alternative, or no place to write
     * the decision — so a caller journals a change and stays silent about
     * a no-op.
     */
    public function apply(string $domain): ?MailProvider
    {
        $alternative = $this->alternativeFor($domain);
        if ($alternative === null || $this->preferences === null || $this->hasManualRule($domain)) {
            return null;
        }

        return $this->preferences->prefer($domain, $alternative->id) ? $alternative : null;
    }

    /**
     * Whether a person wrote an exception for this provider on the page
     * « Acheminement » (issue #1831). The boxes never write over one: a
     * manual choice outranks every proposal, so a proposal there would be
     * a row nothing reads.
     */
    public function hasManualRule(string $domain): bool
    {
        return $this->preferences?->hasManualRule($domain) ?? false;
    }

    /**
     * What a journal line may say about a seed key: a family by name, an
     * exact domain never (SECURITY.md §11) — « famille Microsoft » for
     * `outlook.com`, « domaine exact » for a personal domain.
     */
    public static function publicLabelOf(string $key): string
    {
        try {
            return MailRoutingTarget::fromSeedKey($key)->publicLabel();
        } catch (\InvalidArgumentException) {
            return 'domaine exact';
        }
    }

    /** Back to the mailing lane's own order for this domain. */
    public function clear(string $domain): bool
    {
        return $this->preferences?->forget($domain) ?? false;
    }

    /**
     * Every enabled relay of the mailing lane a domain could be routed
     * TO, in the operator's order.
     *
     * Configuration, not runtime: a relay out of quota or behind an open
     * breaker is still in this list, because this answers « where could
     * this domain's mail go » and not « where can this message go right
     * now ». The second question belongs to `MailTransportChain`, which
     * asks it per message and would give a different answer ten minutes
     * later — an unstable answer is not something to put on a screen or
     * to write into a setting.
     *
     * **The local send is excluded, and leaving it in was a real defect.**
     * `TransportSeeder::layDownChains()` appends `MailProvider::LOCAL_ID`
     * to EVERY lane, enabled, the mailing lane included — its own comment
     * says a unit that would rather not send from the server disables that
     * entry by hand. So the ordinary installation, with one relay, had a
     * chain of two, the « only one relay » guard below never fired, and
     * the alternative offered for a struggling provider was the server's
     * own unauthenticated `mail()`. That is not a remedy, it is the worst
     * transport this site has: no relay reputation, no DKIM from a
     * warmed-up domain, and the one most likely to be filtered. With the
     * automatic switch on, a provider already filtering a unit's mail
     * would have been moved there unattended.
     *
     * Routing a domain somewhere worse is not routing, so « nowhere to
     * route to » is the honest answer and the screen already says it.
     *
     * @return list<MailProvider>
     */
    public function bulkChain(): array
    {
        // Read once per instance: `readings()` asks for it on every row,
        // and a lane chain that changed between two rows of one table
        // would make the table disagree with itself.
        if ($this->bulkChain !== null) {
            return $this->bulkChain;
        }

        if ($this->chains === null || $this->directory === null) {
            return $this->bulkChain = [];
        }

        try {
            $entries = $this->chains->forLane(MailLane::Bulk);
            $providers = $this->directory->all();
        } catch (\Throwable) {
            return $this->bulkChain = [];
        }

        $chain = [];
        foreach ($entries as $entry) {
            if (!$entry->enabled) {
                continue;
            }

            // Never the local send — see the docblock: it is seeded
            // enabled into every lane, so it would silently be the
            // alternative on the commonest installation of all.
            if ($entry->providerId === MailProvider::LOCAL_ID) {
                continue;
            }

            $provider = $providers[$entry->providerId] ?? null;
            if ($provider !== null) {
                $chain[] = $provider;
            }
        }

        return $this->bulkChain = $chain;
    }

    /**
     * What a preferred relay is called, or the id when the relay it names
     * has since been deleted.
     *
     * A stale preference is left readable rather than quietly dropped:
     * « relais nº 7 (supprimé) » on the screen is what tells somebody to
     * clear it, and a blank cell is what makes them believe there is
     * nothing to clear. The send path ignores it anyway — a relay absent
     * from the lane is absent from the candidates.
     */
    private function nameOf(int $providerId): string
    {
        foreach ($this->bulkChain() as $provider) {
            if ($provider->id === $providerId) {
                return $provider->name;
            }
        }

        // The local send is deliberately absent from the chain above, so
        // it is named here rather than reported as deleted — a decision
        // written before that exclusion existed still has to read as what
        // it is.
        if ($providerId === MailProvider::LOCAL_ID) {
            return MailProvider::LOCAL_NAME;
        }

        return 'relais nº ' . $providerId . ' (supprimé)';
    }

    /**
     * The relays behind each provider's measured copies, named, most copies
     * first — « mesuré via Mailjet (12), Brevo (3) » on the page.
     *
     * **A mix that cannot be read is no mix**, never a page that fails: the
     * column arrived with #1831, and the figures beside it rendered without
     * it before.
     *
     * @return array<string, list<array{name: string, copies: int}>>
     */
    private function relayMix(\DateTimeImmutable $since): array
    {
        try {
            $byProvider = $this->copies->relaysByProviderSince($since);
        } catch (\Throwable) {
            return [];
        }

        try {
            $relays = $this->directory?->all();
        } catch (\Throwable) {
            $relays = null;
        }

        $mix = [];
        foreach ($byProvider as $provider => $counts) {
            $named = [];
            foreach ($counts as $count) {
                $name = self::relayName($count['relay_id'], $relays);
                $named[$name] = ($named[$name] ?? 0) + $count['copies'];
            }
            // Again after naming: two deleted relays are one « relais
            // supprimé », whose total may now come first.
            arsort($named);

            $mix[$provider] = array_map(
                static fn(string $name, int $copies): array => ['name' => $name, 'copies' => $copies],
                array_map('strval', array_keys($named)),
                array_values($named)
            );
        }

        return $mix;
    }

    /**
     * What a measured copy's relay is called on the page.
     *
     * Any relay that still exists is named, wherever it now sits in the
     * lanes: the copy was carried by it. A relay gone since is « relais
     * supprimé »; a copy that never said is « relais inconnu ». Without the
     * directory — a reading built for display only — the number is all
     * there is to show.
     *
     * @param array<int, MailProvider>|null $relays
     */
    private static function relayName(?int $relayId, ?array $relays): string
    {
        if ($relayId === null) {
            return 'relais inconnu';
        }

        if ($relayId === MailProvider::LOCAL_ID) {
            return MailProvider::LOCAL_NAME;
        }

        if ($relays === null) {
            return 'relais nº ' . $relayId;
        }

        return isset($relays[$relayId]) ? $relays[$relayId]->name : 'relais supprimé';
    }

    /**
     * Whether anything at all should be proposed to the operator.
     *
     * Deliberately narrow: a recommendation shown on a page where nothing
     * is wrong is a recommendation nobody reads on the day something is.
     */
    public function hasRecommendation(\DateTimeImmutable $since): bool
    {
        foreach ($this->readings($since) as $reading) {
            if ($reading['troubled']) {
                return true;
            }
        }

        return false;
    }
}
