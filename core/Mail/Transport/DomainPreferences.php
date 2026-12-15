<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * Which relay a recipient tries first, on each of the three lanes — the one
 * resolver of the send path (roadmap IT-07, issue #1831).
 *
 * **This is a preference, never a lane.** `MailLane` is derived from
 * `MailPurpose` and from nothing else, and that rule is untouched here: a
 * sign-in link to « hotmail.com » travels the authentication lane exactly
 * as every other sign-in link does. What a preference changes is the ORDER
 * of the relays inside that one lane, and only when the preferred relay is
 * already among the candidates the lane produced. A relay that is disabled,
 * out of quota or behind an open breaker stays out; a preference cannot
 * conjure it back, and a lane of one candidate is never reordered — so the
 * last-candidate rule of the breaker (D15) is untouched too.
 *
 * **One order of resolution, fixed** (decisions D2 and D7 of #1831):
 *
 *  1. a manual exception on the recipient's exact domain;
 *  2. otherwise a manual exception on its family — by its public aliases
 *     ({@see MailFamily::aliases()}), or by the MX cache;
 *  3. otherwise, on the mailing lane only, a proposal of the seed boxes
 *     (exact domain, then family);
 *  4. otherwise the lane's usual order.
 *
 * **The first rule found decides for the lane, including when its column
 * for that lane is empty**: an exception whose authentication column says
 * « ordre habituel » means exactly that, and neither the family rule nor the
 * seed boxes are consulted for that recipient (D2).
 *
 * **On all three lanes** (D1, which rewrites D13): a magic link may take a
 * preferred relay like any other message. What D13 feared — a login path
 * nobody can reason about — is answered by `MailTransportChain` journalling
 * the relay and the rule of every account-access message, and by « Tester
 * une adresse ». The seed boxes stay on the mailing lane: it is the only
 * one they have measurements for.
 *
 * **Never a DNS query, never an exception on the send path.** The family of
 * a personal domain is read from `MailboxProviderRepository`, a cache a
 * scheduled task fills; the rules are read from `mail_routing_rules` at most
 * once a minute per process, so a mailing of four hundred messages makes one
 * read, not four hundred. A failing read is the caller's to absorb —
 * `MailTransportChain::preferred()` keeps the usual order.
 */
final class DomainPreferences
{
    /** How long a process may keep the rules it read, in seconds. */
    public const CACHE_SECONDS = 60;

    /** @var list<MailRoutingRule>|null */
    private ?array $rules = null;
    private int $readAt = 0;

    public function __construct(
        private ?MailRoutingRuleRepository $repository = null,
        /**
         * Which provider really hosts a domain, as the MX records said when
         * the scheduled task last asked (issue #422). Read from the cache
         * and nothing else. Null is « no personal domain belongs to a
         * family », which leaves the public aliases.
         */
        private ?MailboxProviderRepository $mailboxProviders = null,
        /** @var (\Closure(): int)|null seconds since the epoch, for tests */
        private ?\Closure $clock = null
    ) {
    }

    /**
     * What applies to this recipient on this lane, and why.
     *
     * @throws \Throwable when the rules cannot be read — absorbed by the send
     *         path, shown by the diagnostic
     */
    public function decide(MailLane $lane, string $recipient): RoutingDecision
    {
        return $this->decideForDomain($lane, MailDomainName::ofAddress($recipient));
    }

    /**
     * {@see decide()} for a bare domain, already normalised — what « Tester
     * une adresse » asks when somebody typed « domaine-exemple.be » rather
     * than an address. The same resolution, and nothing written: unlike
     * {@see route()}, the domain is not noted.
     *
     * @throws \Throwable when the rules cannot be read
     */
    public function decideForDomain(MailLane $lane, string $domain): RoutingDecision
    {
        if ($domain === '') {
            return RoutingDecision::none();
        }

        [$family, $via] = $this->familyOf($domain);
        $rules = $this->rules();

        $manualDomain = null;
        $manualFamily = null;
        $seedDomain = null;
        $seedFamily = null;
        foreach ($rules as $rule) {
            $target = $rule->target;
            $matchesDomain = $target->domain !== null && $target->domain === $domain;
            $matchesFamily = $target->family !== null && $target->family === $family;
            if ($rule->isManual()) {
                $manualDomain ??= $matchesDomain ? $rule : null;
                $manualFamily ??= $matchesFamily ? $rule : null;
            } else {
                $seedDomain ??= $matchesDomain ? $rule : null;
                $seedFamily ??= $matchesFamily ? $rule : null;
            }
        }

        if ($manualDomain !== null) {
            return $this->decision(RoutingDecision::SOURCE_MANUAL_DOMAIN, $manualDomain, $lane, $family, $via);
        }

        if ($manualFamily !== null) {
            return $this->decision(RoutingDecision::SOURCE_MANUAL_FAMILY, $manualFamily, $lane, $family, $via);
        }

        $seed = $lane === MailLane::Bulk ? ($seedDomain ?? $seedFamily) : null;
        if ($seed !== null) {
            return $this->decision(RoutingDecision::SOURCE_SEED, $seed, $lane, $family, $via);
        }

        return RoutingDecision::none($family, $via);
    }

    /**
     * The candidates of one lane, reordered so this recipient's preferred
     * relay is tried first.
     *
     * **Reorders, never filters.** The rest of the chain keeps its order: a
     * preferred relay that then refuses the message falls through to exactly
     * the fallbacks it would have had. A preference naming a relay the lane
     * did not offer changes nothing at all.
     *
     * @param array<int, MailProvider> $candidates
     * @return array<int, MailProvider>
     */
    public function reorder(array $candidates, MailLane $lane, string $recipient): array
    {
        return $this->route($candidates, $lane, $recipient)[0];
    }

    /**
     * {@see reorder()}, with the decision that produced the order — what
     * the chain journals for an account-access message.
     *
     * @param array<int, MailProvider> $candidates
     * @return array{0: array<int, MailProvider>, 1: RoutingDecision}
     */
    public function route(array $candidates, MailLane $lane, string $recipient): array
    {
        $this->note(MailDomainName::ofAddress($recipient));

        $decision = $this->decide($lane, $recipient);

        return [self::promote($candidates, $decision->providerId), $decision];
    }

    /**
     * The same list with this relay moved to the front, when it is in it.
     *
     * @param array<int, MailProvider> $candidates
     * @return array<int, MailProvider>
     */
    public static function promote(array $candidates, ?int $wanted): array
    {
        if ($wanted === null || $candidates === [] || $candidates[0]->id === $wanted) {
            return $candidates;
        }

        $preferred = [];
        $rest = [];
        foreach ($candidates as $provider) {
            if ($provider->id === $wanted) {
                $preferred[] = $provider;
            } else {
                $rest[] = $provider;
            }
        }

        return array_merge($preferred, $rest);
    }

    /**
     * Every rule, as last read — what the page, the diagnostic and the
     * support archive show.
     *
     * @return list<MailRoutingRule>
     */
    public function rules(): array
    {
        $now = $this->now();
        if ($this->rules === null || $now - $this->readAt >= self::CACHE_SECONDS) {
            $this->rules = $this->repository?->all() ?? [];
            $this->readAt = $now;
        }

        return $this->rules;
    }

    /**
     * Every relay some rule may put first on this lane, whoever the
     * recipient — what `BulkCadence` paces a mailing on (decision D4).
     *
     * A manual exception counts on every lane; a proposal of the seed boxes
     * counts on the mailing lane only, and not when a manual exception on
     * the same target outranks it (D2). Whether the relay is still in the
     * lane, enabled or has quota is the caller's question: this reads the
     * rules and nothing else.
     *
     * @throws \Throwable when the rules cannot be read — absorbed by the caller
     * @return list<int>
     */
    public function designatedRelays(MailLane $lane): array
    {
        $rules = $this->rules();
        $designated = [];
        foreach ($rules as $rule) {
            $providerId = $rule->providerFor($lane);
            if ($providerId === null) {
                continue;
            }

            if (!$rule->isManual() && ($lane !== MailLane::Bulk || self::outranked($rule, $rules))) {
                continue;
            }

            $designated[$providerId] = true;
        }

        return array_keys($designated);
    }

    /**
     * Whether a manual exception on the same target hides this proposal.
     *
     * @param list<MailRoutingRule> $rules
     */
    private static function outranked(MailRoutingRule $proposal, array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($rule->isManual() && $rule->target->equals($proposal->target)) {
                return true;
            }
        }

        return false;
    }

    /** Forget the rules read, so the next question reads the table again. */
    public function refresh(): void
    {
        $this->rules = null;
    }

    // ── The seed boxes' side: proposals on the mailing lane ───────────────
    //
    // `Core\Mail\Feedback\Seed\DomainRouting` speaks in seed keys — a
    // family's provider key (`outlook.com`) or a domain — and writes `seed`
    // rows only. A manual exception on the same target outranks any
    // proposal, so the boxes abstain in front of one rather than write a row
    // nothing would ever read (decision D2, roadmap lot A).

    /**
     * The proposals of the seed boxes, seed key => relay id.
     *
     * @return array<string, int>
     */
    public function all(): array
    {
        $map = [];
        foreach ($this->rules() as $rule) {
            $providerId = $rule->providerFor(MailLane::Bulk);
            if (!$rule->isManual() && $providerId !== null) {
                $map[$rule->target->seedKey()] = $providerId;
            }
        }

        return $map;
    }

    /** The seed boxes' proposal for this key, or null — the normal case. */
    public function forDomain(string $key): ?int
    {
        $target = self::seedTarget($key);
        if ($target === null) {
            return null;
        }

        foreach ($this->rules() as $rule) {
            if (!$rule->isManual() && $rule->target->equals($target)) {
                return $rule->providerFor(MailLane::Bulk);
            }
        }

        return null;
    }

    /** Whether a person has written an exception for exactly this target. */
    public function hasManualRule(string $key): bool
    {
        $target = self::seedTarget($key);
        if ($target === null) {
            return false;
        }

        foreach ($this->rules() as $rule) {
            if ($rule->isManual() && $rule->target->equals($target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write the seed boxes' proposal for this key.
     *
     * @return bool whether anything changed — false as well when a manual
     *              exception is in place, which the boxes never overwrite
     */
    public function prefer(string $key, int $providerId): bool
    {
        $target = self::seedTarget($key);
        if ($target === null || $this->repository === null || $this->hasManualRule($key)) {
            return false;
        }

        $changed = $this->repository->putSeed($target, $providerId, new \DateTimeImmutable());
        $this->refresh();

        return $changed;
    }

    /** @return bool whether there was a proposal to forget */
    public function forget(string $key): bool
    {
        $target = self::seedTarget($key);
        if ($target === null || $this->repository === null) {
            return false;
        }

        $forgotten = $this->repository->deleteSeed($target);
        $this->refresh();

        return $forgotten;
    }

    /**
     * The provider a recipient domain is counted under: the one its MX
     * records named, or the domain itself (issue #422). From the cache only.
     */
    public function providerOf(string $domain): string
    {
        $domain = MailDomainName::normalize($domain);

        try {
            return $this->mailboxProviders?->providerOf($domain) ?? $domain;
        } catch (\Throwable) {
            return $domain;
        }
    }

    /**
     * The domain half of an address, normalised — and the empty string for
     * anything that is not one, which matches no rule.
     */
    public static function domainOf(string $address): string
    {
        return MailDomainName::ofAddress($address);
    }

    /** Whether this is something that could be the right-hand side of an address. */
    public static function isPlausibleDomain(string $domain): bool
    {
        return MailDomainName::isPlausible($domain);
    }

    /**
     * The family of a domain and how it was recognised: its public aliases
     * first, which need nothing, then the MX cache. A cache that cannot be
     * read is « no family », never an exception.
     *
     * @return array{0: ?MailFamily, 1: ?string}
     */
    public function familyOf(string $domain): array
    {
        $family = MailFamily::ofAlias($domain);
        if ($family !== null) {
            return [$family, RoutingDecision::FAMILY_VIA_ALIAS];
        }

        try {
            $family = MailFamily::fromProviderKey($this->mailboxProviders?->providerOf($domain));
        } catch (\Throwable) {
            $family = null;
        }

        return $family === null ? [null, null] : [$family, RoutingDecision::FAMILY_VIA_MX];
    }

    /**
     * What the MX cache says about a domain, for the diagnostic: null when
     * it was never noted (or the cache cannot be read — which the send path
     * reads as « no family » too), otherwise the provider key found, null
     * for nobody recognised, and when the records were last read.
     *
     * @return array{provider: ?string, resolved_at: ?string}|null
     */
    public function mxReading(string $domain): ?array
    {
        try {
            return $this->mailboxProviders?->reading(MailDomainName::normalize($domain));
        } catch (\Throwable) {
            return null;
        }
    }

    private function decision(
        string $source,
        MailRoutingRule $rule,
        MailLane $lane,
        ?MailFamily $family,
        ?string $via
    ): RoutingDecision {
        return new RoutingDecision($source, $rule, $rule->providerFor($lane), $family, $via);
    }

    /**
     * Tell the cache this domain is being written to, so the scheduled task
     * knows to read its MX records — on every lane, so a personal domain
     * that only ever receives sign-in links gets its family too. A write the
     * database refuses is swallowed: noting a domain is worth far less than
     * the message.
     */
    private function note(string $domain): void
    {
        if ($domain === '') {
            return;
        }

        try {
            $this->mailboxProviders?->note($domain, new \DateTimeImmutable());
        } catch (\Throwable) {
            // Nothing: the next message will note it.
        }
    }

    private static function seedTarget(string $key): ?MailRoutingTarget
    {
        try {
            return MailRoutingTarget::fromSeedKey($key);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
