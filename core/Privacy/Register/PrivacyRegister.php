<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Module\SubProcessorView;
use Core\Privacy\ProviderFailure;

/**
 * The register of processing activities (GDPR article 30) as the site
 * holds it right now (chantier RGPD, IT-08): the controller, what the core
 * and each enabled module declare, what the unit added to them, the
 * processings the unit declared itself, and the sub-processors the real
 * configuration engages. The page, the Excel file and the PDF snapshot are
 * three readings of this one object, so they cannot say different things.
 *
 * Not public: it carries the unit's own texts, which may name somebody.
 */
final class PrivacyRegister
{
    /**
     * @param list<RegisterModule> $modules the core first, then the enabled modules
     * @param list<UnitProcessing> $unitProcessings
     * @param list<SubProcessorView> $subProcessors
     * @param list<ProviderFailure> $failures modules that could not answer
     */
    public function __construct(
        public readonly string $unitName,
        public readonly string $contactAddress,
        public readonly string $dpoContact,
        public readonly array $modules,
        public readonly array $unitProcessings,
        public readonly array $subProcessors,
        public readonly array $failures
    ) {
    }

    /** The controller, in the words of the notice's first section. */
    public function controller(): string
    {
        return 'L\'unité scoute ' . $this->unitName . ', affiliée à la fédération Les Scouts ASBL et représentée '
            . 'par son Staff d\'unité';
    }

    public function isComplete(): bool
    {
        return $this->failures === [];
    }

    public function declaredCount(): int
    {
        return array_sum(array_map(
            static fn (RegisterModule $module): int => count($module->processings),
            $this->modules
        ));
    }
}
