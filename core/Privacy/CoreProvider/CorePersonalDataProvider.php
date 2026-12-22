<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\CoreProvider;

use Core\Member\SectionRosterPdfService;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PersonalFile;
use Core\Privacy\PrivacyProviderRegistry;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestStatus;
use Core\Privacy\Request\PrivacyRequestType;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;

/**
 * The core's own answer to the RGPD contract (roadmap IT-02): members,
 * their years, addresses, functions, e-mail addresses, the staff's notes
 * (text and dates, for the review of IT-11: {@see notesBlock()}), photos and
 * private documents, notifications, accounts, and what an address leaves in
 * the sign-in and mail tables (docs/privacy/inventory.md, section 2).
 *
 * **Erased LAST.** The modules' rows point at `members` and `user_accounts`
 * (inventory, section 5); the engine of IT-04 calls every module's `erase()`
 * first and this one after, inside the same transaction. A key a module did
 * not clear makes the delete below throw, and the whole erasure rolls back
 * rather than half-happening.
 *
 * Its deletes lean on the schema's own cascades for what hangs off a year
 * (addresses, functions, badges, section totems) and off an account (keys,
 * devices, push subscriptions, preferences, signature): the preview counts
 * them under the line of the row they hang from. Everything that cascades
 * and would leave a FILE on disk (`files.owner_member_id`,
 * `user_account_photos`) is deleted explicitly instead, its file handed
 * back to be removed after the commit.
 *
 * The privacy policy (chantier RGPD, IT-06): an address's acknowledgements
 * are copied and deleted with the address; a version of the policy an
 * account published stays — people took note of it, a booking may cite
 * it — and loses its author.
 *
 * Two things are KEPT, said in the preview with their reason: the Desk
 * import files, each a whole roster that is never edited and goes at its
 * own retention; and the security journal (decision D6), which holds no
 * name and is the proof of the erasure itself.
 *
 * **A parent row goes whole or not at all.** Deleting a member or an account
 * takes by cascade the rows that hang off it; a plan that approves the
 * parent and leaves out one of those kinds would erase what it did not
 * approve, so it is refused before anything is deleted
 * ({@see assertParentsGoWhole()}).
 */
final class CorePersonalDataProvider implements PersonalDataProvider
{
    /** The printable section rosters cached on disk, which may show the member's name. */
    private const ROSTER_SHEETS = 'section_roster_sheets';

    /** Member-side kinds deleted before the files and the years, in this order. */
    private const MEMBER_ROWS = [
        'member_duplicate_candidates' => 'Paires de doublons détectées',
        'fees_roster_snapshot_members' => 'Effectifs enregistrés pour les cotisations',
        'member_notes' => 'Notes internes du staff',
        'member_emails' => 'Adresses e-mail ajoutées',
        'member_email_alert_log' => 'Traces des alertes sur les adresses e-mail',
        'member_desk_id_aliases' => 'Anciens identifiants Desk',
        'member_section_periods' => 'Historique des sections',
        'member_notifications' => 'Notifications au sujet du membre',
        'member_photos' => 'Photos de l\'année',
        'member_documents' => 'Documents privés',
    ];

    /** Account-side kinds deleted before the account itself. */
    private const ACCOUNT_ROWS = [
        'account_notifications',
        'user_account_photos',
        'account_files',
        'push_subscription_request_log',
        'account_action_log',
        'security_alert_slots',
        'privacy_policy_version_authors',
    ];

    private const EMAIL_ROWS = [
        'magic_links' => 'Liens de connexion demandés',
        'password_reset_tokens' => 'Demandes de nouveau mot de passe',
        'mail_bounce_states' => 'État de distribution des e-mails',
        'mail_send_receipts' => 'Date du dernier e-mail envoyé',
        'privacy_policy_acknowledgements' => 'Prises de connaissance de la politique de protection des données',
    ];

    /** The section roster sheets' cache, relative to the storage root. */
    private const ROSTER_CACHE_PATH = 'temp/' . SectionRosterPdfService::CACHE_SUBDIRECTORY;

    /**
     * @param string|null $storagePath the storage root, whose `temp/` holds
     *        the printable section rosters (public/index.php); null — a
     *        test that does not look at them — leaves the disk alone
     */
    public function __construct(
        private readonly CorePersonalDataRepository $repository,
        private readonly ?string $storagePath = null
    ) {
    }

    public static function fromContext(TaskContext $context): self
    {
        return new self(
            new CorePersonalDataRepository($context->connection->getPdo(), $context->encryption),
            $context->storagePath
        );
    }

