<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Privacy;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Modules\InboundMail\Task\PurgeUnlinkedMessagesHandler;

/**
 * What the stored mail processes (docs/privacy/inventory.md,
 * « inbound_mail »). The unsorted-mail retention is the module's own
 * setting, applied every night by Task\PurgeUnlinkedMessagesHandler; a
 * message filed under a record follows that record.
 */
final class InboundMailProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return 'inbound_mail';
    }

    public function privacyDocument(): string
    {
        return 'modules/inbound_mail/PRIVACY.md';
    }

    public function processingDeclarations(): array
    {
        return [
            new ProcessingDeclaration(
                'inbound_mail',
                'Courrier reçu par l\'unité',
                'Relever les boîtes mail de l\'unité et rattacher chaque message au dossier qu\'il concerne '
                    . '(location, reçu, camp, support).',
                [DataSubjectCategory::ThirdParty, DataSubjectCategory::Member, DataSubjectCategory::Staff],
                [
                    'Expéditeur, destinataires, objet, texte et pièces jointes des courriels, chiffrés',
                    'Qui a classé ou écarté un message',
                ],
                'Les expéditeurs des courriels ; le staff qui les classe',
                [
                    'Le chef d\'unité et les gestionnaires du dossier rattaché',
                    'Le fournisseur d\'intelligence artificielle configuré, pour l\'analyse des messages',
                ],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    PurgeUnlinkedMessagesHandler::SETTING_RETENTION_DAYS,
                    PurgeUnlinkedMessagesHandler::DEFAULT_RETENTION_DAYS,
                    RetentionUnit::Days,
                    'Un message rattaché à aucun dossier est supprimé {duration} après sa réception ; un message '
                        . 'rattaché suit le dossier et disparaît avec lui.'
                )
            ),
        ];
    }
}
