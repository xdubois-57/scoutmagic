<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Availability;

use Core\Service\DateInput;
use Core\View\MonthGrid\DayState;
use Modules\Rental\Pricing\BillingUnit;

/**
 * Who has the asset on which day, and what a visitor may therefore pick.
 *
 * ## The half-open interval (module spec §6.8)
 *
 * In a **nights** model a stay from the 17th to the 20th occupies the nights
 * of the 17th, 18th and 19th — the 20th is free again from the morning, and
 * another rental may *start* on it. In a **full-days** model the same dates
 * occupy the 20th too, because the asset only comes back at the end of that
 * day. Which model applies is read off the billing unit and never configured
 * separately (`BillingUnit::isNightBased()`).
 *
 * The spec singles out the case that breaks implementations: **two stays
 * that touch**. One ending on the 20th and one starting on the 20th are not
 * in conflict in a nights model, and are in a days model. Both directions
 * are pinned by tests.
 *
 * ## Occupied never says why
 *
 * A booking, a temporary hold and a manual block are one `Occupancy` here,
 * with no discriminator. A public visitor cannot tell them apart because
 * there is nothing to tell apart — see `Occupancy`.
 *
 * ## Unavailable is not the same as unselectable
 *
 * A day inside the minimum-notice window is **free** and merely too late to
 * ask for. It gets the past's greyed-out treatment, never "occupé". A
 * visitor shown "taken" for a free day gives up on it, which is the failure
 * this separation exists to prevent. Occupancy and constraints are computed
 * from different inputs, so a constraint can never produce an occupied cell.
 *
 * Pure: no database, no session, and `$today` is always injected.
 */
class AvailabilityCalculator
{
    /**
     * How many units of the asset are still free on $date.
     *
     * @param Occupancy[] $occupancies
     */
    public function remainingUnitsOn(
        \DateTimeImmutable $date,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        int $bufferNights = 0
    ): int {
        $taken = 0;

        foreach ($occupancies as $occupancy) {
            if ($this->occupancyCoversDay($occupancy, $date, $billingUnit, $bufferNights)) {
                if ($occupancy->wholeAsset) {
                    return 0;
                }
                $taken += max(1, $occupancy->units);
            }
        }

        return max(0, $totalUnits - $taken);
    }

    /**
     * Whether an occupancy holds the asset on $date.
     *
     * The buffer extends an occupancy **after** its departure, never before
     * its arrival: it models the cleaning or the caretaker's round that
     * follows a stay. Extending both ends would leave twice the configured
     * gap between two rentals, which is not what "un battement entre deux
     * locations" means.
     */
    private function occupancyCoversDay(
        Occupancy $occupancy,
        \DateTimeImmutable $date,
        BillingUnit $billingUnit,
        int $bufferNights
    ): bool {
        $day = $date->format('Y-m-d');
        $arrival = $occupancy->arrivalDate;

        if ($day < $arrival) {
            return false;
        }

        $lastOccupiedDay = $this->lastOccupiedDay($occupancy, $billingUnit, $bufferNights);

        return $day <= $lastOccupiedDay;
    }

    /**
     * The last day an occupancy actually holds, buffer included.
     *
     * Nights model: the day before departure (the departure day frees up).
     * Days model: the departure day itself.
     *
     * An occupancy whose end date is held outright — a manual block, which
     * is a closed interval of days and not a stay — skips that rule
     * entirely (Availability\Occupancy::$endDateIsHeld).
     */
    private function lastOccupiedDay(Occupancy $occupancy, BillingUnit $billingUnit, int $bufferNights): string
    {
        $departure = DateInput::requireFromStorage($occupancy->departureDate, 'an occupancy departure date');

        $last = ($billingUnit->isNightBased() && !$occupancy->endDateIsHeld)
            ? $departure->modify('-1 day')
            : $departure;

        if ($bufferNights > 0) {
            $last = $last->modify('+' . $bufferNights . ' days');
        }

        // A same-day occupancy in a nights model would otherwise end before
        // it starts. It still holds its arrival day: somebody has the thing.
        $arrival = DateInput::requireFromStorage($occupancy->arrivalDate, 'an occupancy arrival date');

        return max($last->format('Y-m-d'), $arrival->format('Y-m-d'));
    }

