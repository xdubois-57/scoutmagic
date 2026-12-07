<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\MassMail\Privacy;

use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\MassMail\Repository\MassMailPrivacyRepository;
use Modules\MassMail\Repository\SuppressedAddressRepository;

/**
 * What the mailing module holds on a person, copied and erased
 * (docs/privacy/inventory.md, « mass_mail », and section 5).
 *
 * Everything that names the person goes: the mails in their history and
 * the messages frozen to their addresses (a family message that also
 * tracks a brother's mail stays, without this person's link), the
 * mail-merge rows naming them — both `member_id` columns have no cascade
 * and would block the core — the accounts notified of a merged mail, and
 * their entries in custom lists. The mail itself (subject, body) is
 * common to all its recipients and stays.
 *
 * A message found by an address alone that tracks only ANOTHER member's
 * mail — a brother's, sent to the family address — is not the person's: it
 * stays, listed to be checked by hand (maintainer decision of 5 December
 * 2026).
 *
 * The unsubscribe list is KEPT: erasing a hash there would make the site
 * write again to someone who said no.
 */
final class MassMailPersonalDataProvider implements PersonalDataProvider
{
    private const MAILS = 'mails';
    private const MERGE_ROWS = 'merge_rows';
    private const NOTIFIED_ACCOUNTS = 'notified_accounts';
    private const LIST_CONTACTS = 'list_contacts';
    private const UNSUBSCRIBES = 'unsubscribes';
    private const SHARED_ADDRESS_MAILS = 'mails_on_shared_address';

    private const DELIVERY_PURPOSE = 'mass_mail_deliveries.email';
    private const CONTACT_PURPOSE = 'mass_mail_block_contact_email';

    private const STATUSES = [
        'pending' => 'En attente d\'envoi',
        'sent' => 'Envoyé',
        'error' => 'Erreur d\'envoi',
        'unknown' => 'Inconnu (repris de l\'ancien site)',
        'deferred' => 'En attente chez le fournisseur',
    ];

    private MassMailPrivacyRepository $repository;
    private SuppressedAddressRepository $suppressed;

    public function __construct(private TaskContext $context)
    {
        $pdo = $context->connection->getPdo();
        $this->repository = new MassMailPrivacyRepository($pdo, $context->encryption);
        $this->suppressed = new SuppressedAddressRepository($pdo);
    }

    public function moduleId(): string
    {
        return 'mass_mail';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Mails reçus', array_map(static fn(array $row): array => [
                'Sujet' => (string) $row['subject'],
                'Envoyé le' => $row['sent_at'] === null ? null : (string) $row['sent_at'],
                'Personnalisé par un fichier' => $row['audience_row_id'] === null ? 'Non' : 'Oui',
            ], $this->repository->mailsOf($members))),
            new PersonalDataBlock('Adresses auxquelles un mail est parti', array_map(static fn(array $row): array => [
                'Sujet' => $row['subject'],
                'Adresse' => $row['address'],
                'État' => self::STATUSES[$row['status']] ?? $row['status'],
                'Envoyé le' => $row['sent_at'],
            ], $this->repository->deliveriesOf($members, $this->deliveryIndexes($subject)))),
            new PersonalDataBlock('Contact d\'une liste de diffusion', array_map(static fn(array $row): array => [
                'Liste' => $row['list'],
                'Nom' => $row['name'],
                'Désinscrit le' => $row['unsubscribed_at'],
            ], $this->repository->contactsOf($this->contactIndexes($subject))), 'Retrouvé par votre adresse e-mail.'),
            new PersonalDataBlock(
                'Désinscriptions',
                array_fill(
                    0,
                    $this->countUnsubscribed($subject),
                    ['Adresse désinscrite des mails de l\'unité' => 'Oui']
                ),
                'Seule une empreinte de l\'adresse est gardée, pas l\'adresse elle-même.'
            ),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $deliveryIndexes = $this->deliveryIndexes($subject);
        $contactIndexes = $this->contactIndexes($subject);
        if ($members === [] && $accounts === [] && $deliveryIndexes === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::MAILS,
                'Mails reçus dans votre historique et adresses auxquelles ils sont partis (le contenu du mail, '
                    . 'commun à tous, reste)',
                ErasureAction::Delete,
                $this->repository->countTargetsOf($members)
                    + $this->repository->countDeliveriesOf($members, $deliveryIndexes)
            ),
            new ErasurePreviewLine(
                self::MERGE_ROWS,
                'Lignes d\'un fichier de publipostage qui vous désignent',
                ErasureAction::Delete,
                $this->repository->countAudienceRowsOf($members)
            ),
            new ErasurePreviewLine(
                self::NOTIFIED_ACCOUNTS,
                'Notifications d\'un mail personnalisé reçues par votre compte',
                ErasureAction::Delete,
                $this->repository->countNotifiedAccountsOf($accounts)
            ),
            new ErasurePreviewLine(
                self::LIST_CONTACTS,
                'Contacts d\'une liste de diffusion à votre adresse e-mail',
                ErasureAction::Delete,
                $this->repository->countContactsOf($contactIndexes)
            ),
            new ErasurePreviewLine(
                self::UNSUBSCRIBES,
                'Désinscriptions de votre adresse',
                ErasureAction::Keep,
                $this->countUnsubscribed($subject),
                'Gardées exprès, sous forme d\'empreinte : les effacer ferait réécrire à quelqu\'un qui a dit non.'
            ),
            ErasurePreviewLine::toCheckByHand(
                self::SHARED_ADDRESS_MAILS,
                'Mails d\'un autre membre envoyés à la même adresse e-mail',
                $this->repository->countAddressOnlyDeliveriesOf($members, $deliveryIndexes)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $deleted = 0;
        if ($plan->covers(self::MAILS)) {
            $mails = $this->repository->deleteMailsOf($members, $this->deliveryIndexes($subject));
            $deleted += $mails['deliveries'] + $mails['targets'];
        }
        // Before the merge rows, whose deletion cascades to the
        // notifications: the count must be the one the preview showed.
        if ($plan->covers(self::NOTIFIED_ACCOUNTS)) {
            $deleted += $this->repository->deleteNotifiedAccountsOf($subject->userAccountIds());
        }
        if ($plan->covers(self::MERGE_ROWS)) {
            $deleted += $this->repository->deleteAudienceRowsOf($members);
        }
        if ($plan->covers(self::LIST_CONTACTS)) {
            $deleted += $this->repository->deleteContactsOf($this->contactIndexes($subject));
        }

        return new ErasureResult($deleted, 0);
    }

    /** @return list<string> */
    private function deliveryIndexes(PrivacySubject $subject): array
    {
        return $subject->emailBlindIndexes($this->context->encryption, self::DELIVERY_PURPOSE);
    }

    /** @return list<string> */
    private function contactIndexes(PrivacySubject $subject): array
    {
        return $subject->emailBlindIndexes($this->context->encryption, self::CONTACT_PURPOSE);
    }

    private function countUnsubscribed(PrivacySubject $subject): int
    {
        return count(array_filter(
            $subject->emailAddresses(),
            fn(string $a): bool => $this->suppressed->isSuppressed($a)
        ));
    }
}
