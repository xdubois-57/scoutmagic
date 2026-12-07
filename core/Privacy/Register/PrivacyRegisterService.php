<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Privacy\LegalBasis;
use Core\Privacy\PrivacyOrchestrator;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Privacy\Review\RegisterPolicyChanges;
use Core\View\RgpdContentService;

/**
 * Configuration › RGPD › Registre (chantier RGPD, IT-08): the register of
 * processing activities, assembled from what the site declares and what
 * the unit adds, and the only writer of the unit's part.
 *
 * - **What the site knows is read, never stored nor edited.** The
 *   processings are the declarations of the core and of the ENABLED
 *   modules ({@see PrivacyOrchestrator::processings()}, the notice's own
 *   selection), their durations the ones in force, the sub-processors and
 *   the controller those of the notice ({@see RgpdContentService}). The
 *   unit adds to a declaration; it never corrects one (« Décidé »).
 * - **What the unit adds** is two things: a complement to one declared
 *   processing, and a processing of its own outside the site. Each text is
 *   encrypted by its repository, and none reaches the journal or an error
 *   message: a save answers with the KEYS of the fields that changed
 *   ({@see RegisterChange}), which is what the controller journals.
 * - **The register living in the site is the source of truth.** The Excel
 *   file and the PDF are readings of {@see register()} at a moment, and
 *   say so.
 * - **A change the policy may have to follow** (IT-09) — purpose, data,
 *   recipients, transfers, duration, legal basis, a processing of the
 *   unit's deleted — is noted by {@see PrivacyReviewService} in the same
 *   transaction as the write, so the review is asked for exactly when the
 *   register changed.
 */
class PrivacyRegisterService
{
    /** A processing's name: a title, not a paragraph. */
    public const NAME_MAX_LENGTH = 200;

    /** Any other field: a few paragraphs at most. */
    public const TEXT_MAX_LENGTH = 2000;

    public function __construct(
        private readonly PrivacyOrchestrator $privacy,
        private readonly RgpdContentService $notice,
        private readonly RegisterComplementRepository $complements,
        private readonly UnitProcessingRepository $unitProcessings,
        private readonly PrivacyReviewService $review
    ) {
    }

    /**
     * The register as it stands. A module whose declarations cannot be
     * read is listed among the failures, and the register says it is
     * incomplete rather than leaving the module out in silence.
     */
    public function register(): PrivacyRegister
    {
        $overview = $this->privacy->processings();
        $declared = [];
        foreach ($overview->modules as $module) {
            foreach ($module->declarations as $declaration) {
                $declared[] = [$module->moduleId, $declaration->key];
            }
        }
        $complements = [];
        foreach ($this->complements->findFor($declared) as $complement) {
            $complements[$complement->moduleId . '/' . $complement->processingKey] = $complement;
        }

        $modules = [];
        foreach ($overview->modules as $module) {
            $processings = [];
            foreach ($module->declarations as $declaration) {
                $processings[] = new RegisterProcessing(
                    $module->moduleId,
                    $declaration,
                    $this->privacy->retentionText($module->moduleId, $declaration),
                    $complements[$module->moduleId . '/' . $declaration->key] ?? null
                );
            }
            $modules[] = new RegisterModule(
                $module->moduleId,
                $module->moduleName,
                $module->privacyDocument !== null ? $this->notice->documentUrl($module->privacyDocument) : null,
                $processings
            );
        }

        return new PrivacyRegister(
            $this->notice->unitName(),
            $this->notice->contactAddress(),
            $this->notice->dpoContact(),
            $modules,
            $this->unitProcessings->findAll(),
            $this->notice->subProcessors(),
            $overview->failures
        );
    }

    /**
     * Writes the unit's complement to one declared processing, named
     * `<module>/<key>`; a complement emptied of every field is deleted.
     *
     * @param array<string, mixed> $input the form, by key of RegisterComplement::FIELDS
     * @throws RegisterInputException when the processing is not one the
     *         site declares today, or a field is too long
     */
    public function saveComplement(string $reference, array $input, \DateTimeImmutable $at): RegisterChange
    {
        [$moduleId, $processingKey] = $this->declaredProcessing($reference);
        $values = [];
        foreach (RegisterComplement::FIELDS as $field => $label) {
            $values[$field] = self::text($input[$field] ?? '', self::TEXT_MAX_LENGTH, $label);
        }
        $complement = new RegisterComplement($moduleId, $processingKey, $values);

        // One save of a complement at a time, a complement not yet written
        // included (it has no row to lock): the other one is told to try
        // again, and the page hands its text back.
        if (!$this->complements->claimSave($moduleId, $processingKey)) {
            throw new RegisterInputException(
                'Ce complément est en cours d\'enregistrement par quelqu\'un d\'autre : réessayez dans un instant.'
            );
        }
        try {
            return $this->writeComplement($complement, $at);
        } finally {
            $this->complements->releaseSave($moduleId, $processingKey);
        }
    }

