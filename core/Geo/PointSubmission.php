<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Geo;

use Core\Service\TextNormalizerService;

/**
 * What a form carrying the core's point picker
 * (`partials/point_picker.html.twig`, `public/assets/js/point-picker.js`)
 * says about its point — and whether that point is a human's (#1353).
 *
 * The picker posts six fields: `latitude` and `longitude`, `point_automatic`
 * (« the pin sits where the address lookup put it, nobody touched it »),
 * `point_address` (the address that automatic pin was found for),
 * `point_manual` (« a human placed or moved the pin ») and `point_reset`
 * (« a human pressed Réinitialiser: the point is the address's again »,
 * #1678). Without JavaScript only the two coordinates are posted, and a
 * point typed there is a human's.
 *
 * The rules were the carpool's (#642, #692) and every module that shows a
 * point picker needs the same ones, so they live here rather than in each
 * module's service:
 *
 * - an automatic pin found for ANOTHER address than the one posted — the
 *   form was sent before the lookup of the new address answered — is not
 *   this address's point: the form is taken as not carrying one, and the
 *   module's geocoding task finds it;
 * - « Réinitialiser », and the two coordinates emptied by hand — with or
 *   without the script, the same request — RESET the point: a human's
 *   placement is abandoned, the module lifts the manual lock
 *   (`GeoPointStore::release()`) and keeps only what the address gives.
 *   An empty point is never a human's « no point » locked for ever: the
 *   « Retirer » that wrote one is gone (#1678);
 * - an untouched point posted back as it was changes nothing.
 *
 * What each module does with the answer — `GeoPointStore::setManual()` for
 * a human's point, `recordGeocoding()` for an automatic one, `release()`
 * for a reset — stays the module's: the core decides what the form meant, never who may save it.
 */
final class PointSubmission
{
    private function __construct(
        /** The posted point, or null — none, reset to none, or dropped as stale. */
        public readonly ?GeoPoint $point,
        /** The form carried the coordinates, and they are this address's. */
        public readonly bool $given,
        /** The pin came from the address lookup and nobody touched it. */
        public readonly bool $automatic,
        /**
         * A human gave the point back to the address: « Réinitialiser »,
         * or both coordinates emptied. `point` is then the address's
         * automatic point, or null.
         */
        public readonly bool $reset,
        /** The script says a human placed or moved the pin. */
        public readonly bool $manual = false,
        /** The reset was « Réinitialiser » itself, not two emptied fields. */
        private readonly bool $asked = false
    ) {
    }

    /**
     * @param array<string, mixed> $input the posted form
     * @param string $address the address the module will save with it
     * @throws GeoPointException when the coordinates themselves are refused
     */
    public static function fromInput(array $input, string $address): self
    {
        $given = array_key_exists('latitude', $input) || array_key_exists('longitude', $input);
        $point = GeoPoint::fromInput(
            isset($input['latitude']) ? (string) $input['latitude'] : null,
            isset($input['longitude']) ? (string) $input['longitude'] : null
        );
        $automatic = (string) ($input['point_automatic'] ?? '') === '1';
        $manual = $given && !$automatic && $point !== null && (string) ($input['point_manual'] ?? '') === '1';
        // Asked explicitly — kept even when the pin it found turns out to
        // be stale below: the person still gave the point back — or said
        // by two emptied fields, which posts no automatic pin. A pin placed
        // AFTER « Réinitialiser » is a human's again, and wins: with the
        // script `point_manual` says so; without it, a point typed into
        // the fields of a form shown again with `point_reset` still set
        // (showsReset()) is one too — the reset only ever carries the
        // address's pin, or none.
        $asked = !$manual && $given && (string) ($input['point_reset'] ?? '') === '1'
            && ($point === null || $automatic);
        $reset = $asked || (!$manual && $given && $point === null && !$automatic);
        if ($point !== null && $automatic && (
            TextNormalizerService::placeKey((string) ($input['point_address'] ?? ''))
                !== TextNormalizerService::placeKey($address)
        )) {
            $given = $reset;
            $point = null;
        }

        return new self($point, $given, $automatic, $reset, $manual, $asked);
    }

    /**
     * Whether this submission is worth writing over what is saved.
     *
     * Moved or typed by hand, or found for a NEW address — written back even
     * when it lands on the same coordinates, because the module forgot the
     * old address's geocoding when the address changed. A reset is written
     * when it changes the point, or when « Réinitialiser » finds a human's
     * lock to lift. A form that did not carry the point, or posts the saved
     * one back untouched, changes nothing.
     *
     * @param bool $addressChanged whether the saved address is a different one
     */
    public function changes(?GeoPoint $saved, bool $savedIsManual, bool $addressChanged): bool
    {
        if (!$this->given) {
            return false;
        }
        if ($this->reset) {
            // Two empty fields over an empty row — the form of a place
            // that never had a point, sent as it opened — lift nothing:
            // only « Réinitialiser » itself, or a point emptied, asks it.
            return $this->point?->line() !== $saved?->line()
                || ($savedIsManual && $this->asked)
                || ($addressChanged && $this->point !== null);
        }

        return $this->point?->line() !== $saved?->line()
            || ($addressChanged && $this->automatic && $this->point !== null)
            // A pin the script says a human placed — dragged away and back,
            // or dropped exactly where the task had put it — locks the row
            // even on the same coordinates. Without the script nothing says
            // so, and a point posted back untouched stays as it was.
            || ($this->manual && !$savedIsManual);
    }

