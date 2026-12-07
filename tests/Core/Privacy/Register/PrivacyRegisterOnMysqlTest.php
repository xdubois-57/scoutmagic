<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Register;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\AdvisoryLock;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Module\SubProcessorProvider;
use Core\Module\SubProcessorView;
use Core\Privacy\LegalBasis;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Register\PrivacyRegisterService;
use Core\Privacy\Register\RegisterComplement;
use Core\Privacy\Register\RegisterComplementRepository;
use Core\Privacy\Register\RegisterInputException;
use Core\Privacy\Register\UnitProcessing;
use Core\Privacy\Register\UnitProcessingRepository;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Privacy\Fixtures\OwnerProcessingDeclarations;
use Tests\UsesProductionEngine;

/**
 * The register of processing activities (chantier RGPD, IT-08), on the
 * engine production runs: its two tables (an upsert on a unique index, a
 * NULL for an empty field, every text encrypted at rest) and the service
 * that assembles the register from the declarations and writes the unit's
 * part — adding to a declaration, never correcting one.
 */
#[Group('database')]
final class PrivacyRegisterOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const SECRET_TEXT = 'Classeur rouge de Jeanne Dupont au local';

    private \PDO $pdo;

    private EncryptionService $encryption;

    private SettingService $settings;

    private RegisterComplementRepository $complements;

    private UnitProcessingRepository $processings;

    /** @var list<ModulePrivacyEntry> */
    private array $modules = [];

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->complements = new RegisterComplementRepository($this->pdo, $this->encryption);
        $this->processings = new UnitProcessingRepository($this->pdo, $this->encryption);
        $this->modules = [
            new ModulePrivacyEntry('owner', 'Location', true, OwnerProcessingDeclarations::class, null),
            new ModulePrivacyEntry('asleep', 'Endormi', false, OwnerProcessingDeclarations::class, null),
        ];
    }

    // ── The repositories ───────────────────────────────────────────────

    public function testAComplementIsOneRowPerProcessingAndTheLastSaveWins(): void
    {
        $at = new \DateTimeImmutable('2026-12-06 10:00:00');
        $this->complements->save(new RegisterComplement('core', 'member_records', ['notes' => 'Premier']), $at);
        $this->complements->save(
            new RegisterComplement('core', 'member_records', ['recipients' => 'Le comité', 'notes' => 'Second']),
            $at->modify('+1 minute')
        );

        $this->assertSame(1, $this->rows('privacy_register_complements'));
        $stored = $this->complements->find('core', 'member_records');
        $this->assertNotNull($stored);
        $this->assertSame('Second', $stored->values['notes']);
        $this->assertSame('Le comité', $stored->values['recipients']);
        $this->assertSame('', $stored->values['transfers']);
        $this->assertSame('2026-12-06 10:01:00', $stored->updatedAt?->format('Y-m-d H:i:s'));
        $this->assertCount(1, $this->complements->findFor([['core', 'member_records'], ['core', 'security']]));
        $this->assertSame([], $this->complements->findFor([['core', 'security']]));
        $this->assertSame([], $this->complements->findFor([]));
    }

    /**
     * The read, the comparison and the write of a complement hold one lock:
     * a second superadmin's save, probed right after the first one has read
     * the complement, waits — it cannot change the row the first is
     * comparing against, so the journal never names the wrong fields.
     */
    public function testASecondSaveOfAComplementWaitsForTheFirstToWrite(): void
    {
        $this->complements->save(new RegisterComplement('owner', 'bookings', ['notes' => 'Avant']), new \DateTimeImmutable());
        $other = $this->secondConnection();
        $probe = null;
        $complements = new class ($this->pdo, $this->encryption, function () use ($other, &$probe): void {
            $probe = self::probe(static fn () => $other->exec(
                "UPDATE privacy_register_complements SET notes_encrypted = NULL WHERE module_id = 'owner'"
            ));
        }) extends RegisterComplementRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private \Closure $afterTheRead)
            {
                parent::__construct($pdo, $encryption);
            }

            public function findForUpdate(string $moduleId, string $processingKey): ?RegisterComplement
            {
                $complement = parent::findForUpdate($moduleId, $processingKey);
                ($this->afterTheRead)();

                return $complement;
            }
        };

        $change = $this->service(complements: $complements)
            ->saveComplement('owner/bookings', ['notes' => 'Après', 'recipients' => 'Le comité'], new \DateTimeImmutable());

        $this->assertSame('the other session waited', $probe);
        $this->assertSame(['recipients', 'notes'], $change->fields);
        $this->assertSame('Après', $this->complements->find('owner', 'bookings')?->values['notes']);
        $this->assertFalse($this->pdo->inTransaction(), 'The lock is released once the save is written.');
    }

    /**
     * A complement nobody sees — a disabled module's, a declaration that
     * went — is never decrypted: one that would no longer open breaks
     * neither the page nor the exports, and stays stored.
     */
    /**
     * A complement not yet written has no row for FOR UPDATE to hold: two
     * first saves would each compare against nothing. The save is claimed
     * by name instead, and the second one is told to try again.
     */
    public function testAFirstSaveOfAComplementRefusesASecondOneUnderWay(): void
    {
        $other = $this->secondConnection();
        $name = RegisterComplementRepository::saveLock('core', 'member_records');
        $this->assertTrue(AdvisoryLock::acquire($other, $name));

        try {
            $this->service()->saveComplement('core/member_records', ['notes' => 'Second'], new \DateTimeImmutable());
            $this->fail('A save under way elsewhere refuses this one.');
        } catch (RegisterInputException $e) {
            $this->assertStringContainsString('en cours d\'enregistrement', $e->getMessage());
        } finally {
            AdvisoryLock::release($other, $name);
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_complements')->fetchColumn());

        $change = $this->service()->saveComplement('core/member_records', ['notes' => 'Second'], new \DateTimeImmutable());
        $this->assertSame(['notes'], $change->fields, 'The claim is released: the next save goes through.');
    }

    public function testADormantComplementIsNeverDecrypted(): void
    {
        $at = new \DateTimeImmutable();
        $this->complements->save(new RegisterComplement('asleep', 'bookings', ['notes' => 'Gardé']), $at);
        $this->complements->save(new RegisterComplement('core', 'retired_processing', ['notes' => 'Gardé']), $at);
        $this->complements->save(new RegisterComplement('core', 'member_records', ['notes' => 'Lu']), $at);
        $this->pdo->exec(
            "UPDATE privacy_register_complements SET notes_encrypted = 'not a ciphertext'
             WHERE processing_key IN ('bookings', 'retired_processing')"
        );
        $damaged = false;
        try {
            $this->complements->find('asleep', 'bookings');
        } catch (\Throwable) {
            $damaged = true;
        }
        $this->assertTrue($damaged, 'The premise: a damaged complement does not decrypt.');

        $register = $this->service()->register();

        $this->assertSame('Lu', $register->modules[0]->processings[0]->complement?->values['notes']);
        $this->assertSame(3, $this->rows('privacy_register_complements'), 'A dormant complement stays stored.');
    }

    public function testEveryTextIsEncryptedAtRestAndAnEmptyFieldIsNull(): void
    {
        $this->complements->save(
            new RegisterComplement('core', 'member_records', ['notes' => self::SECRET_TEXT]),
            new \DateTimeImmutable()
        );
        $id = $this->processings->create(
            ['name' => self::SECRET_TEXT, 'purpose' => self::SECRET_TEXT, 'medium' => self::SECRET_TEXT],
            LegalBasis::Consent,
            new \DateTimeImmutable()
        );

        $complement = $this->pdo->query('SELECT * FROM privacy_register_complements')->fetch(\PDO::FETCH_ASSOC);
        $processing = $this->pdo->query('SELECT * FROM privacy_register_processings')->fetch(\PDO::FETCH_ASSOC);
        foreach ([$complement, $processing] as $row) {
            $this->assertIsArray($row);
            foreach ($row as $column => $value) {
                $this->assertStringNotContainsString('Jeanne', (string) $value, "{$column} is stored in clear.");
            }
        }
        $this->assertNull($complement['recipients_encrypted']);
        $this->assertNull($processing['recipients_encrypted']);
        $this->assertSame('consent', $processing['legal_basis']);
        $this->assertSame(self::SECRET_TEXT, $this->processings->find($id)?->values['medium']);
    }

    public function testAUnitProcessingIsCreatedRewrittenAndDeleted(): void
    {
        $at = new \DateTimeImmutable('2026-12-06 10:00:00');
        $id = $this->processings->create(['name' => 'Drive', 'purpose' => 'Partager'], LegalBasis::LegitimateInterest, $at);

        $this->assertTrue($this->processings->update($id, ['name' => 'Drive', 'purpose' => 'Partager'], LegalBasis::LegitimateInterest, $at));
        $this->assertTrue($this->processings->update($id, ['name' => 'Drive partagé', 'purpose' => 'Partager', 'security' => 'Accès nominatif'], LegalBasis::Consent, $at));
        $processing = $this->processings->find($id);
        $this->assertNotNull($processing);
        $this->assertSame('Drive partagé', $processing->name());
        $this->assertSame('Accès nominatif', $processing->values['security']);
        $this->assertSame(LegalBasis::Consent, $processing->legalBasis);

        $this->assertTrue($this->processings->delete($id));
        $this->assertFalse($this->processings->delete($id));
        $this->assertFalse($this->processings->update($id, ['name' => 'X', 'purpose' => 'Y'], LegalBasis::Consent, $at));
        $this->assertSame([], $this->processings->findAll());
    }

    /**
     * update() reported success from a read made before its UPDATE: a
     * deletion committed between the two left « true » for a row that was
     * gone. The deletion, probed right after the existence check, now
     * waits for the write; once it has gone through, update() says so.
     */
    public function testNoDeletionLandsBetweenTheExistenceCheckAndTheUpdate(): void
    {
        $at = new \DateTimeImmutable('2026-12-06 10:00:00');
        $id = $this->processings->create(['name' => 'Drive', 'purpose' => 'Partager'], LegalBasis::Consent, $at);
        $other = $this->secondConnection();
        $probe = null;
        $processings = $this->probedProcessings(function () use ($other, $id, &$probe): void {
            $probe = self::probe(static fn () => $other->prepare('DELETE FROM privacy_register_processings WHERE id = ?')->execute([$id]));
        });

        $this->assertTrue($processings->update($id, ['name' => 'Drive partagé', 'purpose' => 'Partager'], LegalBasis::Consent, $at));

        $this->assertSame('the other session waited', $probe);
        $this->assertSame('Drive partagé', $this->processings->find($id)?->name());
        $this->assertFalse($this->pdo->inTransaction());
        $other->prepare('DELETE FROM privacy_register_processings WHERE id = ?')->execute([$id]);
        $this->assertFalse($this->processings->update($id, ['name' => 'X', 'purpose' => 'Y'], LegalBasis::Consent, $at));
    }

    /**
     * The service reads, compares and writes one of the unit's processings
     * under one lock, not only the repository's write: a second save,
     * probed right after the service's own read, waits.
     */
    public function testASecondSaveOfAUnitProcessingWaitsForTheFirstToWrite(): void
    {
        $id = $this->processings->create(['name' => 'Drive', 'purpose' => 'Partager'], LegalBasis::Consent, new \DateTimeImmutable());
        $other = $this->secondConnection();
        $probe = null;
        $calls = 0;
        $processings = $this->probedProcessings(function () use ($other, $id, &$probe, &$calls): void {
            if (++$calls === 1) {
                $probe = self::probe(static fn () => $other->prepare(
                    "UPDATE privacy_register_processings SET legal_basis = 'contract' WHERE id = ?"
                )->execute([$id]));
            }
        });

        $change = $this->service(processings: $processings)->saveUnitProcessing(
            $id,
            ['name' => 'Drive', 'purpose' => 'Partager', 'legal_basis' => 'consent', 'medium' => 'Google Drive'],
            new \DateTimeImmutable()
        );

        $this->assertSame('the other session waited', $probe);
        $this->assertSame(['medium'], $change->fields);
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testAStoredLegalBasisTheListNoLongerKnowsReadsAsUnknownNeverAsAnother(): void
    {
        $id = $this->processings->create(['name' => 'Drive', 'purpose' => 'Partager'], LegalBasis::Consent, new \DateTimeImmutable());
        $this->pdo->prepare('UPDATE privacy_register_processings SET legal_basis = ? WHERE id = ?')->execute(['retired', $id]);

        $this->assertNull($this->processings->find($id)?->legalBasis);
    }

    public function testDeletingAComplementTouchesNoOther(): void
    {
        $at = new \DateTimeImmutable();
        $this->complements->save(new RegisterComplement('core', 'member_records', ['notes' => 'A']), $at);
        $this->complements->save(new RegisterComplement('core', 'security', ['notes' => 'B']), $at);

        $this->assertTrue($this->complements->delete('core', 'member_records'));
        $this->assertFalse($this->complements->delete('core', 'member_records'));
        $this->assertNotNull($this->complements->find('core', 'security'));
    }

    // ── The service ────────────────────────────────────────────────────

    public function testTheRegisterListsTheCoreAndTheEnabledModulesWithTheDurationInForce(): void
    {
        $this->settings->register('booking_retention_months', '18', 'number', 'Durée', 'Mois.', 'owner');
        $this->settings->set('booking_retention_months', '24', 'owner');
        $this->settings->register('site_name', 'Unité scoute', 'text', 'Nom', 'Nom du site.');
        $this->settings->set('site_name', 'Unité Saint-Test');

        $register = $this->service()->register();

        $this->assertSame(['core', 'owner'], array_map(static fn ($module) => $module->moduleId, $register->modules));
        $this->assertTrue($register->isComplete());
        $owner = $register->modules[1];
        $this->assertSame('Location', $owner->moduleName);
        $this->assertSame(
            'https://github.com/xdubois-57/scoutmagic/blob/v1.4.0/docs/privacy/owner.md',
            $owner->documentUrl
        );
        $this->assertSame('24 mois après la location.', $owner->processings[0]->retention);
        $this->assertGreaterThan(5, count($register->modules[0]->processings), 'The core declares its own processings.');
        $this->assertStringContainsString('Unité Saint-Test', $register->controller());
        $this->assertSame(['Hébergeur test'], array_map(static fn ($view) => $view->name, $register->subProcessors));
    }

    public function testAComplementIsAttachedToItsDeclarationAndReportsTheFieldsItChanged(): void
    {
        $service = $this->service();
        $change = $service->saveComplement('owner/bookings', ['recipients' => 'Le propriétaire', 'notes' => ''], new \DateTimeImmutable());

        $this->assertSame(['recipients'], $change->fields);
        $this->assertSame(
            'Le propriétaire',
            $service->register()->modules[1]->processings[0]->complement?->values['recipients']
        );

        $again = $service->saveComplement('owner/bookings', ['recipients' => 'Le propriétaire'], new \DateTimeImmutable());
        $this->assertTrue($again->isEmpty(), 'An unchanged complement changes nothing.');

        $emptied = $service->saveComplement('owner/bookings', [], new \DateTimeImmutable());
        $this->assertSame(['recipients'], $emptied->fields);
        $this->assertSame(0, $this->rows('privacy_register_complements'), 'An emptied complement goes.');
    }

    public function testAComplementForAProcessingTheSiteDoesNotDeclareTodayIsRefused(): void
    {
        foreach (['asleep/bookings', 'owner/unknown', 'core', ''] as $reference) {
            try {
                $this->service()->saveComplement($reference, ['notes' => 'x'], new \DateTimeImmutable());
                $this->fail("{$reference} was accepted.");
            } catch (RegisterInputException $e) {
                $this->assertStringContainsString('plus déclaré', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->rows('privacy_register_complements'));
    }

    public function testAComplementOfADisabledModuleStaysStoredAndIsNotShown(): void
    {
        $this->complements->save(new RegisterComplement('asleep', 'bookings', ['notes' => 'Gardé']), new \DateTimeImmutable());

        $register = $this->service()->register();

        $this->assertNotContains('asleep', array_map(static fn ($module) => $module->moduleId, $register->modules));
        $this->assertNotNull($this->complements->find('asleep', 'bookings'));
    }

    public function testAUnitProcessingNeedsANameAPurposeAndALegalBasisOfTheList(): void
    {
        $service = $this->service();
        $cases = [
            'no name' => [['purpose' => 'P', 'legal_basis' => 'consent'], 'Nom du traitement'],
            'no purpose' => [['name' => 'N', 'legal_basis' => 'consent'], 'Finalité'],
            'no basis' => [['name' => 'N', 'purpose' => 'P'], 'base légale'],
            'a basis off the list' => [['name' => 'N', 'purpose' => 'P', 'legal_basis' => 'whim'], 'base légale'],
            'a name too long' => [['name' => str_repeat('n', 201), 'purpose' => 'P', 'legal_basis' => 'consent'], '200'],
            'a field too long' => [['name' => 'N', 'purpose' => str_repeat('p', 2001), 'legal_basis' => 'consent'], '2000'],
            'not UTF-8' => [['name' => "N\xC3", 'purpose' => 'P', 'legal_basis' => 'consent'], 'illisibles'],
        ];
        foreach ($cases as $case => [$input, $expected]) {
            try {
                $service->saveUnitProcessing(null, $input, new \DateTimeImmutable());
                $this->fail("{$case}: accepted.");
            } catch (RegisterInputException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $case);
                $this->assertStringNotContainsString('nnnn', $e->getMessage(), 'The message never repeats the text.');
            }
        }
        $this->assertSame(0, $this->rows('privacy_register_processings'));
    }

    public function testAUnitProcessingReportsWhatItChangedByFieldKeyOnly(): void
    {
        $service = $this->service();
        $created = $service->saveUnitProcessing(
            null,
            ['name' => "  Fichier papier\r\n", 'purpose' => 'Camp', 'legal_basis' => 'explicit_consent', 'retention' => ''],
            new \DateTimeImmutable()
        );
        $this->assertTrue($created->created);
        $this->assertSame(['name', 'purpose', 'legal_basis'], $created->fields);
        $this->assertNotNull($created->processingId);
        $this->assertSame('Fichier papier', $this->processings->find($created->processingId)?->name());

        $updated = $service->saveUnitProcessing(
            $created->processingId,
            ['name' => 'Fichier papier', 'purpose' => 'Camp', 'legal_basis' => 'consent', 'recipients' => 'Le médecin'],
            new \DateTimeImmutable()
        );
        $this->assertFalse($updated->created);
        $this->assertSame(['recipients', 'legal_basis'], $updated->fields);

        $unchanged = $service->saveUnitProcessing(
            $created->processingId,
            ['name' => 'Fichier papier', 'purpose' => 'Camp', 'legal_basis' => 'consent', 'recipients' => 'Le médecin'],
            new \DateTimeImmutable()
        );
        $this->assertTrue($unchanged->isEmpty());

        $this->assertTrue($service->deleteUnitProcessing($created->processingId));
        $this->expectException(RegisterInputException::class);
        $service->saveUnitProcessing(
            $created->processingId,
            ['name' => 'N', 'purpose' => 'P', 'legal_basis' => 'consent'],
            new \DateTimeImmutable()
        );
    }

    private function rows(string $table): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM ' . $table);

        return $statement !== false ? (int) $statement->fetchColumn() : -1;
    }

    /** A repository that runs $afterTheRead right after each locking read. */
    private function probedProcessings(\Closure $afterTheRead): UnitProcessingRepository
    {
        return new class ($this->pdo, $this->encryption, $afterTheRead) extends UnitProcessingRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private \Closure $afterTheRead)
            {
                parent::__construct($pdo, $encryption);
            }

            public function findForUpdate(int $id): ?UnitProcessing
            {
                $processing = parent::findForUpdate($id);
                ($this->afterTheRead)();

                return $processing;
            }
        };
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

    private function service(
        ?RegisterComplementRepository $complements = null,
        ?UnitProcessingRepository $processings = null
    ): PrivacyRegisterService {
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
        $notice = new RgpdContentService(
            $this->createStub(ModuleManager::class),
            $this->settings,
            $context->privacy(),
            null,
            '1.4.0'
        );
        $notice->addSubProcessorProvider(new class () implements SubProcessorProvider {
            public function getSubProcessors(): array
            {
                return [new SubProcessorView(SubProcessorView::CATEGORY_HOSTING, 'Hébergeur test', 'Hébergement', null, false)];
            }
        });

        PrivacyReviewService::registerSettings($this->settings);

        return new PrivacyRegisterService(
            $context->privacy(),
            $notice,
            $complements ?? $this->complements,
            $processings ?? $this->processings,
            new PrivacyReviewService($this->settings)
        );
    }
}
