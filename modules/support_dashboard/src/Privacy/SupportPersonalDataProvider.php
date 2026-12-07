<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Privacy;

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
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Modules\SupportDashboard\Repository\SupportPrivacyRepository;

/**
 * What the support desk holds on a person, copied and erased
 * (docs/privacy/inventory.md, « support_dashboard »).
 *
 * - **A ticket whose contact address is theirs** is deleted with its
 *   diagnostic archive (the file goes once the erasure is committed).
 * - **A GitHub issue opened from a ticket** is not removed by the site: the
 *   preview says so. The stored analyses summarise many tickets at once
 *   and name nobody searchable; they go with the tickets' retention.
 */
final class SupportPersonalDataProvider implements PersonalDataProvider
{
    private const TICKETS = 'support_tickets';
    private const ISSUES = 'github_issues';

    private SupportPrivacyRepository $repository;

    public function __construct(private readonly TaskContext $context)
    {
        $this->repository = new SupportPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'support_dashboard';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $tickets = $this->ticketIds($subject);

        return new PersonalDataExport([
            new PersonalDataBlock(
                'Demandes de support que vous avez envoyées',
                array_map(static fn(array $row): array => [
                    'Référence' => $row['reference'],
                    'Catégorie' => $row['category'],
                    'État' => $row['status'] === 'closed' ? 'clôturée' : 'ouverte',
                    'Envoyée le' => $row['created_at'],
                    'Description' => $row['description'],
                    'Note de résolution du mainteneur' => $row['has_resolution'] ? 'oui' : 'non',
                ], $this->repository->tickets($tickets)),
                'La note de résolution est écrite par le mainteneur pour son '
                    . 'propre suivi : son contenu n\'est pas joint à cette copie, '
                    . 'sa communication se décide lors de la demande d\'accès.'
            ),
        ], $this->personalFiles($this->repository->archivesOf($tickets)));
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $tickets = $this->ticketIds($subject);
        if ($tickets === []) {
            return ErasurePreview::none();
        }

        $lines = [
            new ErasurePreviewLine(
                self::TICKETS,
                'Demandes de support que vous avez envoyées, avec leur archive de diagnostic',
                ErasureAction::Delete,
                count($tickets)
            ),
        ];
        $issues = $this->repository->countLinkedToAnIssue($tickets);
        if ($issues > 0) {
            $lines[] = new ErasurePreviewLine(
                self::ISSUES,
                'Tickets GitHub ouverts à partir de vos demandes',
                ErasureAction::Keep,
                $issues,
                'Le site ne retire pas un ticket GitHub : le mainteneur le modifie ou le supprime lui-même, sur '
                    . 'demande.'
            );
        }

        return new ErasurePreview($lines, [], $this->personalFiles($this->repository->archivesOf($tickets)));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        if (!$plan->covers(self::TICKETS)) {
            return new ErasureResult(0, 0);
        }
        $tickets = $this->ticketIds($subject);
        $archives = $this->repository->archivesOf($tickets);

        return new ErasureResult(
            $this->repository->deleteTickets($tickets, array_column($archives, 'id')),
            0,
            $this->personalFiles($archives)
        );
    }

    /** @return list<int> */
    private function ticketIds(PrivacySubject $subject): array
    {
        return $this->repository->ticketIdsOf(
            $subject->emailBlindIndexes($this->context->encryption, SupportPrivacyRepository::CONTACT_PURPOSE)
        );
    }

    /**
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}> $rows
     * @return list<PersonalFile>
     */
    private function personalFiles(array $rows): array
    {
        return array_map(static fn(array $row): PersonalFile => new PersonalFile(
            'Archive de diagnostic d\'une demande de support',
            $row['relative_path'],
            $row['encrypted'],
            $row['mime_type']
        ), $rows);
    }
}
