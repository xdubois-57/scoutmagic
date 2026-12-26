<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\Erasure\ErasureServices;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\ErasurePlan;
use Core\Privacy\ErasurePreview;
use Core\Privacy\ErasureResult;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PersonalDataProvider;
use Core\Privacy\PrivacyOrchestrator;
use Core\Privacy\PrivacyProviderRegistry;
use Core\Privacy\PrivacySubject;
use Core\Privacy\ProviderFailure;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Privacy\Fixtures\ChainedReferencesDataProvider;
use Tests\Core\Privacy\Fixtures\CitingDataProvider;
use Tests\Core\Privacy\Fixtures\ConsumerDataProvider;
use Tests\Core\Privacy\Fixtures\EmptyProcessingDeclarations;
use Tests\Core\Privacy\Fixtures\EndlessReferencesDataProvider;
use Tests\Core\Privacy\Fixtures\ExplodingConstructorDataProvider;
use Tests\Core\Privacy\Fixtures\InvalidProcessingDeclarations;
use Tests\Core\Privacy\Fixtures\MisnamedDataProvider;
use Tests\Core\Privacy\Fixtures\NotAProvider;
use Tests\Core\Privacy\Fixtures\OnceOnlyModuleIdDataProvider;
use Tests\Core\Privacy\Fixtures\OnceOnlyModuleIdDeclarations;
use Tests\Core\Privacy\Fixtures\OwnerDataProvider;
use Tests\Core\Privacy\Fixtures\OwnerProcessingDeclarations;
use Tests\Core\Privacy\Fixtures\ThrowingCitingDataProvider;
use Tests\Core\Privacy\Fixtures\ThrowingActivityDataProvider;
use Tests\Core\Privacy\Fixtures\ThrowingDataProvider;
use Tests\Core\Privacy\Fixtures\ThrowingModuleIdDataProvider;
use Tests\DatabaseTestHelper;

require_once __DIR__ . '/Fixtures/MisbehavingDataProviders.php';

/**
 * The module contract of chantier #1672 IT-02, end to end from a module
 * source to a report: which providers are asked (two selections), that
 * every way a provider can be missing is SAID, and the rounds that let a
 * module count rows hanging off another module's record.
 */
