<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location\Protection;

/**
 * What a whole pass did, summed over the slices it took (issue #1457).
 *
 * A pass over a large source ends in many runs of twenty seconds, each of
 * which starts its own counters at zero. The line the journal writes at
 * the end is read as « what this copy did », so it has to carry the sum:
 * written from the last slice alone it said « 3 fichier(s) copié(s) » about
 * a pass that had copied twelve thousand. The sum lives in the protection's
 * working state (`pass_totals`, disposable like the rest of it — D12), and
 * is cleared with it.
 *
 * **Counts only, by construction.** No key and no file name is ever stored
 * here: a failure is counted under the CODE of its reason
 * ({@see CopyOutcome::$code}), a closed vocabulary, because a journal line
 * leaves the installation in a support package and a key is a path that may
 * carry a person's name.
 */
final class ProtectionPassTotals
{
    /**
     * @param array<string, int> $failureReasons reason code => number of files
     */
    public function __construct(
        public readonly int $copied = 0,
        public readonly int $failed = 0,
        public readonly int $markedAbsent = 0,
        public readonly int $deleted = 0,
        public readonly int $slices = 0,
        public readonly bool $refusedMassDisappearance = false,
        public readonly array $failureReasons = []
    ) {
    }

    /** This run's result added to what the previous runs of the same pass did. */
    public function plus(ProtectionPassResult $slice): self
    {
        $reasons = $this->failureReasons;
        foreach ($slice->failureCodes as $code => $count) {
            $reasons[$code] = ($reasons[$code] ?? 0) + $count;
        }
        ksort($reasons);

        return new self(
            $this->copied + $slice->copiedCount,
            $this->failed + count($slice->failures),
            $this->markedAbsent + $slice->markedAbsentCount,
            $this->deleted + $slice->deletedCount,
            $this->slices + 1,
            // A refusal in any slice stays a refusal of the pass: the slice
            // that resumes the sweep has nothing left to mark, and would
            // otherwise erase what the first one concluded.
            $this->refusedMassDisappearance || $slice->refusedMassDisappearance,
            $reasons
        );
    }

    /** From the column; anything unreadable is a pass that starts again from zero. */
    public static function fromJson(?string $json): self
    {
        if ($json === null || $json === '') {
            return new self();
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return new self();
        }

        $reasons = [];
        $stored = $data['failure_reasons'] ?? null;
        if (is_array($stored)) {
            foreach ($stored as $code => $count) {
                if (is_string($code) && is_int($count) && $count > 0) {
                    $reasons[$code] = $count;
                }
            }
        }

        return new self(
            self::count($data, 'copied'),
            self::count($data, 'failed'),
            self::count($data, 'marked_absent'),
            self::count($data, 'deleted'),
            self::count($data, 'slices'),
            ($data['refused_mass_disappearance'] ?? false) === true,
            $reasons
        );
    }

    public function toJson(): string
    {
        return json_encode($this->toArray() + ['refused_mass_disappearance' => $this->refusedMassDisappearance])
            ?: '{}';
    }

    /**
     * The journal context of the line that closes the pass.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'copied' => $this->copied,
            'failed' => $this->failed,
            'marked_absent' => $this->markedAbsent,
            'deleted' => $this->deleted,
            'slices' => $this->slices,
            'failure_reasons' => $this->failureReasons,
        ];
    }

    /** @param array<mixed> $data */
    private static function count(array $data, string $key): int
    {
        $value = $data[$key] ?? 0;

        return is_int($value) && $value > 0 ? $value : 0;
    }
}
