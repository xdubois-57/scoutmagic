<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Review;

use Core\Config\SettingService;
use Core\Privacy\Register\PrivacyRegister;
use Core\Privacy\Register\RegisterChange;
use Core\Security\UserAccountRepository;
use Core\Service\DateInput;

/**
 * The annual review of the register and of the privacy policy, and the
 * link from the register to the policy (chantier RGPD, IT-09).
 *
 * - **Once a year**, from the month of the setting REVIEW_MONTH_SETTING
 *   (January by default, an ordinary setting of the Paramètres page), the
 *   review is due until a superadmin confirms it for that year. The
 *   confirmation keeps its year, its date and its author (an account id).
 *   A review's year runs from its month to the next year's: with the
 *   default, the calendar year.
 * - **A change of the register the policy may have to follow** — purpose,
 *   data, recipients, transfers, duration, legal basis
 *   (RegisterChange::POLICY_FIELDS), or a processing of the unit's own
 *   deleted — is recorded here by PrivacyRegisterService, in the same
 *   transaction as the register's own write, until the next confirmation.
 *
 * Nothing here ever changes or publishes the policy, and nothing sends an
 * e-mail (« Décidé »): it only tells, through
 * {@see PrivacyReviewAttentionProvider}.
 *
 * All state is in settings (the roadmap's « réglages »), none of it
 * personal but the author's account id, which reads as « un compte
 * supprimé » once that account is gone.
 */
class PrivacyReviewService
{
    /** The month (1 to 12) from which the year's review is due. */
    public const REVIEW_MONTH_SETTING = 'privacy_review_month';

    public const DEFAULT_REVIEW_MONTH = 1;

    /** The calendar year of the last confirmed review, '' for never. */
    public const CONFIRMED_YEAR_SETTING = 'privacy_review_confirmed_year';

    /** When the last review was confirmed, `Y-m-d H:i:s`. */
    public const CONFIRMED_AT_SETTING = 'privacy_review_confirmed_at';

    /** Who confirmed it: an account id. */
    public const CONFIRMED_BY_SETTING = 'privacy_review_confirmed_by';

    /** The register's changes since then ({@see RegisterPolicyChanges}). */
    public const CHANGES_SETTING = 'privacy_register_policy_changes';

    /**
     * The settings that record what happened — the confirmed review and the
     * changes waiting for the next one —, as opposed to the month, which is
     * configuration. A reset of the settings to their defaults leaves them
     * alone (Core\Maintenance\Task\ResetSettingsHandler::KEPT_ON_RESET).
     */
    public const RECORD_SETTINGS = [
        self::CONFIRMED_YEAR_SETTING,
        self::CONFIRMED_AT_SETTING,
        self::CONFIRMED_BY_SETTING,
        self::CHANGES_SETTING,
    ];

    public const MONTHS = [
        1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin',
        7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre',
    ];

    public function __construct(
        private readonly SettingService $settings,
        /** Only to name the author of the last review on the review page. */
        private readonly ?UserAccountRepository $accounts = null
    ) {
    }

    /**
     * Declares the five settings, the way every entry point declares its
     * own (public/index.php), and the tests that build a database.
     */
    public static function registerSettings(SettingService $settings): void
    {
        $settings->register(
            self::REVIEW_MONTH_SETTING,
            (string) self::DEFAULT_REVIEW_MONTH,
            'number',
            'Mois de la revue RGPD annuelle',
            'Mois (1 pour janvier, 12 pour décembre) à partir duquel le point d\'attention « Revoir le registre et '
                . 'la politique RGPD » s\'affiche chaque année, jusqu\'à ce que la revue de l\'année soit confirmée '
                . 'dans Configuration > RGPD > Revue.',
            null,
            '^([1-9]|1[0-2])$',
            null,
            true,
            247
        );
        $settings->register(
            self::CONFIRMED_YEAR_SETTING,
            '',
            'text',
            'Revue RGPD : dernière année confirmée',
            'Géré par le site : l\'année de la dernière revue du registre et de la politique RGPD confirmée.',
            null,
            '^([0-9]{4})?$',
            null,
            false,
            247
        );
        $settings->register(
            self::CONFIRMED_AT_SETTING,
            '',
            'text',
            'Revue RGPD : date de la confirmation',
            'Géré par le site : quand la dernière revue du registre et de la politique RGPD a été confirmée.',
            null,
            '^([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})?$',
            null,
            false,
            247
        );
        $settings->register(
            self::CONFIRMED_BY_SETTING,
            '',
            'text',
            'Revue RGPD : auteur de la confirmation',
            'Géré par le site : le compte qui a confirmé la dernière revue du registre et de la politique RGPD.',
            null,
            '^([1-9][0-9]*)?$',
            null,
            false,
            247
        );
        $settings->register(
            self::CHANGES_SETTING,
            '',
            'textarea',
            'Revue RGPD : changements du registre',
            'Géré par le site : les traitements du registre dont la finalité, les données, les destinataires, les '
                . 'transferts, la durée ou la base légale ont changé depuis la dernière revue — leurs références, '
                . 'jamais leur texte.',
            null,
            null,
            null,
            false,
            247
        );
    }

