<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SosStaff\Privacy;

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
use Modules\SosStaff\Repository\SosPrivacyRepository;

/**
 * An animateur's duties on the SOS number, copied and erased
 * (docs/privacy/inventory.md, « sos_staff »): the duties are deleted, and
 * the module's default number stops pointing at them. The phone number
 * itself is the core's (`member_years`), erased with the record.
 */
final class SosStaffPersonalDataProvider implements PersonalDataProvider
{
    private const ASSIGNMENTS = 'oncall_assignments';
    private const DEFAULT_NUMBER = 'default_number';

    private SosPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new SosPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'sos_staff';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $members = $subject->memberIds();
        $blocks = [
            new PersonalDataBlock('Gardes du numéro d\'urgence', array_map(static fn(array $row): array => [
                'Date' => (string) $row['assignment_date'],
                'État' => $row['state'] === 'oncall' ? 'De garde' : 'Indisponible',
            ], $this->repository->assignmentsOf($members))),
        ];
        if ($this->repository->countDefaultNumberOf($members) > 0) {
            $blocks[] = new PersonalDataBlock('Numéro d\'urgence', [
                ['Numéro vers lequel les appels sont renvoyés par défaut' => 'le vôtre'],
            ]);
        }

        return new PersonalDataExport($blocks);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        if ($members === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::ASSIGNMENTS,
                'Jours de garde et d\'indisponibilité',
                ErasureAction::Delete,
                $this->repository->countAssignmentsOf($members)
            ),
            new ErasurePreviewLine(
                self::DEFAULT_NUMBER,
                'Numéro d\'urgence par défaut de l\'unité, qui ne renverra plus vers cette personne',
                ErasureAction::Anonymise,
                $this->repository->countDefaultNumberOf($members)
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();

        return new ErasureResult(
            $plan->covers(self::ASSIGNMENTS) ? $this->repository->deleteAssignmentsOf($members) : 0,
            $plan->covers(self::DEFAULT_NUMBER) ? $this->repository->forgetDefaultNumberOf($members) : 0
        );
    }
}
