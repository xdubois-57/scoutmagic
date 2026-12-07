<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Privacy;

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
use Modules\Presences\Repository\PresencePrivacyRepository;

/**
 * A member's presences, copied and erased (docs/privacy/inventory.md,
 * « presences »): every `presences_records` row under one of the
 * person's member ids is deleted, and so is every `presences_family_notes`
 * row — what the family said, copied in full since it is the family's own
 * word. The rows would go with the member by cascade anyway; deleting them
 * here is what lets the preview count them.
 *
 * The meeting is named by its number: its title and date are the
 * calendar module's, and a provider reads no other module's tables.
 */
final class PresencesPersonalDataProvider implements PersonalDataProvider
{
    private const RECORDS = 'presence_records';
    private const FAMILY_NOTES = 'presence_family_notes';

    private const STATUS_LABELS = [
        'present' => 'Présent',
        'excused' => 'Excusé',
        'absent' => 'Absent',
        'unset' => 'Non renseigné',
    ];

    private PresencePrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new PresencePrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'presences';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([
            new PersonalDataBlock(
                'Présences aux réunions',
                array_map(static fn(array $row): array => [
                    'Réunion (numéro dans l\'agenda)' => $row['event_id'],
                    'Présence' => self::STATUS_LABELS[$row['status']] ?? $row['status'],
                    'Remarque du staff' => $row['has_comment'] ? 'oui' : 'non',
                    'Enregistrée le' => $row['created_at'],
                    'Modifiée le' => $row['updated_at'],
                ], $this->repository->recordsOf($subject->memberIds())),
                'La remarque est écrite par un animateur et n\'est jamais montrée à la famille : son contenu n\'est '
                    . 'pas joint à cette copie, sa communication se décide lors de la demande d\'accès.'
            ),
            new PersonalDataBlock(
                'Absences signalées par la famille',
                array_map(static fn(array $row): array => [
                    'Réunion (numéro dans l\'agenda)' => $row['event_id'],
                    'Excusé par la famille' => $row['excused'] ? 'oui' : 'non',
                    'Excusé le' => $row['excused_at'] ?? '',
                    'Mot pour le staff' => $row['comment'] ?? '',
                    'Écrit le' => $row['comment_at'] ?? '',
                ], $this->repository->familyNotesOf($subject->memberIds()))
            ),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->memberIds() === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::RECORDS,
                'Présences aux réunions et remarques du staff',
                ErasureAction::Delete,
                $this->repository->countRecordsOf($subject->memberIds())
            ),
            new ErasurePreviewLine(
                self::FAMILY_NOTES,
                'Absences signalées par la famille et mots pour le staff',
                ErasureAction::Delete,
                $this->repository->countFamilyNotesOf($subject->memberIds())
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $deleted = 0;
        if ($plan->covers(self::RECORDS)) {
            $deleted += $this->repository->deleteRecordsOf($subject->memberIds());
        }
        if ($plan->covers(self::FAMILY_NOTES)) {
            $deleted += $this->repository->deleteFamilyNotesOf($subject->memberIds());
        }

        return new ErasureResult($deleted, 0);
    }
}
