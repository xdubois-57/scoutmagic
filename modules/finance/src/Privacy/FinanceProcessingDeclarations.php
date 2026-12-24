<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\Finance\Service\MovementRetention;
use Modules\Finance\Task\PurgeOldMovementsHandler;

/**
 * What the finance module processes (docs/privacy/inventory.md,
 * « finance »). The legal basis of the accounts is left as the inventory's
 * open question: a legal obligation if the unit is bound to keep books,
 * a legitimate interest otherwise — the note says so rather than pick.
 */
final class FinanceProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'finance';
    }

    public function privacyDocument(): string
    {
        return 'modules/finance/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'accounts',
                'Comptes de l\'unité',
                'Tenir les comptes de l\'unité : relevés bancaires, justificatifs, catégories.',
                [DataSubjectCategory::ThirdParty, DataSubjectCategory::Member],
                [
                    'Mouvements bancaires : nom et compte de la contrepartie, communication, montant',
                    'Justificatifs (tickets, factures) et ce qui en est lu',
                ],
                'Les relevés de la banque et les justificatifs envoyés par les animateurs',
                [
                    'Les trésoriers, selon les comptes qui leur sont confiés',
                    'Le fournisseur d\'IA configuré, pour lire un justificatif, le rapprocher d\'un mouvement '
                        . '(dont le libellé bancaire lui est transmis) ou proposer une catégorie',
                ],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    PurgeOldMovementsHandler::SETTING_KEY,
                    PurgeOldMovementsHandler::DEFAULT_RETENTION_YEARS,
                    RetentionUnit::Years,
                    'Conservés {duration} après la fin de l\'exercice (l\'année scoute), puis supprimés avec leurs '
                        . 'justificatifs.',
                    minimumAmount: MovementRetention::MIN_YEARS
                ),
                'Une obligation légale si l\'unité est tenue de garder une comptabilité ; à défaut, son intérêt '
                    . 'légitime à justifier ses comptes. Une demande d\'effacement n\'efface pas une pièce comptable '
                    . 'avant cette échéance.'
            ),
            new ProcessingDeclaration(
                'receivables',
                'Sommes attendues des familles',
                'Demander aux familles ce qu\'elles doivent (cotisation, camp, activité) et suivre les paiements.',
                [DataSubjectCategory::Member],
                [
                    'Membre concerné, montant demandé, communication du virement et paiements reçus',
                    'Colonnes du fichier de campagne (nom, adresse, section…)',
                    'Note du trésorier sur une demande, jamais montrée à la famille',
                ],
                'Le fichier de campagne importé par le trésorier ; les modules qui demandent un paiement',
                ['Les trésoriers'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Le fichier de campagne et ses colonnes sont supprimés après deux années scoutes, comme les '
                        . 'imports Desk. Les sommes attendues restent dans l\'historique ; une personne effacée n\'y '
                        . 'est plus nommée.',
                    false
                )
            ),
        ];
    }
}