    public function moduleId(): string
    {
        return PrivacyProviderRegistry::CORE_MODULE_ID;
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $emails = $this->repository->emailIndexes($subject->emailAddresses());

        $blocks = [
            new PersonalDataBlock('Fiche de membre', array_map(static fn(array $row): array => [
                'Identifiant Desk' => (string) $row['desk_id'],
                'Créée le' => (string) $row['created_at'],
                'Fusionnée dans une autre fiche le' => $row['merged_at'] ?? null,
            ], $this->repository->memberRecords($members))),
            new PersonalDataBlock('Années scoutes', array_map(static fn(array $row): array => [
                'Année scoute' => $row['year'],
                'Prénom' => $row['first_name'],
                'Nom' => $row['last_name'],
                'Totem' => $row['totem'],
                'Quali' => $row['quali'],
                'Genre' => $row['gender'],
                'Date de naissance' => $row['birth_date'],
                'Téléphone' => $row['phone'],
                'GSM' => $row['mobile'],
                'Adresse e-mail' => $row['email'],
                'Patrouille' => $row['patrol'],
                'Handicap' => $row['handicap'],
                'Formation' => $row['formation_level'],
                'Assurance complémentaire' => $row['supplementary_insurance'],
                'Accepte les e-mails de la fédération' => self::yesNo($row['federation_mail_consent']),
                'Accepte les e-mails de l\'unité' => self::yesNo($row['unit_mail_consent']),
                'Actif cette année' => self::yesNo($row['is_active']),
                'Départ annoncé' => self::yesNo($row['leaving']),
                'Commentaire de départ' => $row['leaving_comment'],
            ], $this->repository->memberYears($members))),
            new PersonalDataBlock('Adresses', array_map(static fn(array $row): array => [
                'Année scoute' => $row['year'],
                'Type' => $row['type'],
                'Rue' => $row['street'],
                'Numéro' => $row['number'],
                'Boîte' => $row['box'],
                'Complément' => $row['complement'],
                'Code postal' => $row['postal_code'],
                'Localité' => $row['city'],
                'Pays' => $row['country'],
            ], $this->repository->memberAddresses($members))),
            new PersonalDataBlock('Fonctions', array_map(static fn(array $row): array => [
                'Année scoute' => (string) $row['year_label'],
                'Fonction' => (string) $row['function_label'],
                'Section' => $row['section_name'] ?? null,
                'Début' => $row['start_date'] ?? null,
                'Fin' => $row['end_date'] ?? null,
            ], $this->repository->memberFunctions($members))),
            new PersonalDataBlock('Badges', array_map(static fn(array $row): array => [
                'Année scoute' => $row['year'],
                'Badge' => $row['badge'],
                'Attribué le' => $row['assigned_at'],
            ], $this->repository->memberBadges($members))),
            new PersonalDataBlock('Totems de section', array_map(static fn(array $row): array => [
                'Année scoute' => $row['year'],
                'Section' => $row['section'],
                'Totem' => $row['totem'],
                'Modifié le' => $row['updated_at'],
            ], $this->repository->memberSectionTotems($members))),
            new PersonalDataBlock('Adresses e-mail ajoutées', array_map(static fn(array $row): array => [
                'Adresse e-mail' => $row['email'],
                'État' => $row['status'],
                'Confirmée le' => $row['confirmed_at'],
                'Ajoutée le' => $row['created_at'],
            ], $this->repository->memberEmails($members))),
            self::notesBlock($this->repository->memberNotes($members)),
            new PersonalDataBlock('Notifications', array_map(static fn(array $row): array => [
                'Titre' => $row['title'],
                'Texte' => $row['body'],
                'Envoyée le' => $row['created_at'],
                'Lue le' => $row['read_at'],
            ], $this->repository->notifications($members, $accounts))),
            new PersonalDataBlock('Compte d\'accès', array_map(static fn(array $row): array => [
                'Adresse e-mail' => $row['email'],
                'Prénom' => $row['first_name'],
                'Nom' => $row['last_name'],
                'Mot de passe défini' => self::yesNo($row['has_password']),
                'Compte actif' => self::yesNo($row['is_active']),
                'Créé le' => $row['created_at'],
                'Dernière connexion' => $row['last_login_at'],
                'Clés d\'accès enregistrées' => $row['passkeys'],
                'Appareils enregistrés' => $row['devices'],
                'Abonnements aux notifications' => $row['push_subscriptions'],
                'Notifications refusées dans la fenêtre de bienvenue le' => $row['push_invitation_dismissed_at'],
                'Clé numérique refusée dans la fenêtre de bienvenue le' => $row['passkey_invitation_dismissed_at'],
                'Carte « Bien démarrer » masquée le' => $row['getting_started_hidden_at'],
                'Étapes « Bien démarrer » marquées' => $row['getting_started_settled_steps'],
            ], $this->repository->accounts($accounts))),
            new PersonalDataBlock(
                'Préférences de notification',
                array_map(static fn(array $row): array => [
                    'Type de notification' => $row['type'],
                    'Dans le site' => self::channel($row['in_app']),
                    'Notification push' => self::channel($row['push']),
                    'E-mail' => self::channel($row['email']),
                    'Modifiée le' => $row['updated_at'],
                ], $this->repository->notificationPreferences($accounts)),
                '« par défaut » : le choix n\'a pas été modifié, le site applique le réglage prévu pour ce type.'
            ),
            new PersonalDataBlock(
                'Signature',
                array_map(static fn(array $row): array => [
                    'Signature enregistrée' => 'oui',
                    'Enregistrée le' => $row['updated_at'],
                ], $this->repository->signatures($accounts)),
                'L\'image de la signature n\'est pas reprise dans cette copie : seul le titulaire du compte peut la '
                    . 'voir, depuis son compte, pour qu\'aucune autre personne ne puisse signer à sa place.'
            ),
            new PersonalDataBlock('Liens de connexion demandés', array_map(static fn(array $row): array => [
                'Demandé le' => $row['created_at'],
                'Valable jusqu\'au' => $row['expires_at'],
                'Utilisé' => self::yesNo($row['used']),
                'Confirmé le' => $row['confirmed_at'],
            ], $this->repository->magicLinks($emails))),
            new PersonalDataBlock('Demandes de nouveau mot de passe', array_map(static fn(array $row): array => [
                'Demandée le' => $row['created_at'],
                'Valable jusqu\'au' => $row['expires_at'],
                'Utilisée' => self::yesNo($row['used']),
            ], $this->repository->passwordResetTokens($emails))),
            new PersonalDataBlock('État de distribution des e-mails', array_map(static fn(array $row): array => [
                'Type de problème' => $row['category'],
                'Gravité' => $row['severity'],
                'Code d\'erreur' => $row['status_code'],
                'Échecs consécutifs' => $row['failures'],
                'Premier échec le' => $row['first_seen_at'],
                'Dernier échec le' => $row['last_seen_at'],
                'Envois suspendus depuis le' => $row['blocked_at'],
            ], $this->repository->bounceStates($emails))),
            new PersonalDataBlock('Dernier e-mail envoyé', array_map(static fn(array $row): array => [
                'Envoyé le' => $row['last_send_at'],
            ], $this->repository->sendReceipts($emails))),
            new PersonalDataBlock(
                'Prises de connaissance de la politique de protection des données',
                array_map(static fn(array $row): array => [
                    'Version' => $row['policy_version'],
                    'Le' => $row['acknowledged_at'],
                ], $this->repository->policyAcknowledgements($emails)),
                'Chaque version reste consultable sur la page /rgpd/ suivie de son numéro.'
            ),
            new PersonalDataBlock(
                'Demandes d\'exercice de vos droits',
                array_map(static fn(array $row): array => [
                    'Type' => PrivacyRequestType::tryFrom($row['request_type'])?->label() ?? $row['request_type'],
                    'Reçue le' => $row['received_on'],
                    'Statut' => PrivacyRequestStatus::tryFrom($row['status'])?->label() ?? $row['status'],
                    'Clôturée le' => $row['closed_at'],
                ], $this->repository->privacyRequests($members, $accounts, $emails)),
                'Le contenu de chaque demande et les notes de son suivi restent auprès de l\'unité, qui les garde '
                    . 'comme preuve de sa réponse.'
            ),
        ];

        return new PersonalDataExport($blocks, self::files([
            ...$this->repository->memberFiles($members),
            ...$this->repository->accountFiles($accounts),
        ]));
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $emails = $this->repository->emailIndexes($subject->emailAddresses());
        $lines = [];
        $files = [];

        if ($members !== []) {
            foreach (self::MEMBER_ROWS as $kind => $label) {
                $lines[] = $this->deleteLine($kind, $label, $members);
            }
            $memberFiles = $this->repository->memberFiles($members);
            $lines[] = new ErasurePreviewLine(
                'member_files',
                'Fichiers des photos et documents',
                ErasureAction::Delete,
                count($memberFiles)
            );
            $lines[] = $this->deleteLine(
                'member_years',
                'Années scoutes : identité, coordonnées, adresses, fonctions, badges, totems de section',
                $members
            );
            $lines[] = $this->deleteLine('members', 'Fiche du membre et fiches fusionnées avec elle', $members);
            $lines[] = new ErasurePreviewLine(
                'desk_import_files',
                'Fichiers d\'import Desk',
                ErasureAction::Keep,
                null,
                'Chaque fichier est l\'export complet de l\'unité : il n\'est jamais modifié, et il est supprimé à la '
                    . 'fin de sa propre durée de conservation.'
            );
            $files = self::files($memberFiles);
            // Uncounted: the cache is shared by every member, and which of
            // its sheets show this one cannot be told. A count of the whole
            // cache would be added to each subject's total, and would make
            // an approved erasure refuse because an unrelated sheet was
            // printed or expired meanwhile (PrivacyOrchestrator::sameErasure()).
            $lines[] = new ErasurePreviewLine(
                self::ROSTER_SHEETS,
                'Listes de section imprimables gardées sur le serveur, qui peuvent montrer votre nom',
                ErasureAction::Delete,
                null
            );
            $files = [...$files, ...$this->cachedRosterSheets()];
        }

        if ($accounts !== []) {
            $lines[] = new ErasurePreviewLine(
                'account_notifications',
                'Notifications reçues',
                ErasureAction::Delete,
                $this->repository->countAccountNotifications($accounts, $members)
            );
            $accountFiles = $this->repository->accountFiles($accounts);
            $lines[] = $this->deleteLine('user_account_photos', 'Photo du compte', $accounts);
            $lines[] = new ErasurePreviewLine(
                'account_files',
                'Fichier de la photo du compte',
                ErasureAction::Delete,
                count($accountFiles)
            );
            $lines[] = $this->deleteLine(
                'user_accounts',
                'Compte d\'accès, avec ses clés d\'accès, appareils, abonnements, préférences et signature',
                $accounts
            );
            $lines[] = $this->deleteLine(
                'push_subscription_request_log',
                'Traces des demandes d\'abonnement aux notifications',
                $accounts
            );
            $lines[] = $this->deleteLine(
                'account_action_log',
                'Traces des gestes limités par heure (envois de test, demandes retirées, absences changées)',
                $accounts
            );
            $lines[] = $this->deleteLine('security_alert_slots', 'Traces des alertes de sécurité envoyées', $accounts);
            $lines[] = new ErasurePreviewLine(
                'privacy_policy_version_authors',
                'Versions de la politique de protection des données publiées depuis le compte : le texte reste, '
                    . 'son auteur est retiré',
                ErasureAction::Anonymise,
                $this->repository->countPolicyVersionsAuthored($accounts)
            );
            $files = [...$files, ...self::files($accountFiles)];
        }

        if ($emails !== []) {
            foreach (self::EMAIL_ROWS as $kind => $label) {
                $lines[] = $this->deleteLine($kind, $label, $emails);
            }
        }

        if ($members !== [] || $accounts !== []) {
            $lines[] = new ErasurePreviewLine(
                'security_journal',
                'Journal des actions sensibles',
                ErasureAction::Keep,
                null,
                'Il ne contient ni nom ni adresse e-mail, mais il garde l\'adresse IP depuis laquelle les actions '
                    . 'sensibles ont été faites, et des identifiants internes ; il garde aussi la trace '
                    . 'de l\'effacement lui-même ; il s\'efface à sa propre durée de conservation.'
            );
        }

        $requests = count($this->repository->privacyRequests($members, $accounts, $emails));
        if ($requests > 0) {
            // Kept, and said so: a request is the proof the unit answered
            // it — this erasure's own request among them (IT-10). The
            // record it points at goes; its encrypted label stays.
            $lines[] = new ErasurePreviewLine(
                'privacy_requests',
                'Demandes d\'exercice de vos droits et leur suivi',
                ErasureAction::Keep,
                $requests,
                'Elles prouvent que l\'unité a répondu : elles sont effacées '
                    . PrivacyRequest::RETENTION_YEARS . ' ans après leur clôture.'
            );
        }

        return new ErasurePreview($lines, [], $files);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $emails = $this->repository->emailIndexes($subject->emailAddresses());
        $deleted = 0;
        $files = [];
        $memberFiles = $this->repository->memberFiles($members);
        $accountFiles = $this->repository->accountFiles($accounts);
        self::assertParentsGoWhole($plan, $members !== []);
        $this->assertFilesGoWithWhatPointsAtThem($plan, $memberFiles, $accountFiles);

        foreach (array_keys(self::MEMBER_ROWS) as $kind) {
            if ($kind === 'member_photos' || $kind === 'member_documents') {
                continue;
            }
            $deleted += $this->deleteIfCovered($plan, $kind, $members);
        }

        $deleted += $this->deleteIfCovered($plan, 'member_photos', $members);
        $deleted += $this->deleteIfCovered($plan, 'member_documents', $members);
        if ($plan->covers('member_files')) {
            $deleted += $this->repository->deleteFileRows(array_column($memberFiles, 'id'));
            $files = self::files($memberFiles);
        }

        $deleted += $this->deleteIfCovered($plan, 'member_years', $members);
        if ($plan->covers('members') && $members !== []) {
            $this->repository->unlinkMerges($members);
            $deleted += $this->repository->delete('members', $members);
        }
        if ($members !== [] && $plan->covers(self::ROSTER_SHEETS)) {
            // A sheet's name is a hash of its inputs: which people it shows
            // cannot be told, so the whole cache goes, as the trombinoscope's.
            // Not counted in $deleted: they are not this subject's rows.
            $files = [...$files, ...$this->cachedRosterSheets()];
        }

        if ($plan->covers('account_notifications')) {
            $deleted += $this->repository->deleteAccountNotifications($accounts, $members);
        }
        $deleted += $this->deleteIfCovered($plan, 'user_account_photos', $accounts);
        if ($plan->covers('account_files')) {
            $deleted += $this->repository->deleteFileRows(array_column($accountFiles, 'id'));
            $files = [...$files, ...self::files($accountFiles)];
        }
        $deleted += $this->deleteIfCovered($plan, 'push_subscription_request_log', $accounts);
        $deleted += $this->deleteIfCovered($plan, 'account_action_log', $accounts);
        $deleted += $this->deleteIfCovered($plan, 'security_alert_slots', $accounts);
        $anonymised = $plan->covers('privacy_policy_version_authors')
            ? $this->repository->anonymisePolicyVersionAuthors($accounts)
            : 0;
        $deleted += $this->deleteIfCovered($plan, 'user_accounts', $accounts);

        foreach (array_keys(self::EMAIL_ROWS) as $kind) {
            $deleted += $this->deleteIfCovered($plan, $kind, $emails);
        }

        return new ErasureResult($deleted, $anonymised, $files);
    }

