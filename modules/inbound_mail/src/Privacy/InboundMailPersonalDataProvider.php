<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Privacy;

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
use Modules\InboundMail\Repository\InboundMailPrivacyRepository;

/**
 * What the stored mail holds on a person, copied and erased
 * (docs/privacy/inventory.md, « inbound_mail »; D4 of the chantier).
 *
 * - **A message the person sent** is deleted, with its attachments, unless
 *   it is filed under a record the unit keeps (a rental contract, a camp's
 *   paperwork): then it follows that record, which another module answers
 *   for, and goes with it.
 * - **A message filed under a record another module deletes** for this
 *   person ({@see ErasureContext::deletedReferences()}) loses that filing;
 *   left filed nowhere, it is deleted whoever sent it — the promise is that
 *   the mail attached to a file goes with the file.
 * - **The sorting a manager did** (filing, dismissing, excluding) stays,
 *   without their account.
 *
 * Messages the unit sent TO the person are not found: their recipients are
 * one encrypted list with no index. They are purged with the record they
 * are filed under, or after the unsorted-mail retention.
 */
final class InboundMailPersonalDataProvider implements PersonalDataProvider
{
    private const MESSAGES = 'messages';
    private const KEPT = 'messages_kept_with_a_record';
    private const SORTING = 'sorting_actions';

    private const DIRECTIONS = ['received' => 'reçu', 'sent' => 'envoyé'];

    private InboundMailPrivacyRepository $repository;

    public function __construct(private readonly TaskContext $context)
    {
        $this->repository = new InboundMailPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'inbound_mail';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $messages = $this->repository->messagesFrom($this->senderIndexes($subject));
        $files = [];
        foreach ($this->repository->attachmentFilesOf($messages) as $file) {
            $files[] = new PersonalFile(
                'Pièce jointe d\'un courriel que vous avez envoyé',
                $file['relative_path'],
                $file['encrypted'],
                $file['mime_type']
            );
        }

        return new PersonalDataExport([
            new PersonalDataBlock('Courriels que vous avez envoyés à l\'unité', array_map(fn(array $row): array => [
                'Date' => $row['sent_at'],
                'Sens' => self::DIRECTIONS[$row['direction']] ?? $row['direction'],
                'Expéditeur' => $row['from_name'],
                'Objet' => $row['subject'],
                'Texte' => $row['body'],
            ], $this->repository->messages($messages))),
            new PersonalDataBlock('Courriels que vous avez classés', array_map(static fn(array $row): array => [
                'Dossier' => $row['consumer'] . ' ' . $row['reference'],
                'Classé le' => $row['created_at'],
            ], $this->repository->linksMadeBy($subject->userAccountIds()))),
        ], $files);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        [$deletable, $kept] = $this->sort($subject, $context);
        $accounts = $subject->userAccountIds();
        if ($deletable === [] && $kept === [] && $accounts === []) {
            return ErasurePreview::none();
        }

        $lines = [
            new ErasurePreviewLine(
                self::MESSAGES,
                'Courriels que vous avez envoyés, ou classés dans un dossier effacé, avec leurs pièces jointes',
                ErasureAction::Delete,
                count($deletable)
            ),
        ];
        if ($kept !== []) {
            $lines[] = new ErasurePreviewLine(
                self::KEPT,
                'Courriels que vous avez envoyés, classés dans un dossier que l\'unité garde',
                ErasureAction::Keep,
                count($kept),
                'Ils font partie d\'un dossier que l\'unité doit garder (une location, un camp) et sont supprimés avec '
                    . 'lui, à la fin de sa durée de conservation.'
            );
        }
        if ($accounts !== []) {
            $lines[] = new ErasurePreviewLine(
                self::SORTING,
                'Courriels que vous avez classés ou écartés : le classement reste, sans votre nom',
                ErasureAction::Anonymise,
                $this->repository->countSortingActionsOf($accounts)
            );
        }

        return new ErasurePreview($lines, [], $this->personalFiles($this->repository->releasableFilesOf($deletable)));
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $deleted = 0;
        $files = [];
        if ($plan->covers(self::MESSAGES)) {
            [$deletable] = $this->sort($subject, $context);
            $released = $this->repository->releasableFilesOf($deletable);
            $this->repository->forgetReferences($context->deletedReferences());
            $deleted = $this->repository->deleteMessages($deletable, array_column($released, 'id'));
            $files = $this->personalFiles($released);
        }

        return new ErasureResult(
            $deleted,
            $plan->covers(self::SORTING) ? $this->repository->unlinkSortingActionsOf($subject->userAccountIds()) : 0,
            $files
        );
    }

    /**
     * The messages this erasure deletes, and the person's own messages it
     * leaves with a record the unit keeps.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function sort(PrivacySubject $subject, ErasureContext $context): array
    {
        $own = $this->repository->messagesFrom($this->senderIndexes($subject));
        $filed = $this->repository->messagesFiledUnder($context->deletedReferences());
        $candidates = array_values(array_unique([...$own, ...$filed]));
        sort($candidates);
        $links = $this->repository->linksOf($candidates);
        $ownSet = array_fill_keys($own, true);

        $deletable = [];
        $kept = [];
        foreach ($candidates as $messageId) {
            $live = array_filter(
                $links[$messageId] ?? [],
                static fn(array $link): bool => !$context->isDeleted($link['consumer'], $link['reference'])
            );
            if ($live === []) {
                $deletable[] = $messageId;
            } elseif (isset($ownSet[$messageId])) {
                $kept[] = $messageId;
            }
        }

        return [$deletable, $kept];
    }

    /** @return list<string> */
    private function senderIndexes(PrivacySubject $subject): array
    {
        return $subject->emailBlindIndexes($this->context->encryption, InboundMailPrivacyRepository::SENDER_PURPOSE);
    }

    /**
     * @param list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}> $rows
     * @return list<PersonalFile>
     */
    private function personalFiles(array $rows): array
    {
        return array_map(static fn(array $row): PersonalFile => new PersonalFile(
            'Pièce jointe d\'un courriel',
            $row['relative_path'],
            $row['encrypted'],
            $row['mime_type']
        ), $rows);
    }
}
