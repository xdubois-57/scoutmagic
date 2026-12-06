<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Privacy\ProcessingDeclaration;

/**
 * One processing the site declares, as the register shows it: the
 * declaration as the code states it (read-only), its retention with the
 * duration in force, and what the unit added to it, if anything.
 */
final class RegisterProcessing
{
    public function __construct(
        public readonly string $moduleId,
        public readonly ProcessingDeclaration $declaration,
        /** The retention sentence with the duration the settings hold today. */
        public readonly string $retention,
        public readonly ?RegisterComplement $complement
    ) {
    }

    /** What names this processing in a form: module and key, never a position. */
    public function reference(): string
    {
        return $this->moduleId . '/' . $this->declaration->key;
    }
}
