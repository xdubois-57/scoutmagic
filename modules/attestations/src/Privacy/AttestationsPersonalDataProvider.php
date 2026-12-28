<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Privacy;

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
use Modules\Attestations\Repository\AttestationPrivacyRepository;
use Modules\Attestations\Value\AttestationCategory;
use Modules\Attestations\Value\DeliveryState;

/**
 * A member's certificate lines, copied and erased
 * (docs/privacy/inventory.md, « attestations »).
 *
 * **Why the lines are deleted here rather than left to their cascade.**
 * `attestation_batch_lines.file_id` points at `files` with no cascade, and
 * a matched line's file is owned by the member (`files.owner_member_id`):
 * the core deletes those file rows with the member, which the line would
 * block. So the lines go first, here; the files the member owns stay the
 * core's to delete and hand back, and a line's file the member does NOT
 * own (a line matched but never verified) is deleted here and handed back.
 *
 * The published certificate is a `member_documents` row, the core's.
 */
final class AttestationsPersonalDataProvider implements PersonalDataProvider
{
    private const LINES = 'certificate_lines';
    private const LINE_FILES = 'certificate_files';
    private const CANDIDACIES = 'certificate_candidacies';

    private AttestationPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new AttestationPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'attestations';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([
            new PersonalDataBlock('Attestations reçues de la fédération', array_map(static fn(array $row): array => [
                'Année scoute' => $row['year'],
                'Lot' => $row['batch'],
                'Type' => AttestationCategory::tryFrom($row['category'])?->label() ?? $row['category'],
                'Nom lu sur l\'attestation' => $row['read_name'],
                'Section citée par l\'attestation' => $row['section'],
                'Pages du fichier de la fédération' => $row['pages'],
                'Envoi par e-mail' => DeliveryState::tryFrom($row['delivery_state'])?->label()
                    ?? $row['delivery_state'],
                'Envoyée le' => $row['sent_at'],
            ], $this->repository->linesOf($subject->memberIds()))),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $members = $subject->memberIds();
        if ($members === []) {
            return ErasurePreview::none();
        }
        $files = $this->repository->unownedLineFilesOf($members);

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::LINES,
                'Lignes d\'attestation attribuées à la personne',
                ErasureAction::Delete,
                $this->repository->countLinesOf($members)
            ),
            new ErasurePreviewLine(
                self::LINE_FILES,
                'Fichiers d\'attestation qui ne sont pas encore sur la page du membre',
                ErasureAction::Delete,
                count($files)
            ),
            new ErasurePreviewLine(
                self::CANDIDACIES,
                'Mentions de la personne parmi les membres possibles d\'une attestation non attribuée',
                ErasureAction::Delete,
                $this->repository->countCandidaciesOf($members)
            ),
        ], [], self::files($files));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $members = $subject->memberIds();
        $files = $this->repository->unownedLineFilesOf($members);
        // Checked before the first delete: a line and the file it owns go
        // together. The files alone would fail on the lines still pointing
        // at them; the lines alone would leave their files on disk with
        // nothing leading back to them.
        if ($files !== [] && $plan->covers(self::LINES) !== $plan->covers(self::LINE_FILES)) {
            throw new \LogicException('Certificate lines and the files they own are erased together.');
        }
        $deleted = 0;

        if ($plan->covers(self::CANDIDACIES)) {
            $deleted += $this->repository->deleteCandidaciesOf($members);
        }
        if ($plan->covers(self::LINES)) {
            $deleted += $this->repository->deleteLinesOf($members);
        }
        if ($plan->covers(self::LINE_FILES)) {
            $deleted += $this->repository->deleteFileRows(array_column($files, 'id'));

            return new ErasureResult($deleted, 0, self::files($files));
        }

        return new ErasureResult($deleted, 0);
    }

    /**
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}> $rows
     * @return list<PersonalFile>
     */
    private static function files(array $rows): array
    {
        return array_map(
            static fn(array $row): PersonalFile => new PersonalFile(
                'Attestation',
                $row['relative_path'],
                $row['encrypted'],
                $row['mime_type']
            ),
            $rows
        );
    }
}
