<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Journal\JournalService;
use Core\Security\Firewall\SecondOpinion\Opinion;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;

/**
 * What a source did, and the tier that follows (#2108, D2 and D3).
 *
 * The same decisions are taken in Observation and in Active mode; only
 * Firewall answers differently. That is what makes the observation figures a
 * promise of what Active would do.
 *
 * **The thresholds** (justified in SECURITY.md § 42):
 * - each signature of a request is worth SIGNATURE_POINTS and an offence takes
 *   OFFENCE_SCORE within WINDOW_MINUTES, so one alone never triggers
 *   anything — a former WordPress editor typing `/wp-admin` is not a robot;
 * - NOT_FOUND_BURST addresses that do not exist, or CSRF_BURST refused forms,
 *   in the same window.
 *
 * **Offences are counted by series.** A scanner sends two hundred probes in a
 * minute: that is one offence. Another one needs SERIES_GAP_MINUTES to have
 * passed, otherwise the first scan would end in a week's suspension for
 * everybody behind that address, before anyone saw the check page.
 *
 * **A second opinion shortens the way** (D4): a source it confirms goes
 * straight to a day, or a week, from its first suspicious request. It is
 * asked where an offence could start, so never again during a series.
 */
final class SourceLedger
{
    public const SIGNATURE_POINTS = 5;
    public const OFFENCE_SCORE = 10;
    public const WINDOW_MINUTES = 10;
    public const NOT_FOUND_BURST = 30;
    public const CSRF_BURST = 10;
    public const SERIES_GAP_MINUTES = 10;

    /** How long a source that triggered nothing is remembered: what the « 7 days » figures count. */
    public const SUSPECT_MEMORY_DAYS = 7;
    /** A source that only met a few 404 is forgotten with the window that counted them. */
    private const REFUSAL_MEMORY_MINUTES = 60;

    private const JOURNAL_INTERVAL_MINUTES = 60;

    public function __construct(
        private FirewallSourceRepository $sources,
        private FirewallCounterRepository $counters,
        private JournalService $journal,
        private SecondOpinion $secondOpinion
    ) {
    }

    /**
     * A request matched one or more signatures. Returns the source as it now
     * stands.
     *
     * @param non-empty-list<FirewallRule> $rules
     */
    public function recordSignatures(
        string $sourceHash,
        ?FirewallSource $source,
        array $rules,
        ?string $detail,
        FirewallMode $mode,
        \DateTimeImmutable $now,
        string $address
    ): ?FirewallSource {
        // One request, one count — under its first rule.
        $this->counters->increment($rules[0]->counter(), $now);

        // Already suspended: its probes are counted, and change nothing but
        // the moment it was last seen, which says whose requests those were.
        if ($source?->activeTier($now)->isSuspension() === true) {
            $this->sources->markSeen($sourceHash, $now);

            return $source;
        }

        $this->sources->addScore(
            $sourceHash,
            self::SIGNATURE_POINTS * count($rules),
            $now,
            $now->modify('-' . self::WINDOW_MINUTES . ' minutes'),
            $now->modify('+' . self::SUSPECT_MEMORY_DAYS . ' days')
        );
        $source = $this->sources->find($sourceHash);
        if ($source === null || !$this->startsASeries($source, $now)) {
            return $source;
        }

        $opinion = $this->secondOpinion->about($address, $source, $now);
        if ($opinion->confirms()) {
            $this->offendConfirmed($sourceHash, $rules[0], $detail, $opinion, $mode, $now);
        } elseif ($source->score >= self::OFFENCE_SCORE) {
            $this->offend($source, $rules[0], $detail, $mode, $now);
        }

        return $this->sources->find($sourceHash);
    }

    /** A 404 on an address the site does not have, or a refused CSRF token. */
    public function recordRefusal(
        string $sourceHash,
        FirewallRule $rule,
        FirewallMode $mode,
        \DateTimeImmutable $now,
        string $address
    ): void {
        $this->sources->addRefusal(
            $sourceHash,
            $rule,
            $now,
            $now->modify('-' . self::WINDOW_MINUTES . ' minutes'),
            $now->modify('+' . self::REFUSAL_MEMORY_MINUTES . ' minutes')
        );
        $source = $this->sources->find($sourceHash);
        if ($source === null || $source->activeTier($now)->isSuspension()) {
            return;
        }
        $reached = $rule === FirewallRule::CsrfBurst
            ? $source->csrfCount >= self::CSRF_BURST
            : $source->notFoundCount >= self::NOT_FOUND_BURST;
        if (!$reached || !$this->startsASeries($source, $now)) {
            return;
        }
        $opinion = $this->secondOpinion->about($address, $source, $now);
        // Of the requests that saw the threshold reached, one makes the offence.
        $isOffence = $opinion->confirms()
            ? $this->offendConfirmed($sourceHash, $rule, null, $opinion, $mode, $now)
            : $this->offend($source, $rule, null, $mode, $now);
        if ($isOffence) {
            $this->counters->increment($rule->counter(), $now);
        }
    }

    /**
     * What a page of another site made a browser ask for, or a robot that
     * says so: a number for the superadmin, and nothing about the source.
     */
    public function recordForeign(\DateTimeImmutable $now): void
    {
        $this->counters->increment(FirewallCounterRepository::FOREIGN, $now);
    }