    /** The month the review is due from; a value that is not 1 to 12 reads as January. */
    public function reviewMonth(): int
    {
        $month = (string) ($this->settings->get(self::REVIEW_MONTH_SETTING) ?? '');

        return preg_match('/^([1-9]|1[0-2])$/', $month) === 1 ? (int) $month : self::DEFAULT_REVIEW_MONTH;
    }

    /** The last confirmed review, or null when none was ever confirmed. */
    public function lastReview(): ?PrivacyReview
    {
        $year = (string) ($this->settings->get(self::CONFIRMED_YEAR_SETTING) ?? '');
        if (preg_match('/^[0-9]{4}$/', $year) !== 1) {
            return null;
        }
        $at = DateInput::parse('Y-m-d H:i:s', (string) ($this->settings->get(self::CONFIRMED_AT_SETTING) ?? ''));
        $by = (string) ($this->settings->get(self::CONFIRMED_BY_SETTING) ?? '');

        return new PrivacyReview(
            (int) $year,
            $at,
            preg_match('/^[1-9][0-9]*$/', $by) === 1 ? (int) $by : null
        );
    }

    /**
     * The year whose review should be confirmed by $now: this year from
     * the review month on, last year before it.
     */
    public function dueYear(\DateTimeImmutable $now): int
    {
        $year = (int) $now->format('Y');

        return (int) $now->format('n') >= $this->reviewMonth() ? $year : $year - 1;
    }

    /**
     * Whether the annual review is due: the year's review month has come
     * and no review was confirmed for it (or for a later year). Stays true
     * until it is confirmed — a review missed last year is still due.
     */
    public function isDue(\DateTimeImmutable $now): bool
    {
        $last = $this->lastReview();

        return $last === null || $last->year < $this->dueYear($now);
    }

    /** The register's changes the policy may have to follow, since the last confirmation. */
    public function pendingChanges(): RegisterPolicyChanges
    {
        return RegisterPolicyChanges::fromStored($this->storedChanges());
    }

    /**
     * The digest of the changes as they stand: the review page posts it
     * back, and the confirmation is refused if they changed meanwhile.
     */
    public function changesToken(): string
    {
        return RegisterPolicyChanges::token($this->storedChanges());
    }

    /**
     * Notes the fields of a save of the register the policy may have to
     * follow. Nothing is written when there is none (a remark, a name, a
     * security measure). Called by PrivacyRegisterService INSIDE the
     * register's own transaction: the change and its record are written
     * together, or neither is.
     */
    public function recordRegisterChange(string $reference, RegisterChange $change): void
    {
        if ($change->policyFields() === []) {
            return;
        }
        $this->update(static fn (RegisterPolicyChanges $changes): RegisterPolicyChanges => $changes->with(
            $reference,
            $change
        ));
    }

    /** Notes the deletion of a processing of the unit's own, inside the deletion's transaction. */
    public function recordRemoved(int $processingId): void
    {
        $this->update(
            static fn (RegisterPolicyChanges $changes): RegisterPolicyChanges => $changes->withRemoved($processingId)
        );
    }