    /**
     * Whether a stay of $units from $arrival to $departure fits.
     *
     * Availability only — the constraints are `validateRange()`'s job, and
     * keeping them apart is what stops a notice-period rejection from ever
     * being reported as "occupied".
     *
     * @param Occupancy[] $occupancies
     */
    public function isRangeAvailable(
        \DateTimeImmutable $arrival,
        \DateTimeImmutable $departure,
        int $units,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        int $bufferNights = 0
    ): bool {
        $days = $this->daysCoveredByStay($arrival, $departure, $billingUnit);

        if ($days === []) {
            // A range holding no day at all — a departure before the
            // arrival, or a same-day range on a night-based asset. The loop
            // below would report "available" by never running, which is how
            // a zero-night stay used to be written onto a fully booked
            // asset. Nothing is available for a stay that is not one.
            return false;
        }

        // The buffer has to bite in BOTH directions, or the answer for an
        // identical pair of stays would depend on which was created first:
        // lastOccupiedDay() pushes a stored occupancy forward, so a
        // candidate arriving after one is held off — but a candidate
        // *ending* where a stored one begins met no buffer at all. Testing
        // the candidate's own trailing buffer nights closes that half.
        if ($bufferNights > 0) {
            $lastDay = $days[count($days) - 1];
            for ($i = 1; $i <= $bufferNights; $i++) {
                $days[] = $lastDay->modify('+' . $i . ' days');
            }
        }

        foreach ($days as $day) {
            if ($this->remainingUnitsOn($day, $totalUnits, $occupancies, $billingUnit, $bufferNights) < $units) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every day a stay from $arrival to $departure actually holds.
     *
     * This is the one place the half-open rule is expressed for a *candidate*
     * stay, mirroring lastOccupiedDay() for an existing one — a divergence
     * between the two is exactly the off-by-one that lets a departure day be
     * double-booked.
     *
     * @return \DateTimeImmutable[]
     */
    public function daysCoveredByStay(
        \DateTimeImmutable $arrival,
        \DateTimeImmutable $departure,
        BillingUnit $billingUnit
    ): array {
        $bounds = $this->stayBounds($arrival, $departure, $billingUnit);
        if ($bounds === null) {
            return [];
        }

        $days = [];
        for ($day = $bounds[0]; $day <= $bounds[1]; $day = $day->modify('+1 day')) {
            $days[] = $day;
        }

        return $days;
    }

    /**
     * The first and last day a stay holds, or null when it holds none —
     * {@see daysCoveredByStay()} without walking the days in between, so a
     * caller can clip a stay of any length to the window it shows (#1538).
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    private function stayBounds(
        \DateTimeImmutable $arrival,
        \DateTimeImmutable $departure,
        BillingUnit $billingUnit
    ): ?array {
        $start = $arrival->setTime(0, 0);
        $end = $departure->setTime(0, 0);

        if ($end < $start) {
            return null;
        }

        $last = $billingUnit->isNightBased() ? $end->modify('-1 day') : $end;
        if ($last < $start) {
            // Same-day, nights model: no night is taken, so nothing is held.
            return $billingUnit->isNightBased() ? null : [$start, $start];
        }

        return [$start, $last];
    }

    /**
     * Whether this many people fit — the one rule of `validateRange()` that
     * is about the group rather than about the dates.
     *
     * Its own method so it can be asked **alone**. A change request that
     * touches only the head count has to be held to the asset's capacity,
     * but re-running the whole range validation on dates nobody touched
     * refuses a stay already under way with « Cette date est déjà passée »
     * — an answer to a question that was never asked.
     *
     * @return string[] User-facing French reasons; empty means it fits.
     */
    public function validatePersons(?int $persons, BookingConstraints $constraints): array
    {
        if ($persons !== null && $constraints->maxPersons !== null && $persons > $constraints->maxPersons) {
            return [sprintf('La capacité maximum est de %d personnes.', $constraints->maxPersons)];
        }

        return [];
    }

    /**
     * Full validation of a requested range: constraints first, then
     * availability.
     *
     * Returns every reason it failed rather than the first, so a visitor is
     * told everything they need to change in one go instead of discovering
     * the rules one refusal at a time.
     *
     * @param Occupancy[] $occupancies
     * @return string[] User-facing French reasons; empty means the range is valid.
     */
    public function validateRange(
        \DateTimeImmutable $arrival,
        \DateTimeImmutable $departure,
        int $units,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        BookingConstraints $constraints,
        \DateTimeImmutable $today,
        ?int $persons = null,
        bool $arrivalIsNew = true
    ): array {
        $errors = [];
        $start = $arrival->setTime(0, 0);
        $end = $departure->setTime(0, 0);

        if ($end < $start) {
            return ['La date de départ doit suivre la date d\'arrivée.'];
        }

        $nights = (int) $start->diff($end)->format('%a');

        if ($billingUnit->isNightBased() && $nights < 1) {
            $errors[] = 'Le séjour doit couvrir au moins une nuit.';
        }

        if ($constraints->minNights > 0 && $nights < $constraints->minNights) {
            $errors[] = sprintf(
                'La durée minimum est de %d nuit%s.',
                $constraints->minNights,
                $constraints->minNights > 1 ? 's' : ''
            );
        }

        // Never above BookingConstraints::MAX_STAY_NIGHTS, even for an asset
        // with no maximum of its own (#1538), and a stay too long is not
        // then walked day by day to say whether it is free as well.
        $longest = $constraints->longestStay();
        $tooLong = $nights > $longest;
        if ($tooLong) {
            $errors[] = sprintf(
                'La durée maximum est de %d nuit%s.',
                $longest,
                $longest > 1 ? 's' : ''
            );
        }

        // **The three rules about WHEN the stay starts**, skipped when the
        // arrival is one the asker already holds. Extending a departure
        // does not re-ask "may this stay begin then" — it began, possibly
        // yesterday — and asking it anyway answers « Cette date est déjà
        // passée » to somebody who only wanted two more nights. The other
        // rules above and below still apply: the new period's length, the
        // group, the quantity and the availability are all genuinely being
        // changed.
        if ($arrivalIsNew) {
            if ($start < $constraints->earliestArrival($today)) {
                // Deliberately phrased as "too early to ask", never as
                // "unavailable": the asset may well be free.
                $errors[] = $constraints->minNoticeDays > 0
                    ? sprintf(
                        'Une demande doit être introduite au moins %d jour%s à l\'avance.',
                        $constraints->minNoticeDays,
                        $constraints->minNoticeDays > 1 ? 's' : ''
                    )
                    : 'Cette date est déjà passée.';
            }

            $latest = $constraints->latestArrival($today);
            if ($latest !== null && $start > $latest) {
                $errors[] = 'Cette date est trop lointaine pour être réservée dès maintenant.';
            }

            if (!$constraints->allowsArrivalOn($start)) {
                $errors[] = 'Une location ne peut pas commencer ce jour de la semaine.';
            }
        }

        $errors = array_merge($errors, $this->validatePersons($persons, $constraints));

        if ($units < 1) {
            $errors[] = 'La quantité demandée doit valoir au moins 1.';
        } elseif ($units > $totalUnits) {
            $errors[] = sprintf(
                'Seul%s %d exemplaire%s existe%s.',
                $totalUnits > 1 ? 's' : '',
                $totalUnits,
                $totalUnits > 1 ? 's' : '',
                $totalUnits > 1 ? 'nt' : ''
            );
        } elseif (
            !$tooLong
            && $this->stayBounds($start, $end, $billingUnit) !== null
            && !$this->isRangeAvailable(
                $start,
                $end,
                $units,
                $totalUnits,
                $occupancies,
                $billingUnit,
                $constraints->bufferNights
            )
        ) {
            // Says nothing about WHY the period is taken. Skipped outright
            // for a range covering no day: the duration rules above have
            // already said what is wrong with it, and adding "cette période
            // n'est pas disponible" on top would blame the asset for what
            // is really a zero-night request.
            $errors[] = 'Cette période n\'est pas disponible.';
        }

        return $errors;
    }

    /**
     * One `DayState` per day of a month, ready for
     * `Core\View\MonthGrid\DayStateGridBuilder`.
     *
     * The precedence between states is the whole confidentiality contract:
     *
     * 1. **Selected** — what the visitor is currently choosing, always shown.
     * 2. **Outside the bookable window** (past, notice period, horizon) —
     *    greyed out, and deliberately ranked ABOVE occupancy so a free day the
     *    visitor simply cannot ask for is never mislabelled as taken. It also
     *    means occupancy is not disclosed for days nobody can book anyway.
     * 3. **Occupancy** — occupied, partially available, or a half-day (the
     *    morning of a departure, the afternoon of an arrival), with no reason.
     * 4. **Free**.
     *
     * `$discloseOccupancy` swaps 2 and 3 — and only for the managed space.
     * The bookable window is a rule about what a *visitor may ask for*, not
     * about what is happening in the hall: applied to a manager's calendar it
     * greyed out every past month and every day inside the notice period,
     * hiding the very bookings that calendar exists to show. **Every**
     * occupancy state is swapped, not only a fully occupied day: a half-day
     * or a partly let asset in the past is still something the manager has
     * to see (#708, IT-08). A manager has already passed the per-asset
     * authority check, so there is nothing left to withhold from them;
     * nothing else about the occupancy is disclosed either way.
     *
     * @param Occupancy[] $occupancies
     * @param array{0: string, 1: string|null}|null $selection [arrival, departure|null] as `Y-m-d`.
     * @return array<string, DayState> Keyed by `Y-m-d`.
     */
    public function monthDayStates(
        int $year,
        int $month,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        BookingConstraints $constraints,
        \DateTimeImmutable $today,
        ?array $selection = null,
        bool $discloseOccupancy = false
    ): array {
        // The grid the caller will render spans whole weeks, so states are
        // produced for the padding days of the adjacent months too —
        // otherwise a booking running across the month boundary would appear
        // to stop at the first of the month.
        $first = DateInput::firstOfMonth($year, $month);
        $from = $first->modify('-7 days');
        $to = $first->modify('last day of this month')->modify('+7 days');

        $selectedDays = $this->selectedDays($selection, $billingUnit, $from, $to);
        $states = [];

        for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
            $states[$day->format('Y-m-d')] = $this->stateFor(
                $day,
                $totalUnits,
                $occupancies,
                $billingUnit,
                $constraints,
                $today,
                $selectedDays,
                $discloseOccupancy
            );
        }

        return $states;
    }

    /**
     * @param Occupancy[] $occupancies
     * @param array<string, true> $selectedDays
     */
    private function stateFor(
        \DateTimeImmutable $day,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        BookingConstraints $constraints,
        \DateTimeImmutable $today,
        array $selectedDays,
        bool $discloseOccupancy = false
    ): DayState {
        $key = $day->format('Y-m-d');

        if (isset($selectedDays[$key])) {
            return new DayState(DayState::STATE_SELECTED, 'Sélectionné', null, true);
        }

        $occupancy = $this->occupancyState($day, $totalUnits, $occupancies, $billingUnit, $constraints->bufferNights);

        if ($discloseOccupancy && $occupancy !== null) {
            // A manager's grid: what is happening in the hall reads as it is
            // even in a past month or inside the notice period, where the
            // public rule below would have greyed it out and shown nothing.
            // Never selectable here — the managed calendar picks no range.
            return new DayState($occupancy->state, $occupancy->accessibleLabel, null, false, $occupancy->data);
        }

        if ($constraints->isOutsideBookableWindow($day, $today)) {
            // NOT "occupé" — the asset may be perfectly free, this day is
            // just not one a visitor can ask for.
            $label = $day < $today->setTime(0, 0)
                ? 'Date passée'
                : ($constraints->latestArrival($today) !== null && $day > $constraints->latestArrival($today)
                    ? 'Trop lointain pour réserver'
                    : 'Trop tôt pour réserver');

            return new DayState(DayState::STATE_UNSELECTABLE, $label, null, false);
        }

        return $occupancy ?? new DayState(DayState::STATE_FREE, 'Libre', null, true);
    }

    /**
     * What occupancy alone says about a day, or null when it is plainly free.
     *
     * **Half-days are read in nights**, the same rule both ways round (#708,
     * IT-08): a day whose previous night is taken and whose own night is
     * free is a *departure* — taken in the morning, free from midday; a day
     * whose previous night is free and whose own night is taken is an
     * *arrival* — free in the morning, taken from the afternoon. Both nights
     * taken — one stay leaves in the morning, another arrives in the
     * afternoon — is simply occupied. Partial occupancy of a multi-unit
     * asset keeps its priority over both, as before.
     *
     * Half-days exist only for a night-billed asset, and not at all when a
     * buffer night is configured: the buffer already holds the day, so a
     * half-free cell would be a lie.
     *
     * @param Occupancy[] $occupancies
     */
    private function occupancyState(
        \DateTimeImmutable $day,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        int $bufferNights
    ): ?DayState {
        $remaining = $this->remainingUnitsOn($day, $totalUnits, $occupancies, $billingUnit, $bufferNights);

        if ($remaining <= 0) {
            if (
                $billingUnit->isNightBased()
                && $this->isArrivalDay($day, $totalUnits, $occupancies, $billingUnit, $bufferNights)
            ) {
                // Selectable, but only to END a stay on it — leaving the
                // morning others arrive. The server re-validates the range in
                // nights either way; this is a hint for the picker, never a
                // rule (`data-departure-only`, public/assets/js/rental-calendar.js).
                return new DayState(
                    DayState::STATE_ARRIVING,
                    'Libre le matin, arrivée ensuite',
                    null,
                    true,
                    ['departure-only' => '1']
                );
            }

            return new DayState(DayState::STATE_OCCUPIED, 'Occupé', null, false);
        }

        if ($remaining < $totalUnits) {
            return new DayState(
                DayState::STATE_PARTIAL,
                sprintf('%d disponible%s sur %d', $remaining, $remaining > 1 ? 's' : '', $totalUnits),
                null,
                true,
                ['remaining' => (string) $remaining]
            );
        }

        // Free, but somebody leaves this morning: worth showing distinctly,
        // because it is pickable as an arrival while still being the tail of
        // another stay.
        if ($billingUnit->isNightBased() && $this->isDepartureDay($day, $occupancies, $bufferNights)) {
            return new DayState(
                DayState::STATE_DEPARTING,
                'Départ le matin, libre ensuite',
                null,
                true
            );
        }

        return null;
    }

    /**
     * Whether $day is taken tonight only because something ARRIVES on it:
     * the previous night is entirely free, and nothing holding the day is a
     * manual block. A block is a closed interval of whole days, not a stay —
     * its first day is closed from the morning, so it must never read as
     * half free (Occupancy::$endDateIsHeld).
     *
     * @param Occupancy[] $occupancies
     */
    private function isArrivalDay(
        \DateTimeImmutable $day,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        int $bufferNights
    ): bool {
        if ($bufferNights > 0) {
            return false;
        }

        $previous = $day->modify('-1 day');
        if ($this->remainingUnitsOn($previous, $totalUnits, $occupancies, $billingUnit, $bufferNights) < $totalUnits) {
            return false;
        }

        foreach ($occupancies as $occupancy) {
            if ($occupancy->endDateIsHeld && $this->occupancyCoversDay($occupancy, $day, $billingUnit, $bufferNights)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param Occupancy[] $occupancies
     */
    private function isDepartureDay(\DateTimeImmutable $day, array $occupancies, int $bufferNights): bool
    {
        // With a buffer configured there is no "free from midday" day at all
        // — the buffer already holds it — so the state would be a lie.
        if ($bufferNights > 0) {
            return false;
        }

        $key = $day->format('Y-m-d');
        foreach ($occupancies as $occupancy) {
            if ($occupancy->departureDate === $key && $occupancy->arrivalDate < $key && !$occupancy->endDateIsHeld) {
                return true;
            }
        }

        return false;
    }

    /**
     * The selected days inside [$from, $to] — the window the grid shows,
     * and only that: a selection of any length costs the days on screen,
     * never the whole stay (#1538).
     *
     * @param array{0: string, 1: string|null}|null $selection
     * @return array<string, true>
     */
    private function selectedDays(
        ?array $selection,
        BillingUnit $billingUnit,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to
    ): array {
        if ($selection === null || $selection[0] === '') {
            return [];
        }

        // The selection reaches this class already read through DateInput
        // (the controller's resolveSelection()), so a value that is not a
        // date here is a bug in the caller, not a visitor's doing.
        $arrival = DateInput::fromStorage($selection[0]);
        if ($arrival === null) {
            return [];
        }

        $departureRaw = $selection[1] ?? null;
        $departure = DateInput::fromStorage($departureRaw);

        if ($departure === null) {
            // First tap: only the arrival is chosen yet.
            return [$arrival->format('Y-m-d') => true];
        }

        $days = [];
        $bounds = $this->stayBounds($arrival, $departure, $billingUnit);
        if ($bounds !== null) {
            $last = min($bounds[1], $to);
            for ($day = max($bounds[0], $from); $day <= $last; $day = $day->modify('+1 day')) {
                $days[$day->format('Y-m-d')] = true;
            }
        }

        // The departure day is shown as part of the selection even in a
        // nights model, where it is not billed: a visitor who picked "17 to
        // 20" expects to see the 20th highlighted, and a gap there reads as
        // a bug rather than as a subtlety of night counting.
        $days[$departure->format('Y-m-d')] = true;

        return $days;
    }

    /**
     * Whether a candidate range crosses anything unavailable — the check
     * behind "impossible de traverser une indisponibilité" (specifications.md §22.2).
     *
     * @param Occupancy[] $occupancies
     */
    public function rangeCrossesUnavailability(
        \DateTimeImmutable $arrival,
        \DateTimeImmutable $departure,
        int $units,
        int $totalUnits,
        array $occupancies,
        BillingUnit $billingUnit,
        int $bufferNights = 0
    ): bool {
        return !$this->isRangeAvailable(
            $arrival,
            $departure,
            $units,
            $totalUnits,
            $occupancies,
            $billingUnit,
            $bufferNights
        );
    }
}
