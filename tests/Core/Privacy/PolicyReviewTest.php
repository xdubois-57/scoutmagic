<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PolicyReviewAttentionProvider;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * « Point d'attention quand les faits changent sous un texte modifié »
 * (chantier RGPD, IT-07, « Décidé »): the unit's text is never changed by
 * the site, so a change of what the site declares under it is told, as an
 * attention point, until the text is saved again or its review confirmed.
 * And « Réinitialiser » brings back the living notice.
 */
#[Group('database')]
final class PolicyReviewTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;
    private ?string $facts = 'a';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register(PrivacyPolicyService::IN_FORCE_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $this->settings->register(PrivacyPolicyService::REVIEWED_FACTS_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        AuthSession::login(1, 'super@example.org', 'superadmin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    public function testTheLivingNoticeIsNeverToReview(): void
    {
        $this->facts = 'b';

        $this->assertNull($this->policy()->reviewReason());
        $this->assertSame([], $this->provider()->collect(1));
        $this->assertFalse($this->policy()->markReviewed(), 'Nothing to confirm while the notice is in force.');
    }

    public function testASavedTextIsReviewedAgainstTheFactsOfItsSave(): void
    {
        $this->policy()->saveUnitText('<p>Notre texte.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);

        $this->assertNull($this->policy()->reviewReason());
        $this->assertSame([], $this->provider()->collect(1));
    }

    public function testFactsChangingUnderTheUnitsTextRaiseAPointAndLeaveTheTextAlone(): void
    {
        $this->policy()->saveUnitText('<p>Notre texte.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);
        $this->facts = 'b';

        $this->assertSame(PrivacyPolicyService::REVIEW_FACTS_CHANGED, $this->policy()->reviewReason());
        $points = $this->provider()->collect(1);
        $this->assertCount(1, $points);
        $this->assertSame('La politique de protection des données est à revoir', $points[0]->title);
        $this->assertSame('/config/rgpd', $points[0]->actionUrl);
        $this->assertStringContainsString('ne met jamais ce texte à jour', $points[0]->why);
        $this->assertSame('<p>Notre texte.</p>', $this->policy()->currentHtml(), 'The text is never changed by the site.');
    }

    public function testConfirmingTheReviewClearsThePointWithoutTouchingTheText(): void
    {
        $this->policy()->saveUnitText('<p>Notre texte.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);
        $this->facts = 'b';

        $this->assertTrue($this->policy()->markReviewed());

        $this->assertNull($this->policy()->reviewReason());
        $this->assertSame([], $this->provider()->collect(1));
        $this->assertSame('<p>Notre texte.</p>', $this->policy()->currentHtml());
        $this->assertSame(1, $this->versionCount(), 'Confirming archives nothing.');
    }

    /** A text kept from before IT-07 was saved against facts nobody noted. */
    public function testATextWithNoRecordedFactsIsToReview(): void
    {
        (new EditableContentRepository($this->pdo))->upsert(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '<p>Ancien.</p>', null, 1);

        $this->assertSame(PrivacyPolicyService::REVIEW_NOT_RECORDED, $this->policy()->reviewReason());
        $this->assertStringContainsString('relisez-le', $this->provider()->collect(1)[0]->why);
    }

    /** A module that could not answer would otherwise look like a change. */
    public function testUnreadableFactsAreNotAChange(): void
    {
        $this->policy()->saveUnitText('<p>Notre texte.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);
        $this->facts = null;

        $this->assertNull($this->policy()->reviewReason());
        $this->assertFalse($this->policy()->markReviewed());
    }

    /** Saved while a module could not answer: to reread once it can, and said so. */
    public function testATextSavedWhileTheFactsWereUnreadableIsToReviewOnceTheyAre(): void
    {
        $this->policy()->saveUnitText('<p>Premier.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);
        $this->facts = null;
        $this->policy()->saveUnitText('<p>Second.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);
        $this->assertNull($this->policy()->reviewReason(), 'Nothing to compare while they are unreadable.');

        $this->facts = 'a';

        $this->assertSame(
            PrivacyPolicyService::REVIEW_NOT_RECORDED,
            $this->policy()->reviewReason(),
            'The fingerprint of the first save must not pass for the one of the second.'
        );
        $this->assertStringContainsString('ne répondait pas', $this->provider()->collect(1)[0]->why);
        $this->assertTrue($this->policy()->markReviewed());
        $this->assertNull($this->policy()->reviewReason());
    }

    public function testResetBringsBackTheLivingNoticeAndClearsThePoint(): void
    {
        $this->policy()->saveUnitText('<p>Notre texte.</p>', PrivacyPolicyVersion::ORIGIN_EDIT, 1);
        $this->facts = 'b';

        $this->assertTrue($this->policy()->resetToNotice(1));

        $this->assertSame(['html' => '<h2>Notice</h2>', 'unitText' => false], $this->policy()->currentText());
        $this->assertSame([], $this->provider()->collect(1));
        $this->assertFalse($this->policy()->resetToNotice(1), 'Nothing left to reset.');
    }

    private function policy(): PrivacyPolicyService
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');
        $content->method('factsFingerprint')->willReturnCallback(
            fn (): ?string => $this->facts === null ? null : str_repeat($this->facts, 64)
        );
        $this->settings->clearCache();

        return new PrivacyPolicyService(
            $this->settings,
            new EditableContentService(new EditableContentRepository($this->pdo)),
            $content,
            new PrivacyPolicyVersionRepository($this->pdo),
            $this->createStub(PolicyAcknowledgementRepository::class)
        );
    }

    private function provider(): PolicyReviewAttentionProvider
    {
        return new PolicyReviewAttentionProvider($this->policy());
    }

    private function versionCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_policy_versions')->fetchColumn();
    }
}
