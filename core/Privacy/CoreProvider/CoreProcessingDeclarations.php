<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\CoreProvider;

use Core\Privacy\DataSubjectCategory;
use Core\Privacy\LegalBasis;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingDeclarationProvider;
use Core\Privacy\PrivacyPolicyService;
use Core\Privacy\PrivacyProviderRegistry;
use Core\Privacy\Request\Copy\PrivacyExport;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\RetentionRule;
use Core\Privacy\RetentionUnit;
use Core\Security\DetachedCredentialsService;

/**
 * What the core itself processes (docs/privacy/inventory.md, section 2),
 * in the words of the notice. Always part of the notice: the core is never
 * disabled.
 *
 * The durations are those the code applies today, each under the setting
 * that carries it. A former member and an unused account are erased by the
 * retention purge of IT-04 (Core\Privacy\Task\PurgeFormerMembersHandler,
 * decisions D1, D2) under `privacy_former_member_retention_years`.
 */
final class CoreProcessingDeclarations implements ProcessingDeclarationProvider
{
    public function moduleId(): string
    {
        return PrivacyProviderRegistry::CORE_MODULE_ID;
    }

    public function privacyDocument(): string
    {
        return 'docs/privacy/core.md';
    }

    public function processingDeclarations(): array
    {
        $staff = 'Les animateurs et le Staff d\'unité, selon leur rôle';

        return [
            new ProcessingDeclaration(
                'member_records',
                'Gestion des membres',
                'Organiser l\'unité : ses membres, leurs sections et leurs fonctions, année scoute par année scoute.',
                [DataSubjectCategory::Member],
                [
                    'Identité : nom, prénom, totem, genre, date de naissance',
                    'Coordonnées : adresse, téléphones, adresse e-mail',
                    'Section, fonction, badges et qualifications',
                    'Informations reçues de la fédération : assurance complémentaire, handicap',
                    'Départ annoncé et son commentaire',
                ],
                'Desk, la plateforme de la fédération Les Scouts, lors de l\'import fait par l\'unité ; '
                    . 'le staff pour les compléments',
                [$staff],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    'privacy_former_member_retention_years',
                    5,
                    RetentionUnit::Years,
                    'Tant que la personne est membre, puis {duration} après la fin de sa dernière année scoute ; '
                        . 'la fiche est alors effacée, et seules des statistiques anonymes sont gardées, hors les '
                        . 'pièces comptables.'
                )
            ),
            new ProcessingDeclaration(
                'member_notes',
                'Notes internes sur un membre',
                'Garder le suivi d\'un membre au sein du Staff d\'unité.',
                [DataSubjectCategory::Member],
                ['Notes rédigées par le staff'],
                'Le Staff d\'unité',
                ['Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described('Avec la fiche du membre.', true)
            ),
            new ProcessingDeclaration(
                'member_photos_documents',
                'Photos et documents des membres',
                'Reconnaître les membres d\'une année et remettre à chaque famille les documents qui la concernent.',
                [DataSubjectCategory::Member],
                ['Photo de l\'année', 'Documents privés, comme les attestations'],
                'Le staff ; la fédération pour les attestations',
                ['Le membre et sa famille', $staff],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described('Avec la fiche du membre.', true)
            ),
            new ProcessingDeclaration(
                'user_accounts',
                'Comptes d\'accès au site',
                'Vous donner accès au site et à ce qui vous concerne.',
                [DataSubjectCategory::AccountHolder],
                [
                    'Adresse e-mail, nom et prénom',
                    'Photo et signature, si vous en enregistrez',
                    'Préférences de notification',
                    'Choix d\'affichage : propositions de clé et de notifications refusées, carte « Bien démarrer » '
                        . 'masquée et ses étapes marquées',
                ],
                'Desk pour l\'adresse ; vous-même pour le reste',
                ['Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    'privacy_former_member_retention_years',
                    5,
                    RetentionUnit::Years,
                    'Tant qu\'une fiche de membre conservée porte son adresse ; sinon {duration} après la dernière '
                        . 'connexion ; supprimé sur demande. Le compte d\'un administrateur du site est gardé tant '
                        . 'qu\'il a ce rôle.'
                )
            ),
            new ProcessingDeclaration(
                'account_credentials',
                'Moyens de connexion d\'un compte',
                'Vous permettre de vous connecter sans attendre un e-mail, et retirer ces accès quand votre adresse '
                    . 'n\'est plus celle d\'un membre.',
                [DataSubjectCategory::AccountHolder],
                [
                    'Mot de passe (sous forme protégée), clés d\'accès et mots de passe d\'appareil',
                    'Application d\'authentification : sa clé secrète (chiffrée), ses dates d\'ajout et de '
                        . 'dernière utilisation',
                    'Date à laquelle vous avez choisi la connexion renforcée, effacée si vous la désactivez ; '
                        . 'quand l\'unité l\'exige pour votre rôle, rien n\'est retenu',
                    'Date depuis laquelle l\'adresse n\'est plus celle d\'un membre',
                ],
                'Vous-même ; le site pour la date',
                ['Personne d\'autre'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(
                    DetachedCredentialsService::GRACE_DAYS,
                    RetentionUnit::Days,
                    'Tant que le compte existe et que son adresse est celle d\'un membre. {duration} au plus tôt '
                        . 'après que le site a constaté qu\'elle ne l\'est plus, le mot de passe, les clés, '
                        . 'l\'application d\'authentification et le choix de connexion renforcée sont supprimés et '
                        . 'les mots de passe d\'appareil révoqués : ils n\'ouvrent plus rien, mais leur '
                        . 'empreinte et le nom de l\'appareil restent avec le compte. Sauf pour un administrateur '
                        . 'du site.'
                )
            ),
            new ProcessingDeclaration(
                'notifications',
                'Notifications',
                'Vous informer de ce qui vous concerne sur le site.',
                [DataSubjectCategory::AccountHolder, DataSubjectCategory::Member],
                ['Titre et texte des notifications'],
                'Le site',
                ['Vous-même'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    'notifications_retention_days',
                    90,
                    RetentionUnit::Days,
                    'Notifications lues : {duration} ; non lues : avec le compte.'
                ),
                'Vous choisissez les notifications que vous recevez.'
            ),
            new ProcessingDeclaration(
                'desk_imports',
                'Fichiers d\'import Desk',
                'Garder la trace des imports pour pouvoir les vérifier ou les rejouer.',
                [DataSubjectCategory::Member],
                ['Le fichier exporté de Desk, complet'],
                'Desk, la plateforme de la fédération Les Scouts',
                ['Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    'import_retention_scout_years',
                    2,
                    RetentionUnit::ScoutYears,
                    'Les {duration} les plus récentes.'
                )
            ),
            new ProcessingDeclaration(
                'sign_in',
                'Connexion au site',
                'Vous permettre de vous connecter par un lien envoyé par e-mail.',
                [DataSubjectCategory::AccountHolder],
                ['Adresse e-mail, sous forme d\'empreinte'],
                'Vous-même',
                ['Personne d\'autre'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(
                    15,
                    RetentionUnit::Minutes,
                    'Valables {duration} ; leur trace est supprimée par la purge quotidienne, au plus tard le '
                        . 'surlendemain.'
                )
            ),
            new ProcessingDeclaration(
                'privacy_policy',
                'Prise de connaissance de la politique de protection des données',
                'Savoir quelle version de cette politique vous aviez sous les yeux en vous connectant, et '
                    . 'garder chaque version publiée consultable.',
                [DataSubjectCategory::AccountHolder],
                ['Adresse e-mail', 'Version de la politique et date de la connexion'],
                'Vous-même, en cochant la case de la page de connexion',
                ['Le Staff d\'unité'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fixed(
                    PrivacyPolicyService::RETENTION_YEARS,
                    RetentionUnit::Years,
                    '{duration} ; la dernière de chaque adresse est gardée tant qu\'un membre de l\'année en '
                        . 'cours y est rattaché.'
                )
            ),
            new ProcessingDeclaration(
                'security',
                'Sécurité du site',
                'Protéger le site et les comptes : garder la trace des actions sensibles et freiner les robots.',
                [DataSubjectCategory::AccountHolder, DataSubjectCategory::Staff, DataSubjectCategory::ThirdParty],
                ['Adresse IP', 'Journal des actions sensibles, sans nom ni adresse'],
                'L\'usage du site',
                [
                    'L\'administrateur du site',
                    'Un service de réputation d\'adresses IP, si l\'administrateur en a choisi un : l\'adresse '
                        . 'd\'une connexion qui s\'est déjà comportée comme un robot, et rien d\'autre',
                ],
                [LegalBasis::LegitimateInterest],
                RetentionRule::fromSetting(
                    'journal_retention_days',
                    730,
                    RetentionUnit::Days,
                    '{duration} ; il contient l\'adresse IP.'
                )
            ),
            new ProcessingDeclaration(
                'backups',
                'Sauvegardes',
                'Pouvoir restaurer le site après une panne ou une erreur.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder],
                ['Une copie de la base de données et des fichiers du site'],
                'Le site',
                ['L\'administrateur du site'],
                [LegalBasis::LegitimateInterest],
                RetentionRule::described(
                    'Quelques exemplaires, remplacés au fil des nouvelles sauvegardes ; une donnée effacée peut y '
                        . 'subsister jusqu\'au remplacement de la dernière qui la contient.',
                    true
                )
            ),
            // docs/privacy/core.md section 2.16: the register itself, whose
            // texts describe processings but may name somebody, and its
            // annual review (IT-09), kept with its date and its author.
            new ProcessingDeclaration(
                'processing_register',
                'Registre des activités de traitement',
                'Tenir le registre que l\'article 30 du RGPD demande à l\'unité : ce que le site traite, complété '
                    . 'par l\'unité, et ce qu\'elle traite en dehors du site.',
                [DataSubjectCategory::Staff],
                ['Textes rédigés par l\'unité pour décrire ses traitements, qui peuvent nommer quelqu\'un',
                    'Date de la dernière revue annuelle et compte qui l\'a confirmée'],
                'Les superadministrateurs du site',
                ['Les superadministrateurs du site'],
                [LegalBasis::LegalObligation],
                RetentionRule::described(
                    'Tant que l\'unité garde l\'entrée : elle la supprime ou la vide elle-même ; rien ne l\'efface '
                        . 'automatiquement. La date de la revue annuelle et le compte qui l\'a confirmée sont '
                        . 'remplacés par ceux de la revue suivante.',
                    false
                )
            ),
            // docs/privacy/core.md section 2.17: the requests a person made
            // to exercise a right (IT-10), kept as the proof the unit
            // answered, then erased by the retention purge. IT-11 answers
            // them: the copy of the data (privacy_exports, an encrypted ZIP
            // in storage/temp/privacy-exports/ until it is downloaded, the
            // request is closed, or Copy\PrivacyExport::LIFETIME_HOURS)
            // and the erasure, by the engine of IT-04.
            new ProcessingDeclaration(
                'privacy_requests',
                'Demandes d\'exercice des droits',
                'Suivre les demandes d\'accès, de rectification, d\'effacement, d\'opposition, de limitation ou '
                    . 'de portabilité reçues par l\'unité, respecter leur délai de réponse, y répondre — préparer '
                    . 'la copie des données demandée, exécuter l\'effacement demandé — et pouvoir prouver '
                    . 'qu\'elles ont été traitées.',
                [DataSubjectCategory::Member, DataSubjectCategory::AccountHolder, DataSubjectCategory::ThirdParty],
                ['Personne concernée et demandeur, s\'il est une autre personne',
                    'Type, contenu, dates et statut de la demande, notes de suivi',
                    'Copie des données préparée pour la personne, chiffrée, le temps de son téléchargement'],
                'La personne qui fait la demande, par e-mail, courrier ou de vive voix',
                ['Les superadministrateurs du site'],
                [LegalBasis::LegalObligation],
                RetentionRule::fixed(
                    PrivacyRequest::RETENTION_YEARS,
                    RetentionUnit::Years,
                    '{duration} après la clôture de la demande ; une demande en cours est gardée jusqu\'à sa '
                        . 'clôture. La copie des données préparée pour une demande ne se télécharge que pendant '
                        . PrivacyExport::LIFETIME_HOURS . ' heures ; elle est supprimée dès son téléchargement, à '
                        . 'la clôture de la demande, sinon par la tâche de nettoyage qui suit son expiration.'
                )
            ),
        ];
    }
}
