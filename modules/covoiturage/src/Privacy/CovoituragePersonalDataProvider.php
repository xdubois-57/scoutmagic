<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Privacy;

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
use Modules\Covoiturage\Repository\CovoituragePrivacyRepository;

/**
 * What the carpools hold on a person, copied and erased
 * (docs/privacy/inventory.md, « covoiturage »).
 *
 * - **The rides they offer and the seats they asked for** are deleted —
 *   names (often children's), phone numbers, notes. The keys cascade with
 *   the account too; deleting here is what lets the preview count it.
 * - **Other families' requests on one of their rides** go with the ride
 *   (the schema cascades): counted on their own line, so nobody approves
 *   that blind. Those families see the ride disappear, as when the driver
 *   withdraws it.
 * - **A carpool they opened** stays for the others, without its creator.
 */
final class CovoituragePersonalDataProvider implements PersonalDataProvider
{
    private const OWN_ROWS = 'offers_and_requests';
    private const OTHERS_REQUESTS = 'requests_of_others';
    private const CARPOOLS = 'carpool_authorship';

    private const DIRECTIONS = ['outbound' => 'aller', 'return' => 'retour'];

    private const STATUSES = [
        'pending' => 'en attente',
        'accepted' => 'acceptée',
        'refused' => 'refusée',
        'revoked' => 'place retirée',
    ];

    private CovoituragePrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new CovoituragePrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'covoiturage';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $accounts = $subject->userAccountIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Trajets que vous proposez', array_map(static fn(array $row): array => [
                'Date' => $row['date'],
                'Sens' => self::DIRECTIONS[$row['direction']] ?? $row['direction'],
                'Heure de départ' => $row['departure_time'],
                'Lieu de départ ou d\'arrivée' => $row['endpoint'],
                'Places' => $row['seats'],
                'Nom du conducteur' => $row['name'],
                'Téléphone' => $row['phone'],
                'Note' => $row['note'],
            ], $this->repository->offersOf($accounts))),
            new PersonalDataBlock('Places que vous avez demandées', array_map(static fn(array $row): array => [
                'Date' => $row['date'],
                'État' => self::STATUSES[$row['status']] ?? $row['status'],
                'Votre nom' => $row['name'],
                'Passagers' => $row['passengers'],
                'Nombre de passagers' => $row['count'],
                'Téléphone' => $row['phone'],
            ], $this->repository->requestsOf($accounts))),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $accounts = $subject->userAccountIds();
        if ($accounts === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::OWN_ROWS,
                'Vos trajets proposés et vos demandes de place, avec les noms des passagers et votre téléphone',
                ErasureAction::Delete,
                $this->repository->countOwnRowsOf($accounts)
            ),
            new ErasurePreviewLine(
                self::OTHERS_REQUESTS,
                'Demandes de place d\'autres familles sur vos trajets, qui disparaissent avec eux',
                ErasureAction::Delete,
                $this->repository->countOthersRequestsOn($accounts)
            ),
            new ErasurePreviewLine(
                self::CARPOOLS,
                'Covoiturages que vous avez ouverts : ils restent pour les autres, sans votre nom',
                ErasureAction::Anonymise,
                $this->repository->countCarpoolsOpenedBy($accounts)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $accounts = $subject->userAccountIds();
        $deleted = 0;
        if ($plan->covers(self::OWN_ROWS)) {
            if (!$plan->covers(self::OTHERS_REQUESTS) && $this->repository->countOthersRequestsOn($accounts) > 0) {
                // The schema cascades: the rides cannot go without them.
                throw new \LogicException('Carpool offers cannot be erased while the plan keeps the requests on them.');
            }
            $deleted = $this->repository->deleteOwnRowsOf($accounts);
        }

        return new ErasureResult(
            $deleted,
            $plan->covers(self::CARPOOLS) ? $this->repository->unlinkCarpoolsOpenedBy($accounts) : 0
        );
    }
}
