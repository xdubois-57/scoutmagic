<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\PrivacyPolicyDraftService;
use Core\View\RgpdDraftChangedException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The one draft of the privacy policy (issue #1756): every change names
 * the draft it replaces, and nothing here is ever public.
 */
#[Group('database')]
final class PrivacyPolicyDraftServiceTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
    }

    private function drafts(): PrivacyPolicyDraftService
    {
        return new PrivacyPolicyDraftService(new SettingService(new SettingRepository($this->pdo)));
    }

    public function testThereIsNoDraftAtFirst(): void
    {
        $this->assertNull($this->drafts()->current());
        $this->assertSame('', $this->drafts()->currentToken());
    }

    public function testASavedDraftIsSanitisedAndCountedInWords(): void
    {
        $stored = $this->drafts()->save('<p onclick="x()">Trois mots ici</p><script>alert(1)</script>', '', 7);

        $draft = $this->drafts()->current();
        $this->assertNotNull($draft);
        $this->assertSame('<p>Trois mots ici</p>', $draft['content']);
        $this->assertSame('<p>Trois mots ici</p>', $stored['content']);
        $this->assertSame($stored['token'], $draft['token']);
        $this->assertSame(3, $draft['words']);
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_EDIT, $draft['origin']);
    }

    /**
     * The same text saved twice in one second is still a new write: a
     * compare-and-swap whose new value equals the old one succeeds without
     * asking the database, and would hand back a token for a draft another
     * save had replaced meanwhile.
     */
    public function testEverySaveIsANewRevisionEvenForTheSameText(): void
    {
        $first = $this->drafts()->save('<p>Même texte</p>', '', 7);
        $second = $this->drafts()->save('<p>Même texte</p>', $first['token'], 7);

        $this->assertNotSame($first['token'], $second['token']);
        $this->assertSame($second['token'], $this->drafts()->currentToken());
    }

    public function testASaveSaysWhichOriginItStored(): void
    {
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_EDIT, $this->drafts()->save('<p>Un</p>', '', 7)['origin']);

        $this->assertTrue($this->drafts()->propose('<p>IA</p>', $this->drafts()->currentToken(), 7));
        $this->assertSame(
            PrivacyPolicyDraftService::ORIGIN_AI_EDITED,
            $this->drafts()->save('<p>Corrigé</p>', $this->drafts()->currentToken(), 7)['origin']
        );
    }

    public function testAnEmptyDraftIsRefusedAndNothingIsWritten(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->drafts()->save('<p>   </p>', '', 7);
        } finally {
            $this->assertNull($this->drafts()->current());
        }
    }

    public function testASaveNamingAnotherDraftIsRefused(): void
    {
        $first = $this->drafts()->save('<p>Un</p>', '', 7)['token'];
        $this->drafts()->save('<p>Deux</p>', $first, 7);

        $this->expectException(RgpdDraftChangedException::class);
        $this->drafts()->save('<p>Trois</p>', $first, 7);
    }

    public function testCorrectingAnAiDraftSaysSo(): void
    {
        $this->assertTrue($this->drafts()->propose('<p>Proposé</p>', '', null));
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_AI, $this->drafts()->current()['origin'] ?? null);

        $token = $this->drafts()->save('<p>Corrigé</p>', $this->drafts()->currentToken(), 7)['token'];
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_AI_EDITED, $this->drafts()->current()['origin'] ?? null);

        // And a correction of the correction stays one.
        $this->drafts()->save('<p>Recorrigé</p>', $token, 7);
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_AI_EDITED, $this->drafts()->current()['origin'] ?? null);
    }

    public function testAProposalAgainstAnotherDraftIsNotStored(): void
    {
        $this->drafts()->save('<p>À la main</p>', '', 7);

        $this->assertFalse($this->drafts()->propose('<p>Proposé</p>', '', null));
        $this->assertSame('<p>À la main</p>', $this->drafts()->current()['content'] ?? null);
    }

    public function testADraftIsConsumedOnceAndOnlyByItsOwnToken(): void
    {
        $first = $this->drafts()->save('<p>Un</p>', '', 7)['token'];
        $second = $this->drafts()->save('<p>Deux</p>', $first, 7)['token'];

        $this->assertFalse($this->drafts()->consume($first), 'An older draft is not the one stored.');
        $this->assertFalse($this->drafts()->consume(''), 'The empty token names no draft.');
        $this->assertTrue($this->drafts()->consume($second));
        $this->assertFalse($this->drafts()->consume($second), 'Consumed once.');
        $this->assertNull($this->drafts()->current());
    }

    /** A row nobody can read is no draft, rather than an error on the page. */
    public function testAnUnreadableRowIsNoDraft(): void
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(PrivacyPolicyDraftService::SETTING_KEY, '', 'text', 'x', 'x', null, null, null, false);
        $settings->setInternal(PrivacyPolicyDraftService::SETTING_KEY, '{pas du json');

        $this->assertNull($this->drafts()->current());
    }

    public function testOnlyAnUntouchedAiDraftIsArchivedAsTheAis(): void
    {
        $this->assertSame(PrivacyPolicyVersion::ORIGIN_AI, PrivacyPolicyDraftService::versionOrigin('ai'));
        $this->assertSame(PrivacyPolicyVersion::ORIGIN_EDIT, PrivacyPolicyDraftService::versionOrigin('ai_edited'));
        $this->assertSame(PrivacyPolicyVersion::ORIGIN_EDIT, PrivacyPolicyDraftService::versionOrigin('edit'));
    }

    public function testNothingPublicIsTouched(): void
    {
        $this->drafts()->save('<p>Un</p>', '', 7);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM editable_contents')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_policy_versions')->fetchColumn());
    }
}
