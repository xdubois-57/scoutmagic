<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

/**
 * What one save of the register changed: the KEYS of the fields whose text
 * differs from what was stored (RegisterComplement::FIELDS,
 * UnitProcessing::FIELDS, `legal_basis`), never their text.
 *
 * The journal records it as it is; the annual review of IT-09 is meant to
 * read the same list to tell a change of purpose, data, recipient,
 * transfer or duration — which the policy may have to follow — from a
 * remark.
 */
final class RegisterChange
{
    /**
     * @param list<string> $fields
     * @param int|null $processingId the unit's processing written, or null for a complement
     * @param bool $removed a complement emptied of every field, hence deleted
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?int $processingId = null,
        public readonly bool $created = false,
        public readonly bool $removed = false
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }
}