    /**
     * Writes this submission into a row the module has just saved, once
     * changes() said it is worth it — the store call each case means:
     * « Réinitialiser » lifts the lock (`release()`, the address's point
     * or none, and the geocoding task looks again); an automatic pin is
     * recorded as the task would (`recordGeocoding()`, which a human's lock
     * refuses), and no point at all is left for the task to find — never a
     * human's « no point » locked for ever; anything else is a human's
     * point (`setManual()`).
     *
     * `point_automatic` is the form's own word, and trusting it costs
     * nothing: at worst a human's point is stored as automatic, which the
     * next change of address may replace — and the store never lets it
     * overwrite a row a human already locked. The carpool's rules first
     * (#642, #1678), shared with the calendar's events since #1894.
     */
    public function writeTo(GeoPointStore $points, int $id, \DateTimeImmutable $at): void
    {
        if ($this->reset) {
            $points->release($id, $this->point, $at);

            return;
        }
        if ($this->automatic) {
            if ($this->point !== null) {
                $points->recordGeocoding($id, $this->point, $at);
            }

            return;
        }
        if ($this->point !== null) {
            $points->setManual($id, $this->point, $at);
        }
    }

    /**
     * Whether a form shown again shows a human's pin — the picker's
     * `data-manual`. A form shown after a refusal carries the answer
     * itself: the script posts `point_manual`, a reset says the point is
     * no longer a human's; without the script, a point posted without
     * `point_automatic` was typed — unless it is the saved automatic point,
     * which the edit form posts back untouched.
     *
     * @param array<string, mixed> $submitted the refused form, or [] on a first display
     */
    public static function showsManual(array $submitted, ?GeoPoint $saved, bool $savedIsManual): bool
    {
        if ($submitted === []) {
            return $savedIsManual;
        }
        // Both fields posted and emptied: a reset, whatever `point_manual`
        // says — the order fromInput() reads them in, so that the form
        // shown again agrees with what saving it would do. Except a row
        // already empty and locked (the old « Retirer »): only « Réinitialiser »
        // itself lifts that lock, so the pin stays a human's « no point ».
        if (self::emptied($submitted)) {
            return $saved === null && $savedIsManual && (string) ($submitted['point_reset'] ?? '') !== '1';
        }
        if ((string) ($submitted['point_manual'] ?? '') === '1') {
            return true;
        }
        // « Réinitialiser » on the refused form: the point is the
        // address's again, saved lock or not.
        if ((string) ($submitted['point_reset'] ?? '') === '1') {
            return false;
        }
        if ($savedIsManual) {
            return true;
        }
        if (
            trim((string) ($submitted['latitude'] ?? '')) === ''
            || (string) ($submitted['point_automatic'] ?? '') === '1'
        ) {
            return false;
        }

        return $saved === null || $saved->line() !== self::postedLine($submitted);
    }

    /**
     * The picker's `point_reset` on a form shown again: what was posted,
     * or — both fields emptied over a human's point, without the script —
     * the reset that emptying meant. Without it the opening lookup would
     * put the address's pin back as a plain automatic one, which the
     * store's lock then refuses to save.
     *
     * @param array<string, mixed> $submitted the refused form, or [] on a first display
     */
    public static function showsReset(array $submitted, ?GeoPoint $saved, bool $savedIsManual): bool
    {
        if ($submitted === []) {
            return false;
        }
        if ((string) ($submitted['point_reset'] ?? '') === '1') {
            return true;
        }

        return $savedIsManual && $saved !== null && self::emptied($submitted);
    }

    /**
     * @param array<string, mixed> $submitted
     */
    private static function emptied(array $submitted): bool
    {
        return (array_key_exists('latitude', $submitted) || array_key_exists('longitude', $submitted))
            && trim((string) ($submitted['latitude'] ?? '')) === ''
            && trim((string) ($submitted['longitude'] ?? '')) === '';
    }

    /**
     * @param array<string, mixed> $submitted
     */
    private static function postedLine(array $submitted): ?string
    {
        try {
            return GeoPoint::fromInput(
                (string) ($submitted['latitude'] ?? ''),
                (string) ($submitted['longitude'] ?? '')
            )?->line();
        } catch (GeoPointException) {
            return null;
        }
    }
}
