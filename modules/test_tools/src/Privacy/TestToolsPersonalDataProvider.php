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
use Modules\TestTools\Repository\AllowedRecipientRepository;
use Modules\TestTools\Repository\TestToolsPrivacyRepository;

/**
 * What the mail sandbox of a test installation holds on a person, copied
 * and erased (docs/privacy/inventory.md, « test_tools »): every captured
 * message addressed to them is deleted, with its stored files.
 *
 * The copy lists the messages, not their files: a captured message is a
 * test artefact, and its full content is what the site sent — the person
 * received nothing, but the list says what would have reached them.
 *
 * An address of theirs on the allowed-recipient list (issue #1702) is
 * copied and removed too: once removed, mail to it is captured again
 * like everyone else's.
 */
final class TestToolsPersonalDataProvider implements PersonalDataProvider
{
    private const CAPTURED = 'captured_emails';
    private const ALLOWED = 'mail_capture_allowed_recipients';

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
            new PersonalDataBlock(
                'Adresses autorisées à recevoir les courriels de test',
                array_map(
                    static fn(array $row): array => ['Adresse' => $row['address'], 'Ajoutée le' => $row['created_at']],
                    $this->allowed($subject)
                )
            ),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        $emails = array_column($this->captured($subject), 'id');
        $allowed = $this->allowed($subject);
        if ($emails === [] && $allowed === []) {
            return ErasurePreview::none();
        }

        $lines = [];
        if ($emails !== []) {
            $lines[] = new ErasurePreviewLine(
                self::CAPTURED,
                'Courriels de test qui vous étaient adressés, retenus avant envoi, avec leurs pièces jointes',
                ErasureAction::Delete,
                count($emails)
            );
        }
        if ($allowed !== []) {
            $lines[] = new ErasurePreviewLine(
                self::ALLOWED,
                'Votre adresse dans la liste des destinataires autorisés à recevoir les courriels de test',
                ErasureAction::Delete,
                count($allowed)
            );
        }

        return new ErasurePreview($lines, [], $this->personalFiles($this->repository->filesOf($emails)));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $deleted = 0;
        if ($plan->covers(self::ALLOWED)) {
            $deleted += $this->repository->deleteAllowedRecipients(array_column($this->allowed($subject), 'id'));
        }
        if (!$plan->covers(self::CAPTURED)) {
            return new ErasureResult($deleted, 0);
        }
        $emails = array_column($this->captured($subject), 'id');
        $files = $this->repository->filesOf($emails);

        return new ErasureResult(
            $deleted + $this->repository->delete($emails, array_column($files, 'id')),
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

    /** @return list<array{id: int, address: string, created_at: string}> */
    private function allowed(PrivacySubject $subject): array
    {
        return $this->repository->allowedRecipientsFor(
            $subject->emailBlindIndexes($this->context->encryption, AllowedRecipientRepository::BLIND_INDEX_PURPOSE)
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
