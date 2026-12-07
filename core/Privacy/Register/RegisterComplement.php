<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Register;

/**
 * What the unit adds to ONE processing the site declares (chantier RGPD,
 * IT-08): the data it keeps beside the site, the people it shares it with,
 * a transfer, a precision on how long, a remark. Never a correction — the
 * declaration itself is read from the code and is not editable.
 *
 * The processing is named by its module and its declaration's stable key
 * (Core\Privacy\ProcessingDeclaration::$key), which is what that key was
 * made stable for.
 */
final class RegisterComplement
{
    /**
     * The fields, in the order the page, the form and the exports show
     * them: key => French label. The keys are stable — the journal names
     * them, and the annual review of IT-09 will tell a change of
     * recipients from a change of remark by them.
     */
    public const FIELDS = [
        'data_categories' => 'Données ajoutées par l\'unité',
        'recipients' => 'Destinataires ajoutés par l\'unité',
        'transfers' => 'Transferts hors de l\'Espace économique européen',
        'retention' => 'Précisions sur la conservation',
        'notes' => 'Remarques et mesures de sécurité',
    ];

    /** @var array<string, string> every key of FIELDS, '' when empty */
    public readonly array $values;

    /**
     * @param array<string, string> $values by key of FIELDS; a missing key is empty
     */
    public function __construct(
        public readonly string $moduleId,
        public readonly string $processingKey,
        array $values,
        public readonly ?\DateTimeImmutable $updatedAt = null
    ) {
        $normalised = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $normalised[$field] = $values[$field] ?? '';
        }
        $this->values = $normalised;
    }

    public function isEmpty(): bool
    {
        return implode('', $this->values) === '';
    }
}
