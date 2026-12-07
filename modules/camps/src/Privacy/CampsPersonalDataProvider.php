<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Privacy;

use Core\Audit\AuditRepository;
use Core\Audit\AuditService;
use Core\Audit\AuditSource;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasurePreviewLine;
use Core\Privacy\ErasureResult;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacyRows;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\Camps\Repository\CampsPrivacyRepository;
use Modules\Camps\Repository\ContactRepository;
use Modules\Camps\Service\CampLabels;
use Modules\Camps\Service\CampService;

/**
 * What the camps module holds on a person, copied and erased
 * (docs/privacy/inventory.md, « camps », and section 5).
 *
 * - **Contacts** sharing one of the person's e-mail addresses are
 *   ANONYMISED, not deleted — the same thing the module's own
 *   « Anonymiser » button does: the row keeps its role, so the place
 *   still shows « Propriétaire » with nobody behind it, and the values
 *   those rows left in the stays' change history are scrubbed.
 * - **Stays they booked** keep everything but the booker: the member link
 *   and the encrypted name kept as its fallback both go, and so does that
 *   name in the stay's history.
 * - **Reviews** stay — they are about the place, and the next unit needs
 *   them — without their author.
 */
final class CampsPersonalDataProvider implements PersonalDataProvider
{
    private const CONTACTS = 'camp_contacts';
    private const BOOKINGS = 'camp_bookings';
    private const REVIEWS = 'camp_reviews';

    private const BLIND_INDEX_PURPOSE = 'camp_contacts.email';

    private CampsPrivacyRepository $repository;
    private ContactRepository $contacts;
    private AuditRepository $audit;

    public function __construct(private TaskContext $context)
    {
        $pdo = $context->connection->getPdo();
        $this->repository = new CampsPrivacyRepository($pdo, $context->encryption);
        $this->contacts = new ContactRepository($pdo, $context->encryption);
        $this->audit = new AuditRepository($pdo, $context->encryption);
    }