    /** @return list<PersonalFile> */
    private function cachedRosterSheets(): array
    {
        return $this->storagePath === null ? [] : self::cachedRosterSheetsIn($this->storagePath);
    }

    /**
     * Every printable section list in the cache under $storagePath — what
     * an erasure empties, and what the retention purge empties again
     * (Core\Privacy\Retention\RetentionPurge::sweepRosterSheets()).
     *
     * @return list<PersonalFile>
     */
    public static function cachedRosterSheetsIn(string $storagePath): array
    {
        $files = [];
        foreach (glob($storagePath . '/' . self::ROSTER_CACHE_PATH . '/*.pdf') ?: [] as $path) {
            $files[] = new PersonalFile(
                'Liste de section imprimable',
                self::ROSTER_CACHE_PATH . '/' . basename($path),
                false,
                'application/pdf'
            );
        }

        return $files;
    }

    /**
     * Refuse, before the first delete, a plan that approves a member or an
     * account and leaves out a kind of row that hangs off it. The cascades
     * of the schema (`fk_member_notes_member`, `fk_notif_member`,
     * `fk_notif_user`, `fk_file_owner_member`, …) would delete those rows
     * although the plan did not approve them, and a file row going by
     * cascade leaves its file on disk with nothing pointing at it. Throwing
     * rolls the whole erasure back.
     *
     * A notification about the subject's member sent to the subject's
     * account hangs off both, and is counted under the member: so an account
     * goes only with the members' notifications too. And a photo or a
     * document goes only with its file.
     */
    private static function assertParentsGoWhole(ErasurePlan $plan, bool $hasMembers): void
    {
        $children = [];
        if ($plan->covers('members')) {
            $children = [...array_keys(self::MEMBER_ROWS), 'member_files', 'member_years'];
        }
        if ($plan->covers('user_accounts')) {
            $children = [...$children, ...self::ACCOUNT_ROWS];
            if ($hasMembers) {
                $children[] = 'member_notifications';
            }
        }
        foreach ($children as $kind) {
            if (!$plan->covers($kind)) {
                throw new \LogicException(
                    "A plan that erases a member or an account must also erase what hangs off it: {$kind}."
                );
            }
        }

        // The rows that point at a file go only with the file: deleting
        // them alone leaves the `files` row and the bytes on disk, and an
        // account photo then has nothing left that leads back to it.
        foreach (['member_photos' => 'member_files', 'member_documents' => 'member_files',
            'user_account_photos' => 'account_files'] as $kind => $files) {
            if ($plan->covers($kind) && !$plan->covers($files)) {
                throw new \LogicException("A plan that erases {$kind} must also erase their files ({$files}).");
            }
        }
    }

