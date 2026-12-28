<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Value;

use Core\Security\Role;

/**
 * The function ONE certificate is about: what the filter groups by, what its
 * row shows and what decides whether it is ticked in advance (issue #2156).
 *
 * Per line, never per member: two certificates of the same person can name
 * two sections, hence two functions.
 */
final class LineFunction
{
    public function __construct(
        public readonly FunctionSource $source,
        public readonly ?HeldFunction $function,
        private readonly ?string $sectionCode = null
    ) {
    }

    /**
     * Whether the certificate is an animé's: the role the site gives the
     * function, never its label. A role nobody confirmed yet does not count.
     */
    public function isAnime(): bool
    {
        return $this->function !== null
            && $this->function->roleConfirmed
            && $this->function->role === Role::IDENTIFIED->value;
    }

    /** Whether the site only guesses this function's role so far. */
    public function awaitsRoleConfirmation(): bool
    {
        return $this->function !== null && !$this->function->roleConfirmed;
    }

    /** The section the function was found through; null when it is the main one. */
    public function sectionLabel(): ?string
    {
        return $this->source === FunctionSource::Section ? $this->function?->sectionLabel : null;
    }

    /** Why there is no function, or null when there is one. */
    public function doubt(string $yearLabel): ?string
    {
        return match ($this->source) {
            FunctionSource::Section, FunctionSource::Main => null,
            FunctionSource::SeveralSections => 'L\'attestation cite plusieurs sections.',
            FunctionSource::UnknownSection => 'L\'attestation cite la section ' . $this->sectionCode
                . ', que le site ne connaît pas.',
            FunctionSource::NoFunction => 'Ce membre n\'a aucune fonction en ' . $yearLabel . '.',
            FunctionSource::NotInSection => 'L\'attestation cite la section ' . $this->sectionCode
                . ', où ce membre n\'a aucune fonction en ' . $yearLabel . '.',
            FunctionSource::SeveralFunctions => 'Ce membre a plusieurs fonctions dans la section '
                . $this->sectionCode . ' en ' . $yearLabel . '.',
        };
    }
}