    /**
     * Records the review due at $at ({@see dueYear()}) as confirmed by
     * $accountId, and forgets the register's changes it covered — in one
     * transaction. The year is the review's, not the calendar's: with the
     * review in June, a confirmation in March closes last year's review,
     * and this year's is still due in June. A year already confirmed that
     * is later than that is kept: the date and the author move to this
     * confirmation, the year never goes down.
     *
     * @param string $changesToken the token of the changes the page showed ({@see changesToken()})
     * @return PrivacyReview|null the review recorded, or null when the
     *         register changed since the page was shown: nothing is
     *         recorded, the reviewer is to look again
     */
    public function confirm(int $accountId, \DateTimeImmutable $at, string $changesToken): ?PrivacyReview
    {
        return $this->settings->transactionally(function () use ($accountId, $at, $changesToken): ?PrivacyReview {
            // Locked first: a save of the register waits for this
            // confirmation, then records its change for the next review.
            $stored = $this->settings->lockedValue(self::CHANGES_SETTING);
            if (!hash_equals(RegisterPolicyChanges::token($stored), $changesToken)) {
                return null;
            }
            // Never lowers a later year already confirmed: with the month
            // moved from January to June in February, a confirmation of a
            // register change made then must not turn this year's review
            // back into last year's. Its date and author are still the
            // latest confirmation's — what the page says it is.
            $confirmed = $this->lastReview()?->year;
            $year = max($this->dueYear($at), $confirmed ?? 0);
            $review = new PrivacyReview($year, $at, $accountId);
            $this->settings->setManyInternal([
                self::CONFIRMED_YEAR_SETTING => (string) $review->year,
                self::CONFIRMED_AT_SETTING => $at->format('Y-m-d H:i:s'),
                self::CONFIRMED_BY_SETTING => (string) $accountId,
                // Empty under a fresh mark: a page shown before this
                // confirmation, even one listing no change, is now stale.
                self::CHANGES_SETTING => RegisterPolicyChanges::cleared()->toStored(),
            ]);

            return $review;
        });
    }

    /**
     * Who confirmed $review, as the review page names them: the account's
     * name, « un compte sans nom », or « un compte supprimé » once the
     * account is gone — never its address.
     */
    public function authorName(PrivacyReview $review): string
    {
        if ($review->confirmedBy === null) {
            return 'un compte inconnu';
        }
        $names = $this->accounts?->findNamesByIds([$review->confirmedBy]) ?? [];
        if (!isset($names[$review->confirmedBy])) {
            return $this->accounts === null ? 'un compte inconnu' : 'un compte supprimé';
        }
        $name = trim(($names[$review->confirmedBy]['first_name'] ?? '') . ' '
            . ($names[$review->confirmedBy]['last_name'] ?? ''));

        return $name !== '' ? $name : 'un compte sans nom';
    }

    /**
     * The pending changes as the review page lists them (a superadmin's
     * page, like the register): each processing by its name in $register —
     * the unit's own included —, the anchor of its card there, and what
     * changed.
     *
     * @return list<array{label: string, anchor: ?string, changed: string}>
     */
    public function pendingChangeRows(PrivacyRegister $register): array
    {
        $declared = [];
        foreach ($register->modules as $module) {
            foreach ($module->processings as $processing) {
                $declared[RegisterPolicyChanges::declaredReference($module->moduleId, $processing->declaration->key)] =
                    ['« ' . $processing->declaration->name . ' » (' . $module->moduleName . ')',
                        'registre-' . $module->moduleId . '-' . $processing->declaration->key];
            }
        }
        foreach ($register->unitProcessings as $processing) {
            $declared[RegisterPolicyChanges::unitReference($processing->id)] =
                ['« ' . $processing->name() . ' » (traitement propre à l\'unité)', 'registre-unite-' . $processing->id];
        }

        $rows = [];
        foreach ($this->pendingChanges()->entries() as $reference => $keys) {
            [$label, $anchor] = $declared[$reference] ?? [
                is_int(RegisterPolicyChanges::parse($reference))
                    ? 'Un traitement propre à l\'unité, supprimé depuis'
                    : 'Un traitement que le site ne déclare plus (module désactivé)',
                null,
            ];
            $rows[] = ['label' => $label, 'anchor' => $anchor, 'changed' => RegisterPolicyChanges::cite($keys)];
        }

        return $rows;
    }

    /**
     * @param callable(RegisterPolicyChanges): RegisterPolicyChanges $change
     */
    private function update(callable $change): void
    {
        $this->settings->transactionally(function () use ($change): void {
            $stored = $this->settings->lockedValue(self::CHANGES_SETTING);
            $updated = $change(RegisterPolicyChanges::fromStored($stored))->toStored();
            if ($updated !== $stored) {
                $this->settings->setInternal(self::CHANGES_SETTING, $updated);
            }
        });
    }

    private function storedChanges(): string
    {
        return (string) ($this->settings->get(self::CHANGES_SETTING) ?? '');
    }
}
