<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Health\Security;

use Core\Config\AppClock;
use Core\System\CronExecutionFacts;

/**
 * What the box « Mises à jour et sécurité de l'hébergement » says beside
 * the frozen snapshot — the part that depends on NOW (issue #1632).
 *
 * The snapshot is the result of the last check and never changes between
 * two checks; what does is whether a newer measurement exists and when
 * the next check runs. A text stored with the snapshot cannot know
 * either, and the one it carried — « la prochaine mesure complétera cette
 * ligne » — stayed on screen for days after the measurement existed. So
 * three things are decided here, from the facts as they are when the page
 * renders and from the check's queued row:
 *
 * - the date of the next check, for the header;
 * - for a line whose subject has a newer measurement than the check,
 *   « Mesure disponible depuis le … (PHP 8.5.13) : prise en compte au
 *   prochain contrôle, le … »;
 * - « Rien à demander pour l'instant » only when a check is due within
 *   {@see HostSecuritySnapshot::EARLY_RECHECK_SECONDS} or running now.
 *
 * Pure: it reads no setting and no row itself, so every sentence has a
 * test. Nothing here consults a source or arms a chain.
 */
final class HostSecurityScreen
{
    private const RIEN_A_DEMANDER = 'Rien à demander pour l\'instant';

    /**
     * @param array<string, ObservedComponent> $measured what the facts say now, by subject (present only)
     */
    private function __construct(
        private readonly HostSecuritySnapshot $snapshot,
        /** When the queued check runs, null when none is queued. */
        public readonly ?int $nextCheckAt,
        /** A check is running right now. */
        public readonly bool $checkRunning,
        private readonly array $measured,
        private readonly int $now,
    ) {
    }

    /**
     * @param array<string, mixed>|null $chainRow the check's live scheduler row
     *                                            ({@see \Core\Scheduler\SchedulerService::findLive()})
     */
    public static function build(
        HostSecuritySnapshot $snapshot,
        ?WebRuntimeFacts $web,
        ?CronExecutionFacts $cron,
        ?array $chainRow,
        int $now
    ): self {
        $measured = [];
        foreach (HostInventory::collect($web, $cron, null, null, $now) as $component) {
            if ($component->presence === ObservedComponent::PRESENT && $component->version !== null && $component->measuredAt !== null) {
                $measured[$component->subject] = $component;
            }
        }

        $status = is_array($chainRow) ? ($chainRow['status'] ?? null) : null;
        $runAt = $status === 'pending' && is_string($chainRow['run_at'] ?? null) ? strtotime($chainRow['run_at']) : false;

        return new self(
            $snapshot,
            $runAt !== false ? $runAt : null,
            $status === 'processing',
            $measured,
            $now
        );
    }

    /** « le 04/12/2026 à 03:41 », « en cours », or what happens with nothing queued. */
    public function nextCheckLabel(): string
    {
        return match (true) {
            $this->checkRunning => 'en cours',
            $this->nextCheckAt !== null => 'le ' . self::moment($this->nextCheckAt),
            default => 'au prochain passage de la tâche planifiée',
        };
    }

    /** A check will have run within the hour — the one case « Rien à demander pour l'instant » is true. */
    public function recheckSoon(): bool
    {
        return $this->checkRunning
            || ($this->nextCheckAt !== null && $this->nextCheckAt - $this->now <= HostSecuritySnapshot::EARLY_RECHECK_SECONDS);
    }

    /**
     * « Mesure disponible depuis le … (PHP 8.5.13) : prise en compte au
     * prochain contrôle, le … » when the line's subject was measured after
     * the check with another version than the one it shows — a line the
     * check could not measure included. Null otherwise.
     */
    public function pendingMeasurement(ComponentAssessment $line): ?string
    {
        $component = $this->measured[$line->subject] ?? null;
        if (
            $component === null
            || $component->version === $line->version
            || (int) $component->measuredAt <= $this->snapshot->checkedAt
        ) {
            return null;
        }

        $family = ComponentFamily::get($component->family);

        return 'Mesure disponible depuis le ' . self::moment((int) $component->measuredAt)
            . ' (' . ($family !== null ? $family->label : $line->familyLabel) . ' ' . $component->version . ') : '
            . ($this->checkRunning ? 'prise en compte par le contrôle en cours.' : 'prise en compte au prochain contrôle'
                . ($this->nextCheckAt !== null ? ', le ' . self::moment($this->nextCheckAt) : '') . '.');
    }

    /**
     * The « À faire » of a line: the snapshot's own, except where it
     * depends on when the next check runs.
     */
    public function action(ComponentAssessment $line): string
    {
        $context = HostInventory::contextOf($line->subject);
        $unmeasured = $context !== null
            && $line->state === ComponentAssessment::STATE_UNVERIFIABLE
            && $line->version === null
            && $line->measuredAt === null;

        if ($this->pendingMeasurement($line) !== null) {
            // The line itself says when the measurement is taken into account.
            return $this->recheckSoon() ? self::RIEN_A_DEMANDER . '.' : ($unmeasured ? '' : $line->action);
        }

        if ($unmeasured && !$this->snapshot->measurementOverdue((string) $context)) {
            return $this->recheckSoon()
                ? self::RIEN_A_DEMANDER . ' : ' . ($this->checkRunning
                    ? 'un contrôle est en cours.'
                    : 'un nouveau contrôle est prévu ' . $this->nextCheckLabel() . '.')
                : 'Cette ligne sera reprise au prochain contrôle, ' . $this->nextCheckLabel()
                    . ', si une mesure existe d\'ici là.';
        }

        // A snapshot written before issue #1632 still carries the sentence;
        // it is only shown when it is true.
        if (str_starts_with($line->action, self::RIEN_A_DEMANDER) && !$this->recheckSoon()) {
            return 'Le prochain contrôle, ' . $this->nextCheckLabel() . ', réessaiera.';
        }

        return $line->action;
    }

    private static function moment(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(AppClock::zone())->format('d/m/Y à H:i');
    }
}
