<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * How long a processing keeps its data, as a module declares it.
 *
 * The roadmap's rule is « chaque durée affichée vient d'une déclaration, et
 * de son réglage, jamais recopiée » (IT-05): so a duration that a setting
 * carries is declared as that setting's KEY with its default, never as a
 * number written into a sentence. The sentence holds `{duration}` where the
 * duration goes, and {@see describe()} puts it there.
 *
 * Three shapes, one named constructor each:
 *
 * - {@see fromSetting()} — a task applies a duration a setting holds;
 * - {@see fixed()} — a task applies a duration the code holds;
 * - {@see described()} — no duration: « tant que le compte existe »,
 *   « avec la réservation », or a rule nothing applies yet (`enforced`
 *   false, the inventory's « non appliquée ») — said as it is rather than
 *   promised.
 */
final class RetentionRule
{
    public const DURATION_PLACEHOLDER = '{duration}';

    private function __construct(
        public readonly string $description,
        public readonly bool $enforced,
        public readonly ?int $defaultAmount,
        public readonly ?RetentionUnit $unit,
        public readonly ?string $settingKey,
        public readonly int $minimumAmount = 1
    ) {
    }

    /**
     * A duration a setting carries, applied by a task. A value that is
     * empty, zero or not a positive integer falls back on $defaultAmount
     * — never on zero, which would place the limit at today and erase
     * everything on the next pass (the defect #1442 fixed in Finances).
     *
     * @param string $description French, containing {@see DURATION_PLACEHOLDER}
     * @param int $minimumAmount the lowest duration the task applies: a
     *        smaller setting reads as this one, so what is announced is what
     *        is done
     * @param bool $enforced false while the task that applies the duration
     *        does not exist yet — the former members' duration until IT-04
     *        ships its purge — so the setting is declared once, where it
     *        will live, and nobody reads it as a promise kept
     */
    public static function fromSetting(
        string $settingKey,
        int $defaultAmount,
        RetentionUnit $unit,
        string $description,
        bool $enforced = true,
        int $minimumAmount = 1
    ): self {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $settingKey) !== 1) {
            throw new \InvalidArgumentException('A retention setting key is a setting key: ' . $settingKey);
        }
        self::assertDuration($defaultAmount, $description);

        return new self(trim($description), $enforced, $defaultAmount, $unit, $settingKey, $minimumAmount);
    }

    /**
     * A duration the code holds, applied by a task.
     *
     * @param string $description French, containing {@see DURATION_PLACEHOLDER}
     */
    public static function fixed(int $amount, RetentionUnit $unit, string $description): self
    {
        self::assertDuration($amount, $description);

        return new self(trim($description), true, $amount, $unit, null);
    }

    /**
     * No duration of its own. $enforced says whether something actually
     * removes the data at the moment the sentence names; false is the
     * honest answer for what nothing purges yet.
     */
    public static function described(string $description, bool $enforced): self
    {
        if (trim($description) === '') {
            throw new \InvalidArgumentException('A retention rule needs a French description.');
        }
        if (str_contains($description, self::DURATION_PLACEHOLDER)) {
            throw new \InvalidArgumentException('A rule without a duration cannot place one in its description.');
        }

        return new self(trim($description), $enforced, null, null, null);
    }

    /**
     * The French sentence, with the duration in place.
     *
     * @param string|null $settingValue the setting's raw value, for a rule
     *        {@see fromSetting()} built — anything but a positive integer
     *        reads as the default
     */
    public function describe(?string $settingValue = null): string
    {
        if ($this->unit === null || $this->defaultAmount === null) {
            return $this->description;
        }

        return str_replace(
            self::DURATION_PLACEHOLDER,
            $this->unit->format($this->amount($settingValue)),
            $this->description
        );
    }

    /**
     * The duration in force: the setting's value when it is a positive
     * integer, the default otherwise. Null for a rule without a duration.
     *
     * A positive integer is read the way the purges read it, by an integer
     * cast: leading zeros are dropped (`'030'` is 30, which a `number`
     * setting accepts and `(int)` turns into 30 days), and there is no
     * ceiling below `PHP_INT_MAX`. A value beyond it reads as the default
     * rather than as a wrong number.
     */
    public function amount(?string $settingValue = null): ?int
    {
        if ($this->defaultAmount === null) {
            return null;
        }
        if ($this->settingKey !== null && $settingValue !== null
            && preg_match('/^0*([1-9][0-9]*)$/', trim($settingValue), $digits) === 1
        ) {
            $amount = filter_var($digits[1], FILTER_VALIDATE_INT);
            if (is_int($amount)) {
                return max($this->minimumAmount, $amount);
            }
        }

        return $this->defaultAmount;
    }

    private static function assertDuration(int $amount, string $description): void
    {
        if ($amount < 1) {
            throw new \InvalidArgumentException('A retention duration is at least 1, never 0.');
        }
        if (!str_contains($description, self::DURATION_PLACEHOLDER)) {
            throw new \InvalidArgumentException(
                'A retention description must say where the duration goes: ' . self::DURATION_PLACEHOLDER
            );
        }
    }
}
