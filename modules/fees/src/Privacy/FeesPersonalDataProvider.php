<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Fees\Privacy;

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
use Modules\Fees\Repository\FeesPrivacyRepository;

/**
 * What the fees module holds on a member, copied and erased
 * (docs/privacy/inventory.md, « fees », and section 5).
 *
 * - `fees_invoice_people.member_id` has **no cascade**: it would block the
 *   core from deleting the member. The invoice line stays — it is the
 *   federation's bill and its count must stay right — and only the link to
 *   the person goes (`member_id` → NULL, the shape the import already
 *   gives a person it could not match).
 * - A household set aside by the fee check, at one of the person's
 *   addresses, is deleted with its reason when nobody else lived there
 *   that year. Shared with a brother, a sister or a parent who is also a
 *   member, it is the family's: listed to be checked by hand and never
 *   erased automatically (maintainer decision of 5 December 2026).
 */
final class FeesPersonalDataProvider implements PersonalDataProvider
{
    private const INVOICE_PEOPLE = 'invoice_people';
    private const IGNORED_HOUSEHOLDS = 'ignored_households';
    private const SHARED_HOUSEHOLDS = 'ignored_households_shared';

    private FeesPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new FeesPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'fees';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Lignes de la facture de cotisations', array_map(static fn(array $row): array => [
                'Facture' => (string) $row['document_number'],
                'Date de la facture' => $row['issue_date'] === null ? null : (string) $row['issue_date'],
                'Ligne' => (string) $row['descriptor'],
                'Montant unitaire (€)' => number_format(((int) $row['unit_price_cents']) / 100, 2, ',', ''),
            ], $this->repository->invoiceLinesOf($members))),
            new PersonalDataBlock('Foyers mis de côté dans la vérification des tarifs', array_map(
                static fn(array $row): array => [
                    'Année scoute' => $row['year'],
                    'Mis de côté le' => $row['created_at'],
                ],
                $this->repository->ignoredHouseholdsOf($members)
            ), 'Cela concerne tout le foyer. La raison écrite par le Staff d\'unité n\'est pas jointe à cette copie : '
                . 'sa communication se décide lors de la demande d\'accès.'),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        if ($members === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::INVOICE_PEOPLE,
                'Mentions de la personne sur la facture de la fédération (la ligne et son montant restent)',
                ErasureAction::Anonymise,
                $this->repository->countInvoicePeopleOf($members)
            ),
            new ErasurePreviewLine(
                self::IGNORED_HOUSEHOLDS,
                'Foyers mis de côté dans la vérification des tarifs, avec leur raison',
                ErasureAction::Delete,
                $this->repository->countIgnoredHouseholdsOf($members)
            ),
            ErasurePreviewLine::toCheckByHand(
                self::SHARED_HOUSEHOLDS,
                'Foyers mis de côté dans la vérification des tarifs, partagés avec d\'autres membres de la famille',
                $this->repository->countSharedIgnoredHouseholdsOf($members)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();

        return new ErasureResult(
            $plan->covers(self::IGNORED_HOUSEHOLDS) ? $this->repository->deleteIgnoredHouseholdsOf($members) : 0,
            $plan->covers(self::INVOICE_PEOPLE) ? $this->repository->unlinkInvoicePeopleOf($members) : 0
        );
    }
}
