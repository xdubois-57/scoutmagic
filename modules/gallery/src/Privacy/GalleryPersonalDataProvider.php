<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Privacy;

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
use Modules\Gallery\Repository\GalleryPrivacyRepository;

/**
 * What the gallery holds on a person, copied and erased
 * (docs/privacy/inventory.md, « gallery », and section 5).
 *
 * - **Albums the person created stay** — they are the unit's — and lose
 *   their creator (`gallery_albums.created_by` → NULL). That column has no
 *   cascade, on purpose: it is what used to stop the core from deleting
 *   the account at all.
 * - **ZIP download traces** go.
 * - **Photos and videos** are not tied to anybody: nothing says who is on
 *   them. They are kept, and the preview says how one is removed — by hand,
 *   in the album, on request.
 */
final class GalleryPersonalDataProvider implements PersonalDataProvider
{
    private const ALBUMS = 'album_authorship';
    private const ZIP_DOWNLOADS = 'zip_downloads';
    private const MEDIA = 'photos_and_videos';

    private GalleryPrivacyRepository $repository;

    public function __construct(TaskContext $context)
    {
        $this->repository = new GalleryPrivacyRepository($context->connection->getPdo(), $context->encryption);
    }

    public function moduleId(): string
    {
        return 'gallery';
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([
            new PersonalDataBlock(
                'Albums que vous avez créés',
                array_map(static fn(array $row): array => [
                    'Album' => $row['title'],
                    'Date de l\'album' => $row['album_date'],
                    'Créé le' => $row['created_at'],
                ], $this->repository->albumsOf($subject->userAccountIds())),
                'Les albums et leurs photos sont ceux de l\'unité.'
            ),
        ]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        if ($subject->isEmpty()) {
            return ErasurePreview::none();
        }
        $accounts = $subject->userAccountIds();

        return new ErasurePreview([
            new ErasurePreviewLine(
                self::ALBUMS,
                'Albums que vous avez créés : ils restent, sans votre nom',
                ErasureAction::Anonymise,
                $this->repository->countAlbumsOf($accounts)
            ),
            new ErasurePreviewLine(
                self::ZIP_DOWNLOADS,
                'Traces de vos téléchargements d\'albums',
                ErasureAction::Delete,
                $this->repository->countZipDownloadsOf($accounts)
            ),
            new ErasurePreviewLine(
                self::MEDIA,
                'Photos et vidéos des activités où vous pourriez apparaître',
                ErasureAction::Keep,
                null,
                'Aucune photo n\'est rattachée à une personne : une photo se retire sur demande, à la main, dans '
                    . 'son album.'
            ),
        ]);
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        $accounts = $subject->userAccountIds();

        return new ErasureResult(
            $plan->covers(self::ZIP_DOWNLOADS) ? $this->repository->deleteZipDownloadsOf($accounts) : 0,
            $plan->covers(self::ALBUMS) ? $this->repository->unlinkAlbumsOf($accounts) : 0
        );
    }
}