    /**
     * The other direction of the last check of {@see assertParentsGoWhole()}:
     * refuse, before the first delete, a plan that erases the files and
     * keeps a photo or document row still pointing at one of them. Their
     * `file_id` has no `ON DELETE` (schema/core.sql), so the `DELETE FROM
     * files` would fail half-way with a database error instead of a refusal.
     *
     * Only rows that really point at those files count: a member with no
     * photo and no document, or whose only file is a replaced photo
     * (`owner_type = 'member_photo'`, with no `member_photos` row left
     * pointing at it), may still have their files erased alone.
     *
     * @param list<array{
     *     id: int, relative_path: string, encrypted: bool, mime_type: string, label: string
     * }> $memberFiles
     * @param list<array{
     *     id: int, relative_path: string, encrypted: bool, mime_type: string, label: string
     * }> $accountFiles
     */
    private function assertFilesGoWithWhatPointsAtThem(ErasurePlan $plan, array $memberFiles, array $accountFiles): void
    {
        $references = [
            'member_files' => [array_column($memberFiles, 'id'), ['member_photos', 'member_documents']],
            'account_files' => [array_column($accountFiles, 'id'), ['user_account_photos']],
        ];
        foreach ($references as $files => [$fileIds, $kinds]) {
            if (!$plan->covers($files)) {
                continue;
            }
            foreach ($kinds as $kind) {
                if (!$plan->covers($kind) && $this->repository->countFileReferences($kind, $fileIds) > 0) {
                    throw new \LogicException(
                        "A plan that erases {$files} must also erase the {$kind} rows pointing at them."
                    );
                }
            }
        }
    }

