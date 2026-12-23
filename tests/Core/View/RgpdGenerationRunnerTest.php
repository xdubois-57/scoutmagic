<?php

declare(strict_types=1);

namespace Tests\Core\View;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Privacy\PrivacyPolicyDraftService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\View\RgpdContentService;
use Core\View\RgpdGenerationRunner;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Generating the RGPD document is a background job.
 *
 * The measurement is in the runner's own docblock; the short version is
 * that the system prompt carries the whole 135 KB reference document —
 * some 38 000 tokens — and the model is asked for a ten-section HTML
 * document across up to three sequential calls. Run inside the HTTP
 * request, with a ninety-second provider timeout, it produced « Échec de
 * génération : Timeout lors de l'appel au fournisseur IA » on a call that
 * had not failed so much as not finished.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RgpdGenerationRunnerTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;
    private SchedulerService $scheduler;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->scheduler = new SchedulerService(new SchedulerRepository($this->pdo));

        // Declared by public/index.php on every web request, so the row
        // exists by the time any background run happens. Repeated here
        // rather than re-declared by the runner: re-registering a setting
        // from a task would let a background process rewrite the page's
        // own declaration of it, which is a worse failure than the one it
        // would avoid.
        $this->settings->register(RgpdGenerationRunner::PROMPT_SETTING_KEY, '', 'textarea', 'Prompt RGPD personnalisé', 'x', null, null, null, false);
    }

    private function runner(?RgpdContentService $content = null): RgpdGenerationRunner
    {
        return new RgpdGenerationRunner(
            fn (): RgpdContentService => $content ?? $this->createStub(RgpdContentService::class),
            $this->settings,
            $this->scheduler,
            new JournalService(new JournalRepository($this->pdo)),
            $this->drafts()
        );
    }

    private function drafts(): PrivacyPolicyDraftService
    {
        return new PrivacyPolicyDraftService(new SettingService(new SettingRepository($this->pdo)));
    }

    private function queuedCount(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM scheduled_actions WHERE task_key = ?');
        $stmt->execute([RgpdGenerationRunner::TASK_KEY]);

        return (int) $stmt->fetchColumn();
    }

    public function testAskingForOneQueuesATaskRatherThanGeneratingHere(): void
    {
        $runner = $this->runner();

        $this->assertTrue($runner->scheduleBackgroundRun('Nous utilisons Google Drive.', 7));
        $this->assertSame(1, $this->queuedCount());
        $this->assertTrue($runner->isRunning());
        $this->assertSame(['running' => true, 'status' => 'running'], $runner->status());
    }

    /**
     * Two runs of a job this expensive would be two providers' bills for
     * one document, and a race over which answer gets saved.
     */
    public function testASecondRequestWhileOneIsInFlightIsRefused(): void
    {
        $runner = $this->runner();
        $runner->scheduleBackgroundRun('', 7);

        $this->assertFalse($runner->scheduleBackgroundRun('', 7));
        $this->assertSame(1, $this->queuedCount());
    }

    public function testTheOutcomeIsWhatThePageEventuallyReads(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<h2>Politique</h2>');

        $runner = $this->runner($content);
        $runner->scheduleBackgroundRun('', 7);
        $runner->runInBackground('', 7);

        $status = $runner->status();
        $this->assertFalse($status['running']);
        $this->assertSame('done', $status['status']);
        $this->assertSame('<h2>Politique</h2>', $this->drafts()->current()['content'] ?? null);
    }

    /**
     * A run that crashed must not leave the button disabled for half an
     * hour: the marker is cleared in a `finally`, whatever happened.
     */
    public function testAFailedRunFreesTheButton(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willThrowException(new \RuntimeException('boum'));

        $runner = $this->runner($content);
        $runner->scheduleBackgroundRun('', 7);
        $runner->runInBackground('', 7);

        $this->assertFalse($runner->isRunning());
        $this->assertSame('failed', $runner->status()['status']);
        $this->assertTrue($runner->scheduleBackgroundRun('', 7));
    }

    /**
     * The first frames of a provider failure are the HTTP transport's, whose
     * arguments are the key and the prompt (issue #2020). The line must stay
     * clean even on a host that keeps arguments in its traces.
     */
    public function testAFailedRunJournalsNoCallArgument(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturnCallback(
            static fn (): string => self::unreachableProvider(['Authorization: Bearer clef-factice-2020'], 'Prompt 2020')
        );
        $previous = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $this->runner($content)->runInBackground('Prompt 2020', 7);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        $context = (string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'rgpd_generation_failed'"
        )->fetchColumn();
        $this->assertStringNotContainsString('clef-factice-2020', $context);
        $this->assertStringNotContainsString('Prompt 2020', $context);
        $this->assertStringNotContainsString('"args"', $context);
        // Still enough to diagnose: the error, where it was thrown, the calls.
        $decoded = json_decode($context, true);
        $this->assertSame('Fournisseur injoignable', $decoded['error']);
        $this->assertSame(\RuntimeException::class, $decoded['error_class']);
        $this->assertSame(__FILE__, $decoded['file']);
        $this->assertIsInt($decoded['line']);
        $this->assertStringContainsString(self::class . '::unreachableProvider() ', $decoded['trace_preview'][0]);
        $this->assertLessThanOrEqual(5, count($decoded['trace_preview']));
    }

    /**
     * @param list<string> $headers
     */
    private static function unreachableProvider(array $headers, string $body): never
    {
        throw new \RuntimeException('Fournisseur injoignable');
    }

    /**
     * The pass that held the marker died — the host recycled the process,
     * a fatal hit a time limit — so nothing ever wrote an outcome. Saying
     * « interrompue » beats « en cours » for ever, and beats « terminé »
     * for a document nobody wrote.
     */
    public function testAMarkerThatExpiredWithNoOutcomeIsReportedAsInterrupted(): void
    {
        $runner = $this->runner();
        $runner->scheduleBackgroundRun('', 7);

        $this->settings->setInternal('rgpd_generation_started_at', (string) (time() - 7200));

        $status = $runner->status();
        $this->assertFalse($status['running']);
        $this->assertSame('failed', $status['status']);
        $this->assertStringContainsString('interrompue', $status['error'] ?? '');
    }

    /**
     * The state lives in the settings table and not in the session that
     * asked: reloading the page mid-run has to pick the ticker back up,
     * and the run outlives the request by minutes.
     */
    public function testTheStateSurvivesTheRequestThatAskedForIt(): void
    {
        $this->runner()->scheduleBackgroundRun('', 7);

        $fresh = new RgpdGenerationRunner(
            fn (): RgpdContentService => $this->createStub(RgpdContentService::class),
            new SettingService(new SettingRepository($this->pdo)),
            new SchedulerService(new SchedulerRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo)),
            $this->drafts()
        );

        $this->assertTrue($fresh->isRunning());
    }

    /**
     * A run writes the one DRAFT, never the policy (chantier RGPD, IT-07;
     * issue #1756): nothing is published before « Publier ». The draft is
     * sanitised before it is stored — it is model output shown on a page
     * as HTML —, its tables kept, the instructions kept for the field, and
     * no text key is touched.
     */
    public function testARunProposesASanitisedDraftAndPublishesNothing(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn(
            '<h2>Politique</h2><script>alert(1)</script><p onclick="x()">Texte</p>'
            . '<table><thead><tr><th>Finalité</th><th>Base légale</th></tr></thead></table>'
        );

        $this->runner($content)->runInBackground('Nos outils.', 7);

        $draft = $this->drafts()->current();
        $this->assertNotNull($draft);
        $this->assertSame(
            '<h2>Politique</h2><p>Texte</p><table><thead><tr><th>Finalité</th><th>Base légale</th></tr></thead></table>',
            $draft['content']
        );
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_AI, $draft['origin']);
        $this->settings->clearCache();
        $this->assertSame('Nos outils.', $this->settings->get(RgpdGenerationRunner::PROMPT_SETTING_KEY));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM editable_contents')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_policy_versions')->fetchColumn());
    }

    /**
     * The journal counts what the page will show, not what the model wrote
     * around it: a <style> block's text is gone once sanitised.
     */
    public function testTheJournalCountsTheWordsOfTheStoredDraft(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn(
            '<style>un deux trois quatre cinq six sept</style><p>Trois mots ici</p>'
        );

        $this->runner($content)->runInBackground('', 7);

        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'rgpd_content_generated'"
        )->fetchColumn(), true);
        $this->assertSame(3, $context['words']);
        $this->assertSame(3, $this->drafts()->current()['words'] ?? null);
    }

    /**
     * A proposal the runner of before issue #1756 left in its outcome row,
     * unread when the site was upgraded, becomes the draft — once.
     */
    public function testAProposalLeftByTheFormerRunnerBecomesTheDraft(): void
    {
        $this->storeFormerOutcome('<p>Proposition en attente</p>');

        $this->runner()->adoptPendingDraft();
        $this->runner()->adoptPendingDraft();

        $draft = $this->drafts()->current();
        $this->assertSame('<p>Proposition en attente</p>', $draft['content'] ?? null);
        $this->assertSame(PrivacyPolicyDraftService::ORIGIN_AI, $draft['origin'] ?? null);
        $this->settings->clearCache();
        $this->assertSame(
            ['status' => 'done'],
            json_decode((string) $this->settings->get(RgpdGenerationRunner::OUTCOME_SETTING_KEY), true)
        );
        $this->assertFalse($this->runner()->status()['running']);
    }

    public function testAFormerProposalNeverReplacesADraft(): void
    {
        $this->drafts()->save('<p>Ma version</p>', '', 7);
        $this->storeFormerOutcome('<p>Ancienne proposition</p>');

        $this->runner()->adoptPendingDraft();

        $this->assertSame('<p>Ma version</p>', $this->drafts()->current()['content'] ?? null);
    }

    public function testAnOutcomeWithoutContentAdoptsNothing(): void
    {
        $this->settings->register(RgpdGenerationRunner::OUTCOME_SETTING_KEY, '', 'text', 'x', 'x', null, null, null, false);
        $this->settings->setInternal(RgpdGenerationRunner::OUTCOME_SETTING_KEY, (string) json_encode(['status' => 'failed', 'error' => 'boum']));

        $this->runner()->adoptPendingDraft();

        $this->assertNull($this->drafts()->current());
    }

    private function storeFormerOutcome(string $content): void
    {
        $this->settings->register(RgpdGenerationRunner::OUTCOME_SETTING_KEY, '', 'text', 'x', 'x', null, null, null, false);
        $this->settings->setInternal(
            RgpdGenerationRunner::OUTCOME_SETTING_KEY,
            (string) json_encode(['status' => 'done', 'content' => $content])
        );
    }

    public function testADraftLeftEmptyBySanitisingIsAFailureNotADraft(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<script>alert(1)</script>');

        $runner = $this->runner($content);
        $runner->runInBackground('', 7);

        $this->assertNull($this->drafts()->current());
        $this->assertSame('failed', $runner->status()['status']);
        $this->assertStringContainsString('vide', $runner->status()['error'] ?? '');
    }

    /**
     * Issue #1756: a run queued against a draft replaces THAT draft — the
     * superadmin confirmed it before the run was queued.
     */
    public function testARunQueuedAgainstADraftReplacesIt(): void
    {
        $base = $this->drafts()->save('<p>Ma version</p>', '', 7)['token'];
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<p>Proposition</p>');

        $this->runner($content)->runInBackground('', 7, $base);

        $this->assertSame('<p>Proposition</p>', $this->drafts()->current()['content'] ?? null);
    }

    /**
     * Issue #1756: a hand correction saved while the model was writing is
     * never overwritten by the run that finishes after it — the run says
     * so, and the correction stays.
     */
    public function testARunNeverOverwritesADraftCorrectedMeanwhile(): void
    {
        $base = $this->drafts()->save('<p>Première version</p>', '', 7)['token'];
        $this->drafts()->save('<p>Corrigée pendant la rédaction</p>', $base, 7);
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<p>Proposition</p>');

        $runner = $this->runner($content);
        $runner->runInBackground('', 7, $base);

        $this->assertSame('<p>Corrigée pendant la rédaction</p>', $this->drafts()->current()['content'] ?? null);
        $this->assertSame('failed', $runner->status()['status']);
        $this->assertStringContainsString('vos modifications sont intactes', $runner->status()['error'] ?? '');
        $this->assertFalse($runner->isRunning());
    }

    /**
     * The draft the run was asked to replace was discarded (or published)
     * meanwhile: nothing is left to overwrite, so the proposal becomes the
     * draft rather than being thrown away with a message about
     * modifications that do not exist.
     */
    public function testARunWhoseDraftWasDiscardedMeanwhileBecomesTheDraft(): void
    {
        $base = $this->drafts()->save('<p>Première version</p>', '', 7)['token'];
        $this->assertTrue($this->drafts()->consume($base));
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<p>Proposition</p>');

        $runner = $this->runner($content);
        $runner->runInBackground('', 7, $base);

        $this->assertSame('<p>Proposition</p>', $this->drafts()->current()['content'] ?? null);
        $this->assertSame('done', $runner->status()['status']);
    }

    /** A run queued with no draft does not overwrite one written since. */
    public function testARunQueuedWithNoDraftLeavesADraftWrittenSince(): void
    {
        $this->drafts()->save('<p>Écrit pendant la rédaction</p>', '', 7);
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<p>Proposition</p>');

        $this->runner($content)->runInBackground('', 7);

        $this->assertSame('<p>Écrit pendant la rédaction</p>', $this->drafts()->current()['content'] ?? null);
    }

    /** A failed generation leaves the draft as it was. */
    public function testAFailedGenerationLeavesTheDraftAsItWas(): void
    {
        $base = $this->drafts()->save('<p>Ma version</p>', '', 7)['token'];
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willThrowException(new \RuntimeException('boum'));

        $this->runner($content)->runInBackground('', 7, $base);

        $this->assertSame('<p>Ma version</p>', $this->drafts()->current()['content'] ?? null);
    }

    /**
     * The journal line follows the commit of the draft: a journal that
     * cannot be written leaves the draft in place, never « failed » over
     * the only stored copy of it (review of #1715).
     */
    public function testAJournalThatCannotBeWrittenLeavesTheStoredDraft(): void
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('generateWithAi')->willReturn('<p>Brouillon</p>');
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \PDOException('event_log is gone'));
        $runner = new RgpdGenerationRunner(
            static fn (): RgpdContentService => $content,
            $this->settings,
            $this->scheduler,
            $journal,
            $this->drafts()
        );

        $previous = ini_set('error_log', '/dev/null');
        try {
            $runner->runInBackground('', 7);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        $this->assertSame('done', $runner->status()['status']);
        $this->assertSame('<p>Brouillon</p>', $this->drafts()->current()['content'] ?? null);
    }

    /**
     * Issue #1756: the draft stays on the page while a new run is in
     * flight — the document is never lost to a generation in progress.
     */
    public function testTheDraftStaysWhileARunIsInFlight(): void
    {
        $this->drafts()->save('<p>Brouillon</p>', '', 7);

        $this->runner()->scheduleBackgroundRun('', 7, $this->drafts()->currentToken());

        $this->assertSame('<p>Brouillon</p>', $this->drafts()->current()['content'] ?? null);
    }

    /** The token the page holds travels with the queued task. */
    public function testTheQueuedTaskCarriesTheDraftItWasAskedAgainst(): void
    {
        $this->runner()->scheduleBackgroundRun('', 7, 'abc');

        $payload = (string) $this->pdo->query('SELECT payload FROM scheduled_actions')->fetchColumn();
        $this->assertSame('abc', json_decode($payload, true)['base_draft_token'] ?? null);
    }
}
