<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

use Core\Privacy\LegalBasis;

/**
 * A processing the unit performs outside the site — a shared drive, a
 * paper file, an external service — as it writes it into its register
 * (chantier RGPD, IT-08). The site knows nothing of it but what is typed.
 */
final class UnitProcessing
{
    /**
     * The text fields, in the order the page, the form and the exports
     * show them: key => French label. The legal basis is apart, a closed
     * choice ({@see LegalBasis}). The keys are stable: the journal names
     * them, and IT-09 will read them to know whether a change touches what
     * the policy says.
     */
    public const FIELDS = [
        'name' => 'Nom du traitement',
        'purpose' => 'Finalité',
        'data_subjects' => 'Personnes concernées',
        'data_categories' => 'Données traitées',
        'medium' => 'Support ou outil',
        'recipients' => 'Destinataires',
        'transfers' => 'Transferts hors de l\'Espace économique européen',
        'retention' => 'Durée de conservation',
        'security' => 'Mesures de sécurité',
    ];

    /** The fields a processing cannot be written without. */
    public const REQUIRED = ['name', 'purpose'];

    /** The key the journal and the changed-field list give the legal basis. */
    public const LEGAL_BASIS_FIELD = 'legal_basis';

    /** @var array<string, string> every key of FIELDS, '' when empty */
    public readonly array $values;

    /**
     * @param LegalBasis|null $legalBasis null only for a stored value the
     *        list no longer knows, which the page shows as unknown
     * @param array<string, string> $values by key of FIELDS; a missing key is empty
     */
    public function __construct(
        public readonly int $id,
        public readonly ?LegalBasis $legalBasis,
        array $values,
        public readonly ?\DateTimeImmutable $updatedAt = null
    ) {
        $normalised = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $normalised[$field] = $values[$field] ?? '';
        }
        $this->values = $normalised;
    }

    public function name(): string
    {
        return $this->values['name'];
    }
}
