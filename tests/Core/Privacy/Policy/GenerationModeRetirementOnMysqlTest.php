<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Policy;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\RgpdConfigController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Module\ModuleManager;
use Core\Privacy\Policy\GenerationModeRetirement;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PolicyArchive;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyDraftService;
use Core\Privacy\PrivacyPolicyService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\View\EditableContentForbiddenException;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use Core\View\RgpdGenerationRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The upgrade from the three generation modes to one document (chantier
 * RGPD #1672, IT-07), and the writes that replaced them, on the engine
 * production runs: the move decides on a unique index
 * (EditableContentRepository::insertIfAbsent()), the reserved key on the
 * collation of `content_key`, and the AI draft's publication on a compare-and-swap
 * whose answer is `rowCount()`.
 *
 * What must hold: an installation in `default` keeps showing the living
 * notice; a `custom` or `ai` text survives untouched — same bytes, same
 * date, same author — and is archived with the origin its mode named.
 */
#[Group('database')]
final class GenerationModeRetirementOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const NOTICE = '<h2>Protection des données</h2><p>La notice vivante.</p>';

    private \PDO $pdo;
    private EditableContentRepository $contents;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->contents = new EditableContentRepository($this->pdo);
        // Declared before the retirement runs, as public/index.php does.
        $this->settings();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testThisEngineIsTheProductionOne(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /**
     * A `default` installation's `rgpd.text` was never published — the old
     * page wrote a copy of the default content there at every switch — and
     * must not become so: the living notice stays in force.
     *
     * @return array<string, array{?string, string}>
     */
    public static function installationsOnTheNotice(): array
    {
        return [
            'default, with a copy left over' => ['default', '<p>Ancienne notice de 32 500 mots</p>'],
            'default, nothing stored' => ['default', ''],
            'custom, nothing stored' => ['custom', ''],
            'ai, a blank text' => ['ai', '   '],
            'a fresh installation' => [null, ''],
            'an unknown value' => ['bogus', '<p>Texte</p>'],
        ];
    }

    #[DataProvider('installationsOnTheNotice')]
    public function testAnInstallationOnTheNoticeKeepsTheLivingNotice(?string $mode, string $legacy): void
    {
        if ($legacy !== '') {
            $this->contents->upsert('rgpd.text', 'rich_text', $legacy, null, $this->account());
        }

        $outcome = $this->retirement()->run($mode);

        $this->assertSame(GenerationModeRetirement::OUTCOME_NOTICE, $outcome);
        $this->assertNull($this->contents->findByKey('rgpd.text'), 'The old key goes in every case.');
        $this->assertSame('', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null);
        $this->assertSame(['html' => self::NOTICE, 'unitText' => false], $this->policy()->currentText());
        $this->assertSame(0, $this->rows('privacy_policy_versions'), 'Nothing archived: the notice is, on its first reading.');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function installationsWithTheirOwnText(): array
    {
        return [
            'custom' => ['custom', PrivacyPolicyVersion::ORIGIN_EDIT],
            'ai' => ['ai', PrivacyPolicyVersion::ORIGIN_AI],
        ];
    }

    #[DataProvider('installationsWithTheirOwnText')]
    public function testAStoredTextSurvivesUntouchedAndIsArchivedWithItsHonestOrigin(string $mode, string $origin): void
    {
        $author = $this->account();
        $text = "<h2>Notre politique</h2>\n<p>Texte de l'unité, écrit en 2025 — avec ses espaces.  </p>";
        $this->contents->upsert('rgpd.text', 'rich_text', $text, null, $author);
        $before = $this->contents->findByKey('rgpd.text');

        $outcome = $this->retirement()->run($mode);

        $this->assertSame(GenerationModeRetirement::OUTCOME_UNIT_TEXT, $outcome);
        $moved = $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY);
        $this->assertNotNull($moved);
        $this->assertSame($text, $moved['content_value'], 'Byte for byte.');
        $this->assertSame($before['modified_at'] ?? null, $moved['modified_at']);
        $this->assertSame($author, (int) $moved['modified_by']);
        $this->assertNull($this->contents->findByKey('rgpd.text'));

        $version = PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf($text));
        $this->assertSame([$version], $this->versions());
        $this->assertEquals([['version' => $version, 'origin' => $origin]], $this->journalContexts('privacy_policy_version_created'));
        $this->assertSame(['html' => $text, 'unitText' => true], $this->policy()->currentText());
        $this->assertSame($version, $this->policy()->current()->version, 'Found, not archived again.');
        $this->assertCount(1, $this->journalContexts('privacy_policy_version_created'));
    }

    /**
     * The move runs at the first request after the upgrade, and a superadmin
     * may save a text on the new page at that very moment: whatever the new
     * key already holds wins, and the old text is never published again.
     */
    public function testANewerTextWinsOverTheMove(): void
    {
        $this->contents->upsert('rgpd.text', 'rich_text', '<p>Ancien texte</p>', null, $this->account());
        $this->assertTrue($this->contents->insertIfAbsent(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '', null, null));
        $superadmin = $this->account();
        AuthSession::login($superadmin, 'super@example.org', 'superadmin');
        $this->policy()->saveUnitText('<p>Plus récent</p>', PrivacyPolicyVersion::ORIGIN_EDIT, $superadmin);

        $outcome = $this->retirement()->run('custom');

        $this->assertSame(GenerationModeRetirement::OUTCOME_UNIT_TEXT, $outcome);
        $this->assertSame('<p>Plus récent</p>', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null);
        $this->assertNull($this->contents->findByKey('rgpd.text'));
        $this->assertSame(
            [PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf('<p>Plus récent</p>'))],
            $this->versions(),
            'The old text, never in force again, is not archived.'
        );
    }

    /**
     * Before IT-07 `privacy.policy_text` was not reserved: an `admin` could
     * create it through the generic editor, and it had no effect. Found by
     * the retirement — under the key's own spelling or one the collation
     * equates with it —, it is no save of the policy and is never published
     * (review of #1715): the text the installation's mode named takes its
     * place, under the key's own spelling.
     *
     * @return array<string, array{string, ?string, string}>
     */
    public static function rowsLeftBeforeTheUpgrade(): array
    {
        return [
            'default, the exact key' => [PrivacyPolicyService::STORED_TEXT_KEY, 'default', ''],
            'default, an accented key' => ['prívacy.policy_text', 'default', ''],
            'default, a fullwidth letter' => ["\u{FF50}rivacy.policy_text", 'default', ''],
            'default, a trailing space' => [PrivacyPolicyService::STORED_TEXT_KEY . ' ', 'default', ''],
            'a fresh installation, a cased key' => ['Privacy.Policy_Text', null, ''],
            'custom, the exact key' => [PrivacyPolicyService::STORED_TEXT_KEY, 'custom', '<p>Le texte de l\'unité.</p>'],
            'ai, an accented key' => ['prívacy.policy_text', 'ai', '<p>Le texte de l\'unité.</p>'],
        ];
    }

    #[DataProvider('rowsLeftBeforeTheUpgrade')]
    public function testARowLeftBeforeTheUpgradeIsNeverPublished(string $key, ?string $mode, string $legacy): void
    {
        $admin = $this->account();
        $this->contents->upsert($key, 'rich_text', '<p>Politique d\'un admin</p>', null, $admin);
        if ($legacy !== '') {
            $this->contents->upsert('rgpd.text', 'rich_text', $legacy, null, $this->account());
        }

        $this->retirement()->run($mode);
        $this->retirement()->run($mode);

        $row = $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY);
        $this->assertSame(
            [PrivacyPolicyService::STORED_TEXT_KEY, $legacy],
            [$row['content_key'] ?? null, $row['content_value'] ?? null],
            'The legacy text, or nothing, under the key\'s own spelling.'
        );
        $this->assertSame(1, $this->rows('editable_contents'));
        $this->assertSame(
            $legacy === '' ? ['html' => self::NOTICE, 'unitText' => false] : ['html' => $legacy, 'unitText' => true],
            $this->policy()->currentText()
        );
        $this->assertNotContains(
            PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf('<p>Politique d\'un admin</p>')),
            $this->versions()
        );
    }

    /**
     * A superadmin's save between two passes is archived by its own
     * transaction, and the late pass keeps it.
     */
    public function testASaveBetweenTwoPassesIsKept(): void
    {
        $this->contents->upsert(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '<p>Politique d\'un admin</p>', null, $this->account());
        $this->retirement()->run('default');
        $superadmin = $this->account();
        AuthSession::login($superadmin, 'super@example.org', 'superadmin');
        $this->policy()->saveUnitText('<p>Enregistré par un superadmin</p>', PrivacyPolicyVersion::ORIGIN_EDIT, $superadmin);

        $this->retirement()->run('default');

        $this->assertSame(
            ['html' => '<p>Enregistré par un superadmin</p>', 'unitText' => true],
            $this->policy()->currentText()
        );
    }

    /**
     * Why « Paramètres par défaut » keeps the marker
     * (ResetSettingsHandler::KEPT_ON_RESET): the reset empties the version
     * in force, and a second pass after it — the old mode long deleted —
     * takes the unit's published text for a row it does not recognise.
     */
    public function testARerunAfterASettingsResetWouldEmptyTheUnitsPublishedText(): void
    {
        $this->retirement()->run('default');
        $superadmin = $this->account();
        AuthSession::login($superadmin, 'super@example.org', 'superadmin');
        $this->policy()->saveUnitText('<p>Politique de l\'unité</p>', PrivacyPolicyVersion::ORIGIN_EDIT, $superadmin);

        (new SettingRepository($this->pdo))->resetAllToDefaults();
        $this->retirement()->run(null);

        $this->assertSame(['html' => self::NOTICE, 'unitText' => false], $this->policy()->currentText());
    }

    /** An older version, archived before the upgrade and copied into the row, is nobody's save. */
    public function testAnOldArchivedVersionLeftInTheRowIsNotPublishedAgain(): void
    {
        $superadmin = $this->account();
        AuthSession::login($superadmin, 'super@example.org', 'superadmin');
        $this->policy()->saveUnitText('<p>Ancienne version</p>', PrivacyPolicyVersion::ORIGIN_EDIT, $superadmin);
        $this->policy()->saveUnitText('<p>Version suivante</p>', PrivacyPolicyVersion::ORIGIN_EDIT, $superadmin);
        $this->contents->upsert(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '<p>Ancienne version</p>', null, $this->account());

        $this->retirement()->run('default');

        $this->assertSame(['html' => self::NOTICE, 'unitText' => false], $this->policy()->currentText());
    }

    /**
     * The conditional rewrite compares the text as bytes: a text written
     * meanwhile that differs from the one read only by case or accents —
     * which the collation of `content_value` calls equal — is not replaced.
     */
    public function testTheConditionalRewriteYieldsToATextDifferingOnlyByCaseOrAccents(): void
    {
        $this->contents->upsert(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '<p>ÉTÉ</p>', null, $this->account());
        $equal = $this->pdo->prepare('SELECT COUNT(*) FROM editable_contents WHERE content_value = ?');
        $equal->execute(['<p>ete</p>']);
        $this->assertSame(1, (int) $equal->fetchColumn(), 'Premise: the collation calls them equal.');

        $this->assertFalse($this->contents->replaceIfUnchanged(PrivacyPolicyService::STORED_TEXT_KEY, '<p>ete</p>', '', null, null));
        $this->assertSame('<p>ÉTÉ</p>', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null);
        $this->assertTrue($this->contents->replaceIfUnchanged(PrivacyPolicyService::STORED_TEXT_KEY, '<p>ÉTÉ</p>', '', null, null));
        $this->assertSame('', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null);
    }

    /**
     * The AI's last outcome before IT-07 was stored unsanitised — the old
     * runner only removed the document's wrapper — and was the text it had
     * just published: it is never offered as a draft (review of #1715).
     */
    public function testAnAiOutcomeStoredBeforeTheUpgradeIsNoDraft(): void
    {
        $settings = $this->settings();
        $settings->register(RgpdGenerationRunner::OUTCOME_SETTING_KEY, '', 'text', 'x', 'x', null, null, null, false);
        $settings->setInternal(
            RgpdGenerationRunner::OUTCOME_SETTING_KEY,
            (string) json_encode(['status' => 'done', 'content' => '<p onclick="x()">Ancienne génération</p>'])
        );
        $runner = new RgpdGenerationRunner(
            fn (): RgpdContentService => $this->content(),
            $settings,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            new PrivacyPolicyDraftService($settings)
        );

        $this->retirement()->run('ai');

        $settings->clearCache();
        // Since issue #1756 a draft is its own row, never an old outcome.
        $this->assertNull((new PrivacyPolicyDraftService($settings))->current());
        $this->assertSame('idle', $runner->status()['status']);
    }

    /** Interrupted or run twice, it finds what it already did. */
    public function testRunningTwiceChangesNothingMore(): void
    {
        $this->contents->upsert('rgpd.text', 'rich_text', '<p>Notre texte</p>', null, $this->account());
        $this->retirement()->run('ai');

        $this->assertSame(GenerationModeRetirement::OUTCOME_UNIT_TEXT, $this->retirement()->run('ai'));

        $this->assertCount(1, $this->versions());
        $this->assertCount(1, $this->journalContexts('privacy_policy_version_created'));
        $this->assertSame('<p>Notre texte</p>', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null);
    }

    /**
     * After the move the policy's row always exists, so the generic editing
     * endpoints — `admin` — are refused it whatever spelling the collation
     * equates with its key: case, trailing spaces, an accent. A superadmin
     * still writes it.
     *
     * @return array<string, array{string}>
     */
    public static function spellingsOfTheReservedKey(): array
    {
        return [
            'exact' => [PrivacyPolicyService::STORED_TEXT_KEY],
            'case' => ['Privacy.Policy_Text'],
            'trailing spaces' => [PrivacyPolicyService::STORED_TEXT_KEY . '   '],
            'an accent' => ['privacy.pólicy_text'],
            'the old key' => ['rgpd.text'],
        ];
    }

    /**
     * The row the policy reads may be stored under a spelling the collation
     * merely equates with its key — an empty row an `admin` created before
     * the key was reserved, which the retirement keeps since it publishes
     * nothing. Written through that very spelling, or another one, it is
     * still the policy's row, and still refused (review of #1715).
     *
     * @return array<string, array{string}>
     */
    public static function spellingsOfAnAliasedRow(): array
    {
        return [
            'the stored spelling' => ['prívacy.policy_text'],
            'the key itself' => [PrivacyPolicyService::STORED_TEXT_KEY],
            'another accent' => ['privacy.pólicy_text'],
            'case' => ['PRIVACY.policy_text'],
            'a trailing space' => [PrivacyPolicyService::STORED_TEXT_KEY . ' '],
            'a fullwidth letter' => ["\u{FF50}rivacy.policy_text"],
        ];
    }

    /**
     * An empty row left under an alias publishes nothing and is kept, but
     * the retirement gives it the key's own spelling (review of #1715).
     *
     * @return array<string, array{string}>
     */
    public static function aliasesOfTheKey(): array
    {
        return [
            'an accent' => ['prívacy.policy_text'],
            'case' => ['Privacy.Policy_Text'],
            'a fullwidth letter' => ["\u{FF50}rivacy.policy_text"],
        ];
    }

    #[DataProvider('aliasesOfTheKey')]
    public function testAnEmptyRowUnderAnAliasEndsUnderTheKeysOwnSpelling(string $alias): void
    {
        $this->contents->upsert($alias, 'rich_text', '', null, $this->account());
        $this->assertSame($alias, $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_key'] ?? null, 'Premise: the collation equates them.');

        $this->retirement()->run('default');

        $this->assertSame(PrivacyPolicyService::STORED_TEXT_KEY, $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_key'] ?? null);
        $this->assertSame(1, $this->rows('editable_contents'));
    }

    /** An empty row left before the upgrade must not cost the unit its text. */
    public function testAnEmptyRowLeftBeforeTheUpgradeDoesNotLoseTheUnitsText(): void
    {
        $this->contents->upsert(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '', null, $this->account());
        $this->contents->upsert(GenerationModeRetirement::LEGACY_TEXT_KEY, 'rich_text', '<p>Texte de l\'unité</p>', null, $this->account());

        $this->assertSame(GenerationModeRetirement::OUTCOME_UNIT_TEXT, $this->retirement()->run('custom'));

        $this->assertSame(
            '<p>Texte de l\'unité</p>',
            $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null
        );
        $this->assertCount(1, $this->versions(), 'The moved text is archived.');
    }

    #[DataProvider('spellingsOfAnAliasedRow')]
    public function testTheGenericEditorCannotWriteThePolicyStoredUnderAnAlias(string $key): void
    {
        // Not through the retirement, which gives the row its own spelling
        // (below): the service decides by the row whatever spelling holds it.
        $this->contents->upsert('prívacy.policy_text', 'rich_text', '', null, $this->account());
        $this->assertSame('prívacy.policy_text', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_key'] ?? null);
        AuthSession::login(1, 'admin@example.org', 'admin');

        $service = new EditableContentService($this->contents);
        $this->assertSame('superadmin', $service->roleMinToWrite($key));
        try {
            $service->set($key, '<p>Politique d\'un admin</p>', 'rich_text', $this->account());
            $this->fail('An admin wrote the published privacy policy.');
        } catch (EditableContentForbiddenException) {
            // Refused.
        }

        $this->assertSame(['html' => self::NOTICE, 'unitText' => false], $this->policy()->currentText());
    }

    /** A key that is no alias of a reserved one stays the endpoint's to decide. */
    public function testAnOrdinaryKeyIsNotReserved(): void
    {
        $this->retirement()->run('default');
        $this->contents->upsert('home.intro', 'rich_text', '<p>Bienvenue</p>', null, $this->account());

        $service = new EditableContentService($this->contents);
        $this->assertNull($service->roleMinToWrite('home.intro'));
        $this->assertNull($service->roleMinToWrite('home.nothing_yet'));
    }

    #[DataProvider('spellingsOfTheReservedKey')]
    public function testTheGenericEditorCannotWriteThePolicy(string $key): void
    {
        $this->retirement()->run('default');
        AuthSession::login(1, 'admin@example.org', 'admin');

        $service = new EditableContentService($this->contents);
        $this->assertSame('superadmin', $service->roleMinToWrite($key));
        try {
            $service->set($key, '<p>Politique d\'un admin</p>', 'rich_text', $this->account());
            $this->fail('An admin wrote the published privacy policy.');
        } catch (EditableContentForbiddenException) {
            // Refused.
        }

        $this->assertSame(['html' => self::NOTICE, 'unitText' => false], $this->policy()->currentText());
        $this->assertSame(1, $this->rows('editable_contents'));
    }

    /**
     * « Publier » on an AI draft, end to end: the draft becomes the unit's
     * text, archived as `ai`, and is consumed in the same transaction — so
     * the same draft cannot be published twice.
     */
    public function testPublishingTheAiDraftPublishesItOnceWithTheAiOrigin(): void
    {
        $this->retirement()->run('default');
        $superadmin = $this->account();
        AuthSession::login($superadmin, 'super@example.org', 'superadmin');
        $settings = $this->settings();
        $content = $this->content();
        $content->method('generateWithAi')->willReturn('<h2>Politique</h2><p>Proposée par l\'IA.</p>');
        $drafts = new PrivacyPolicyDraftService($settings);
        $runner = new RgpdGenerationRunner(
            static fn (): RgpdContentService => $content,
            $settings,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            $drafts
        );
        $runner->runInBackground('', $superadmin);
        $draft = $drafts->current();
        $this->assertNotNull($draft);
        $controller = new RgpdConfigController(
            new Environment(new ArrayLoader([])),
            $content,
            $settings,
            $this->createStub(ModuleManager::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->policy($settings),
            $drafts,
            $runner
        );

        $first = $controller->publishDraft($this->form($draft['token']), []);
        $second = $controller->publishDraft($this->form($draft['token']), []);

        $this->assertSame(302, $first->getStatusCode());
        $this->assertSame(302, $second->getStatusCode());
        $this->assertSame(
            ['html' => '<h2>Politique</h2><p>Proposée par l\'IA.</p>', 'unitText' => true],
            $this->policy()->currentText()
        );
        $version = PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf('<h2>Politique</h2><p>Proposée par l\'IA.</p>'));
        $this->assertSame([$version], $this->versions());
        $this->assertEquals([['version' => $version, 'origin' => 'ai']], $this->journalContexts('privacy_policy_version_created'));
        $this->assertCount(1, $this->journalContexts('rgpd_content_updated'), 'Published once.');
        $this->assertNull($drafts->current());
    }

    // ── Fixtures ───────────────────────────────────────────────────────

    private function retirement(): GenerationModeRetirement
    {
        return new GenerationModeRetirement(
            $this->contents,
            new PolicyArchive(
                new PrivacyPolicyVersionRepository($this->pdo),
                new JournalService(new JournalRepository($this->pdo))
            ),
            new SettingRepository($this->pdo)
        );
    }

    private function settings(): SettingService
    {
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(PrivacyPolicyService::IN_FORCE_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $settings->register(PrivacyPolicyService::REVIEWED_FACTS_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $settings->register(RgpdGenerationRunner::PROMPT_SETTING_KEY, '', 'textarea', 'x', 'x', null, null, null, false);

        return $settings;
    }

    /** @return RgpdContentService&\PHPUnit\Framework\MockObject\Stub */
    private function content(): RgpdContentService
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn(self::NOTICE);
        $content->method('factsFingerprint')->willReturn(str_repeat('a', 64));

        return $content;
    }

    private function policy(?SettingService $settings = null): PrivacyPolicyService
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        return new PrivacyPolicyService(
            $settings ?? $this->settings(),
            new EditableContentService($this->contents),
            $this->content(),
            new PrivacyPolicyVersionRepository($this->pdo),
            new PolicyAcknowledgementRepository($this->pdo, $encryption),
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function form(string $token): Request
    {
        $csrf = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $csrf;

        return new Request('POST', '/config/rgpd/draft/publish', [], ['_csrf_token' => $csrf, 'draft_token' => $token], [], []);
    }

    private function account(): int
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $email = 'auteur' . bin2hex(random_bytes(4)) . '@example.org';
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
            $encryption->encrypt($email, 'user_accounts.email'),
            $encryption->blindIndex($email, 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<string> */
    private function versions(): array
    {
        return array_map('strval', $this->pdo->query('SELECT version FROM privacy_policy_versions')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    /**
     * The decoded contexts of the journal lines of $type — compared with
     * assertEquals by the callers: MySQL 8 reorders the keys of a JSON
     * object, MariaDB does not.
     *
     * @return list<array<string, mixed>>
     */
    private function journalContexts(string $type): array
    {
        $statement = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ? ORDER BY id');
        $statement->execute([$type]);

        return array_map(
            static fn (mixed $context): array => (array) json_decode((string) $context, true),
            $statement->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}