    /**
     * The staff's notes, with their text (chantier RGPD, IT-11, « Décidé » :
     * the internal notes on a member are not excluded by default from an
     * access request). Never their author. The superadmin who prepares the
     * copy reviews this block like any other: discards it, a note of it, or
     * masks a passage that concerns somebody else
     * (Core\Privacy\Request\Copy\PrivacyExportReview).
     *
     * @param list<array{body: string, created_at: string, updated_at: string|null}> $notes
     */
    private static function notesBlock(array $notes): PersonalDataBlock
    {
        $records = [];
        foreach ($notes as $note) {
            $records[] = [
                'Note' => $note['body'],
                'Écrite le' => $note['created_at'],
                'Modifiée le' => $note['updated_at'],
            ];
        }

        return new PersonalDataBlock(
            'Notes internes du staff',
            $records,
            'Notes écrites par le Staff d\'unité à votre sujet, telles qu\'elles figurent sur votre fiche.'
        );
    }

    /**
     * @param list<int|string> $keys
     */
    private function deleteLine(string $kind, string $label, array $keys): ErasurePreviewLine
    {
        return new ErasurePreviewLine($kind, $label, ErasureAction::Delete, $this->repository->count($kind, $keys));
    }

    /**
     * @param list<int|string> $keys
     */
    private function deleteIfCovered(ErasurePlan $plan, string $kind, array $keys): int
    {
        return $plan->covers($kind) ? $this->repository->delete($kind, $keys) : 0;
    }

    /**
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string, label: string}> $rows
     * @return list<PersonalFile>
     */
    private static function files(array $rows): array
    {
        return array_map(
            static fn(array $row): PersonalFile => new PersonalFile(
                $row['label'],
                $row['relative_path'],
                $row['encrypted'],
                $row['mime_type']
            ),
            $rows
        );
    }

    private static function channel(?bool $value): string
    {
        return $value === null ? 'par défaut' : self::yesNo($value);
    }

    private static function yesNo(mixed $value): string
    {
        return $value ? 'oui' : 'non';
    }
}
