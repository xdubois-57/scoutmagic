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
 * The journal records it as it is; the review of IT-09 reads the same list
 * ({@see policyFields()}) to tell a change of purpose, data, recipient,
 * transfer, duration or legal basis — which the policy may have to follow
 * — from a remark, a name or a security measure.
 */
final class RegisterChange
{
    /**
     * The fields whose change the privacy policy may have to follow
     * (chantier RGPD, IT-09): what articles 13 and 14 make the notice
     * state. The same key names a field of a complement and of a unit's
     * processing (RegisterComplement::FIELDS, UnitProcessing::FIELDS).
     * The legal basis is not in the roadmap's list, and is here all the
     * same: the notice states the basis of every purpose.
     */
    public const POLICY_FIELDS = ['purpose', 'data_categories', 'recipients', 'transfers', 'retention', 'legal_basis'];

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

    /**
     * The changed fields the policy may have to follow, in the order of
     * POLICY_FIELDS; empty for a change of remarks, name, medium or
     * security measures only.
     *
     * @return list<string>
     */
    public function policyFields(): array
    {
        return array_values(array_filter(
            self::POLICY_FIELDS,
            fn (string $field): bool => in_array($field, $this->fields, true)
        ));
    }
}
