<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Social\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\ErasureAction;
use Core\Privacy\PrivacySubject;
use Modules\Social\Privacy\SocialPersonalDataProvider;
use Modules\Social\Privacy\SocialProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The social sharing's answer to the RGPD contract (chantier #1672,
 * IT-03). Neither author column has a foreign key: without the provider,
 * a deleted account's id would stay behind.
 */
#[Group('database')]
final class SocialPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('social', new SocialProcessingDeclarations(), new SocialPersonalDataProvider($this->context));
    }

    public function testOneAccountsPublicationsAreReturnedAndNotAnothers(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $this->publication(1, $chef, 'Camp d\'été', 'remote-1');
        $this->publication(2, $other, 'Week-end', 'remote-2');
        $this->communication($chef, 'Inscriptions ouvertes');
        $this->communication($other, 'Souper');

        $export = (new SocialPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef]));

        $this->assertSame(['Camp d\'été'], array_column(self::block($export, 'Publications sur les réseaux sociaux que vous avez envoyées')->records, 'Contenu'));
        $this->assertSame(['Inscriptions ouvertes'], array_column(self::block($export, 'Communications que vous avez rédigées')->records, 'Titre'));
    }

    public function testThePreviewCountsAndTheErasureUnlinksTheAuthor(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $this->publication(1, $chef, 'Camp d\'été', 'remote-1');
        $this->publication(2, $chef, 'Week-end', null);
        $this->publication(3, $other, 'Hike', 'remote-3');
        $this->communication($chef, 'Inscriptions ouvertes');
        $subject = new PrivacySubject([], [$chef]);
        $provider = new SocialPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(3, self::lineCount($preview, 'publication_authorship'));
        $this->assertSame(1, self::lineCount($preview, 'published_at_meta'));
        $this->assertSame(ErasureAction::Keep, self::previewLine($preview, 'published_at_meta')->action);

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([0, 3], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('social_publications', 'user_account_id = ?', [$chef]));
        $this->assertSame(0, $this->countWhere('social_communications', 'created_by = ?', [$chef]));
        $this->assertSame(3, $this->countWhere('social_publications', '1 = 1'), 'The history stays.');
        $this->assertSame(1, $this->countWhere('social_publications', 'user_account_id = ?', [$other]));
    }

    private function publication(int $sourceId, int $account, string $title, ?string $remoteId): void
    {
        $this->pdo->prepare(
            "INSERT INTO social_publications (source_kind, source_id, destination, status, remote_id, attempted_at, user_account_id, source_title)
             VALUES ('album', ?, 'facebook', ?, ?, NOW(), ?, ?)"
        )->execute([$sourceId, $remoteId !== null ? 'published' : 'failed', $remoteId, $account, $title]);
    }

    private function communication(int $account, string $title): void
    {
        $this->pdo->prepare('INSERT INTO social_communications (title, body, created_by, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())')
            ->execute([$title, 'Texte', $account]);
    }
}
