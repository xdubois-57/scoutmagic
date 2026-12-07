<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Review;

use Core\Config\SettingException;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Maintenance\Task\ResetSettingsHandler;
use Core\Module\ModuleManager;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacyOrchestrator;
use Core\Privacy\Register\PrivacyRegisterService;
use Core\Privacy\Register\RegisterChange;
use Core\Privacy\Register\RegisterComplementRepository;
use Core\Privacy\Register\UnitProcessingRepository;
use Core\Privacy\Review\PrivacyReviewAttentionProvider;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Privacy\Review\RegisterPolicyChanges;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Privacy\Fixtures\OwnerProcessingDeclarations;
use Tests\UsesProductionEngine;

/**
 * The annual review and the link from the register to the policy
 * (chantier RGPD, IT-09), on the engine production runs: a save of the
 * register that touches what the policy says is noted in the register's
 * own transaction, behind a locking read of the one setting that holds
 * the notes; the confirmation keeps its year, date and author and forgets
 * the notes it covered; the attention points cite what changed without a
 * word of the unit's text.
 */
#[Group('database')]
final class PrivacyReviewOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const SECRET_TEXT = 'Classeur rouge de Jeanne Dupont au local';

    private \PDO $pdo;

    private EncryptionService $encryption;

    private SettingService $settings;

    /** @var list<ModulePrivacyEntry> */
    private array $modules = [];

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        PrivacyReviewService::registerSettings($this->settings);
        $this->modules = [new ModulePrivacyEntry('owner', 'Location', true, OwnerProcessingDeclarations::class, null)];
        $this->today = new \DateTimeImmutable('2026-12-07 10:00:00');
    }

    // ── What a save of the register notes ──────────────────────────────

    public function testAChangeOfWhatThePolicySaysIsNotedByReferenceAndKeyOnly(): void
    {
        $this->register()->saveComplement(
            'owner/bookings',
            ['recipients' => self::SECRET_TEXT, 'notes' => self::SECRET_TEXT],
            $this->today
        );

        $this->assertSame(['declared:owner/bookings' => ['recipients']], $this->review()->pendingChanges()->entries());
        $stored = $this->storedChanges();
        $this->assertStringNotContainsString('Jeanne', $stored, 'No text of the unit in the setting.');
    }

    public function testARemarkANameOrASecurityMeasureIsNotNoted(): void
    {
        $register = $this->register();
        $register->saveComplement('owner/bookings', ['notes' => 'Une remarque'], $this->today);
        $created = $register->saveUnitProcessing(null, ['name' => 'Fichier', 'purpose' => 'Camp', 'legal_basis' => 'consent'], $this->today);
        $this->confirmNow();

        $register->saveUnitProcessing(
            $created->processingId,
            ['name' => 'Fichier renommé', 'purpose' => 'Camp', 'legal_basis' => 'consent', 'security' => 'Armoire fermée',
                'medium' => 'Papier', 'data_subjects' => 'Les animés'],
            $this->today
        );
        $register->saveComplement('owner/bookings', ['notes' => 'Une autre remarque'], $this->today);

        $this->assertTrue($this->review()->pendingChanges()->isEmpty());
    }

    public function testCreatingRewritingAndDeletingAProcessingOfTheUnitAreNoted(): void
    {
        $register = $this->register();
        $created = $register->saveUnitProcessing(
            null,
            ['name' => self::SECRET_TEXT, 'purpose' => 'Camp', 'data_categories' => 'Régimes', 'legal_basis' => 'consent'],
            $this->today
        );
        $id = (int) $created->processingId;
        $reference = RegisterPolicyChanges::unitReference($id);
        $this->assertSame([$reference => ['purpose', 'data_categories', 'legal_basis']], $this->review()->pendingChanges()->entries());

        $this->confirmNow();
        $register->saveUnitProcessing($id, ['name' => self::SECRET_TEXT, 'purpose' => 'Camp', 'data_categories' => 'Régimes',
            'retention' => 'Un an', 'legal_basis' => 'legitimate_interest'], $this->today);
        $this->assertSame([$reference => ['retention', 'legal_basis']], $this->review()->pendingChanges()->entries());

        $this->assertTrue($register->deleteUnitProcessing($id));
        $this->assertSame(
            [$reference => ['retention', 'legal_basis', RegisterPolicyChanges::REMOVED]],
            $this->review()->pendingChanges()->entries()
        );
        $this->assertFalse($register->deleteUnitProcessing($id), 'Gone: nothing to delete, nothing more to note.');
    }

    public function testAnEmptiedComplementNotesTheFieldsItTookAway(): void
    {
        $register = $this->register();
        $register->saveComplement('owner/bookings', ['transfers' => 'Drive aux États-Unis', 'notes' => 'x'], $this->today);
        $this->confirmNow();

        $change = $register->saveComplement('owner/bookings', [], $this->today);

        $this->assertTrue($change->removed);
        $this->assertSame(['declared:owner/bookings' => ['transfers']], $this->review()->pendingChanges()->entries());
    }

    /**
     * The note is written in the register's transaction: a note that
     * cannot be written takes the register's write with it, so the register
     * never changes without the review hearing of it.
     */
    public function testANoteThatCannotBeWrittenTakesTheRegistersWriteWithIt(): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE module_id IS NULL AND setting_key = ?')
            ->execute([PrivacyReviewService::CHANGES_SETTING]);

        try {
            $this->register()->saveUnitProcessing(null, ['name' => 'N', 'purpose' => 'P', 'legal_basis' => 'consent'], $this->today);
            $this->fail('The save went through without its note.');
        } catch (SettingException) {
            // expected
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_processings')->fetchColumn());
        $this->assertFalse($this->pdo->inTransaction());
    }

    // ── The locks ──────────────────────────────────────────────────────

    /**
     * The locking read of the notes holds their row, and their row only:
     * another session's write to it waits, a write to another setting goes
     * through. Asserted first, since every guarantee below rests on it.
     */
    public function testTheLockingReadHoldsTheNotesRowAndNoOther(): void
    {
        $other = $this->secondConnection();
        $probes = [];

        $this->settings->transactionally(function () use ($other, &$probes): void {
            $this->settings->lockedValue(PrivacyReviewService::CHANGES_SETTING);
            $probes['notes'] = self::probe(static fn () => $other->prepare(
                'UPDATE settings SET setting_value = ? WHERE module_id IS NULL AND setting_key = ?'
            )->execute(['x', PrivacyReviewService::CHANGES_SETTING]));
            $probes['month'] = self::probe(static fn () => $other->prepare(
                'UPDATE settings SET setting_value = ? WHERE module_id IS NULL AND setting_key = ?'
            )->execute(['6', PrivacyReviewService::REVIEW_MONTH_SETTING]));
        });

        $this->assertSame(['notes' => 'the other session waited', 'month' => 'the other session wrote'], $probes);
    }

    /**
     * Two saves of two different entries both read, merge and write the
     * notes: the second waits for the first to commit, then merges into
     * what it wrote — neither note is lost.
     */
    public function testASaveOfTheRegisterHoldsTheNotesUntilItCommits(): void
    {
        $other = $this->secondConnection();
        $probe = null;
        $review = new class ($this->settings, function () use ($other, &$probe): void {
            $probe = self::probe(static function () use ($other): void {
                $other->beginTransaction();
                try {
                    $other->prepare('SELECT setting_value FROM settings WHERE module_id IS NULL AND setting_key = ? FOR UPDATE')
                        ->execute([PrivacyReviewService::CHANGES_SETTING]);
                } finally {
                    $other->rollBack();
                }
            });
        }) extends PrivacyReviewService {
            public function __construct(SettingService $settings, private \Closure $afterTheNote)
            {
                parent::__construct($settings);
            }

            public function recordRegisterChange(string $reference, RegisterChange $change): void
            {
                parent::recordRegisterChange($reference, $change);
                ($this->afterTheNote)();
            }
        };

        $this->register($review)->saveComplement('owner/bookings', ['retention' => 'Cinq ans'], $this->today);
        $this->register()->saveUnitProcessing(null, ['name' => 'N', 'purpose' => 'P', 'legal_basis' => 'consent'], $this->today);

        $this->assertSame('the other session waited', $probe);
        $this->assertCount(2, $this->review()->pendingChanges()->entries(), 'Both notes are kept.');
    }

    // ── The confirmation ───────────────────────────────────────────────

    public function testTheConfirmationKeepsItsYearDateAndAuthorAndForgetsTheNotesItCovered(): void
    {
        $this->register()->saveComplement('owner/bookings', ['recipients' => 'Le comité'], $this->today);
        $this->assertTrue($this->review()->isDue($this->today));

        $review = $this->review()->confirm(42, $this->today, $this->review()->changesToken());

        $this->assertNotNull($review);
        $this->assertSame(2026, $review->year);
        $last = $this->review()->lastReview();
        $this->assertNotNull($last);
        $this->assertSame(2026, $last->year);
        $this->assertSame('2026-12-07 10:00:00', $last->confirmedAt?->format('Y-m-d H:i:s'));
        $this->assertSame(42, $last->confirmedBy);
        $this->assertTrue($this->review()->pendingChanges()->isEmpty());
        $this->assertFalse($this->review()->isDue($this->today));
        $this->assertTrue($this->review()->isDue(new \DateTimeImmutable('2027-01-01 00:00:00')), 'Due again next January.');
    }

    public function testWithTheReviewInJuneAConfirmationInMarchClosesLastYearsReview(): void
    {
        $this->settings->set(PrivacyReviewService::REVIEW_MONTH_SETTING, '6');

        $review = $this->review()->confirm(1, new \DateTimeImmutable('2027-03-10 12:00:00'), $this->review()->changesToken());

        $this->assertSame(2026, $review?->year);
        $this->assertFalse($this->review()->isDue(new \DateTimeImmutable('2027-05-31 12:00:00')));
        $this->assertTrue($this->review()->isDue(new \DateTimeImmutable('2027-06-01 12:00:00')));
    }

    public function testAConfirmationIsRefusedWhenTheRegisterChangedSinceThePageWasShown(): void
    {
        $shown = $this->review()->changesToken();
        $this->register()->saveComplement('owner/bookings', ['data_categories' => 'Téléphone'], $this->today);

        $this->assertNull($this->review()->confirm(1, $this->today, $shown));
        $this->assertNull($this->review()->lastReview(), 'Nothing recorded.');
        $this->assertFalse($this->review()->pendingChanges()->isEmpty(), 'The change waits for the next review.');
    }

    public function testAPageShownBetweenTwoChangesOfTheSameFieldIsRefused(): void
    {
        $this->register()->saveComplement('owner/bookings', ['recipients' => 'Le comité'], $this->today);
        $shown = $this->review()->changesToken();
        $listed = $this->review()->pendingChanges()->entries();

        // The same field again: nothing new to list, a change all the same.
        $this->register()->saveComplement('owner/bookings', ['recipients' => 'Le comité et le trésorier'], $this->today);
        $this->assertSame($listed, $this->review()->pendingChanges()->entries());

        $this->assertNull($this->review()->confirm(1, $this->today, $shown), 'The page shown before it is stale.');
        $this->assertNull($this->review()->lastReview());
        $this->assertNotNull($this->review()->confirm(1, $this->today, $this->review()->changesToken()));
    }

    public function testAPageShownWithNoChangeIsStaleOnceSomeoneElseConfirmedAChange(): void
    {
        // Shown with nothing to follow…
        $shown = $this->review()->changesToken();
        // …then the register changes and someone else confirms the review.
        $this->register()->saveComplement('owner/bookings', ['recipients' => 'Le comité'], $this->today);
        $this->assertNotNull($this->review()->confirm(42, $this->today, $this->review()->changesToken()));
        $this->assertTrue($this->review()->pendingChanges()->isEmpty());

        // The list is empty again, the first page is stale all the same.
        $later = new \DateTimeImmutable('2026-12-08 09:00:00');
        $this->assertNull($this->review()->confirm(7, $later, $shown));
        $last = $this->review()->lastReview();
        $this->assertSame(42, $last?->confirmedBy, 'The author of the review is not replaced.');
        $this->assertSame('2026-12-07 10:00:00', $last?->confirmedAt?->format('Y-m-d H:i:s'));

        // Two confirmations in a row never leave the same token either.
        $first = $this->review()->changesToken();
        $this->assertNotNull($this->review()->confirm(42, $later, $first));
        $this->assertNotSame($first, $this->review()->changesToken());
    }

    public function testAConfirmationNeverLowersALaterYearAndStillRecordsItsDateAndAuthor(): void
    {
        $january = new \DateTimeImmutable('2026-01-15 09:00:00');
        $this->assertSame(2026, $this->review()->confirm(1, $january, $this->review()->changesToken())?->year);

        // The month moved to June: in February, the review due is last
        // year's (2025) — already behind the one confirmed in January.
        $this->settings->set(PrivacyReviewService::REVIEW_MONTH_SETTING, '6');
        $february = new \DateTimeImmutable('2026-02-20 14:30:00');
        $this->register()->saveComplement('owner/bookings', ['recipients' => 'Le comité'], $february);

        $review = $this->review()->confirm(7, $february, $this->review()->changesToken());

        $this->assertSame(2026, $review?->year, 'The year never goes down.');
        $last = $this->review()->lastReview();
        $this->assertSame(2026, $last?->year);
        $this->assertSame('2026-02-20 14:30:00', $last?->confirmedAt?->format('Y-m-d H:i:s'), 'The latest confirmation\'s date…');
        $this->assertSame(7, $last?->confirmedBy, '…and author.');
        $this->assertTrue($this->review()->pendingChanges()->isEmpty(), 'The changes it covered are forgotten.');
        $this->assertFalse($this->review()->isDue(new \DateTimeImmutable('2026-06-15 12:00:00')), 'Not due again in June 2026…');
        $this->assertTrue($this->review()->isDue(new \DateTimeImmutable('2027-06-01 12:00:00')), '…but in June 2027.');
    }

    // ── The reset of the settings ──────────────────────────────────────

    public function testAResetOfTheSettingsKeepsTheReviewsRecordsAndResetsItsMonth(): void
    {
        $this->settings->set(PrivacyReviewService::REVIEW_MONTH_SETTING, '6');
        $this->register()->saveComplement('owner/bookings', ['recipients' => 'Le comité'], $this->today);
        $this->review()->confirm(42, $this->today, $this->review()->changesToken());
        $this->register()->saveComplement('owner/bookings', ['transfers' => 'Aucun'], $this->today);
        $changes = $this->settings->get(PrivacyReviewService::CHANGES_SETTING);
        $this->assertNotSame('', $changes);

        $this->settings->resetAllToDefaults(ResetSettingsHandler::KEPT_ON_RESET);

        $this->assertSame(1, $this->review()->reviewMonth(), 'The month is configuration: reset.');
        $last = $this->review()->lastReview();
        $this->assertSame(2026, $last?->year, 'The confirmed review is a record: kept…');
        $this->assertSame('2026-12-07 10:00:00', $last?->confirmedAt?->format('Y-m-d H:i:s'));
        $this->assertSame(42, $last?->confirmedBy);
        $this->assertSame($changes, $this->settings->get(PrivacyReviewService::CHANGES_SETTING), '…and so are the changes waiting.');
        $this->assertSame(
            ['privacy_review_confirmed_year', 'privacy_review_confirmed_at', 'privacy_review_confirmed_by', 'privacy_register_policy_changes'],
            ResetSettingsHandler::KEPT_ON_RESET
        );

        $this->settings->resetAllToDefaults();
        $this->assertSame(
            2026,
            $this->review()->lastReview()?->year,
            'Without the list too: the records are internal settings, which no reset touches (IT-12).'
        );
    }

    // ── The attention points ───────────────────────────────────────────

    public function testTheAnnualPointShowsUntilTheYearsReviewIsConfirmed(): void
    {
        $points = $this->provider()->collect(1);
        $this->assertCount(1, $points);
        $this->assertSame('Revoir le registre et la politique RGPD', $points[0]->title);
        $this->assertStringContainsString('jamais été revus', $points[0]->why);
        $this->assertSame('/config/rgpd/revue', $points[0]->actionUrl);

        $this->confirmNow();

        $this->assertSame([], $this->provider()->collect(1));
        $next = $this->provider(new \DateTimeImmutable('2027-01-04 08:00:00'))->collect(1);
        $this->assertCount(1, $next);
        $this->assertStringContainsString('celle de 2026', $next[0]->why);
    }

    public function testTheChangePointCitesWhatChangedAndNeverTheUnitsText(): void
    {
        $register = $this->register();
        $this->confirmNow();
        $register->saveComplement('owner/bookings', ['recipients' => self::SECRET_TEXT, 'retention' => 'Cinq ans'], $this->today);
        $register->saveUnitProcessing(null, ['name' => self::SECRET_TEXT, 'purpose' => self::SECRET_TEXT, 'legal_basis' => 'consent'], $this->today);

        $points = $this->provider()->collect(1);

        $this->assertCount(1, $points);
        $this->assertSame('Le registre a changé : la politique RGPD est peut-être à revoir', $points[0]->title);
        $this->assertStringContainsString(
            'les destinataires et la durée de conservation de « Réservations » (Location)',
            $points[0]->why
        );
        $this->assertStringContainsString('la finalité et la base légale d\'un traitement propre à l\'unité', $points[0]->why);
        $this->assertStringNotContainsString('Jeanne', $points[0]->why);
        $this->assertSame('/config/rgpd/revue', $points[0]->actionUrl);

        $this->review()->confirm(1, $this->today, $this->review()->changesToken());
        $this->assertSame([], $this->provider()->collect(1));
    }

    public function testAProcessingNoLongerDeclaredIsStillCited(): void
    {
        $this->confirmNow();
        $this->register()->saveComplement('owner/bookings', ['transfers' => 'Oui'], $this->today);
        $this->modules = [];

        $points = $this->provider()->collect(1);

        $this->assertStringContainsString('les transferts hors de l\'Espace économique européen d\'un traitement que le site ne déclare plus', $points[0]->why);
    }

    public function testTheReviewPageNamesEachProcessingTheUnitsOwnIncluded(): void
    {
        $register = $this->register();
        $kept = $register->saveUnitProcessing(null, ['name' => 'Dossier partagé', 'purpose' => 'P', 'legal_basis' => 'consent'], $this->today);
        $gone = $register->saveUnitProcessing(null, ['name' => 'Ancien fichier', 'purpose' => 'P', 'legal_basis' => 'consent'], $this->today);
        $register->deleteUnitProcessing((int) $gone->processingId);
        $register->saveComplement('owner/bookings', ['data_categories' => 'Téléphone'], $this->today);

        $rows = $this->review()->pendingChangeRows($register->register());

        $this->assertSame([
            ['label' => '« Dossier partagé » (traitement propre à l\'unité)', 'anchor' => 'registre-unite-' . $kept->processingId,
                'changed' => 'la finalité et la base légale'],
            ['label' => 'Un traitement propre à l\'unité, supprimé depuis', 'anchor' => null,
                'changed' => 'la finalité, la base légale et sa suppression'],
            ['label' => '« Réservations » (Location)', 'anchor' => 'registre-owner-bookings', 'changed' => 'les données'],
        ], $rows);
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function confirmNow(): void
    {
        $this->assertNotNull($this->review()->confirm(1, $this->today, $this->review()->changesToken()));
    }

    private function storedChanges(): string
    {
        $statement = $this->pdo->prepare('SELECT setting_value FROM settings WHERE module_id IS NULL AND setting_key = ?');
        $statement->execute([PrivacyReviewService::CHANGES_SETTING]);

        return (string) $statement->fetchColumn();
    }

    private function review(): PrivacyReviewService
    {
        return new PrivacyReviewService($this->settings);
    }

    private function provider(?\DateTimeImmutable $today = null): PrivacyReviewAttentionProvider
    {
        $today ??= $this->today;

        return new PrivacyReviewAttentionProvider(
            $this->review(),
            $this->orchestrator(),
            static fn (): \DateTimeImmutable => $today
        );
    }

    private function orchestrator(): PrivacyOrchestrator
    {
        $modules = $this->modules;
        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings,
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            privacySource: new class ($modules) implements ModulePrivacySource {
                /** @param list<ModulePrivacyEntry> $entries */
                public function __construct(private readonly array $entries)
                {
                }

                public function modulePrivacyEntries(): array
                {
                    return $this->entries;
                }
            }
        );

        return $context->privacy();
    }

    private function register(?PrivacyReviewService $review = null): PrivacyRegisterService
    {
        $orchestrator = $this->orchestrator();

        return new PrivacyRegisterService(
            $orchestrator,
            new RgpdContentService($this->createStub(ModuleManager::class), $this->settings, $orchestrator),
            new RegisterComplementRepository($this->pdo, $this->encryption),
            new UnitProcessingRepository($this->pdo, $this->encryption),
            $review ?? $this->review()
        );
    }

    /**
     * What a write from another session met: the lock (it waited, then
     * timed out), or nothing (it went through).
     */
    private static function probe(\Closure $write): string
    {
        try {
            $write();

            return 'the other session wrote';
        } catch (\PDOException $e) {
            // 1205: ER_LOCK_WAIT_TIMEOUT. Anything else proves nothing.
            return (int) ($e->errorInfo[1] ?? 0) === 1205 ? 'the other session waited' : 'failed: ' . $e->getMessage();
        }
    }

    /** Another session on this class's database, that gives up a lock wait after a second. */
    private function secondConnection(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }
}