#[Group('database')]
final class PrivacyOrchestratorTest extends TestCase
{
    private \PDO $pdo;
    private TaskContext $context;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir()
        );
    }

    public function testDeclarationsComeFromTheCoreAndTheEnabledModulesOnly(): void
    {
        $overview = $this->orchestrator([
            new ModulePrivacyEntry('owner', 'Location', true, OwnerProcessingDeclarations::class, null),
            new ModulePrivacyEntry('asleep', 'Endormi', false, OwnerProcessingDeclarations::class, null),
        ])->processings();

        $this->assertTrue($overview->isComplete());
        $this->assertSame(['core', 'owner'], array_map(static fn($m) => $m->moduleId, $overview->modules));
        $this->assertSame('Cœur du site', $overview->modules[0]->moduleName);
        $this->assertSame('Location', $overview->modules[1]->moduleName);
        $this->assertSame('docs/privacy/owner.md', $overview->modules[1]->privacyDocument);
    }

    public function testTheCoreDeclaresItsOwnProcessingWithNoModuleAtAll(): void
    {
        $overview = $this->orchestrator([])->processings();

        $keys = array_map(static fn($d) => $d->key, $overview->modules[0]->declarations);
        $this->assertContains('member_records', $keys);
        $this->assertContains('user_accounts', $keys);
        $this->assertContains('security', $keys);
    }

    public function testTheRetentionSentenceReadsTheSettingInTheModulesScopeAndFallsBackToTheDefault(): void
    {
        $orchestrator = $this->orchestrator([
            new ModulePrivacyEntry('owner', 'Location', true, OwnerProcessingDeclarations::class, null),
        ]);
        $declaration = $orchestrator->processings()->modules[1]->declarations[0];

        $this->assertSame('18 mois après la location.', $orchestrator->retentionText('owner', $declaration));

        $this->setting('owner', 'booking_retention_months', '24');
        $this->assertSame('24 mois après la location.', $orchestrator->retentionText('owner', $declaration));

        $this->pdo->exec("UPDATE settings SET setting_value = 'abc' WHERE setting_key = 'booking_retention_months'");
        $this->context->settings->clearCache();
        $this->assertSame('18 mois après la location.', $orchestrator->retentionText('owner', $declaration));
    }

    public function testTheCoreRetentionReadsTheGlobalSetting(): void
    {
        $orchestrator = $this->orchestrator([]);
        $notifications = null;
        foreach ($orchestrator->processings()->modules[0]->declarations as $declaration) {
            if ($declaration->key === 'notifications') {
                $notifications = $declaration;
            }
        }
        $this->assertNotNull($notifications);

        $this->setting(null, 'notifications_retention_days', '30');

        $this->assertStringContainsString('30 jours', $orchestrator->retentionText('core', $notifications));
    }

    public function testADisabledModuleStillAnswersForTheDataItHolds(): void
    {
        $report = $this->orchestrator([
            new ModulePrivacyEntry('owner', 'Location', false, null, OwnerDataProvider::class),
        ])->export(new PrivacySubject([1]));

        $this->assertTrue($report->isComplete());
        $this->assertSame(['core', 'owner'], array_map(static fn($m) => $m->moduleId, $report->modules));
        $this->assertSame('Réservations', $report->modules[1]->export->blocks[0]->title);
    }

    public function testEachProviderIsBuiltFromTheTaskContext(): void
    {
        $registry = new PrivacyProviderRegistry(
            new FixedPrivacySource([new ModulePrivacyEntry('owner', 'Location', true, null, OwnerDataProvider::class)]),
            $this->context,
            null,
            new SilentCoreProvider()
        );

        $owner = $registry->dataProviders()['owner'];
        $this->assertInstanceOf(OwnerDataProvider::class, $owner);
        $this->assertSame($this->context, $owner->context);
    }

    public function testEveryWayAProviderCanBeMissingIsReportedNeverSkipped(): void
    {
        $report = $this->orchestrator([
            new ModulePrivacyEntry('absent', 'Absent', true, null, 'Modules\\Absent\\Privacy\\Nowhere'),
            new ModulePrivacyEntry('wrong', 'Mauvais', true, null, NotAProvider::class),
            new ModulePrivacyEntry('exploding', 'Explosif', true, null, ExplodingConstructorDataProvider::class),
            new ModulePrivacyEntry('misnamed', 'Mal nommé', true, null, MisnamedDataProvider::class),
            new ModulePrivacyEntry('unreadable', 'Illisible', false, null, null, true),
            new ModulePrivacyEntry('broken', 'Cassé', true, null, ThrowingDataProvider::class),
            new ModulePrivacyEntry('quiet', 'Sans données', true, null, null),
        ])->export(new PrivacySubject([1]));

        $this->assertFalse($report->isComplete());
        $reasons = [];
        foreach ($report->failures as $failure) {
            $reasons[$failure->moduleId] = $failure->reason;
        }
        $this->assertSame([
            'absent' => ProviderFailure::MISSING_CLASS,
            'broken' => ProviderFailure::PROVIDER_FAILED,
            'exploding' => ProviderFailure::CONSTRUCTION_FAILED,
            'misnamed' => ProviderFailure::MODULE_MISMATCH,
            'unreadable' => ProviderFailure::UNREADABLE_MANIFEST,
            'wrong' => ProviderFailure::WRONG_INTERFACE,
        ], self::sorted($reasons));

        foreach ($report->failures as $failure) {
            $this->assertStringNotContainsString('secret', $failure->message(), 'An exception message never reaches a report.');
        }
        $broken = array_values(array_filter($report->failures, static fn($f) => $f->moduleId === 'broken'))[0];
        $this->assertSame(\RuntimeException::class, $broken->errorClass);
        $this->assertSame('Cassé', $broken->moduleName);
    }

    public function testAManifestThatCannotBeReadMakesTheRegisterOfProcessingsIncompleteToo(): void
    {
        // An unreadable manifest is never in the loaded set: it arrives here
        // as "not enabled", and must be reported all the same.
        $overview = $this->orchestrator([
            new ModulePrivacyEntry('unreadable', 'Illisible', false, null, null, true),
        ])->processings();

        $this->assertFalse($overview->isComplete());
        $reasons = [];
        foreach ($overview->failures as $failure) {
            $reasons[$failure->moduleId] = $failure->reason;
        }
        $this->assertSame(['unreadable' => ProviderFailure::UNREADABLE_MANIFEST], $reasons);
    }

    /**
     * Chantier RGPD, IT-06: the versions of the privacy policy the modules'
     * rows cite, each once — and null, « do not know », as soon as one
     * module could not be asked, so the daily purge deletes no version.
     */
    public function testTheVersionsTheModulesCiteAreGatheredOnce(): void
    {
        $cited = $this->orchestrator([
            new ModulePrivacyEntry('citing', 'Location', true, null, CitingDataProvider::class),
            new ModulePrivacyEntry('owner', 'Propriétaire', true, null, OwnerDataProvider::class),
        ])->citedPolicyVersions();

        $this->assertNotNull($cited);
        sort($cited);
        $this->assertSame(['0123456789ab', 'ba9876543210'], $cited);
        $this->assertSame([], $this->orchestrator([])->citedPolicyVersions());
    }

    /** @return array<string, array{class-string}> */
    public static function modulesThatCannotSay(): array
    {
        return [
            'throws when asked' => [ThrowingCitingDataProvider::class],
            'does not build' => [ExplodingConstructorDataProvider::class],
        ];
    }

    /** @param class-string $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('modulesThatCannotSay')]
    public function testAModuleThatCannotSayWhatItCitesMakesTheAnswerUnknown(string $class): void
    {
        $this->assertNull($this->orchestrator([
            new ModulePrivacyEntry('citing', 'Location', true, null, CitingDataProvider::class),
            new ModulePrivacyEntry('unsure', 'Incertain', true, null, $class),
        ])->citedPolicyVersions());
    }

    public function testWithoutAModuleSourceTheCitedVersionsAreUnknown(): void
    {
        $orchestrator = new PrivacyOrchestrator(
            new PrivacyProviderRegistry(null, $this->context, null, new SilentCoreProvider()),
            $this->context->settings
        );

        $this->assertNull($orchestrator->citedPolicyVersions());
    }

    public function testAContextWithoutAModuleSourceSaysOnlyTheCoreAnswered(): void
    {
        $orchestrator = new PrivacyOrchestrator(
            new PrivacyProviderRegistry(null, $this->context, null, new SilentCoreProvider()),
            $this->context->settings
        );

        $report = $orchestrator->export(new PrivacySubject([1]));

        $this->assertFalse($report->isComplete());
        $this->assertSame(ProviderFailure::NO_MODULE_SOURCE, $report->failures[0]->reason);
        $this->assertFalse($orchestrator->processings()->isComplete());
    }

    public function testAModuleSourceThatThrowsLeavesTheCoreAnsweringAndEveryReportIncomplete(): void
    {
        $orchestrator = new PrivacyOrchestrator(
            new PrivacyProviderRegistry(new ThrowingPrivacySource(), $this->context, null, new SilentCoreProvider()),
            $this->context->settings
        );
        $subject = new PrivacySubject([1]);

        $export = $orchestrator->export($subject);
        $preview = $orchestrator->erasurePreview($subject, self::context());
        $overview = $orchestrator->processings();

        foreach ([$export, $preview, $overview] as $report) {
            $this->assertFalse($report->isComplete());
            $this->assertCount(1, $report->failures);
            $this->assertSame(ProviderFailure::NO_MODULE_SOURCE, $report->failures[0]->reason);
            $this->assertSame(\PDOException::class, $report->failures[0]->errorClass);
        }
        // The silent core previews nothing, so only the export and the
        // overview have a core entry to show that it still answered.
        $this->assertSame(['core'], array_map(static fn($m) => $m->moduleId, $export->modules));
        $this->assertSame(['core'], array_map(static fn($m) => $m->moduleId, $overview->modules));
        $this->assertSame('1', $export->modules[0]->export->blocks[0]->records[0]['Identifiant Desk']);
    }

    public function testTheTaskContextWithoutASourceGivesAnOrchestratorThatSaysSo(): void
    {
        $this->assertSame($this->context->privacy(), $this->context->privacy());
        $this->assertFalse($this->context->privacy()->processings()->isComplete());
    }

    public function testAPreviewRunsInRoundsUntilTheBusinessReferencesStopGrowing(): void
    {
        $report = $this->orchestrator([
            new ModulePrivacyEntry('consumer', 'Courrier entrant', false, null, ConsumerDataProvider::class),
            new ModulePrivacyEntry('owner', 'Location', true, null, OwnerDataProvider::class),
        ])->erasurePreview(new PrivacySubject([1]), self::context());

        $this->assertTrue($report->isComplete());
        $this->assertTrue($report->context->isDeleted('booking', '42'));
        $consumer = $report->previewOf('consumer');
        $this->assertNotNull($consumer, 'The disabled consumer counts the rows under the booking the owner deletes.');
        $this->assertSame(3, $consumer->countOf(ErasureAction::Delete));
        $this->assertSame(4, $report->countOf(ErasureAction::Delete));
        $this->assertNull($report->previewOf('core'), 'A module with nothing to erase is left out of the report.');
    }

    public function testRoundsThatNeverSettleAreReportedRatherThanTrusted(): void
    {
        $report = $this->orchestrator([
            new ModulePrivacyEntry('endless', 'Sans fin', true, null, EndlessReferencesDataProvider::class),
        ])->erasurePreview(new PrivacySubject([1]), self::context());

        $this->assertFalse($report->isComplete());
        $this->assertSame(ProviderFailure::REFERENCES_NOT_SETTLED, $report->failures[0]->reason);
    }

    public function testAProviderThatThrowsInAPreviewMakesTheReportIncompleteAndTheOthersStillAnswer(): void
    {
        $report = $this->orchestrator([
            new ModulePrivacyEntry('broken', 'Cassé', true, null, ThrowingDataProvider::class),
            new ModulePrivacyEntry('owner', 'Location', true, null, OwnerDataProvider::class),
        ])->erasurePreview(new PrivacySubject([1]), self::context());

        $this->assertFalse($report->isComplete());
        $this->assertCount(1, $report->failures);
        $this->assertNotNull($report->previewOf('owner'));
    }

    public function testDeclarationsThatBreakTheInterfacesPromiseAreAFailureNotACompleteOverview(): void
    {
        $overview = $this->orchestrator([
            new ModulePrivacyEntry('empty', 'Vide', true, EmptyProcessingDeclarations::class, null),
            new ModulePrivacyEntry('invalid', 'Invalide', true, InvalidProcessingDeclarations::class, null),
            new ModulePrivacyEntry('owner', 'Location', true, OwnerProcessingDeclarations::class, null),
        ])->processings();

        $this->assertFalse($overview->isComplete());
        $this->assertSame(['core', 'owner'], array_map(static fn($m) => $m->moduleId, $overview->modules));
        $reasons = [];
        foreach ($overview->failures as $failure) {
            $reasons[$failure->moduleId] = $failure->reason;
        }
        $this->assertSame(
            ['empty' => ProviderFailure::PROVIDER_FAILED, 'invalid' => ProviderFailure::PROVIDER_FAILED],
            self::sorted($reasons)
        );
    }

    public function testAnExceptionWhileLoadingTheClassOrAskingItsModuleIdIsAFailureNotACrash(): void
    {
        $haunted = 'Modules\\Haunted\\Privacy\\HauntedPersonalDataProvider';
        $autoloader = static function (string $class) use ($haunted): void {
            if ($class === $haunted) {
                throw new \LogicException('its parent class is gone');
            }
        };
        spl_autoload_register($autoloader);
        try {
            $report = $this->orchestrator([
                new ModulePrivacyEntry('haunted', 'Hanté', true, null, $haunted),
                new ModulePrivacyEntry('nameless', 'Sans nom', true, null, ThrowingModuleIdDataProvider::class),
                new ModulePrivacyEntry('owner', 'Location', true, null, OwnerDataProvider::class),
            ])->export(new PrivacySubject([1]));
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertFalse($report->isComplete());
        $this->assertSame(['core', 'owner'], array_map(static fn($m) => $m->moduleId, $report->modules));
        $failures = [];
        foreach ($report->failures as $failure) {
            $failures[$failure->moduleId] = [$failure->reason, $failure->errorClass];
        }
        ksort($failures);
        $this->assertSame([
            'haunted' => [ProviderFailure::CONSTRUCTION_FAILED, \LogicException::class],
            'nameless' => [ProviderFailure::CONSTRUCTION_FAILED, \RuntimeException::class],
        ], $failures);
    }

    public function testAModuleIdAskedOnlyOnceByTheRegistryNamesTheFailureWithoutCrashingTheReport(): void
    {
        $entries = [
            new ModulePrivacyEntry(
                'fickle',
                'Capricieux',
                true,
                OnceOnlyModuleIdDeclarations::class,
                OnceOnlyModuleIdDataProvider::class
            ),
            new ModulePrivacyEntry('owner', 'Location', true, OwnerProcessingDeclarations::class, OwnerDataProvider::class),
        ];
        $subject = new PrivacySubject([1]);

        $overview = $this->orchestrator($entries)->processings();
        $export = $this->orchestrator($entries)->export($subject);
        $preview = $this->orchestrator($entries)->erasurePreview($subject, self::context());

        $this->assertSame(['core', 'owner'], array_map(static fn($m) => $m->moduleId, $overview->modules));
        $this->assertSame(['core', 'owner'], array_map(static fn($m) => $m->moduleId, $export->modules));
        $this->assertNotNull($preview->previewOf('owner'));
        foreach ([$overview->failures, $export->failures, $preview->failures] as $failures) {
            $this->assertCount(1, $failures);
            $this->assertSame('fickle', $failures[0]->moduleId);
            $this->assertSame('Capricieux', $failures[0]->moduleName);
            $this->assertSame(ProviderFailure::PROVIDER_FAILED, $failures[0]->reason);
        }
    }

    public function testTheCoresOwnProviderPassesThroughTheSameBoundaryAsAModules(): void
    {
        $orchestrator = new PrivacyOrchestrator(
            new PrivacyProviderRegistry(
                new FixedPrivacySource([new ModulePrivacyEntry('owner', 'Location', true, null, OwnerDataProvider::class)]),
                $this->context,
                null,
                new ThrowingModuleIdCoreProvider()
            ),
            $this->context->settings
        );

        $report = $orchestrator->export(new PrivacySubject([1]));

        $this->assertSame(['owner'], array_map(static fn($m) => $m->moduleId, $report->modules));
        $this->assertCount(1, $report->failures);
        $this->assertSame(PrivacyProviderRegistry::CORE_MODULE_ID, $report->failures[0]->moduleId);
        $this->assertSame(ProviderFailure::CONSTRUCTION_FAILED, $report->failures[0]->reason);
        $this->assertSame(\RuntimeException::class, $report->failures[0]->errorClass);
    }

    public function testABrokenDeclarationsClassIsNotReportedAsADataProvider(): void
    {
        $overview = $this->orchestrator([
            new ModulePrivacyEntry('absent', 'Absent', true, 'Modules\\Absent\\Privacy\\Nowhere', null),
            new ModulePrivacyEntry('wrong', 'Mauvais', true, NotAProvider::class, null),
        ])->processings();

        $this->assertCount(2, $overview->failures);
        foreach ($overview->failures as $failure) {
            $this->assertStringNotContainsString('fournisseur de données', $failure->message());
        }
    }

    public function testAChainLongerThanTheProviderCountStillSettles(): void
    {
        $report = $this->orchestrator([
            new ModulePrivacyEntry('chained', 'Enchaîné', true, null, ChainedReferencesDataProvider::class),
        ])->erasurePreview(new PrivacySubject([1]), self::context());

        $this->assertTrue($report->isComplete(), 'Two providers, six links: the rounds follow the chain to its end.');
        $this->assertCount(ChainedReferencesDataProvider::LENGTH, $report->context->deletedReferencesOf('chain'));
    }

    public function testAnIncompleteSubjectMakesTheReportsIncomplete(): void
    {
        $orchestrator = $this->orchestrator([]);
        $subject = new PrivacySubject([1], [], [], [], false);

        $export = $orchestrator->export($subject);
        $preview = $orchestrator->erasurePreview($subject, self::context());

        $this->assertFalse($export->isComplete());
        $this->assertSame(ProviderFailure::SUBJECT_INCOMPLETE, $export->failures[0]->reason);
        $this->assertFalse($preview->isComplete());
        $this->assertSame(ProviderFailure::SUBJECT_INCOMPLETE, $preview->failures[0]->reason);
        $this->assertTrue($orchestrator->export(new PrivacySubject([1]))->isComplete());
    }

    public function testAnEmptySubjectDesignatesNobodyAndIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->orchestrator([])->export(new PrivacySubject());
    }

    private function setting(?string $moduleId, string $key, string $value): void
    {
        $this->pdo->prepare(
            "INSERT INTO settings (module_id, setting_key, setting_value, label, description) VALUES (?, ?, ?, 'x', 'x')"
        )->execute([$moduleId, $key, $value]);
        $this->context->settings->clearCache();
    }

    /**
     * A module whose activity check crashes keeps the person, and says so
     * once in the journal — never with the subject or the exception's
     * message (PR #2107 review).
     */
    public function testAnActivityCheckThatCrashesKeepsThePersonAndIsJournaledOnce(): void
    {
        $orchestrator = new PrivacyOrchestrator(
            new PrivacyProviderRegistry(
                new FixedPrivacySource([
                    new ModulePrivacyEntry('broken', 'Cassé', true, null, ThrowingActivityDataProvider::class),
                ]),
                $this->context,
                null,
                new SilentCoreProvider()
            ),
            $this->context->settings,
            ErasureServices::fromContext($this->context)
        );
        $since = new \DateTimeImmutable('2026-01-01 00:00:00');

        $this->assertTrue($orchestrator->isActiveSince(new PrivacySubject([1]), $since));
        $this->assertTrue($orchestrator->isActiveSince(new PrivacySubject([2]), $since));

        $rows = $this->pdo
            ->query("SELECT level, context FROM event_log WHERE event_type = 'privacy_retention_activity_failed'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'Once per module, not once per person.');
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertSame(
            ['module_id' => 'broken', 'error_class' => \RuntimeException::class],
            json_decode((string) $rows[0]['context'], true)
        );
    }

    /** @param list<ModulePrivacyEntry> $entries */
    private function orchestrator(array $entries): PrivacyOrchestrator
    {
        return new PrivacyOrchestrator(
            new PrivacyProviderRegistry(new FixedPrivacySource($entries), $this->context, null, new SilentCoreProvider()),
            $this->context->settings
        );
    }

    private static function context(): ErasureContext
    {
        return new ErasureContext(ErasureOrigin::Request, new \DateTimeImmutable('2026-12-02 10:00:00'));
    }

    /**
     * @param array<string, string> $reasons
     * @return array<string, string>
     */
    private static function sorted(array $reasons): array
    {
        ksort($reasons);

        return $reasons;
    }
}

