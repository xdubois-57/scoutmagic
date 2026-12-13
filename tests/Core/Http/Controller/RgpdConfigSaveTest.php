<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\RgpdConfigController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Journal\JournalService;
use Core\Module\ModuleManager;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyDraftService;
use Core\Privacy\PrivacyPolicyService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\AuthSession;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use Core\View\RgpdGenerationRunner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Configuration › RGPD › Politique (issue #1756): « Enregistrer » in the
 * editor writes the one draft and publishes nothing; « Publier » writes the
 * unit's text as ONE change (chantier RGPD, IT-07, and the point carried
 * over from the review of IT-06) — the text, its version with its origin,
 * the version in force, the facts it was written against and the consumed
 * draft land together or not at all —; « Réinitialiser » is one statement
 * that empties the text and leaves a draft where it is.
 */
#[Group('database')]
final class RgpdConfigSaveTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;

    /** @var list<array{string, array<string, mixed>}> */
    private array $journal = [];

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        // Declared by public/index.php on every web request.
        $this->settings->register(PrivacyPolicyService::IN_FORCE_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $this->settings->register(PrivacyPolicyService::REVIEWED_FACTS_SETTING, '', 'text', 'x', 'x', null, null, null, false);
        $this->settings->register(RgpdGenerationRunner::PROMPT_SETTING_KEY, '', 'textarea', 'x', 'x', null, null, null, false);
        AuthSession::login(1, 'super@example.org', 'superadmin');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testSavingInTheEditorWritesADraftAndPublishesNothing(): void
    {
        $response = $this->controller()->save($this->saveRequest('<p>Notre texte.</p>'), []);

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertSame('<p>Notre texte.</p>', $body['content']);
        $this->assertSame($this->drafts()->currentToken(), $body['draft_token']);
        $this->assertSame('<p>Notre texte.</p>', $this->drafts()->current()['content'] ?? null);
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_EDIT, $this->drafts()->current()['origin'] ?? null);
        $this->assertNull($this->storedText(), 'Nothing is public before « Publier ».');
        $this->assertSame([], $this->versions());
        $this->assertSame([['rgpd_draft_saved', ['origin' => 'edit']]], $this->journal);
    }

    public function testSavingAgainReplacesTheSameDraftByItsToken(): void
    {
        $first = $this->saveDraft('<p>Un</p>');

        $response = $this->controller()->save($this->saveRequest('<p>Deux</p>', $first), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<p>Deux</p>', $this->drafts()->current()['content'] ?? null);
        $this->assertNull($this->storedText());
    }

    /**
     * An editor opened on an older draft — a second tab, a second session,
     * the AI's run landing meanwhile — overwrites nothing, and says so.
     */
    public function testAnEditorOpenedOnAnOlderDraftOverwritesNothing(): void
    {
        $first = $this->saveDraft('<p>Un</p>');
        $this->saveDraft('<p>Deux, dans un autre onglet</p>', $first);

        $response = $this->controller()->save($this->saveRequest('<p>Trois</p>', $first), []);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('a changé', (string) json_decode($response->getBody(), true)['error']);
        $this->assertSame('<p>Deux, dans un autre onglet</p>', $this->drafts()->current()['content'] ?? null);
    }

    /** No token while a draft exists: the editor was opened on the text in force, before it. */
    public function testAnEditorOpenedBeforeTheDraftExistedOverwritesNothing(): void
    {
        $this->saveDraft('<p>Un</p>');

        $response = $this->controller()->save($this->saveRequest('<p>Deux</p>'), []);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('<p>Un</p>', $this->drafts()->current()['content'] ?? null);
    }

    public function testATextTheSanitiserEmptiesIsRefusedAndNothingIsWritten(): void
    {
        $response = $this->controller()->save($this->saveRequest('<script>alert(1)</script>'), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Réinitialiser', (string) json_decode($response->getBody(), true)['error']);
        $this->assertNull($this->drafts()->current());
        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
    }

    public function testAForgedSaveWritesNothing(): void
    {
        $this->token();
        $request = $this->createConfiguredStub(Request::class, [
            'getRawBody' => (string) json_encode(['_csrf_token' => 'forged', 'content' => '<p>x</p>']),
        ]);

        $response = $this->controller()->save($request, []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($this->drafts()->current());
    }

    /**
     * « Publier » makes exactly the draft the page showed public — the
     * text, its version (`edit`), the version in force and its facts — and
     * consumes the draft in the same transaction.
     */
    public function testPublishingPutsTheDraftInForceArchivedAsAnEditWithItsFacts(): void
    {
        $token = $this->saveDraft('<p>Notre texte.</p>');
        $this->journal = [];

        $response = $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('<p>Notre texte.</p>', $this->storedText());
        $version = PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf('<p>Notre texte.</p>'));
        $this->assertSame([$version], $this->versions());
        $this->settings->clearCache();
        $this->assertSame($version, $this->settings->get(PrivacyPolicyService::IN_FORCE_SETTING));
        $this->assertSame(str_repeat('f', 64), $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
        $this->assertNull($this->drafts()->current(), 'The draft is consumed by its publication.');
        $this->assertContains(['privacy_policy_version_created', ['version' => $version, 'origin' => 'edit']], $this->journal);
        $this->assertContains(['rgpd_content_updated', ['origin' => 'edit', 'draft_origin' => 'edit']], $this->journal);
    }

    /** An AI draft nobody corrected is archived as `ai`. */
    public function testAnUntouchedAiDraftIsPublishedAsAi(): void
    {
        $this->propose('<p>Proposé</p>');

        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $this->drafts()->currentToken()]), []);

        $this->assertSame('<p>Proposé</p>', $this->storedText());
        $this->assertContains(['rgpd_content_updated', ['origin' => 'ai', 'draft_origin' => 'ai']], $this->journal);
    }

    /**
     * Issue #1756: « Modifier » on an AI draft edits THAT draft — corrected
     * twice, published once, exactly as last saved, and archived as the
     * hand's (`edit`), with the draft's own origin in the journal.
     */
    public function testAnAiDraftCorrectedTwiceIsPublishedAsLastSaved(): void
    {
        $this->propose('<p>Proposé</p>');
        $token = $this->saveDraft('<p>Corrigé une fois</p>', $this->drafts()->currentToken());
        $token = $this->saveDraft('<p>Corrigé deux fois</p>', $token);
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_AI_EDITED, $this->drafts()->current()['origin'] ?? null);
        $this->assertNull($this->storedText());

        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);

        $this->assertSame('<p>Corrigé deux fois</p>', $this->storedText());
        $this->assertCount(1, $this->versions());
        $this->assertContains(['rgpd_content_updated', ['origin' => 'edit', 'draft_origin' => 'ai_edited']], $this->journal);
    }

    /** A draft keeps its tables from the editor to the text in force. */
    public function testATableSurvivesTheDraftAndItsPublication(): void
    {
        $table = '<table><thead><tr><th>Finalité</th><th>Base légale</th></tr></thead>'
            . '<tbody><tr><td>Inscription</td><td>Contrat</td></tr></tbody></table>';
        $token = $this->saveDraft($table);

        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);

        $this->assertSame($table, $this->storedText());
    }

    /**
     * The text and its version are one transaction: a version that cannot
     * be archived leaves no text behind, and the draft stays — a reader can
     * never meet the text without its version.
     */
    public function testAVersionThatCannotBeArchivedLeavesNoTextBehindAndTheDraft(): void
    {
        $token = $this->saveDraft('<p>Notre texte.</p>');
        $versions = $this->createStub(PrivacyPolicyVersionRepository::class);
        $versions->method('findByHash')->willReturn(null);
        $versions->method('insert')->willThrowException(new \PDOException('disque plein'));
        FlashMessage::get();

        try {
            $this->controller($versions)->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);
            $this->fail('The failed write reaches the caller.');
        } catch (\PDOException $e) {
            $this->assertSame('disque plein', $e->getMessage());
        }

        $this->assertNull($this->storedText());
        $this->settings->clearCache();
        $this->assertSame('', $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
        $this->assertNull(FlashMessage::get(), 'Not told as a draft that changed.');
        $this->assertSame('<p>Notre texte.</p>', $this->drafts()->current()['content'] ?? null);
    }

    /** A stale token publishes nothing: the draft read is not the one stored. */
    public function testAStaleDraftTokenPublishesNothing(): void
    {
        $shown = $this->saveDraft('<p>Premier brouillon</p>');
        $this->saveDraft('<p>Second brouillon</p>', $shown);
        $this->journal = [];

        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $shown]), []);

        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
        $this->assertSame([], $this->journal);
        $this->assertSame('<p>Second brouillon</p>', $this->drafts()->current()['content'] ?? null);
    }

    /** A double click: the second « Publier » finds the draft consumed. */
    public function testPublishingTwiceWritesOnce(): void
    {
        $token = $this->saveDraft('<p>Notre texte.</p>');
        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);
        $this->journal = [];
        FlashMessage::get();

        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);

        $this->assertCount(1, $this->versions());
        $this->assertSame([], $this->journal);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    /**
     * The draft consumed by another request between the page's read and
     * this transaction: the compare-and-swap refuses inside it, nothing is
     * written, and the page says the draft changed.
     */
    public function testADraftConsumedMeanwhileIsRefusedInsideTheTransaction(): void
    {
        $token = $this->saveDraft('<p>Brouillon</p>');
        $this->journal = [];
        $drafts = new class ($this->settings) extends PrivacyPolicyDraftService {
            public function consume(string $token): bool
            {
                return false;
            }
        };
        FlashMessage::get();

        $this->controller(drafts: $drafts)
            ->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);

        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
        $this->assertSame([], $this->journal);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    public function testAForgedRequestDoesNotPublishTheDraft(): void
    {
        $token = $this->saveDraft('<p>Brouillon</p>');

        $this->controller()->publishDraft(
            new Request('POST', '/config/rgpd/draft/publish', [], ['_csrf_token' => 'forged', 'draft_token' => $token], [], []),
            []
        );

        $this->assertNull($this->storedText());
        $this->assertNotNull($this->drafts()->current());
    }

    public function testDiscardingTheDraftPublishesNothingAndRemovesIt(): void
    {
        $this->publishText('<p>Texte publié</p>');
        $token = $this->saveDraft('<p>Brouillon</p>');
        $this->journal = [];

        $response = $this->controller()->discardDraft($this->formRequest('/config/rgpd/draft/discard', ['draft_token' => $token]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull($this->drafts()->current());
        $this->assertSame('<p>Texte publié</p>', $this->storedText());
        $this->assertCount(1, $this->versions());
        $this->assertSame([['rgpd_draft_discarded', []]], $this->journal);
    }

    /** « Abandonner » on an older page: the newer draft stays, and the page says so. */
    public function testDiscardingWithAStaleTokenKeepsTheNewerDraft(): void
    {
        $shown = $this->saveDraft('<p>Un</p>');
        $this->saveDraft('<p>Deux</p>', $shown);
        $this->journal = [];
        FlashMessage::get();

        $this->controller()->discardDraft($this->formRequest('/config/rgpd/draft/discard', ['draft_token' => $shown]), []);

        $this->assertSame('<p>Deux</p>', $this->drafts()->current()['content'] ?? null);
        $this->assertSame([], $this->journal);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    /** « Réinitialiser » empties the text in ONE statement and archives nothing itself. */
    public function testResetEmptiesTheTextInOneWrite(): void
    {
        $this->publishText('<p>Notre texte.</p>');
        $this->journal = [];

        $statements = new \ArrayObject();
        $counting = new class ($this->pdo, $statements) extends EditableContentRepository {
            /** @param \ArrayObject<int, string> $log */
            public function __construct(\PDO $pdo, private \ArrayObject $log)
            {
                parent::__construct($pdo);
            }

            public function upsert(string $key, string $type, string $value, ?string $moduleId, int $modifiedBy): void
            {
                $this->log[] = 'upsert ' . $key . '=' . $value;
                parent::upsert($key, $type, $value, $moduleId, $modifiedBy);
            }

            public function delete(string $key): void
            {
                $this->log[] = 'delete ' . $key;
                parent::delete($key);
            }
        };

        $response = $this->controller(null, new EditableContentService($counting))
            ->reset($this->formRequest('/config/rgpd/reset'), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(['upsert ' . PrivacyPolicyService::STORED_TEXT_KEY . '='], $statements->getArrayCopy());
        $this->assertSame('', $this->storedText(), 'Emptied, not deleted: the row stays reserved.');
        $this->assertSame([['rgpd_content_reset', []]], $this->journal);
        $this->assertCount(1, $this->versions(), 'The notice is archived by its first reading, not by the reset.');
    }

    /**
     * Issue #1756: « Réinitialiser » acts on the text in force, and a draft
     * in progress is never lost to it — it is still there to publish.
     */
    public function testResetLeavesADraftInProgressWhereItIs(): void
    {
        $this->publishText('<p>Notre texte.</p>');
        $this->saveDraft('<p>Brouillon en cours</p>');

        $this->controller()->reset($this->formRequest('/config/rgpd/reset'), []);

        $this->assertSame('', $this->storedText());
        $this->assertSame('<p>Brouillon en cours</p>', $this->drafts()->current()['content'] ?? null);
    }

    public function testResetWithNoUnitTextWritesNothing(): void
    {
        $this->controller()->reset($this->formRequest('/config/rgpd/reset'), []);

        $this->assertNull($this->storedText());
        $this->assertSame([], $this->journal);
    }

    public function testResetRefusesAForgedRequest(): void
    {
        $this->publishText('<p>Notre texte.</p>');

        $this->controller()->reset(new Request('POST', '/config/rgpd/reset', [], ['_csrf_token' => 'forged'], [], []), []);

        $this->assertSame('<p>Notre texte.</p>', $this->storedText());
    }

    /**
     * Issue #1756: a new AI proposal never replaces a draft silently. The
     * request must name the draft it replaces — the one the superadmin was
     * asked about — or nothing is queued.
     */
    public function testAGenerationOverADraftThatWasNotConfirmedQueuesNothing(): void
    {
        $this->saveDraft('<p>Ma version</p>');

        $response = $this->controller()->generate($this->generateRequest(), []);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getBody(), true)['draft_exists'] ?? false);
        $this->assertSame(0, $this->queuedRuns());
    }

    public function testAConfirmedReplacementQueuesARunAgainstThatDraft(): void
    {
        $token = $this->saveDraft('<p>Ma version</p>');

        $response = $this->controller()->generate($this->generateRequest($token), []);

        $this->assertSame(200, $response->getStatusCode());
        $payload = (string) $this->pdo->query('SELECT payload FROM scheduled_actions')->fetchColumn();
        $this->assertSame($token, json_decode($payload, true)['base_draft_token'] ?? null);
        $this->assertSame('<p>Ma version</p>', $this->drafts()->current()['content'] ?? null, 'Kept until the run lands.');
    }

    /** A confirmation given for a draft changed since is no confirmation. */
    public function testAReplacementConfirmedForAnOlderDraftQueuesNothing(): void
    {
        $shown = $this->saveDraft('<p>Un</p>');
        $this->saveDraft('<p>Deux</p>', $shown);

        $response = $this->controller()->generate($this->generateRequest($shown), []);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(0, $this->queuedRuns());
    }

    public function testAGenerationWithNoDraftNeedsNoConfirmation(): void
    {
        $response = $this->controller()->generate($this->generateRequest(), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->queuedRuns());
    }

    /** « Confirmer la relecture » notes today's facts and touches no text. */
    public function testConfirmingTheReviewRecordsTodaysFactsOnly(): void
    {
        $this->publishText('<p>Notre texte.</p>');
        $this->settings->setInternal(PrivacyPolicyService::REVIEWED_FACTS_SETTING, str_repeat('0', 64));
        $this->journal = [];

        $this->controller()->review($this->formRequest('/config/rgpd/review'), []);

        $this->settings->clearCache();
        $this->assertSame(str_repeat('f', 64), $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
        $this->assertSame('<p>Notre texte.</p>', $this->storedText());
        $this->assertCount(1, $this->versions());
        $this->assertSame([['rgpd_policy_reviewed', []]], $this->journal);
    }

    public function testThereIsNothingToReviewUnderTheLivingNotice(): void
    {
        FlashMessage::get();
        $this->controller()->review($this->formRequest('/config/rgpd/review'), []);

        $this->settings->clearCache();
        $this->assertSame('', $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
        $this->assertSame([], $this->journal);
        $this->assertSame(
            ['type' => 'warning', 'message' => 'Il n\'y a rien à relire : la notice remplie par le site suit les faits d\'elle-même.'],
            FlashMessage::get()
        );
    }

    /**
     * Facts that cannot be read whole while the unit's text is in force:
     * nothing is recorded, and the page says the review is not done and
     * the unit's text still published — never that the notice is (review
     * of #1715).
     */
    public function testAReviewAgainstUnreadableFactsIsNotRecordedAndSaysSo(): void
    {
        $this->publishText('<p>Notre texte.</p>');
        $this->settings->setInternal(PrivacyPolicyService::REVIEWED_FACTS_SETTING, str_repeat('0', 64));
        $this->journal = [];
        FlashMessage::get();

        $this->controller(facts: null)->review($this->formRequest('/config/rgpd/review'), []);

        $this->settings->clearCache();
        $this->assertSame(str_repeat('0', 64), $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
        $this->assertSame([], $this->journal);
        $this->assertSame('<p>Notre texte.</p>', $this->storedText());
        $this->assertSame(
            [
                'type' => 'warning',
                'message' => 'La relecture n\'est pas enregistrée : le site ne parvient pas à lire tous les faits déclarés '
                    . 'pour l\'instant (un module ne répond pas). Le texte de l\'unité reste publié. Réessayez plus tard.',
            ],
            FlashMessage::get()
        );
    }

    private function propose(string $html): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn($html);
        $this->runner($content)->runInBackground('', 1, $this->drafts()->currentToken());
    }

    private function drafts(): PrivacyPolicyDraftService
    {
        return new PrivacyPolicyDraftService(new SettingService(new SettingRepository($this->pdo)));
    }

    /** « Enregistrer » in the editor; the new draft's token. */
    private function saveDraft(string $html, string $token = ''): string
    {
        return $this->drafts()->save($html, $token, 1)['token'];
    }

    /** A unit text in force, the way the page makes one: a draft, published. */
    private function publishText(string $html): void
    {
        $token = $this->saveDraft($html, $this->drafts()->currentToken());
        $this->controller()->publishDraft($this->formRequest('/config/rgpd/draft/publish', ['draft_token' => $token]), []);
        $this->assertSame($html, $this->storedText());
        $this->journal = [];
    }

    private function queuedRuns(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'generate_rgpd_content'")
            ->fetchColumn();
    }

    private function generateRequest(?string $replaceToken = null): Request
    {
        $body = ['_csrf_token' => $this->token(), 'prompt' => ''];
        if ($replaceToken !== null) {
            $body['replace_draft_token'] = $replaceToken;
        }

        return $this->createConfiguredStub(Request::class, ['getRawBody' => (string) json_encode($body)]);
    }

    private function runner(?RgpdContentService $content = null): RgpdGenerationRunner
    {
        $settings = new SettingService(new SettingRepository($this->pdo));

        return new RgpdGenerationRunner(
            fn (): RgpdContentService => $content ?? $this->createStub(RgpdContentService::class),
            $settings,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->createStub(JournalService::class),
            new PrivacyPolicyDraftService($settings)
        );
    }

    private function controller(
        ?PrivacyPolicyVersionRepository $versions = null,
        ?EditableContentService $editable = null,
        ?string $facts = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff',
        ?RgpdGenerationRunner $runner = null,
        ?PrivacyPolicyDraftService $drafts = null
    ): RgpdConfigController {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');
        $content->method('factsFingerprint')->willReturn($facts);
        $content->method('isAvailable')->willReturn(true);
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('getEnabledModuleIds')->willReturn(['llm_connector']);
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(
            function (string $category, string $type, string $level, string $description, array $context = []): void {
                $this->journal[] = [$type, $context];
            }
        );

        return new RgpdConfigController(
            new Environment(new ArrayLoader([])),
            $content,
            $this->settings,
            $modules,
            $journal,
            new PrivacyPolicyService(
                $this->settings,
                $editable ?? new EditableContentService(new EditableContentRepository($this->pdo)),
                $content,
                $versions ?? new PrivacyPolicyVersionRepository($this->pdo),
                $this->createStub(PolicyAcknowledgementRepository::class),
                $journal
            ),
            $drafts ?? new PrivacyPolicyDraftService($this->settings),
            $runner ?? $this->runner()
        );
    }

    private function storedText(): ?string
    {
        $row = (new EditableContentRepository($this->pdo))->findByKey(PrivacyPolicyService::STORED_TEXT_KEY);

        return $row === null ? null : (string) $row['content_value'];
    }

    /** @return list<string> */
    private function versions(): array
    {
        return array_map('strval', $this->pdo->query('SELECT version FROM privacy_policy_versions')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function token(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $token;
    }

    private function saveRequest(string $content, string $draftToken = ''): Request
    {
        return $this->createConfiguredStub(Request::class, [
            'getRawBody' => (string) json_encode(
                ['_csrf_token' => $this->token(), 'content' => $content, 'draft_token' => $draftToken]
            ),
        ]);
    }

    /** @param array<string, string> $fields */
    private function formRequest(string $path, array $fields = []): Request
    {
        return new Request('POST', $path, [], ['_csrf_token' => $this->token()] + $fields, [], []);
    }
}
