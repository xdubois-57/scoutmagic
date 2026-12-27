<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Security\Firewall\SecondOpinion\ReputationServices;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\RateLimitAddress;

/** One line of « Sources freinées en ce moment », worded (#2108). */
final class HeldBackSource
{
    /**
     * @param ?string $address as RateLimitAddress::key() writes it, null once
     *   the journal line that held it is gone
     * @param int $series the number of the series of probes, 0 when it says nothing
     * @param bool $isDetailPath whether the detail is an address, shown as code
     * @param bool $hasSignedIn whether somebody signed in from it this week:
     *   a person, most likely
     * @param list<array{label: string, tone: string}> $badges the second opinion, in words;
     *   the tone is `bad` for who confirmed it, `good`, or `neutral`
     */
    private function __construct(
        public readonly string $sourceHash,
        public readonly ?string $address,
        public readonly string $reason,
        public readonly int $series,
        public readonly ?string $detail,
        public readonly bool $isDetailPath,
        public readonly string $tierLabel,
        public readonly \DateTimeImmutable $until,
        public readonly bool $hasSignedIn,
        public readonly array $badges
    ) {
    }

    /** @param ?string $address the address the journal holds for this source */
    public static function from(
        FirewallSource $source,
        \DateTimeImmutable $until,
        ?string $address,
        bool $hasSignedIn
    ): self {
        $rule = $source->reason;
        $isProbe = $rule === FirewallRule::ProbePath;
        [$reason, $detail] = match (true) {
            // A rule an earlier version knew and this one does not.
            $rule === null => ['Raison inconnue', null],
            $isProbe => ['Sondes', $source->reasonDetail],
            $rule->counter() === FirewallCounterRepository::PARAMETERS => ["Paramètre d'attaque", $rule->label()],
            default => [ucfirst($rule->label()), null],
        };

        return new self(
            $source->sourceHash,
            $address === null ? null : RateLimitAddress::key($address),
            $reason,
            $isProbe && $source->offenceCount > 1 ? $source->offenceCount : 0,
            $detail,
            $isProbe,
            $source->tier->label(),
            $until,
            $hasSignedIn,
            self::badges($source)
        );
    }

    /**
     * What was asked, and only that: a source nobody was asked about has none.
     *
     * @return list<array{label: string, tone: string}>
     */
    private static function badges(FirewallSource $source): array
    {
        $badges = [];
        if ($source->confirmedBy === SecondOpinion::CROWDSEC || $source->isListed === true) {
            $badges[] = ['label' => 'Liste CrowdSec', 'tone' => 'bad'];
        } elseif ($source->isListed === false) {
            // No good sign once somebody else confirms the source.
            $badges[] = [
                'label' => 'Absente de la liste CrowdSec',
                'tone' => $source->confirmedBy === null ? 'good' : 'neutral',
            ];
        }
        $reputation = self::reputationBadge($source);

        return $reputation === null ? $badges : [...$badges, $reputation];
    }

    /** @return ?array{label: string, tone: string} */
    private static function reputationBadge(FirewallSource $source): ?array
    {
        $score = $source->reputationScore;
        if ($source->confirmedBy !== null && $source->confirmedBy !== SecondOpinion::CROWDSEC) {
            // The score goes after a day; who confirmed the source stays as long as it is held back.
            $isItsScore = $score !== null && $source->reputationService === $source->confirmedBy;

            return [
                'label' => ReputationServices::labelOf($source->confirmedBy) . ($isItsScore ? ' ' . $score : ''),
                'tone' => 'bad',
            ];
        }

        return $score === null || $source->reputationService === null ? null : [
            'label' => ReputationServices::labelOf($source->reputationService) . ' ' . $score,
            'tone' => $score === 0 ? 'good' : 'neutral',
        ];
    }
}