final class FixedPrivacySource implements ModulePrivacySource
{
    /** @param list<ModulePrivacyEntry> $entries */
    public function __construct(private readonly array $entries)
    {
    }

    public function modulePrivacyEntries(): array
    {
        return $this->entries;
    }
}

/** A module list that cannot be read: the module registry table, say. */
final class ThrowingPrivacySource implements ModulePrivacySource
{
    public function modulePrivacyEntries(): array
    {
        throw new \PDOException('SQLSTATE[42S02]: module_registry is gone');
    }
}

/** The core's place in the registry, holding nothing: the modules are what these tests watch. */
final class SilentCoreProvider implements PersonalDataProvider
{
    public function moduleId(): string
    {
        return PrivacyProviderRegistry::CORE_MODULE_ID;
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return new PersonalDataExport([new PersonalDataBlock('Fiche de membre', [['Identifiant Desk' => '1']])]);
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return ErasurePreview::none();
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}

/** The core's place, failing when asked which module it belongs to. */
final class ThrowingModuleIdCoreProvider implements PersonalDataProvider
{
    public function moduleId(): string
    {
        throw new \RuntimeException('secret detail that must not reach a report');
    }

    public function export(PrivacySubject $subject): PersonalDataExport
    {
        return PersonalDataExport::none();
    }

    public function erasurePreview(PrivacySubject $subject, ErasureContext $context): ErasurePreview
    {
        return ErasurePreview::none();
    }

    public function erase(PrivacySubject $subject, ErasurePlan $plan, ErasureContext $context): ErasureResult
    {
        return ErasureResult::nothing();
    }
}