    private function writeComplement(RegisterComplement $complement, \DateTimeImmutable $at): RegisterChange
    {
        // Read, compared and written under one lock: a second superadmin's
        // save waits, then compares against this one's, so the fields the
        // journal names are the ones each save really changed.
        return $this->complements->atomically(function () use ($complement, $at): RegisterChange {
            $previous = $this->complements->findForUpdate($complement->moduleId, $complement->processingKey)
                ?? new RegisterComplement($complement->moduleId, $complement->processingKey, []);
            $changed = self::changedFields($previous->values, $complement->values);
            if ($changed === []) {
                return new RegisterChange([]);
            }

            if ($complement->isEmpty()) {
                $this->complements->delete($complement->moduleId, $complement->processingKey);
                $change = new RegisterChange($changed, null, false, true);
            } else {
                $this->complements->save($complement, $at);
                $change = new RegisterChange($changed);
            }
            $this->review->recordRegisterChange(
                RegisterPolicyChanges::declaredReference($complement->moduleId, $complement->processingKey),
                $change
            );

            return $change;
        });
    }

    /**
     * Creates the unit's own processing ($id null) or rewrites it.
     *
     * @param array<string, mixed> $input the form, by key of UnitProcessing::FIELDS and `legal_basis`
     * @throws RegisterInputException when a required field is empty, a
     *         field too long, the legal basis not one of the list, or the
     *         processing to rewrite gone
     */
    public function saveUnitProcessing(?int $id, array $input, \DateTimeImmutable $at): RegisterChange
    {
        $values = [];
        foreach (UnitProcessing::FIELDS as $field => $label) {
            $max = $field === 'name' ? self::NAME_MAX_LENGTH : self::TEXT_MAX_LENGTH;
            $values[$field] = self::text($input[$field] ?? '', $max, $label);
            if ($values[$field] === '' && in_array($field, UnitProcessing::REQUIRED, true)) {
                throw new RegisterInputException(sprintf('Le champ « %s » est obligatoire.', $label));
            }
        }
        $basis = LegalBasis::tryFrom(is_string($input[UnitProcessing::LEGAL_BASIS_FIELD] ?? null)
            ? $input[UnitProcessing::LEGAL_BASIS_FIELD]
            : '');
        if ($basis === null) {
            throw new RegisterInputException('Choisissez la base légale du traitement dans la liste.');
        }

        if ($id === null) {
            return $this->unitProcessings->atomically(function () use ($values, $basis, $at): RegisterChange {
                $newId = $this->unitProcessings->create($values, $basis, $at);
                $change = new RegisterChange(
                    [...array_keys(array_filter($values, static fn (string $value): bool => $value !== '')),
                        UnitProcessing::LEGAL_BASIS_FIELD],
                    $newId,
                    true
                );
                $this->review->recordRegisterChange(RegisterPolicyChanges::unitReference($newId), $change);

                return $change;
            });
        }

        // Read, compared and written under one lock, as a complement is.
        return $this->unitProcessings->atomically(function () use ($id, $values, $basis, $at): RegisterChange {
            $previous = $this->unitProcessings->findForUpdate($id);
            if ($previous === null) {
                throw new RegisterInputException(
                    'Ce traitement n\'existe plus : il a peut-être été supprimé entre-temps.'
                );
            }
            $changed = self::changedFields($previous->values, $values);
            if ($previous->legalBasis !== $basis) {
                $changed[] = UnitProcessing::LEGAL_BASIS_FIELD;
            }
            if ($changed === []) {
                return new RegisterChange([], $id);
            }
            if (!$this->unitProcessings->update($id, $values, $basis, $at)) {
                throw new RegisterInputException(
                    'Ce traitement n\'existe plus : il a peut-être été supprimé entre-temps.'
                );
            }
            $change = new RegisterChange($changed, $id);
            $this->review->recordRegisterChange(RegisterPolicyChanges::unitReference($id), $change);

            return $change;
        });
    }

    /**
     * Whether there was such a processing to delete. A processing gone is
     * a purpose the policy may still describe: noted for the review in
     * the deletion's transaction.
     */
    public function deleteUnitProcessing(int $id): bool
    {
        return $this->unitProcessings->atomically(function () use ($id): bool {
            if (!$this->unitProcessings->delete($id)) {
                return false;
            }
            $this->review->recordRemoved($id);

            return true;
        });
    }

    /**
     * `<module>/<key>` of a processing the site declares today — of the
     * core or of an enabled module —, as a pair. A complement is never
     * written for a processing nobody can see on the page.
     *
     * @return array{string, string}
     */
    private function declaredProcessing(string $reference): array
    {
        foreach ($this->privacy->processings()->modules as $module) {
            foreach ($module->declarations as $declaration) {
                if ($module->moduleId . '/' . $declaration->key === $reference) {
                    return [$module->moduleId, $declaration->key];
                }
            }
        }

        throw new RegisterInputException(
            'Ce traitement n\'est plus déclaré par le site (un module a peut-être été désactivé) : '
                . 'rien n\'a été enregistré.'
        );
    }

    /**
     * A field as it is stored: trimmed, lines ending in `\n`, no control
     * character but the line break and the tab.
     */
    private static function text(mixed $value, int $max, string $label): string
    {
        $text = is_string($value) ? $value : '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        if ($cleaned === null) {
            // Not UTF-8: refused, never stored as an empty field in silence.
            throw new RegisterInputException(sprintf('Le champ « %s » contient des caractères illisibles.', $label));
        }
        $text = trim($cleaned);
        if (mb_strlen($text) > $max) {
            throw new RegisterInputException(sprintf(
                'Le champ « %s » ne peut dépasser %d caractères.',
                $label,
                $max
            ));
        }

        return $text;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return list<string>
     */
    private static function changedFields(array $before, array $after): array
    {
        $changed = [];
        foreach ($after as $field => $value) {
            if (($before[$field] ?? '') !== $value) {
                $changed[] = $field;
            }
        }

        return $changed;
    }
}
