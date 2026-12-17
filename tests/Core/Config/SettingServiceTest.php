<?php

declare(strict_types=1);

namespace Tests\Core\Config;

use Core\Config\SettingException;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[\PHPUnit\Framework\Attributes\Group('database')]
class SettingServiceTest extends TestCase
{
    private SettingService $service;
    private SettingRepository $repo;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repo = new SettingRepository($this->pdo);
        $this->service = new SettingService($this->repo);
    }

    public function testRegisterCreatesNewSetting(): void
    {
        $this->service->register('test_key', 'default_val', 'text', 'Label', 'Desc');

        $result = $this->repo->findByModuleAndKey(null, 'test_key');
        $this->assertNotNull($result);
        $this->assertSame('default_val', $result['setting_value']);
        $this->assertSame('text', $result['setting_type']);
    }

    /**
     * A settings table that cannot be read for a moment must not leave the
     * process answering « default » for everything that follows: the empty
     * cache was memoised before the read, so the failure was remembered as
     * « there are no settings ».
     */
    public function testAFailedFirstLoadIsRetriedByTheNextReadInsteadOfMemoisingAnEmptyCache(): void
    {
        $this->service->register('retry_key', 'default_val', 'text', 'Label', 'Desc');
        $this->repo->updateValue(null, 'retry_key', 'stored_val');

        $flaky = new class ($this->pdo) extends SettingRepository {
            public int $failures = 1;

            public function findAll(): array
            {
                if ($this->failures-- > 0) {
                    throw new \PDOException('settings unavailable');
                }

                return parent::findAll();
            }
        };
        $service = new SettingService($flaky);

        try {
            $service->get('retry_key');
            $this->fail('the failed load should surface to the first caller');
        } catch (\PDOException) {
            // expected: the caller decides how to degrade
        }

        $this->assertSame('stored_val', $service->get('retry_key', null, 'fallback'));
    }

    public function testRegisterDoesNotOverwriteExistingValue(): void
    {
        $this->service->register('existing', 'original', 'text', 'Label', 'Desc');
        $this->repo->updateValue(null, 'existing', 'modified');

        // Re-register should NOT overwrite
        $this->service->register('existing', 'new_default', 'text', 'Label', 'Desc');

        $this->service->clearCache();
        $this->assertSame('modified', $this->service->get('existing'));
    }

    // --- pruneUndeclared(): a setting dropped from a module.json ---

    public function testPruneUndeclaredRemovesAModuleSettingTheManifestNoLongerDeclares(): void
    {
        $this->service->register('kept', '1', 'text', 'Gardé', 'Desc', 'calendar');
        $this->service->register('event_reminder_hour', '18:00', 'text', 'Heure', 'Desc', 'calendar');

        $this->assertSame(1, $this->service->pruneUndeclared('calendar', ['kept']));

        $this->assertNotNull($this->repo->findByModuleAndKey('calendar', 'kept'));
        $this->assertNull($this->repo->findByModuleAndKey('calendar', 'event_reminder_hour'));
    }

    /**
     * The restriction that makes this safe: every setting a module
     * registers at runtime rather than from its manifest (finance's
     * seeded/running bookkeeping flags) is registered non-editable, and is
     * therefore never a candidate for pruning.
     */
    public function testPruneUndeclaredNeverTouchesANonEditableInternalFlag(): void
    {
        $this->service->register('declared', '1', 'text', 'Déclaré', 'Desc', 'finance');
        $this->service->register('finance_seeded', '1', 'boolean', 'Interne', 'Desc', 'finance', null, null, false);

        $this->assertSame(0, $this->service->pruneUndeclared('finance', ['declared']));
        $this->assertNotNull($this->repo->findByModuleAndKey('finance', 'finance_seeded'));
    }

    public function testPruneUndeclaredLeavesOtherModulesAndCoreAlone(): void
    {
        $this->service->register('core_key', '1', 'text', 'Coeur', 'Desc');
        $this->service->register('other_key', '1', 'text', 'Autre', 'Desc', 'gallery');
        $this->service->register('declared', '1', 'text', 'Déclaré', 'Desc', 'calendar');

        $this->assertSame(0, $this->service->pruneUndeclared('calendar', ['declared']));

        $this->assertNotNull($this->repo->findByModuleAndKey(null, 'core_key'));
        $this->assertNotNull($this->repo->findByModuleAndKey('gallery', 'other_key'));
    }

    /**
     * An empty declared list is a caller mistake far more often than a
     * deliberate "clear this module's settings", so it deletes nothing.
     */
    public function testPruneUndeclaredIsANoOpWhenNothingIsDeclared(): void
    {
        $this->service->register('some_key', '1', 'text', 'Label', 'Desc', 'calendar');

        $this->assertSame(0, $this->service->pruneUndeclared('calendar', []));
        $this->assertNotNull($this->repo->findByModuleAndKey('calendar', 'some_key'));
    }

    public function testPruneUndeclaredClearsTheCacheSoAPrunedSettingStopsResolving(): void
    {
        $this->service->register('declared', '1', 'text', 'Déclaré', 'Desc', 'calendar');
        $this->service->register('gone', 'x', 'text', 'Parti', 'Desc', 'calendar');
        $this->assertSame('x', $this->service->get('gone', 'calendar'));

        $this->service->pruneUndeclared('calendar', ['declared']);

        $this->assertNull($this->service->get('gone', 'calendar'));
    }

    // --- deleteCoreSettings(): the only way a CORE setting ever goes ---

    /**
     * Core settings have no pruning mechanism at all: pruneUndeclared() is
     * scoped to a module_id, and nothing anywhere removes a
     * `module_id IS NULL` row that the composition root stopped
     * registering. That was harmless only while core never retired a
     * setting; retiring seven of them (the scheduler-continuation and
     * migration-chain settings) is what this exists for.
     */
    public function testDeleteCoreSettingsRemovesExactlyTheNamedCoreRows(): void
    {
        $this->service->register('scheduler_max_hops', '30', 'number', 'Plafond', 'Desc');
        $this->service->register('scheduler_chain_hops', '0', 'number', 'Compteur', 'Desc', null, null, null, false);
        $this->service->register('base_url', 'https://exemple.be', 'url', 'URL', 'Desc');

        $this->assertSame(
            2,
            $this->repo->deleteCoreSettings(['scheduler_max_hops', 'scheduler_chain_hops'])
        );

        $this->assertNull($this->repo->findByModuleAndKey(null, 'scheduler_max_hops'));
        $this->assertNull($this->repo->findByModuleAndKey(null, 'scheduler_chain_hops'));
        $this->assertNotNull($this->repo->findByModuleAndKey(null, 'base_url'));
    }

    /**
     * Unlike pruneUndeclared(), this deletes non-editable rows too — the
     * retired settings included internal counters nobody could ever see,
     * and leaving those behind would defeat the point. The safety here is
     * that the caller names every key, rather than computing a difference.
     */
    public function testDeleteCoreSettingsRemovesNonEditableRowsAsWell(): void
    {
        $this->service->register('migration_chain_hops', '0', 'number', 'Interne', 'Desc', null, null, null, false);

        $this->assertSame(1, $this->repo->deleteCoreSettings(['migration_chain_hops']));
        $this->assertNull($this->repo->findByModuleAndKey(null, 'migration_chain_hops'));
    }

    /**
     * A module's row that happens to share a key with a retired core one
     * must survive: the two are different settings, and only the core one
     * was retired.
     */
    public function testDeleteCoreSettingsNeverTouchesAModuleRowOfTheSameName(): void
    {
        $this->service->register('shared_key', '1', 'text', 'Coeur', 'Desc');
        $this->service->register('shared_key', '1', 'text', 'Module', 'Desc', 'gallery');

        $this->assertSame(1, $this->repo->deleteCoreSettings(['shared_key']));

        $this->assertNull($this->repo->findByModuleAndKey(null, 'shared_key'));
        $this->assertNotNull($this->repo->findByModuleAndKey('gallery', 'shared_key'));
    }

    public function testDeleteCoreSettingsIsANoOpOnAnEmptyListAndOnKeysThatDoNotExist(): void
    {
        $this->service->register('kept', '1', 'text', 'Gardé', 'Desc');

        $this->assertSame(0, $this->repo->deleteCoreSettings([]));
        $this->assertSame(0, $this->repo->deleteCoreSettings(['never_registered']));
        $this->assertNotNull($this->repo->findByModuleAndKey(null, 'kept'));
    }

    public function testRegisterSelfHealsDefaultValueOnAnAlreadyExistingRow(): void
    {
        $this->service->register('existing', 'original', 'text', 'Label', 'Desc');
        $this->repo->updateValue(null, 'existing', 'modified');

        // Simulates default_value having been NULL for a row that predates
        // this column (or whose declared default changed since) — the next
        // boot's register() call must still backfill it, not skip it just
        // because the row already exists.
        $this->service->register('existing', 'original', 'text', 'Label', 'Desc');

        $this->service->resetAllToDefaults();

        $this->service->clearCache();
        $this->assertSame('original', $this->service->get('existing'));
    }

    /**
     * The boot path calls register() ~130 times per request; a row that
     * already exists with an unchanged default must cost zero SQL. Proven
     * by deleting the row behind the service's back: a no-op register()
     * leaves it deleted, any INSERT or UPDATE would have recreated it or
     * thrown.
     */
    public function testRegisterIsANoOpWhenTheRowExistsWithTheSameDefault(): void
    {
        $this->service->register('warm', 'default_val', 'text', 'Label', 'Desc');
        // Prime the cache the way the boot path does before module loading.
        $this->service->get('warm');

        $this->pdo->exec("DELETE FROM settings WHERE setting_key = 'warm'");

        $this->service->register('warm', 'default_val', 'text', 'Label', 'Desc');

        $stmt = $this->pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'warm'");
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    /**
     * A setting reworded in code reaches a site that already has its row:
     * the Réglages page reads label and description from the row, so an
     * insert-only register() left an upgraded site describing what the
     * setting no longer does. Its value stays the site's own.
     */
    public function testRegisterRewritesTheWordsOfAnExistingRowButNotItsValue(): void
    {
        $this->service->register('worded', 'default_val', 'text', 'Old label', 'Old description', sortOrder: 250);
        $this->repo->updateValue(null, 'worded', 'chosen');
        $this->service->clearCache();

        $this->service->register('worded', 'default_val', 'text', 'New label', 'New description', sortOrder: 251);

        $row = $this->repo->findByModuleAndKey(null, 'worded');
        $this->assertNotNull($row);
        $this->assertSame('New label', $row['label']);
        $this->assertSame('New description', $row['description']);
        $this->assertSame(251, (int) $row['sort_order']);
        $this->assertSame('chosen', $row['setting_value']);
    }

    public function testRegisterHealsADefaultValueLeftNullByAnOlderRow(): void
    {
        $this->service->register('legacy', 'declared', 'text', 'Label', 'Desc');
        $this->pdo->exec("UPDATE settings SET default_value = NULL WHERE setting_key = 'legacy'");
        $this->service->clearCache();

        $this->service->register('legacy', 'declared', 'text', 'Label', 'Desc');

        $stmt = $this->pdo->query("SELECT default_value FROM settings WHERE setting_key = 'legacy'");
        $this->assertSame('declared', $stmt->fetchColumn());
    }

    // --- A moved default reaches the values nobody customised (#355) ---

    public function testANeverCustomisedValueFollowsANewDeclaredDefault(): void
    {
        $this->service->register('page_url', 'https://old.example/page', 'url', 'Page', 'Desc', 'fees');

        (new SettingService($this->repo))
            ->register('page_url', 'https://new.example/page', 'url', 'Page', 'Desc', 'fees');

        $row = $this->repo->findByModuleAndKey('fees', 'page_url');
        $this->assertSame('https://new.example/page', $row['setting_value'] ?? null);
        $this->assertSame('https://new.example/page', $row['default_value'] ?? null);
    }

    public function testACustomisedValueStaysWhenTheDefaultMoves(): void
    {
        $this->service->register('page_url', 'https://old.example/page', 'url', 'Page', 'Desc', 'fees');
        $this->repo->updateValue('fees', 'page_url', 'https://unit.example/page');

        (new SettingService($this->repo))
            ->register('page_url', 'https://new.example/page', 'url', 'Page', 'Desc', 'fees');

        $row = $this->repo->findByModuleAndKey('fees', 'page_url');
        $this->assertSame('https://unit.example/page', $row['setting_value'] ?? null);
        $this->assertSame('https://new.example/page', $row['default_value'] ?? null);
    }

    /** Case matters: a value typed with other capitals is somebody's value. */
    public function testAValueDifferingFromTheOldDefaultOnlyByCaseIsCustomised(): void
    {
        $this->service->register('page_url', 'https://old.example/page', 'url', 'Page', 'Desc');
        $this->repo->updateValue(null, 'page_url', 'https://old.example/PAGE');

        (new SettingService($this->repo))->register('page_url', 'https://new.example/page', 'url', 'Page', 'Desc');

        $this->assertSame(
            'https://old.example/PAGE',
            $this->repo->findByModuleAndKey(null, 'page_url')['setting_value'] ?? null
        );
    }

    public function testASecretSettingIsNeverMovedEvenWhenItHoldsTheOldDefault(): void
    {
        $this->service->register('token_hash', '', 'secret', 'Jeton', 'Desc', 'support_dashboard', null, null, false);

        (new SettingService($this->repo))
            ->register('token_hash', 'changed', 'secret', 'Jeton', 'Desc', 'support_dashboard', null, null, false);

        $row = $this->repo->findByModuleAndKey('support_dashboard', 'token_hash');
        $this->assertSame('', $row['setting_value'] ?? null);
        $this->assertSame('changed', $row['default_value'] ?? null);
    }

    /**
     * Only a URL follows. The unit's name is registered with a default read
     * from secrets.enc, per installation: an entry point that registers it
     * with another default must not take the unit's name for an untouched
     * value — the E2E suite once saw « Unité scoute » replace it.
     */
    public function testANonUrlSettingNeverFollowsItsDefault(): void
    {
        $this->service->register('site_name', 'Unité de test', 'text', 'Nom', 'Desc');

        (new SettingService($this->repo))->register('site_name', 'Unité scoute', 'text', 'Nom', 'Desc');

        $row = $this->repo->findByModuleAndKey(null, 'site_name');
        $this->assertSame('Unité de test', $row['setting_value'] ?? null);
        $this->assertSame('Unité scoute', $row['default_value'] ?? null);
    }

    public function testAnEmptyOldDefaultAlsoMatchesANullValue(): void
    {
        $this->service->register('optional', '', 'url', 'Optionnel', 'Desc');
        $this->pdo->exec("UPDATE settings SET setting_value = NULL WHERE setting_key = 'optional'");

        (new SettingService($this->repo))->register('optional', 'https://filled.example', 'url', 'Optionnel', 'Desc');

        $this->assertSame(
            'https://filled.example',
            $this->repo->findByModuleAndKey(null, 'optional')['setting_value'] ?? null
        );
    }

    /** No old default on record: nothing says the value was never chosen. */
    public function testAValueIsNotMovedWhenTheOldDefaultWasNeverRecorded(): void
    {
        $this->service->register('legacy', 'https://declared.example', 'url', 'Label', 'Desc');
        $this->pdo->exec("UPDATE settings SET default_value = NULL WHERE setting_key = 'legacy'");

        (new SettingService($this->repo))->register('legacy', 'https://redeclared.example', 'url', 'Label', 'Desc');

        $this->assertSame('https://declared.example', $this->repo->findByModuleAndKey(null, 'legacy')['setting_value'] ?? null);
    }

    /** The same service instance must not keep serving the value it moved. */
    public function testAFollowedValueIsReadBackWithoutAStaleCache(): void
    {
        $this->service->register('page_url', 'https://old.example/page', 'url', 'Page', 'Desc');
        $this->assertSame('https://old.example/page', $this->service->get('page_url'));

        $this->service->register('page_url', 'https://new.example/page', 'url', 'Page', 'Desc');

        $this->assertSame('https://new.example/page', $this->service->get('page_url'));
    }

    public function testMovingOneSettingsDefaultLeavesTheSameKeyInAnotherScopeAlone(): void
    {
        $this->service->register('page_url', 'https://old.example/page', 'url', 'Page', 'Desc');
        $this->service->register('page_url', 'https://old.example/page', 'url', 'Page', 'Desc', 'fees');

        (new SettingService($this->repo))
            ->register('page_url', 'https://new.example/page', 'url', 'Page', 'Desc', 'fees');

        $this->assertSame(
            'https://old.example/page',
            $this->repo->findByModuleAndKey(null, 'page_url')['setting_value'] ?? null
        );
        $this->assertSame(
            'https://new.example/page',
            $this->repo->findByModuleAndKey('fees', 'page_url')['setting_value'] ?? null
        );
    }

    public function testRegisteredSettingIsReadableWithoutClearingTheCache(): void
    {
        // Module settings register after the boot has already primed the
        // cache; they must resolve in the same request without a reload.
        $this->service->get('anything');
        $this->service->register('late_key', 'late_val', 'text', 'L', 'D', 'calendar');

        $this->assertSame('late_val', $this->service->get('late_key', 'calendar'));
    }

    public function testResetAllToDefaultsRestoresEveryChangedValue(): void
    {
        $this->service->register('key_a', 'default_a', 'text', 'L', 'D');
        $this->service->register('key_b', 'default_b', 'text', 'L', 'D');
        $this->repo->updateValue(null, 'key_a', 'changed_a');
        $this->repo->updateValue(null, 'key_b', 'changed_b');

        $this->service->resetAllToDefaults();

        $this->service->clearCache();
        $this->assertSame('default_a', $this->service->get('key_a'));
        $this->assertSame('default_b', $this->service->get('key_b'));
    }

    /**
     * `editable` false says where a setting is edited, not that it is no
     * configuration: a setting written by a page of its own goes back to
     * its default like one of Réglages. Only the core keys the caller
     * names are kept — a module's row of the same key is not the core's.
     */
    public function testResetAllToDefaultsTakesTheSettingsNotOnReglagesTooAndKeepsOnlyTheNamedCoreKeys(): void
    {
        $this->service->register('written_elsewhere', '0', 'boolean', 'L', 'D', 'calendar', null, null, false);
        $this->service->register('internal_core', '', 'text', 'L', 'D', null, null, null, false);
        $this->service->register('named_record', '', 'text', 'L', 'D', null, null, null, false);
        $this->service->register('named_record', '', 'text', 'L', 'D', 'calendar', null, null, false);
        $this->service->setInternal('written_elsewhere', '1', 'calendar');
        $this->service->setInternal('internal_core', 'changed');
        $this->service->setInternal('named_record', 'recorded');
        $this->service->setInternal('named_record', 'module', 'calendar');

        $this->service->resetAllToDefaults(['named_record']);

        $this->service->clearCache();
        $this->assertSame('0', $this->service->get('written_elsewhere', 'calendar'));
        $this->assertSame('', $this->service->get('internal_core'));
        $this->assertSame('recorded', $this->service->get('named_record'));
        $this->assertSame('', $this->service->get('named_record', 'calendar'));
    }

    public function testGetReturnsValue(): void
    {
        $this->service->register('key1', 'value1', 'text', 'L', 'D');
        $this->service->clearCache();
        $this->assertSame('value1', $this->service->get('key1'));
    }

    public function testGetReturnsDefaultForMissingKey(): void
    {
        $this->assertSame('fallback', $this->service->get('nonexistent', null, 'fallback'));
    }

    public function testSetUpdatesValue(): void
    {
        $this->service->register('editable_key', 'old', 'text', 'L', 'D');
        $this->service->clearCache();

        $this->service->set('editable_key', 'new');
        $this->assertSame('new', $this->service->get('editable_key'));
    }

    public function testSetManyWritesEveryValue(): void
    {
        $this->service->register('a_key', 'old', 'text', 'L', 'D');
        $this->service->register('b_key', 'old', 'text', 'L', 'D');
        $this->service->clearCache();

        $this->service->setMany(['a_key' => 'un', 'b_key' => 'deux']);

        $this->assertSame('un', $this->service->get('a_key'));
        $this->assertSame('deux', $this->service->get('b_key'));
    }

    /**
     * Values that only make sense together — the addresses a site sends
     * under, say — must not survive half-written. A screen that says
     * nothing was saved while three of five values were is worse than the
     * refusal: the next reader cannot tell that half-state from a
     * configuration somebody meant.
     *
     * This one proves the FIRST of the two guards: every value is checked
     * before any is written, so the ordinary failure — somebody mistyped
     * an address — never reaches the database at all. The second guard,
     * the transaction that covers a write failing once they have started,
     * is {@see self::testAFailureMidWriteRollsBackWhatWasAlreadyWritten()}.
     */
    public function testSetManyWritesNothingAtAllWhenOneValueIsRefused(): void
    {
        $this->service->register('a_key', 'old', 'text', 'L', 'D');
        $this->service->register('b_key', 'old', 'email', 'L', 'D');
        $this->service->clearCache();

        try {
            $this->service->setMany(['a_key' => 'un', 'b_key' => 'pas-une-adresse']);
            $this->fail('An invalid value must be refused.');
        } catch (SettingException) {
            // expected
        }

        $this->service->clearCache();
        $this->assertSame('old', $this->service->get('a_key'), 'The first write must have been rolled back.');
        $this->assertSame('old', $this->service->get('b_key'));
    }

    public function testSetManyRefusesANonEditableSettingWithoutWritingTheOthers(): void
    {
        $this->service->register('a_key', 'old', 'text', 'L', 'D');
        $this->service->register('locked_key', 'val', 'text', 'L', 'D', null, null, null, false);
        $this->service->clearCache();

        $this->expectException(SettingException::class);
        try {
            $this->service->setMany(['a_key' => 'un', 'locked_key' => 'changed']);
        } finally {
            $this->service->clearCache();
            $this->assertSame('old', $this->service->get('a_key'));
        }
    }

    /**
     * The second guard, tested where it actually lives: pre-validation
     * cannot catch a write that fails once the writes have begun, and
     * without the transaction the rows written before it would stay.
     */
    public function testAFailureMidWriteRollsBackWhatWasAlreadyWritten(): void
    {
        $this->service->register('a_key', 'old', 'text', 'L', 'D');
        $this->service->register('b_key', 'old', 'text', 'L', 'D');
        $this->service->clearCache();

        try {
            $this->repo->transactionally(function (): void {
                $this->repo->updateValue(null, 'a_key', 'écrit');
                throw new \RuntimeException('the database gave up half-way');
            });
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException) {
            // expected — and the point is what it left behind
        }

        $this->service->clearCache();
        $this->assertSame('old', $this->service->get('a_key'));
    }

    /**
     * A caller that already opened a transaction keeps ownership of it:
     * committing somebody else's is a subtler bug than the one the
     * wrapper exists to prevent.
     */
    public function testAnAlreadyOpenTransactionIsLeftToItsOwner(): void
    {
        $this->service->register('a_key', 'old', 'text', 'L', 'D');
        $this->service->clearCache();

        $this->pdo->beginTransaction();
        $this->repo->transactionally(function (): void {
            $this->repo->updateValue(null, 'a_key', 'écrit');
        });
        $this->assertTrue($this->pdo->inTransaction(), 'The outer transaction must still be open.');

        $this->pdo->rollBack();
        $this->service->clearCache();
        $this->assertSame('old', $this->service->get('a_key'));
    }

    public function testSetThrowsForNonEditableSetting(): void
    {
        $this->service->register('readonly_key', 'val', 'text', 'L', 'D', null, null, null, false);
        $this->service->clearCache();

        $this->expectException(SettingException::class);
        $this->service->set('readonly_key', 'changed');
    }

    /**
     * SettingException is marked Core\Exception\UserFacingException, and
     * Core\Http\Controller\SettingsController::update() renders its
     * message straight into the settings dialog. It used to say
     * "Setting 'x' is not editable." there — English, to a French-speaking
     * chef d'unité, in violation of AGENTS.md § Language.
     */
    public function testEverySettingRefusalIsAFrenchSentenceNamingTheSetting(): void
    {
        $this->service->register('readonly_key', 'val', 'text', 'L', 'D', null, null, null, false);
        $this->service->register('email_key', '', 'email', 'L', 'D');
        $this->service->clearCache();

        $messages = [];
        foreach ([
            ['unknown_key', 'whatever'],
            ['readonly_key', 'changed'],
            ['email_key', 'not-an-email'],
        ] as [$key, $value]) {
            try {
                $this->service->set($key, $value);
                $this->fail("set('{$key}') was expected to be refused");
            } catch (SettingException $e) {
                $messages[$key] = $e->getMessage();
            }
        }

        foreach ($messages as $key => $message) {
            $this->assertStringNotContainsString('Setting', $message);
            $this->assertStringNotContainsString('not editable', $message);
            $this->assertStringNotContainsString('Invalid value', $message);
            // The key stays visible: it is the label the chef just clicked.
            $this->assertStringContainsString($key, $message);
            $this->assertStringEndsWith('.', $message);
        }

        $this->assertStringContainsString('introuvable', $messages['unknown_key']);
        $this->assertStringContainsString('modifiable', $messages['readonly_key']);
        $this->assertStringContainsString('invalide', $messages['email_key']);
    }

    /**
     * setInternal() bypasses the `editable` guard, not the message rule —
     * its refusals reach the same dialog through the same class.
     */
    public function testSetInternalRefusalsAreFrenchToo(): void
    {
        $this->expectException(SettingException::class);
        $this->expectExceptionMessage('Le réglage « no_such_key » est introuvable');
        $this->service->setInternal('no_such_key', 'value');
    }

    public function testValidateEmail(): void
    {
        $this->service->register('email_key', '', 'email', 'L', 'D');
        $this->assertTrue($this->service->validate('email_key', 'test@example.com'));
        $this->assertFalse($this->service->validate('email_key', 'not-an-email'));
        $this->assertTrue($this->service->validate('email_key', '')); // empty allowed
    }

    public function testValidateUrl(): void
    {
        $this->service->register('url_key', '', 'url', 'L', 'D');
        $this->assertTrue($this->service->validate('url_key', 'https://example.com'));
        $this->assertFalse($this->service->validate('url_key', 'not a url'));
    }

    public function testValidateNumber(): void
    {
        $this->service->register('num_key', '0', 'number', 'L', 'D');
        $this->assertTrue($this->service->validate('num_key', '42'));
        $this->assertTrue($this->service->validate('num_key', '3.14'));
        $this->assertFalse($this->service->validate('num_key', 'abc'));
    }

    public function testValidateBoolean(): void
    {
        $this->service->register('bool_key', '0', 'boolean', 'L', 'D');
        $this->assertTrue($this->service->validate('bool_key', '0'));
        $this->assertTrue($this->service->validate('bool_key', '1'));
        $this->assertFalse($this->service->validate('bool_key', 'yes'));
    }

    public function testValidateSelect(): void
    {
        $this->service->register('sel_key', 'a', 'select', 'L', 'D', null, null, ['a', 'b', 'c']);
        $this->service->clearCache();
        $this->assertTrue($this->service->validate('sel_key', 'a'));
        $this->assertTrue($this->service->validate('sel_key', 'b'));
        $this->assertFalse($this->service->validate('sel_key', 'd'));
    }

    public function testValidateWithRegex(): void
    {
        $this->service->register('regex_key', '', 'text', 'L', 'D', null, '^[A-Z]{3}$');
        $this->assertTrue($this->service->validate('regex_key', 'ABC'));
        $this->assertFalse($this->service->validate('regex_key', 'abc'));
        $this->assertFalse($this->service->validate('regex_key', 'ABCD'));
    }

    public function testCacheIsUsed(): void
    {
        $this->service->register('cached', 'val', 'text', 'L', 'D');
        $this->service->clearCache();

        // First call loads cache
        $this->assertSame('val', $this->service->get('cached'));

        // Modify directly in DB (bypassing service)
        $this->repo->updateValue(null, 'cached', 'changed');

        // Should still return cached value
        $this->assertSame('val', $this->service->get('cached'));

        // After clear, should reflect change
        $this->service->clearCache();
        $this->assertSame('changed', $this->service->get('cached'));
    }

    public function testGetAllGroupedReturnsGroupedSettings(): void
    {
        $this->service->register('core_a', 'v1', 'text', 'Core A', 'Desc A');
        $this->service->register('mod_a', 'v2', 'text', 'Mod A', 'Desc A', 'calendar');
        $this->service->register('mod_b', 'v3', 'text', 'Mod B', 'Desc B', 'calendar');

        $groups = $this->service->getAllGrouped();
        $this->assertArrayHasKey('core', $groups);
        $this->assertArrayHasKey('calendar', $groups);
        $this->assertCount(1, $groups['core']['settings']);
        $this->assertCount(2, $groups['calendar']['settings']);
    }

    public function testModuleIdIsolation(): void
    {
        $this->service->register('same_key', 'core_val', 'text', 'L', 'D');
        $this->service->register('same_key', 'mod_val', 'text', 'L', 'D', 'mymodule');
        $this->service->clearCache();

        $this->assertSame('core_val', $this->service->get('same_key'));
        $this->assertSame('mod_val', $this->service->get('same_key', 'mymodule'));
    }

    public function testClaimIfEmptyWritesOnlyWhileTheValueIsEmpty(): void
    {
        $this->service->register('claimable', '', 'text', 'L', 'D');

        $this->assertTrue($this->service->claimIfEmpty('claimable', 'first'));
        $this->assertSame('first', $this->service->get('claimable'));

        $this->assertFalse($this->service->claimIfEmpty('claimable', 'second'));
        $this->assertSame('first', $this->service->get('claimable'));
    }

    /**
     * Two requests booting the same module at the same moment.
     *
     * register() decides « the row exists » from a cache loaded at the
     * start of the request; `settings` has a unique index on
     * (module_id, setting_key), so the second INSERT gets a 23000. It used
     * to escape — register() runs from the composition root, so the loser
     * of the race 500ed the whole page. Seen in production on
     * `fees-fees_federal_scale_url`, in a support archive's event journal
     * as an uncaught PDOException.
     *
     * The row the loser wanted exists with the values it wanted, so the
     * race has no loser: absorbed, cache dropped, page served.
     */
    public function testARowInsertedByAConcurrentRequestIsNotAFatalError(): void
    {
        // The second request loads its snapshot first — the row does not
        // exist yet, so its register() will decide to INSERT.
        $stale = new SettingService(new SettingRepository($this->pdo));
        $this->assertNull($stale->get('race_key', 'fees'));

        // The first request wins the race and creates the row.
        $winner = new SettingService(new SettingRepository($this->pdo));
        $winner->register('race_key', 'v', 'text', 'L', 'D', 'fees');

        // The loser now INSERTs against a unique index that is taken.
        $stale->register('race_key', 'v', 'text', 'L', 'D', 'fees');

        $this->assertSame('v', $stale->get('race_key', 'fees'));
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'race_key'")->fetchColumn()
        );
    }

    /**
     * The same race on a CORE key (issue #1808): `module_id` is NULL, which
     * the composite index above cannot hold, so the loser's INSERT used to
     * succeed and leave two rows — and, with them, a compare-and-swap that
     * reported a lost write for ever. `core_setting_key` makes it refuse,
     * and the refusal is absorbed exactly as the module's is.
     */
    public function testACoreRowInsertedByAConcurrentRequestIsNotDuplicated(): void
    {
        $stale = new SettingService(new SettingRepository($this->pdo));
        $this->assertNull($stale->get('core_race_key'));

        $winner = new SettingService(new SettingRepository($this->pdo));
        $winner->register('core_race_key', 'v', 'text', 'L', 'D');

        $stale->register('core_race_key', 'v', 'text', 'L', 'D');

        $this->assertSame('v', $stale->get('core_race_key'));
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'core_race_key'")->fetchColumn()
        );
        // And the swap the duplicate used to break works.
        $this->assertTrue($stale->replaceIfUnchanged('core_race_key', 'v', 'w'));
    }

    /**
     * A genuine SQL fault must still be loud — the absorption above is
     * for the duplicate key and for nothing else.
     */
    public function testAnySqlFaultOtherThanTheDuplicateStillThrows(): void
    {
        $this->pdo->exec('DROP TABLE settings');

        $this->expectException(\PDOException::class);

        $this->service->register('anything', 'v', 'text', 'L', 'D');
    }

    /**
     * The compare-and-swap sibling of claimIfEmpty(), for values the
     * application reads, changes and writes back (issue #199).
     */
    public function testReplaceIfUnchangedWritesOnlyWhileTheValueIsTheOneRead(): void
    {
        $this->service->register('appendable', '', 'text', 'L', 'D');
        $this->assertTrue($this->service->replaceIfUnchanged('appendable', '', 'first'));
        $this->assertSame('first', $this->service->get('appendable'));

        // Somebody else got there in between: the writer holding « first »
        // is refused, and the value it had not seen survives.
        $this->assertTrue($this->service->replaceIfUnchanged('appendable', 'first', 'second'));
        $this->assertFalse($this->service->replaceIfUnchanged('appendable', 'first', 'third'));
        $this->assertSame('second', $this->service->get('appendable'));
    }

    public function testReplaceIfUnchangedTreatsNullAsEmpty(): void
    {
        $this->service->register('appendable_null', '', 'text', 'L', 'D');
        $this->pdo->exec("UPDATE settings SET setting_value = NULL WHERE setting_key = 'appendable_null'");
        $this->service->clearCache();

        $this->assertTrue($this->service->replaceIfUnchanged('appendable_null', '', 'value'));
        $this->assertSame('value', $this->service->get('appendable_null'));
    }

    /**
     * Without `MYSQL_ATTR_FOUND_ROWS`, MySQL counts rows it CHANGED, so an
     * UPDATE writing back an identical value answers 0 and reads exactly
     * like « somebody else won ». A caller retrying on false would spin
     * for ever, and the state it wanted is already the state on disk.
     */
    public function testReplaceIfUnchangedReportsAWriteOfTheSameValueAsWon(): void
    {
        $this->service->register('idempotent', '', 'text', 'L', 'D');
        $this->service->replaceIfUnchanged('idempotent', '', 'same');

        $this->assertTrue($this->service->replaceIfUnchanged('idempotent', 'same', 'same'));
        $this->assertSame('same', $this->service->get('idempotent'));
    }

    public function testReplaceIfUnchangedReportsFalseForAnUnknownSetting(): void
    {
        $this->assertFalse($this->service->replaceIfUnchanged('never_registered_either', '', 'value'));
        $this->assertNull($this->service->get('never_registered_either'));
    }

    public function testClaimIfEmptyReportsFalseForAnUnknownSetting(): void
    {
        $this->assertFalse($this->service->claimIfEmpty('never_registered', 'value'));
        $this->assertNull($this->service->get('never_registered'));
    }

    public function testClaimIfEmptyTreatsNullAsEmpty(): void
    {
        $this->service->register('claimable_null', '', 'text', 'L', 'D');
        $this->pdo->exec("UPDATE settings SET setting_value = NULL WHERE setting_key = 'claimable_null'");
        $this->service->clearCache();

        $this->assertTrue($this->service->claimIfEmpty('claimable_null', 'value'));
        $this->assertSame('value', $this->service->get('claimable_null'));
    }

    // ---- Issue #1593: a changed type or validation reaches an installed site ----

    private function freshService(): SettingService
    {
        // A new process: nothing remembered from the earlier boot.
        $service = new SettingService($this->repo);
        $service->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );

        return $service;
    }

    private function ruleOf(string $key): array
    {
        $row = $this->repo->findByModuleAndKey(null, $key);
        $this->assertNotNull($row);

        return $row;
    }

    private function ruleNotAppliedLines(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'setting_rule_not_applied'"
        )->fetchColumn();
    }

    public function testATypeAndValidationChangedInCodeReachAnExistingRowWhoseValueComplies(): void
    {
        $this->service->register('retention_years', '10', 'text', 'L', 'D');
        $this->repo->updateValue(null, 'retention_years', '7');

        $this->freshService()->register('retention_years', '10', 'number', 'L', 'D', null, '^([1-9]|[1-9]\d)$');

        $row = $this->ruleOf('retention_years');
        $this->assertSame('number', $row['setting_type']);
        $this->assertSame('^([1-9]|[1-9]\d)$', $row['validation_regex']);
        $this->assertSame('7', $row['setting_value'], 'the stored value is never rewritten');
        $this->assertSame(0, $this->ruleNotAppliedLines());

        // And the Réglages screen now refuses what a new installation refuses.
        $service = $this->freshService();
        $this->expectException(SettingException::class);
        $service->set('retention_years', 'cinq');
    }

    public function testAStoredValueThatBreaksTheNewRuleKeepsTheOldRuleAndIsJournalledOnce(): void
    {
        $this->service->register('retention_years', '10', 'text', 'L', 'D');
        $this->repo->updateValue(null, 'retention_years', 'cinq');

        for ($boot = 0; $boot < 3; $boot++) {
            $this->freshService()->register('retention_years', '10', 'number', 'L', 'D', null, '^([1-9]|[1-9]\d)$');
        }

        $row = $this->ruleOf('retention_years');
        $this->assertSame('text', $row['setting_type'], 'the old rule stays');
        $this->assertNull($row['validation_regex']);
        $this->assertSame('cinq', $row['setting_value'], 'the value is never modified in silence');
        $this->assertSame(1, $this->ruleNotAppliedLines(), 'said once, not once per request');
    }

    public function testTheRuleIsAppliedAtTheBootAfterTheValueHasBeenCorrected(): void
    {
        $this->service->register('retention_years', '10', 'text', 'L', 'D');
        $this->repo->updateValue(null, 'retention_years', 'cinq');
        $this->freshService()->register('retention_years', '10', 'number', 'L', 'D', null, '^([1-9]|[1-9]\d)$');

        $this->repo->updateValue(null, 'retention_years', '5');
        $this->freshService()->register('retention_years', '10', 'number', 'L', 'D', null, '^([1-9]|[1-9]\d)$');

        $this->assertSame('number', $this->ruleOf('retention_years')['setting_type']);
    }

    public function testChangedSelectOptionsReachAnExistingRowOnlyWhenTheValueIsStillOffered(): void
    {
        $this->service->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);
        $this->repo->updateValue(null, 'mode', 'b');

        $this->freshService()->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b', 'c']);
        $this->assertSame(['a', 'b', 'c'], json_decode((string) $this->ruleOf('mode')['select_options'], true));

        $this->freshService()->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'c']);
        $this->assertSame(
            ['a', 'b', 'c'],
            json_decode((string) $this->ruleOf('mode')['select_options'], true),
            '« b » is no longer offered: the old options stay'
        );
        $this->assertSame(1, $this->ruleNotAppliedLines());
    }

    public function testAnUnchangedDeclarationWritesNothing(): void
    {
        $this->service->register('stable', 'x', 'select', 'L', 'D', null, '^[a-z]$', ['x', 'y']);
        $writes = new class ($this->pdo) extends SettingRepository {
            public int $ruleWrites = 0;

            public function updateRule(
                ?string $moduleId,
                string $key,
                string $type,
                ?string $validationRegex,
                ?string $selectOptionsJson,
                string $expectedValue
            ): bool {
                $this->ruleWrites++;

                return parent::updateRule(
                    $moduleId,
                    $key,
                    $type,
                    $validationRegex,
                    $selectOptionsJson,
                    $expectedValue
                );
            }
        };

        (new SettingService($writes))->register('stable', 'x', 'select', 'L', 'D', null, '^[a-z]$', ['x', 'y']);

        $this->assertSame(0, $writes->ruleWrites, 'one boot per release at most, never one per request');
    }

    public function testARuleThatCannotBeAppliedIsSilentWithoutAJournalService(): void
    {
        $this->service->register('quiet', '10', 'text', 'L', 'D');
        $this->repo->updateValue(null, 'quiet', 'cinq');

        (new SettingService($this->repo))->register('quiet', '10', 'number', 'L', 'D');

        $this->assertSame('text', $this->ruleOf('quiet')['setting_type']);
    }

    public function testATextSettingMadeUrlKeepsTheValueAnAdministratorSavedWhenItsDefaultMovesToo(): void
    {
        $this->service->register('portal', 'https://old.example', 'text', 'L', 'D');
        // The stored value equals the default being replaced — exactly what a
        // `url` row would follow, and what a `text` row never does.

        $this->freshService()->register('portal', 'https://new.example', 'url', 'L', 'D');

        $row = $this->ruleOf('portal');
        $this->assertSame('url', $row['setting_type']);
        $this->assertSame('https://old.example', $row['setting_value'], 'judged as the text row it still was');
        $this->assertSame('https://new.example', $row['default_value']);
    }

    public function testAnUrlSettingStillFollowsItsDefaultWhenItMoves(): void
    {
        $this->service->register('portal', 'https://old.example', 'url', 'L', 'D');

        $this->freshService()->register('portal', 'https://new.example', 'url', 'L', 'D');

        $this->assertSame('https://new.example', $this->ruleOf('portal')['setting_value']);
    }

    public function testTheRuleIsNotWrittenWhenTheValueChangedSinceItWasChecked(): void
    {
        $this->service->register('retention_years', '10', 'text', 'L', 'D');
        $this->repo->updateValue(null, 'retention_years', '7');

        $racing = new class ($this->pdo) extends SettingRepository {
            public function updateRule(
                ?string $moduleId,
                string $key,
                string $type,
                ?string $validationRegex,
                ?string $selectOptionsJson,
                string $expectedValue
            ): bool {
                // An administrator saves between the check and the write.
                $this->updateValue($moduleId, $key, 'cinq');

                return parent::updateRule($moduleId, $key, $type, $validationRegex, $selectOptionsJson, $expectedValue);
            }
        };

        (new SettingService($racing))->register('retention_years', '10', 'number', 'L', 'D', null, '^[1-9]$');

        $row = $this->ruleOf('retention_years');
        $this->assertSame('text', $row['setting_type'], 'the new rule must not sit next to a value it refuses');
        $this->assertSame('cinq', $row['setting_value']);

        // Nothing was wrong with the value checked, so nothing is said; the
        // next boot looks again.
        $this->assertSame(0, $this->ruleNotAppliedLines());
    }

    public function testUpdateRuleComparesTheValueAsBytesAndReadsNullAsEmpty(): void
    {
        $this->service->register('k', 'x', 'text', 'L', 'D');

        $this->assertFalse($this->repo->updateRule(null, 'k', 'number', null, null, 'y'));
        $this->assertSame('text', $this->ruleOf('k')['setting_type']);

        $this->pdo->exec("UPDATE settings SET setting_value = NULL WHERE setting_key = 'k'");
        $this->assertTrue($this->repo->updateRule(null, 'k', 'number', null, null, ''));
        $this->assertSame('number', $this->ruleOf('k')['setting_type']);
    }

    public function testASelectWhoseNewOptionsDoNotOfferTheStoredValueSaysSoWithoutPointingAtTheSettingsScreen(): void
    {
        $this->service->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);

        // Disjoint sets: no value the old list offers satisfies the new one.
        $this->freshService()->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        $this->assertSame(['a', 'b'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
        $line = (string) $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'setting_rule_not_applied'"
        )->fetchColumn();
        $this->assertStringContainsString('liste de choix', $line);
        $this->assertStringNotContainsString('corrigez-la dans les Réglages', $line);
    }

    // ---- Issue #1660: a select list replaced with no common choice ----

    /** @return array<string, mixed> the row as the Réglages screen gets it */
    private function screenRow(SettingService $service, string $key, ?string $moduleId = null): array
    {
        foreach ($service->getAllGrouped() as $group) {
            foreach ($group['settings'] as $row) {
                if ($row['setting_key'] === $key && ($row['module_id'] ?? null) === $moduleId) {
                    return $row;
                }
            }
        }
        $this->fail('setting not listed: ' . $key);
    }

    private function disjointSelect(?string $moduleId = null): SettingService
    {
        $this->service->register('mode', 'a', 'select', 'L', 'D', $moduleId, null, ['a', 'b']);
        $service = $this->freshService();
        $service->register('mode', 'c', 'select', 'L', 'D', $moduleId, null, ['c', 'd']);

        return $service;
    }

    public function testTheScreenOffersTheNewChoicesBesideTheStoredOnesWhenTheListsShareNone(): void
    {
        $service = $this->disjointSelect();

        $this->assertSame(
            ['c', 'd', 'a', 'b'],
            json_decode((string) $this->screenRow($service, 'mode')['select_options'], true)
        );
        $this->assertSame(
            ['a', 'b'],
            json_decode((string) $this->ruleOf('mode')['select_options'], true),
            'nothing is written until somebody chooses'
        );
    }

    public function testChoosingANewChoiceAppliesTheNewListAndSaysSoWithoutTheValue(): void
    {
        $service = $this->disjointSelect();

        $service->set('mode', 'd');

        $row = $this->ruleOf('mode');
        $this->assertSame('d', $row['setting_value']);
        $this->assertSame(['c', 'd'], json_decode((string) $row['select_options'], true));
        $line = (string) $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'setting_rule_applied'"
        )->fetchColumn();
        $this->assertStringContainsString('mode', $line);
        $this->assertStringNotContainsString("'d'", $line);
        $this->assertSame(
            ['c', 'd'],
            json_decode((string) $this->screenRow($service, 'mode')['select_options'], true),
            'the old choices are gone once the list applies'
        );
        // Applied: the old list is refused like on a new installation.
        $this->expectException(SettingException::class);
        $service->set('mode', 'a');
    }

    public function testKeepingAnOldChoiceLeavesTheNewListPending(): void
    {
        $service = $this->disjointSelect();

        $service->set('mode', 'b');

        $row = $this->ruleOf('mode');
        $this->assertSame('b', $row['setting_value']);
        $this->assertSame(['a', 'b'], json_decode((string) $row['select_options'], true));
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'setting_rule_applied'"
        )->fetchColumn());
        $this->assertSame(
            ['c', 'd', 'a', 'b'],
            json_decode((string) $this->screenRow($service, 'mode')['select_options'], true)
        );
    }

    public function testAValueOfNeitherListIsStillRefused(): void
    {
        $service = $this->disjointSelect();

        $this->expectException(SettingException::class);
        $service->set('mode', 'z');
    }

    public function testSavingSeveralSettingsAppliesThePendingListInTheSameBatch(): void
    {
        $service = $this->disjointSelect();
        $service->register('other', 'x', 'text', 'L', 'D');

        $service->setMany(['mode' => 'c', 'other' => 'y']);

        $this->assertSame(['c', 'd'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
        $this->assertSame('y', $this->ruleOf('other')['setting_value']);
    }

    public function testARefusedBatchLeavesThePendingListUntouched(): void
    {
        $service = $this->disjointSelect();
        $service->register('other', '5', 'number', 'L', 'D');

        try {
            $service->setMany(['mode' => 'c', 'other' => 'cinq']);
            $this->fail('the batch must be refused');
        } catch (SettingException) {
            // expected
        }

        $this->assertSame('a', $this->ruleOf('mode')['setting_value']);
        $this->assertSame(['a', 'b'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
    }

    public function testAModuleSettingFollowsTheSameRule(): void
    {
        $service = $this->disjointSelect('mod');

        $this->assertSame(
            ['c', 'd', 'a', 'b'],
            json_decode((string) $this->screenRow($service, 'mode', 'mod')['select_options'], true)
        );
        $service->set('mode', 'c', 'mod');

        $row = $this->repo->findByModuleAndKey('mod', 'mode');
        $this->assertSame(['c', 'd'], json_decode((string) $row['select_options'], true));
    }

    /**
     * The pending rule is judged whole: a list kept as it was, with only a
     * stricter expression the stored value fails, must not let that same
     * value be saved under the new expression.
     */
    public function testAPendingRuleIsNotAppliedToAValueItsExpressionRefuses(): void
    {
        $this->service->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);
        $service = $this->freshService();
        $service->register('mode', 'a', 'select', 'L', 'D', null, '^b$', ['a', 'b']);

        // 'a' is a choice of the pending list but fails its expression: it
        // is saved under the rule the row still has, which accepts it.
        $service->set('mode', 'a');

        $row = $this->ruleOf('mode');
        $this->assertSame('a', $row['setting_value']);
        $this->assertNull($row['validation_regex'] ?? null);
        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'setting_rule_applied'"
        )->fetchColumn());

        // 'b' satisfies both: the rule applies.
        $service->set('mode', 'b');
        $this->assertSame('^b$', $this->ruleOf('mode')['validation_regex']);
    }

    public function testTheWarningPromisesChoicesBeforeTheOldOnesOnlyWhenTheyAreOffered(): void
    {
        $this->disjointSelect();
        $offered = (string) $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'setting_rule_not_applied'"
        )->fetchColumn();
        $this->assertStringContainsString('avant les anciens', $offered);

        // A text row made a select has no choices to offer: it is told to
        // correct the value instead.
        $this->service->register('legacy', 'x', 'text', 'L', 'D');
        $this->freshService()->register('legacy', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);
        $lines = $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'setting_rule_not_applied'"
            . " AND description LIKE '%legacy%'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('corrigez-la dans les Réglages', (string) $lines[0]);
        $this->assertStringNotContainsString('proposés', (string) $lines[0]);
    }

    /**
     * The value and the list it belongs to are one write: a failing rule
     * write leaves neither, and the list stays pending so the same save can
     * be tried again.
     */
    public function testAFailingRuleWriteLeavesNeitherTheValueNorTheLostList(): void
    {
        $this->service->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);
        $failing = new class ($this->pdo) extends SettingRepository {
            public bool $fail = true;

            public function updateRule(
                ?string $moduleId,
                string $key,
                string $type,
                ?string $validationRegex,
                ?string $selectOptionsJson,
                string $expectedValue
            ): bool {
                if ($this->fail && $expectedValue === 'c') {
                    throw new \RuntimeException('the rule write failed');
                }

                return parent::updateRule(
                    $moduleId,
                    $key,
                    $type,
                    $validationRegex,
                    $selectOptionsJson,
                    $expectedValue
                );
            }
        };
        $service = new SettingService($failing);
        $service->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        try {
            $service->set('mode', 'c');
            $this->fail('the rule write must fail');
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertSame('a', $this->ruleOf('mode')['setting_value'], 'rolled back with the rule write');

        // Still pending: the same save goes through once the write can.
        $failing->fail = false;
        $service->set('mode', 'c');
        $this->assertSame(['c', 'd'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
    }

    public function testARolledBackBatchLeavesTheListPendingAndTheCallRetryable(): void
    {
        $this->service->register('mode', 'a', 'select', 'L', 'D', null, null, ['a', 'b']);
        $this->service->register('other', 'x', 'text', 'L', 'D');
        $failing = new class ($this->pdo) extends SettingRepository {
            public bool $fail = true;

            public function updateValue(?string $moduleId, string $key, string $value): void
            {
                if ($this->fail && $key === 'other') {
                    throw new \RuntimeException('the second write failed');
                }
                parent::updateValue($moduleId, $key, $value);
            }
        };
        $service = new SettingService($failing);
        $service->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        try {
            $service->setMany(['mode' => 'c', 'other' => 'y']);
            $this->fail('the batch must fail');
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertSame('a', $this->ruleOf('mode')['setting_value']);

        $failing->fail = false;
        $service->setMany(['mode' => 'c', 'other' => 'y']);
        $this->assertSame(['c', 'd'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
        $this->assertSame('y', $this->ruleOf('other')['setting_value']);
    }

    /**
     * set() inside the caller's transaction (PrivacyPolicyService does it):
     * the list stays pending until that transaction commits, so a rollback
     * and a second try on the same instance still apply it.
     */
    public function testAnEnclosingTransactionThatRollsBackLeavesTheCallRetryable(): void
    {
        $this->disjointSelect();
        $service = $this->freshService();
        $service->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        try {
            $service->transactionally(function () use ($service): void {
                $service->set('mode', 'c');
                throw new \RuntimeException('the caller gives up');
            });
            $this->fail('the transaction must roll back');
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertSame('a', $this->ruleOf('mode')['setting_value']);
        $this->assertSame(0, $this->appliedLines());

        $service->set('mode', 'c');
        $this->assertSame(['c', 'd'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
        $this->assertSame(1, $this->appliedLines());
    }

    public function testAnEnclosingTransactionThatCommitsSettlesTheListOnce(): void
    {
        $this->disjointSelect();
        $service = $this->freshService();
        $service->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        $service->transactionally(function () use ($service): void {
            $service->set('mode', 'c');
            $this->assertSame(0, $this->appliedLines(), 'nothing journalled before the commit');
        });

        $this->assertSame(1, $this->appliedLines());
        $service->set('mode', 'd');
        $this->assertSame(1, $this->appliedLines(), 'the list is settled: no second line');
    }

    /**
     * A transaction opened on the connection directly, not through the
     * service: nothing says it commits, so an unrelated save afterwards must
     * neither settle the list nor lose it.
     */
    public function testARolledBackPdoTransactionLeavesTheListPendingAfterAnUnrelatedSave(): void
    {
        $this->disjointSelect();
        $this->service->register('other', 'x', 'text', 'L', 'D');
        $service = $this->freshService();
        $service->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        $this->pdo->beginTransaction();
        $service->set('mode', 'c');
        $this->pdo->rollBack();
        $this->assertSame('a', $this->ruleOf('mode')['setting_value']);

        $service->setMany(['other' => 'y']);
        $this->assertSame(0, $this->appliedLines(), 'nothing was applied, nothing is said');

        $service->set('mode', 'c');
        $this->assertSame(['c', 'd'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
        $this->assertSame(1, $this->appliedLines());
    }

    /**
     * The screen offers only what a save would accept: a new choice the
     * pending rule's own expression excludes is not listed.
     */
    public function testAPendingChoiceItsOwnRegexExcludesIsNotOffered(): void
    {
        $this->disjointSelect();
        $service = $this->freshService();
        $service->register('mode', 'c', 'select', 'L', 'D', null, '^c$', ['c', 'd']);

        $this->assertSame(
            ['c', 'a', 'b'],
            json_decode((string) $this->screenRow($service, 'mode')['select_options'], true)
        );
        $this->expectException(SettingException::class);
        $service->set('mode', 'd');
    }

    private function appliedLines(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'setting_rule_applied'"
        )->fetchColumn();
    }

    public function testAProcessThatDidNotSeeTheDeclarationOffersNothingExtra(): void
    {
        $this->disjointSelect();

        // A process that booted without the register() call (a script): the
        // list stays as stored, and a new choice is refused as before.
        $bare = $this->freshService();
        $this->assertSame(
            ['a', 'b'],
            json_decode((string) $this->screenRow($bare, 'mode')['select_options'], true)
        );
        $this->expectException(SettingException::class);
        $bare->set('mode', 'c');
    }

    public function testTheListAppliesAtTheNextBootOnceTheStoredValueIsOneOfItsChoices(): void
    {
        $this->disjointSelect();
        $this->repo->updateValue(null, 'mode', 'c');

        $next = $this->freshService();
        $next->register('mode', 'c', 'select', 'L', 'D', null, null, ['c', 'd']);

        $this->assertSame(['c', 'd'], json_decode((string) $this->ruleOf('mode')['select_options'], true));
        $this->assertSame(
            ['c', 'd'],
            json_decode((string) $this->screenRow($next, 'mode')['select_options'], true)
        );
    }
}
