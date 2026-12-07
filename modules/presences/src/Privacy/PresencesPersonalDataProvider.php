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
    private const FAMILY_AUTHORSHIP = 'presence_family_authorship';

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
                array_map(
                    static fn(array $row): array => [
                        'Réunion (numéro dans l\'agenda)' => $row['event_id'],
                        'Excusé par la famille' => $row['excused'] ? 'oui' : 'non',
                        'Excusé le' => $row['excused_at'] ?? '',
                        'Mot pour le staff' => $row['comment'] ?? '',
                        'Écrit le' => $row['comment_at'] ?? '',
                    ],
                    $this->repository->familyNotesOf($subject->memberIds())
                )
            ),
            new PersonalDataBlock(
                'Absences signalées depuis ce compte',
                array_map(
                    static fn(array $row): array => [
                        'Réunion (numéro dans l\'agenda)' => $row['event_id'],
                        'Animé (numéro de membre)' => $row['member_id'],
                        'Excusé par ce compte le' => $row['excused_at'] ?? '',
                        'Mot écrit par ce compte' => $row['comment'] ?? '',
                        'Écrit le' => $row['comment_at'] ?? '',
                    ],
                    $this->repository->familyNotesWrittenBy($subject->userAccountIds())
                ),
                'Ce que ce compte a dit au staff au sujet d\'un animé : chaque partie n\'apparaît que si ce compte '
                    . 'en est l\'auteur.'
            ),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $lines = [];
        if ($subject->memberIds() !== []) {
            $lines[] = new ErasurePreviewLine(
                self::RECORDS,
                'Présences aux réunions et remarques du staff',
                ErasureAction::Delete,
                $this->repository->countRecordsOf($subject->memberIds())
            );
            $lines[] = new ErasurePreviewLine(
                self::FAMILY_NOTES,
                'Absences signalées par la famille et mots pour le staff',
                ErasureAction::Delete,
                $this->repository->countFamilyNotesOf($subject->memberIds())
            );
        }
        if ($subject->userAccountIds() !== []) {
            // The excuse and the word are about the child and stay theirs;
            // only the account named as their author goes.
            $lines[] = new ErasurePreviewLine(
                self::FAMILY_AUTHORSHIP,
                'Auteur des absences signalées et des mots pour le staff',
                ErasureAction::Anonymise,
                $this->repository->countFamilyNotesWrittenBy($subject->userAccountIds(), $subject->memberIds())
            );
        }

        return $lines === [] ? ErasurePreview::none() : new ErasurePreview($lines);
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

        $anonymised = 0;
        if ($plan->covers(self::FAMILY_AUTHORSHIP)) {
            $anonymised = $this->repository->forgetFamilyNoteAuthor($subject->userAccountIds(), $subject->memberIds());
        }

        return new ErasureResult($deleted, $anonymised);
    }
}
