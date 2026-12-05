<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\News\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Core\Security\EncryptionService;
use Modules\News\Privacy\NewsPersonalDataProvider;
use Modules\News\Privacy\NewsProcessingDeclarations;
use Modules\News\Repository\ArticleRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The news module's answer to the RGPD contract (chantier #1672, IT-03).
 * `news_articles.created_by` had no cascade and was NOT NULL: an author's
 * account could not be deleted at all. It is nullable now, the provider
 * lets go of the author, and the unit's article survives with no author.
 */
#[Group('database')]
final class NewsPrivacyTest extends ModulePrivacyTestCase
{
    private int $staff;

    private int $articleId;

    private int $formId;

    private int $fieldId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = $this->account('chef@example.org');
        $this->articleId = $this->article($this->staff, 'Souper de la Toussaint');
        $this->pdo->prepare("INSERT INTO news_forms (news_article_id, digest_email) VALUES (?, 'Chef@Example.org')")
            ->execute([$this->articleId]);
        $this->formId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO news_form_fields (form_id, sort_order, field_type, label, capacity_max, capacity_used)
             VALUES (?, 1, 'number', 'Couverts', 50, 0)"
        )->execute([$this->formId]);
        $this->fieldId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('news', new NewsProcessingDeclarations(), new NewsPersonalDataProvider($this->context));
    }

    public function testOnePersonsResponsesArticlesAndDigestsAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $this->response('parent-lea@example.org', null, $this->memberYear($lea), '4');
        $this->response('autre@example.org', null, null, '2');

        $member = (new NewsPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));
        $records = self::block($member, 'Réponses aux formulaires des actualités')->records;
        $this->assertCount(1, $records);
        $this->assertSame('parent-lea@example.org', $records[0]['Adresse de contact']);
        $this->assertSame('Couverts : 4', $records[0]['Réponses']);
        $this->assertSame('Souper de la Toussaint', $records[0]['Actualité']);

        $chef = (new NewsPersonalDataProvider($this->context))->export(new PrivacySubject([], [$this->staff], ['chef@example.org']));
        $this->assertSame(['Souper de la Toussaint'], array_column(self::block($chef, 'Actualités que vous avez écrites')->records, 'Titre'));
        $this->assertCount(1, self::block($chef, 'Formulaires dont le résumé quotidien vous est envoyé')->records);

        $nobody = (new NewsPersonalDataProvider($this->context))->export(new PrivacySubject([], [], ['inconnu@example.org']));
        $this->assertTrue($nobody->isEmpty());
    }

    public function testThePreviewCountsByAccountMemberAndAddressAndTheErasureGivesThePlacesBack(): void
    {
        $lea = $this->member('DESK-1');
        $parent = $this->account('parent@example.org');
        $this->response('parent@example.org', $parent, $this->memberYear($lea), '4');
        $this->response('Parent@Example.org', null, null, '1');
        $this->response('autre@example.org', null, null, '2');
        $this->pdo->exec('UPDATE news_form_fields SET capacity_used = 7');
        $subject = new PrivacySubject([$lea], [$parent], ['parent@example.org']);
        $provider = new NewsPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'form_responses'), 'One response found three ways counts once.');
        $this->assertSame(0, self::lineCount($preview, 'article_authorship'));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(2, $result->deleted);
        $this->assertSame(1, $this->countWhere('news_form_responses', 'form_id = ?', [$this->formId]));
        $this->assertSame(1, $this->countWhere('news_form_response_values', '1 = 1'));
        $this->assertSame(
            '2.00',
            (string) $this->pdo->query("SELECT capacity_used FROM news_form_fields WHERE id = {$this->fieldId}")->fetchColumn(),
            'The places of the erased responses go back to the pool.'
        );
    }

    public function testAnAuthorsAccountCanBeErasedAndTheArticleStaysWithoutAuthor(): void
    {
        $other = $this->article($this->account('autre-chef@example.org'), 'Camp d\'été');
        $subject = new PrivacySubject([], [$this->staff], ['chef@example.org']);
        $provider = new NewsPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'article_authorship'));
        $this->assertSame(1, self::lineCount($preview, 'form_digest_addresses'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame(2, $result->anonymised);
        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$this->staff]), 'The author\'s account is gone.');
        $article = (new ArticleRepository($this->pdo))->findById($this->articleId);
        $this->assertNotNull($article, 'The unit\'s article survives its author.');
        $this->assertNull($article->createdBy);
        $this->assertSame(0, $this->countWhere('news_forms', 'digest_email IS NOT NULL'));
        $this->assertSame(1, $this->countWhere('news_articles', 'id = ? AND created_by IS NOT NULL', [$other]));
    }

    /**
     * Maintainer decision of 5 December 2026: found by the family address
     * alone, a response sent for a brother is his — listed, and kept.
     */
    public function testAResponseForASiblingFoundByTheFamilyAddressIsListedToCheckAndKept(): void
    {
        $lea = $this->member('DESK-1');
        $hugo = $this->member('DESK-3', 'Dupont', 'Hugo');
        $this->response('famille@example.org', null, $this->memberYear($lea), '1');
        $this->response('famille@example.org', null, $this->memberYear($hugo), '1');
        $subject = new PrivacySubject([$lea], [], ['famille@example.org']);
        $provider = new NewsPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'form_responses'));
        $this->assertSame(1, self::lineCount($preview, 'form_responses_on_shared_address'));
        $this->assertTrue(self::previewLine($preview, 'form_responses_on_shared_address')->isToCheckByHand());

        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $this->countWhere('news_form_responses', 'member_year_id = ?', [$this->memberYear($hugo)]));
        $this->assertSame(0, $this->countWhere('news_form_responses', 'member_year_id = ?', [$this->memberYear($lea)]));
    }

    private function article(int $authorId, string $title): int
    {
        $this->pdo->prepare("INSERT INTO news_articles (title, created_by, has_form) VALUES (?, ?, 1)")
            ->execute([$title, $authorId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function response(string $email, ?int $accountId, ?int $memberYearId, string $seats): void
    {
        $normalized = EncryptionService::normalizeEmailForIndex($email);
        $this->pdo->prepare(
            'INSERT INTO news_form_responses (form_id, user_account_id, member_year_id, contact_email, contact_email_blind_index)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $this->formId,
            $accountId,
            $memberYearId,
            $this->encryption->encrypt($normalized, 'news_form_responses.contact_email'),
            $this->encryption->blindIndex($normalized, 'news_contact_email'),
        ]);
        $this->pdo->prepare('INSERT INTO news_form_response_values (response_id, field_id, value) VALUES (?, ?, ?)')
            ->execute([(int) $this->pdo->lastInsertId(), $this->fieldId, $this->encryption->encrypt($seats, 'news_form_response_values.value')]);
    }
}
