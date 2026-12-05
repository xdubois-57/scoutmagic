<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Social\Privacy;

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
use Modules\Social\Repository\SocialPrivacyRepository;

/**
 * What the social module holds on a person, copied and erased
 * (docs/privacy/inventory.md, « social »).
 *
 * - **The history of what an account published, and the communications it
 *   wrote**, stay — they are the unit's — and lose their author. Neither
 *   column has a foreign key: without this, they would keep the id of an
 *   account that no longer exists.
 * - **What was published at Meta is not removed by the site**: the preview
 *   says so on a line of its own, rather than letting an erasure look
 *   complete.
 */
final class SocialPersonalDataProvider implements PersonalDataProvider
{
    private const AUTHORSHIP = 'publication_authorship';
    private const REMOTE = 'published_at_meta';

    private SocialPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new SocialPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'social';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        $accounts = $subject->userAccountIds();

        return new PersonalDataExport([
            new PersonalDataBlock('Publications sur les réseaux sociaux que vous avez envoyées', array_map(
                static fn(array $row): array => [
                    'Contenu' => $row['title'],
                    'Destination' => $row['destination'],
                    'État' => $row['status'],
                    'Publiée le' => $row['published_at'],
                    'Légende' => $row['caption'],
                ],
                $this->repository->publicationsOf($accounts)
            )),
            new PersonalDataBlock('Communications que vous avez rédigées', array_map(static fn(array $row): array => [
                'Titre' => $row['title'],
                'Texte' => $row['body'],
                'Créée le' => $row['created_at'],
            ], $this->repository->communicationsOf($accounts))),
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
                self::AUTHORSHIP,
                'Publications et communications que vous avez préparées : elles restent, sans votre nom',
                ErasureAction::Anonymise,
                $this->repository->countAuthoredOf($accounts)
            ),
            new ErasurePreviewLine(
                self::REMOTE,
                'Publications parues sur la page de l\'unité chez Meta (Facebook, Instagram)',
                ErasureAction::Keep,
                $this->repository->countPublishedOf($accounts),
                'Le site ne retire pas une publication déjà parue chez Meta : l\'unité la supprime elle-même, depuis '
                    . 'sa page, sur demande.'
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return new ErasureResult(
            0,
            $plan->covers(self::AUTHORSHIP) ? $this->repository->unlinkAuthoredOf($subject->userAccountIds()) : 0
        );
    }
}
