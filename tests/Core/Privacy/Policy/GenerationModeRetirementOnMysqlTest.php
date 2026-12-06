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
 * collation of `content_key`, and the AI draft's save on a compare-and-swap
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
        $this->assertTrue($this->contents->insertIfAbsent(PrivacyPolicyService::STORED_TEXT_KEY, 'rich_text', '<p>Plus récent</p>', null, null));

        $outcome = $this->retirement()->run('custom');

        $this->assertSame(GenerationModeRetirement::OUTCOME_UNIT_TEXT, $outcome);
        $this->assertSame('<p>Plus récent</p>', $this->contents->findByKey(PrivacyPolicyService::STORED_TEXT_KEY)['content_value'] ?? null);
        $this->assertNull($this->contents->findByKey('rgpd.text'));
        $this->assertSame([], $this->versions(), 'The old text, never in force again, is not archived.');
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
     * « Enregistrer » under the AI draft, end to end: the draft becomes the
     * unit's text, archived as `ai`, and is consumed in the same
     * transaction — so the same draft cannot be saved twice.
     */
    public function testSavingTheAiDraftPublishesItOnceWithTheAiOrigin(): void
    {
        $this->retirement()->run('default');
        $superadmin = $this->account();
        AuthSession::login($superadmin, 'super@example.org', 'superadmin');
        $settings = $this->settings();
        $content = $this->content();
        $content->method('generateWithAi')->willReturn('<h2>Politique</h2><p>Proposée par l\'IA.</p>');
        $runner = new RgpdGenerationRunner(
            static fn (): RgpdContentService => $content,
            $settings,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo))
        );
        $runner->runInBackground('', $superadmin);
        $draft = $runner->draft();
        $this->assertNotNull($draft);
        $controller = new RgpdConfigController(
            new Environment(new ArrayLoader([])),
            $content,
            $settings,
            $this->createStub(ModuleManager::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->policy($settings),
            $runner
        );

        $first = $controller->saveDraft($this->form($draft['token']), []);
        $second = $controller->saveDraft($this->form($draft['token']), []);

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
        $this->assertNull($runner->draft());
    }

    // ── Fixtures ───────────────────────────────────────────────────────

    private function retirement(): GenerationModeRetirement
    {
        return new GenerationModeRetirement(
            $this->contents,
            new PolicyArchive(
                new PrivacyPolicyVersionRepository($this->pdo),
                new JournalService(new JournalRepository($this->pdo))
            )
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

        return new Request('POST', '/config/rgpd/draft/save', [], ['_csrf_token' => $csrf, 'draft_token' => $token], [], []);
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
