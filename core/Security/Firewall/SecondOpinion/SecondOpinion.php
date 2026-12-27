<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Journal\JournalService;
use Core\Security\Firewall\FailureNotice;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallSource;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\FirewallTier;

/**
 * The second opinion on a source that ALREADY behaved like a robot (#2108,
 * D4): the CrowdSec list kept here first, then the one reputation service
 * chosen, only when the address is not on the list. Each is optional.
 *
 * Never asked for an ordinary request. **Whatever fails, the answer is « no
 * opinion »** and the firewall goes on by itself, as it does with neither
 * configured.
 *
 * What bounds the service: one lookup per source and per 24 hours, the free
 * account's daily quota, two seconds, and a pause for everybody after a
 * failure — a scanner must not be able to keep the site waiting.
 */
class SecondOpinion
{
    public const CROWDSEC = 'crowdsec';
    /** The whole call: a suspicious request waits for it. */
    public const TIMEOUT_SECONDS = 2.0;
    /** The superadmin's own test, who would rather wait than be told wrong. */
    public const TEST_TIMEOUT_SECONDS = 10.0;

    public const CONFIRMED = FirewallTier::OneDay;
    /** For a score of 100. */
    public const CERTAIN = FirewallTier::OneWeek;

    public const SCORE_KEPT_HOURS = 24;
    /** A lookup that got no answer may be tried again after this. */
    private const RETRY_MINUTES = 10;

    public function __construct(
        private Blocklist $blocklist,
        private ReputationServices $services,
        private OpinionSettings $settings,
        private CredentialRepository $credentials,
        private FirewallSourceRepository $sources,
        private FirewallCounterRepository $counters,
        private JournalService $journal,
        private FailureNotice $failures
    ) {
    }

    /** Whether there is anybody to ask: without that, a filled honeypot leaves no trace of its source. */
    public function isConfigured(): bool
    {
        return ($this->blocklist->header() !== null && $this->credentials->has(self::CROWDSEC))
            || $this->services->chosen() !== null;
    }

    /**
     * The file alone authorises nothing: without a saved access, a list that
     * could not be deleted is not consulted.
     */
    private function isListed(string $address, \DateTimeImmutable $now): ?bool
    {
        $isListed = $this->blocklist->contains($address, $now);

        return $isListed !== null && $this->credentials->has(self::CROWDSEC) ? $isListed : null;
    }

    /** @param FirewallSource $source a row that exists: the score is kept on it */
    public function about(string $address, FirewallSource $source, \DateTimeImmutable $now): Opinion
    {
        try {
            $isListed = $this->isListed($address, $now);
            if ($isListed !== null && $isListed !== $source->isListed) {
                $this->sources->noteListed($source->sourceHash, $isListed);
            }

            return $isListed === true
                ? new Opinion(self::CONFIRMED, self::CROWDSEC)
                : $this->reputation($address, $source, $now);
        } catch (\Throwable $e) {
            $this->failures->reportOpinion($this->journal, 'site', $e::class);

            return new Opinion();
        }
    }

    private function reputation(string $address, FirewallSource $source, \DateTimeImmutable $now): Opinion
    {
        $service = $this->services->chosen();
        if ($service === null) {
            return new Opinion();
        }
        $isKept = $source->reputationService === $service->id()
            && $source->reputationAt !== null
            && $source->reputationAt > $now->modify('-' . self::SCORE_KEPT_HOURS . ' hours');
        $score = $isKept && $source->reputationScore !== null
            ? $source->reputationScore
            : $this->lookUp($service, $address, $source, $now);
        $tier = match (true) {
            $score === null, $score < $this->settings->threshold() => FirewallTier::None,
            $score === 100 => self::CERTAIN,
            default => self::CONFIRMED,
        };

        return new Opinion($tier, $service->id());
    }

    private function lookUp(
        ReputationService $service,
        string $address,
        FirewallSource $source,
        \DateTimeImmutable $now
    ): ?int {
        if ($this->settings->pausedFor($service->id(), $now) !== null) {
            return null;
        }
        $key = $this->credentials->read($service->id());
        // Of the requests a scanner sends together, one asks.
        if ($key === null || !$this->sources->claimReputation(
            $source->sourceHash,
            $service->id(),
            $now,
            $now->modify('-' . self::SCORE_KEPT_HOURS . ' hours'),
            $now->modify('-' . self::RETRY_MINUTES . ' minutes'),
            $now->modify('+' . self::SCORE_KEPT_HOURS . ' hours')
        )) {
            return null;
        }
        if (!$this->spendOneLookup($service, $now)) {
            $this->failures->reportOpinion($this->journal, $service->id(), 'daily_quota');

            return null;
        }
        $reply = $service->score($address, $key);
        if ($reply->score === null) {
            $this->settings->pause($service->id(), $reply, $now);
            $this->failures->reportOpinion($this->journal, $service->id(), (string) $reply->problem?->value);

            return null;
        }
        $this->sources->storeReputation($source->sourceHash, $service->id(), $reply->score);

        return $reply->score;
    }

    public function spendOneLookup(ReputationService $service, \DateTimeImmutable $now): bool
    {
        return $this->counters->incrementBelow(
            self::quotaCounter($service->id()),
            self::quotaDay($now),
            $service->dailyQuota()
        );
    }

    /** The daily counter of the lookups sent to a service. */
    public static function quotaCounter(string $service): string
    {
        return 'lookups_' . $service;
    }

    /** Both services start their day again at midnight UTC. */
    public static function quotaDay(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimezone(new \DateTimeZone('UTC'));
    }
}
