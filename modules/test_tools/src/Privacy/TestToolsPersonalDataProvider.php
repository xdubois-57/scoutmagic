<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\TestTools\Privacy;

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
use Modules\TestTools\Repository\TestToolsPrivacyRepository;

/**
 * What the mail sandbox of a test installation holds on a person, copied
 * and erased (docs/privacy/inventory.md, « test_tools »): every captured
 * message addressed to them is deleted, with its stored files.
 *
 * The copy lists the messages, not their files: a captured message is a
 * test artefact, and its full content is what the site sent — the person
 * received nothing, but the list says what would have reached them.
 */
final class TestToolsPersonalDataProvider implements PersonalDataProvider
{
    private const CAPTURED = 'captured_emails';

    private TestToolsPrivacyRepository $repository;

    public function __construct(private readonly TaskContext $context)
    {
        $this->repository = new TestToolsPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'test_tools';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([
            new PersonalDataBlock('Courriels de test retenus avant envoi', array_map(static fn(array $row): array => [
                'Date' => $row['captured_at'],
                'Objet' => $row['subject'],
                'Expéditeur' => $row['from'],
            ], $this->captured($subject))),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $emails = array_column($this->captured($subject), 'id');
        if ($emails === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::CAPTURED,
                'Courriels de test qui vous étaient adressés, retenus avant envoi, avec leurs pièces jointes',
                ErasureAction::Delete,
                count($emails)
            ),
        ], [], $this->personalFiles($this->repository->filesOf($emails)));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        if (!$plan->covers(self::CAPTURED)) {
            return new ErasureResult(0, 0);
        }
        $emails = array_column($this->captured($subject), 'id');
        $files = $this->repository->filesOf($emails);

        return new ErasureResult(
            $this->repository->delete($emails, array_column($files, 'id')),
            0,
            $this->personalFiles($files)
        );
    }

    /** @return list<array{id: int, captured_at: string, subject: string, from: string}> */
    private function captured(PrivacySubject $subject): array
    {
        return $this->repository->capturedFor(
            $subject->emailBlindIndexes($this->context->encryption, TestToolsPrivacyRepository::RECIPIENT_PURPOSE)
        );
    }

    /**
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}> $rows
     * @return list<PersonalFile>
     */
    private function personalFiles(array $rows): array
    {
        return array_map(static fn(array $row): PersonalFile => new PersonalFile(
            'Contenu d\'un courriel de test',
            $row['relative_path'],
            $row['encrypted'],
            $row['mime_type']
        ), $rows);
    }
}