    public function moduleId(): string
    {
        return 'camps';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Séjours réservés', array_map(static fn(array $row): array => [
                'Lieu' => $row['place'],
                'Dates' => CampLabels::dateRange($row['start_date'], $row['end_date'], $row['year_only']),
                'Statut' => CampLabels::status($row['status']),
                'Nom noté comme réservant' => $row['booked_by_name'],
            ], $this->repository->bookingsOf($members))),
            new PersonalDataBlock('Avis sur un séjour', array_map(static fn(array $row): array => [
                'Lieu' => (string) $row['place'],
                'Note' => $row['rating'] === null ? null : (int) $row['rating'] . ' / 5',
                'Commentaire' => $row['comment'] === null ? null : (string) $row['comment'],
                'Écrit le' => (string) $row['created_at'],
            ], $this->repository->reviewsOf($members))),
            new PersonalDataBlock('Contact d\'un lieu de camp', array_map(static fn(array $row): array => [
                'Lieu' => $row['place'],
                'Rôle' => $row['role'],
                'Nom' => $row['name'],
                'Adresse e-mail' => $row['email'],
                'Téléphone' => $row['phone'],
                'Autres coordonnées' => $row['other_details'],
            ], $this->contactsOf($subject)), 'Retrouvé par votre adresse e-mail.'),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        $indexes = $subject->emailBlindIndexes($this->context->encryption, self::BLIND_INDEX_PURPOSE);
        if ($members === [] && $indexes === []) {
            return ErasurePreview::none();
        }
        $this->assertHistoryCanBeScrubbed($subject);

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::CONTACTS,
                'Contacts d\'un lieu de camp à votre adresse e-mail, et leurs valeurs dans l\'historique des séjours '
                    . '(le rôle reste)',
                ErasureAction::Anonymise,
                $this->repository->countContactsOf($indexes)
            ),
            new ErasurePreviewLine(
                self::BOOKINGS,
                'Séjours que vous avez réservés : votre nom n\'y figure plus (le séjour reste)',
                ErasureAction::Anonymise,
                $this->repository->countBookingsOf($members)
            ),
            new ErasurePreviewLine(
                self::REVIEWS,
                'Avis que vous avez laissés sur un séjour : ils restent, sans auteur',
                ErasureAction::Anonymise,
                $this->repository->countReviewsOf($members)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $anonymised = 0;
        $this->assertHistoryCanBeScrubbed($subject);

        if ($plan->covers(self::CONTACTS)) {
            $anonymised += $this->anonymiseContacts($this->contactsOf($subject));
        }
        if ($plan->covers(self::BOOKINGS)) {
            $bookings = $this->repository->bookingsOf($members);
            foreach ($bookings as $booking) {
                if ($booking['booked_by_name'] !== null) {
                    $this->audit->anonymiseValuesMatching(
                        CampService::ENTITY_TYPE,
                        [$booking['camp_id']],
                        ['booked_by'],
                        [$booking['booked_by_name']]
                    );
                }
            }
            $anonymised += $this->repository->unlinkBookings(array_column($bookings, 'camp_id'));
        }
        if ($plan->covers(self::REVIEWS)) {
            $anonymised += $this->repository->unlinkReviewsOf($members);
        }

        return new ErasureResult(0, $anonymised);
    }

    /**
     * The stays' change history is scrubbed by value: a booker's name or a
     * contact's value that no longer decrypts cannot be looked for, and
     * would stay in that history while the erasure looked complete. So the
     * module fails instead — its failure makes the preview incomplete, and
     * an incomplete preview is never executed.
     */
    private function assertHistoryCanBeScrubbed(PrivacySubject $subject): void
    {
        $values = array_column($this->repository->bookingsOf($subject->memberIds()), 'booked_by_name');
        foreach ($this->contactsOf($subject) as $contact) {
            array_push($values, $contact['name'], $contact['email'], $contact['phone']);
        }
        if (in_array(PrivacyRows::UNREADABLE, $values, true)) {
            throw new \UnexpectedValueException('A value to scrub from the stays\' history does not decrypt.');
        }
    }

    /**
     * @return list<array{
     *     id: int, camp_id: int, place: string, role: ?string, name: ?string, email: ?string,
     *     phone: ?string, other_details: ?string
     * }>
     */
    private function contactsOf(PrivacySubject $subject): array
    {
        return $this->repository->contactsOf(
            $subject->emailBlindIndexes($this->context->encryption, self::BLIND_INDEX_PURPOSE)
        );
    }

    /**
     * The module's own anonymisation, targeted on these rows' values so the
     * other contacts of the same stays keep their history.
     *
     * @param list<array{
     *     id: int, camp_id: int, place: string, role: ?string, name: ?string, email: ?string,
     *     phone: ?string, other_details: ?string
     * }> $contacts
     */
    private function anonymiseContacts(array $contacts): int
    {
        $needlesByCamp = [];
        foreach ($contacts as $contact) {
            foreach ([$contact['name'], $contact['email'], $contact['phone']] as $value) {
                if ($value !== null && trim($value) !== '') {
                    $needlesByCamp[$contact['camp_id']][] = $value;
                }
            }
        }

        $changed = $this->contacts->anonymise(array_column($contacts, 'id'));
        $history = new AuditService($this->audit);
        foreach (array_unique(array_column($contacts, 'camp_id')) as $campId) {
            $this->audit->anonymiseValuesMatching(
                CampService::ENTITY_TYPE,
                [$campId],
                ['contact'],
                $needlesByCamp[$campId] ?? []
            );
            $history->record(
                CampService::ENTITY_TYPE,
                $campId,
                'contact',
                null,
                null,
                AuditSource::System,
                'Contact anonymisé à la demande de la personne concernée'
            );
        }

        return $changed;
    }
}
