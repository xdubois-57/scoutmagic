<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Privacy;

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
use Modules\Retro\Repository\RetroPrivacyRepository;

/**
 * What the retrospectives hold on a person, copied and erased
 * (docs/privacy/inventory.md, « retro »).
 *
 * - **Boards the person created** stay for the participants, without their
 *   creator.
 * - **A closing notice** sent to one of the person's addresses stops: the
 *   address is removed from the board.
 * - **Comments and votes** are anonymous — a one-way voter hash, no
 *   account, no member — so there is nothing of the person to find. A
 *   comment may name somebody; that is not searchable and not counted.
 */
final class RetroPersonalDataProvider implements PersonalDataProvider
{
    private const BOARDS = 'board_authorship';
    private const NOTIFY = 'closing_notice_addresses';

    private RetroPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new RetroPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'retro';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([
            new PersonalDataBlock('Rétrospectives que vous avez créées', array_map(static fn(array $row): array => [
                'Rétrospective' => $row['title'],
                'Date' => $row['board_date'],
            ], $this->repository->boardsOf($subject->userAccountIds()))),
            new PersonalDataBlock('Rétrospectives qui vous préviennent à leur clôture', array_map(
                static fn(array $row): array => ['Rétrospective' => $row['title']],
                $this->repository->notifiedBoardsOf($subject->emailAddresses())
            )),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->userAccountIds() === [] && $subject->emailAddresses() === []) {
            return ErasurePreview::none();
        }

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::BOARDS,
                'Rétrospectives que vous avez créées : elles restent, sans votre nom',
                ErasureAction::Anonymise,
                count($this->repository->boardsOf($subject->userAccountIds()))
            ),
            new ErasurePreviewLine(
                self::NOTIFY,
                'Rétrospectives qui vous préviennent à leur clôture : l\'envoi s\'arrête',
                ErasureAction::Anonymise,
                count($this->repository->notifiedBoardsOf($subject->emailAddresses()))
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $anonymised = 0;
        if ($plan->covers(self::BOARDS)) {
            $anonymised += $this->repository->unlinkBoardsOf($subject->userAccountIds());
        }
        if ($plan->covers(self::NOTIFY)) {
            $anonymised += $this->repository->clearNotifyAddresses(
                array_column($this->repository->notifiedBoardsOf($subject->emailAddresses()), 'id')
            );
        }

        return new ErasureResult(0, $anonymised);
    }
}
