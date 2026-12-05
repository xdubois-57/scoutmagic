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
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;

/**
 * The core's own answer to the RGPD contract (roadmap IT-02): members,
 * their years, addresses, functions, e-mail addresses, notes, photos and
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
 * Two things are KEPT, said in the preview with their reason: the Desk
 * import files, each a whole roster that is never edited and goes at its
 * own retention; and the security journal (decision D6), which holds no
 * name and is the proof of the erasure itself.
 */
final class CorePersonalDataProvider implements PersonalDataProvider
{
    /** Member-side kinds deleted before the files and the years, in this order. */
    private const ROSTER_SHEETS = 'section_roster_sheets';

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

    private const EMAIL_ROWS = [
        'magic_links' => 'Liens de connexion demandés',
        'password_reset_tokens' => 'Demandes de nouveau mot de passe',
        'mail_bounce_states' => 'État de distribution des e-mails',
        'mail_send_receipts' => 'Date du dernier e-mail envoyé',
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
            new PersonalDataBlock('Adresses e-mail ajoutées', array_map(static fn(array $row): array => [
                'Adresse e-mail' => $row['email'],
                'État' => $row['status'],
                'Confirmée le' => $row['confirmed_at'],
                'Ajoutée le' => $row['created_at'],
            ], $this->repository->memberEmails($members))),
            new PersonalDataBlock(
                'Notes internes du staff',
                array_map(static fn(array $row): array => [
                    'Note' => $row['body'],
                    'Écrite le' => $row['created_at'],
                    'Modifiée le' => $row['updated_at'],
                ], $this->repository->memberNotes($members)),
                'Le texte est celui que le Staff d\'unité a écrit.'
            ),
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
            ], $this->repository->accounts($accounts))),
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
                'Années scoutes : identité, coordonnées, adresses, fonctions, badges',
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
            $sheets = $this->cachedRosterSheets();
            $lines[] = new ErasurePreviewLine(
                self::ROSTER_SHEETS,
                'Listes de section imprimables gardées sur le serveur, qui peuvent montrer votre nom',
                ErasureAction::Delete,
                count($sheets)
            );
            $files = [...$files, ...$sheets];
        }

        if ($accounts !== []) {
            $lines[] = $this->deleteLine('account_notifications', 'Notifications reçues', $accounts);
            $lines[] = $this->deleteLine(
                'push_subscription_requests',
                'Demandes d\'abonnement aux notifications sur un appareil',
                $accounts
            );
            $lines[] = $this->deleteLine('security_alert_slots', 'Alertes de sécurité déjà envoyées', $accounts);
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
                'Il ne contient ni nom ni adresse, seulement des identifiants qui ne mèneront plus à personne, et '
                    . 'il garde la trace de l\'effacement lui-même ; il s\'efface à sa propre durée de conservation.'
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

        foreach (array_keys(self::MEMBER_ROWS) as $kind) {
            if ($kind === 'member_photos' || $kind === 'member_documents') {
                continue;
            }
            $deleted += $this->deleteIfCovered($plan, $kind, $members);
        }

        $memberFiles = $this->repository->memberFiles($members);
        $deleted += $this->deleteIfCovered($plan, 'member_photos', $members);
        $deleted += $this->deleteIfCovered($plan, 'member_documents', $members);
        if ($plan->covers('member_files')) {
            $deleted += $this->repository->deleteFileRows(array_column($memberFiles, 'id'));
            $files = self::files($memberFiles);
        } elseif ($memberFiles !== [] && $plan->covers('members')) {
            // The member's own files would go with the record by cascade,
            // and stay on disk with nothing pointing at them.
            throw new \LogicException('A member cannot be erased while the plan keeps their files.');
        }

        $deleted += $this->deleteIfCovered($plan, 'member_years', $members);
        if ($plan->covers('members') && $members !== []) {
            $this->repository->unlinkMerges($members);
            $deleted += $this->repository->delete('members', $members);
        }
        if ($members !== [] && $plan->covers(self::ROSTER_SHEETS)) {
            // A sheet's name is a hash of its inputs: which people it shows
            // cannot be told, so the whole cache goes, as the trombinoscope's.
            $sheets = $this->cachedRosterSheets();
            $deleted += count($sheets);
            $files = [...$files, ...$sheets];
        }

        $deleted += $this->deleteIfCovered($plan, 'account_notifications', $accounts);
        $deleted += $this->deleteIfCovered($plan, 'push_subscription_requests', $accounts);
        $deleted += $this->deleteIfCovered($plan, 'security_alert_slots', $accounts);
        $accountFiles = $this->repository->accountFiles($accounts);
        $deleted += $this->deleteIfCovered($plan, 'user_account_photos', $accounts);
        if ($plan->covers('account_files')) {
            $deleted += $this->repository->deleteFileRows(array_column($accountFiles, 'id'));
            $files = [...$files, ...self::files($accountFiles)];
        } elseif ($accountFiles !== [] && $plan->covers('user_accounts')) {
            throw new \LogicException('An account cannot be erased while the plan keeps its photo.');
        }
        $deleted += $this->deleteIfCovered($plan, 'user_accounts', $accounts);

        foreach (array_keys(self::EMAIL_ROWS) as $kind) {
            $deleted += $this->deleteIfCovered($plan, $kind, $emails);
        }

        return new ErasureResult($deleted, 0, $files);
    }

    /** @return list<PersonalFile> */
    private function cachedRosterSheets(): array
    {
        if ($this->storagePath === null) {
            return [];
        }
        $files = [];
        foreach (glob($this->storagePath . '/' . self::ROSTER_CACHE_PATH . '/*.pdf') ?: [] as $path) {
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

    private static function yesNo(mixed $value): string
    {
        return $value ? 'oui' : 'non';
    }
}
