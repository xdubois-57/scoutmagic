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
 * Configuration › RGPD › Politique writes the unit's text as ONE change
 * (chantier RGPD, IT-07, and the point carried over from the review of
 * IT-06): the text, its version with its origin, the version in force and
 * the facts it was written against land together or not at all — and
 * « Réinitialiser » is one statement that empties the text.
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

    public function testASavedTextIsInForceArchivedAsAnEditWithItsFacts(): void
    {
        $response = $this->controller()->save($this->saveRequest('<p>Notre texte.</p>'), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<p>Notre texte.</p>', $this->storedText());
        $version = PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf('<p>Notre texte.</p>'));
        $this->assertSame([$version], $this->versions());
        $this->settings->clearCache();
        $this->assertSame($version, $this->settings->get(PrivacyPolicyService::IN_FORCE_SETTING));
        $this->assertSame(str_repeat('f', 64), $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
        $this->assertContains(['privacy_policy_version_created', ['version' => $version, 'origin' => 'edit']], $this->journal);
        $this->assertContains(['rgpd_content_updated', ['origin' => 'edit']], $this->journal);
    }

    /**
     * The text and its version are one transaction: a version that cannot
     * be archived leaves no text behind — a reader can never meet the text
     * without its version, nor archive it under an origin it guessed.
     */
    public function testAVersionThatCannotBeArchivedLeavesNoTextBehind(): void
    {
        $versions = $this->createStub(PrivacyPolicyVersionRepository::class);
        $versions->method('findByHash')->willReturn(null);
        $versions->method('insert')->willThrowException(new \PDOException('disque plein'));

        try {
            $this->controller($versions)->save($this->saveRequest('<p>Notre texte.</p>'), []);
            $this->fail('The failed write reaches the caller.');
        } catch (\PDOException $e) {
            $this->assertSame('disque plein', $e->getMessage());
        }

        $this->assertNull($this->storedText());
        $this->settings->clearCache();
        $this->assertSame('', $this->settings->get(PrivacyPolicyService::REVIEWED_FACTS_SETTING));
    }

    public function testATextTheSanitiserEmptiesIsRefusedAndNothingIsWritten(): void
    {
        $response = $this->controller()->save($this->saveRequest('<script>alert(1)</script>'), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Réinitialiser', (string) json_decode($response->getBody(), true)['error']);
        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
    }

    /** « Réinitialiser » empties the text in ONE statement and archives nothing itself. */
    public function testResetEmptiesTheTextInOneWrite(): void
    {
        $this->controller()->save($this->saveRequest('<p>Notre texte.</p>'), []);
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

    public function testResetWithNoUnitTextWritesNothing(): void
    {
        $this->controller()->reset($this->formRequest('/config/rgpd/reset'), []);

        $this->assertNull($this->storedText());
        $this->assertSame([], $this->journal);
    }

    public function testResetRefusesAForgedRequest(): void
    {
        $this->controller()->save($this->saveRequest('<p>Notre texte.</p>'), []);

        $this->controller()->reset(new Request('POST', '/config/rgpd/reset', [], ['_csrf_token' => 'forged'], [], []), []);

        $this->assertSame('<p>Notre texte.</p>', $this->storedText());
    }

    /**
     * « Enregistrer » under a draft publishes the draft the page showed —
     * named by its token — and nothing else: a draft replaced in between
     * is not published in its place (the draft actually saved, with its
     * origin `ai`, is followed end to end in
     * GenerationModeRetirementOnMysqlTest).
     */
    public function testAStaleDraftTokenPublishesNothing(): void
    {
        $this->propose('<p>Premier brouillon</p>');
        $shown = $this->runner()->draft();
        $this->assertNotNull($shown);
        $this->propose('<p>Second brouillon</p>');

        $this->controller()->saveDraft($this->formRequest('/config/rgpd/draft/save', ['draft_token' => $shown['token']]), []);

        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
        $this->assertSame([], $this->journal);
        $this->assertNotNull($this->runner()->draft(), 'The newer draft is still on the page.');
    }

    /**
     * The draft consumed by another save between the page's read and this
     * transaction: the compare-and-swap refuses inside it, nothing is
     * written, and the page says the draft changed.
     */
    public function testADraftConsumedMeanwhileIsRefusedInsideTheTransaction(): void
    {
        $this->propose('<p>Brouillon</p>');
        $shown = $this->runner()->draft();
        $this->assertNotNull($shown);
        $runner = new class (
            static fn (): RgpdContentService => throw new \LogicException('not generating'),
            new SettingService(new SettingRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->createStub(JournalService::class)
        ) extends RgpdGenerationRunner {
            public function consumeDraft(string $token): bool
            {
                return false;
            }
        };
        FlashMessage::get();

        $this->controller(runner: $runner)
            ->saveDraft($this->formRequest('/config/rgpd/draft/save', ['draft_token' => $shown['token']]), []);

        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
        $this->assertSame([], $this->journal);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    /**
     * A database failure while the draft is published is no « changed
     * meanwhile »: it reaches the caller, as in save(), and writes nothing
     * (review of #1715).
     */
    public function testADatabaseFailureWhilePublishingTheDraftIsNotToldAsAChangedDraft(): void
    {
        $this->propose('<p>Brouillon</p>');
        $shown = $this->runner()->draft();
        $this->assertNotNull($shown);
        $versions = $this->createStub(PrivacyPolicyVersionRepository::class);
        $versions->method('findByHash')->willReturn(null);
        $versions->method('insert')->willThrowException(new \PDOException('disque plein'));
        FlashMessage::get();

        try {
            $this->controller($versions)
                ->saveDraft($this->formRequest('/config/rgpd/draft/save', ['draft_token' => $shown['token']]), []);
            $this->fail('The failed write reaches the caller.');
        } catch (\PDOException $e) {
            $this->assertSame('disque plein', $e->getMessage());
        }

        $this->assertNull($this->storedText());
        $this->assertNull(FlashMessage::get());
        $this->assertNotNull($this->runner()->draft(), 'The draft is still there.');
    }

    public function testAForgedRequestDoesNotPublishTheDraft(): void
    {
        $this->propose('<p>Brouillon</p>');
        $draft = $this->runner()->draft();
        $this->assertNotNull($draft);
        $this->token();

        $this->controller()->saveDraft(
            new Request('POST', '/config/rgpd/draft/save', [], ['_csrf_token' => 'forged', 'draft_token' => $draft['token']], [], []),
            []
        );

        $this->assertNull($this->storedText());
        $this->assertNotNull($this->runner()->draft());
    }

    public function testDiscardingTheDraftPublishesNothingAndRemovesIt(): void
    {
        $this->propose('<p>Brouillon</p>');
        $draft = $this->runner()->draft();
        $this->assertNotNull($draft);

        $response = $this->controller()->discardDraft($this->formRequest('/config/rgpd/draft/discard', ['draft_token' => $draft['token']]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull($this->runner()->draft());
        $this->assertNull($this->storedText());
        $this->assertSame([], $this->versions());
        $this->assertSame([['rgpd_draft_discarded', []]], $this->journal);
    }

    /** « Confirmer la relecture » notes today's facts and touches no text. */
    public function testConfirmingTheReviewRecordsTodaysFactsOnly(): void
    {
        $this->controller()->save($this->saveRequest('<p>Notre texte.</p>'), []);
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
        $this->controller()->save($this->saveRequest('<p>Notre texte.</p>'), []);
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
        $this->runner($content)->runInBackground('', 1);
    }

    private function runner(?RgpdContentService $content = null): RgpdGenerationRunner
    {
        $settings = new SettingService(new SettingRepository($this->pdo));

        return new RgpdGenerationRunner(
            fn (): RgpdContentService => $content ?? $this->createStub(RgpdContentService::class),
            $settings,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->createStub(JournalService::class)
        );
    }

    private function controller(
        ?PrivacyPolicyVersionRepository $versions = null,
        ?EditableContentService $editable = null,
        ?string $facts = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff',
        ?RgpdGenerationRunner $runner = null
    ): RgpdConfigController {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');
        $content->method('factsFingerprint')->willReturn($facts);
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
            $this->createStub(ModuleManager::class),
            $journal,
            new PrivacyPolicyService(
                $this->settings,
                $editable ?? new EditableContentService(new EditableContentRepository($this->pdo)),
                $content,
                $versions ?? new PrivacyPolicyVersionRepository($this->pdo),
                $this->createStub(PolicyAcknowledgementRepository::class),
                $journal
            ),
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

    private function saveRequest(string $content): Request
    {
        return $this->createConfiguredStub(Request::class, [
            'getRawBody' => (string) json_encode(['_csrf_token' => $this->token(), 'content' => $content]),
        ]);
    }

    /** @param array<string, string> $fields */
    private function formRequest(string $path, array $fields = []): Request
    {
        return new Request('POST', $path, [], ['_csrf_token' => $this->token()] + $fields, [], []);
    }
}
