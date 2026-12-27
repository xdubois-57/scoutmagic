<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;

/**
 * What the certificates module processes (docs/privacy/inventory.md,
 * « attestations »). The documents it publishes become the core's private
 * documents, declared by the core; this is the batch that produced them.
 */
final class AttestationsProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'attestations';
    }

    public function privacyDocument(): string
    {
        return 'modules/attestations/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'certificate_batches',
                'Attestations de la fédération',
                'Découper les attestations que la fédération envoie à l\'unité et remettre à chaque famille la '
                    . 'sienne, sur la page du membre et par e-mail.',
                [DataSubjectCategory::Member],
                [
                    'Nom lu sur l\'attestation et le membre auquel elle est attribuée',
                    'La section citée par l\'attestation',
                    'L\'attestation elle-même',
                    'L\'état de son envoi par e-mail',
                ],
                'Le fichier d\'attestations de la fédération Les Scouts, déposé par le Staff d\'unité',
                ['Le membre et sa famille', 'Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Avec la fiche du membre ; un lot repris depuis le début efface ses lignes.',
                    false
                )
            ),
        ];
    }
}