    /**
     * A form's honeypot was filled. The form was refused; its source is held
     * back only if a second opinion confirms it (D5) — a password manager
     * fills a field too.
     */
    public function recordHoneypot(
        string $sourceHash,
        FirewallMode $mode,
        \DateTimeImmutable $now,
        string $address
    ): void {
        $this->counters->increment(FirewallCounterRepository::HONEYPOTS, $now);
        // Nobody to ask: then the source leaves no trace at all.
        if (!$this->secondOpinion->isConfigured()) {
            return;
        }
        $this->sources->remember($sourceHash, $now->modify('+' . self::REFUSAL_MEMORY_MINUTES . ' minutes'));
        $source = $this->sources->find($sourceHash);
        if ($source === null || $source->activeTier($now)->isSuspension()) {
            return;
        }
        $opinion = $this->secondOpinion->about($address, $source, $now);
        if ($opinion->confirms()) {
            $this->counters->increment(
                FirewallCounterRepository::honeypotsConfirmedBy((string) $opinion->by),
                $now
            );
            $this->offendConfirmed($sourceHash, FirewallRule::HoneypotFilled, null, $opinion, $mode, $now);
        }
    }

    /** The check was passed: the tier is lifted, the offence still counts for the next one. */
    public function checkPassed(string $sourceHash, \DateTimeImmutable $now): void
    {
        $this->sources->clearCheck($sourceHash);
        $this->counters->increment(FirewallCounterRepository::CHECKS_PASSED, $now);
    }

    /** The check was failed — a forged, unsolved or reused proof, a filled honeypot: next tier, at once. */
    public function checkFailed(FirewallSource $source, FirewallMode $mode, \DateTimeImmutable $now): ?FirewallSource
    {
        $this->counters->increment(FirewallCounterRepository::CHECKS_FAILED, $now);

        $this->offend($source, FirewallRule::CheckFailed, null, $mode, $now);

        return $this->sources->find($source->sourceHash);
    }

    /** « Lever le blocage »: the tier and the offences are forgotten. */
    public function lift(string $sourceHash, \DateTimeImmutable $now): bool
    {
        if (!$this->sources->lift($sourceHash)) {
            return false;
        }
        $this->counters->increment(FirewallCounterRepository::LIFTED, $now);

        return true;
    }

    private function startsASeries(FirewallSource $source, \DateTimeImmutable $now): bool
    {
        return $source->lastOffenceAt === null
            || $source->lastOffenceAt <= $now->modify('-' . self::SERIES_GAP_MINUTES . ' minutes');
    }

    /** False when another request of the same burst already recorded it. */
    private function offend(
        FirewallSource $source,
        FirewallRule $rule,
        ?string $detail,
        FirewallMode $mode,
        \DateTimeImmutable $now
    ): bool {
        $number = $source->offencesInMemory($now) + 1;
        $tier = FirewallTier::forOffence($number);
        if (!$this->sources->recordOffence($source, $number, $tier, $rule, $detail, $now)) {
            return false;
        }
        $this->journalOffence($source->sourceHash, $rule, $detail, $tier, $mode, $now);

        return true;
    }

    /**
     * Straight to the tier of the opinion, or the next one if it is longer.
     *
     * The source is read again: asking took time, and another request of the
     * same burst may have made the offence without waiting for the answer.
     * Then it is the same offence, and only its tier goes up.
     *
     * @return bool whether it is this request that made the offence
     */
    private function offendConfirmed(
        string $sourceHash,
        FirewallRule $rule,
        ?string $detail,
        Opinion $opinion,
        FirewallMode $mode,
        \DateTimeImmutable $now
    ): bool {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $source = $this->sources->find($sourceHash);
            if ($source === null || $source->activeTier($now)->value >= $opinion->tier->value) {
                return false;
            }
            $isNew = $this->startsASeries($source, $now);
            $number = $source->offencesInMemory($now) + ($isNew ? 1 : 0);
            $tier = FirewallTier::forOffence($number)->atLeast($opinion->tier);
            if ($this->sources->recordOffence($source, $number, $tier, $rule, $detail, $now, $opinion->by)) {
                $this->journalOffence($sourceHash, $rule, $detail, $tier, $mode, $now, $opinion);

                return $isNew;
            }
        }

        return false;
    }

    private function journalOffence(
        string $sourceHash,
        FirewallRule $rule,
        ?string $detail,
        FirewallTier $tier,
        FirewallMode $mode,
        \DateTimeImmutable $now,
        ?Opinion $opinion = null
    ): void {
        $since = $now->modify('-' . self::JOURNAL_INTERVAL_MINUTES . ' minutes');
        if (!$this->sources->claimJournalSlot($sourceHash, $now, $since)) {
            return;
        }
        // $detail is a label of ProbePaths' own list, never the address asked for.
        $this->journal->log(
            'core',
            $rule->eventType(),
            'security',
            'Pare-feu : source ' . ($mode === FirewallMode::Active ? 'freinée' : 'qui aurait été freinée')
                . ' (' . $rule->label() . ')',
            ['rule' => $rule->value, 'probe' => $detail, 'tier' => $tier->value, 'mode' => $mode->value]
                // Who, never the score: a journal line outlives the day a score is kept.
                + ($opinion === null ? [] : ['confirmed_by' => $opinion->by])
        );
    }
}
