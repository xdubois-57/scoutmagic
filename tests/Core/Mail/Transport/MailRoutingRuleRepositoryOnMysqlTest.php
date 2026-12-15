<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Database\AdvisoryLock;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailRoutingRule;
use Core\Mail\Transport\MailRoutingRuleException;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * `MailRoutingRuleRepository::updateManual()` on the engine production
 * runs (issue #1831). There `rowCount()` counts the rows an `UPDATE`
 * changed, not the ones it matched: saving an exception exactly as it was
 * changes nothing, and must still answer « it exists ». SQLite counts the
 * matched rows and cannot tell the two apart.
 */
#[Group('database')]
final class MailRoutingRuleRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    /** The premise: on SQLite nothing below would test anything. */
    public function testThisIsTheProductionEngine(): void
    {
        $this->assertNotSame('sqlite', $this->productionEngine()->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testSavingAnExceptionUnchangedStillFindsIt(): void
    {
        $pdo = $this->productionEngine();
        $rules = new MailRoutingRuleRepository(
            $pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $now = new \DateTimeImmutable('2026-12-15 10:00:00');
        $id = $rules->createManual(MailRoutingTarget::family(MailFamily::Microsoft), ['bulk' => 1], 7, $now);

        // The engine's own answer to the very statement, first: nothing changed.
        $same = $pdo->prepare(
            'UPDATE mail_routing_rules
                SET authentication_provider_id = NULL, transactional_provider_id = NULL, bulk_provider_id = 1,
                    updated_at = ?, updated_by = 7
              WHERE id = ?'
        );
        $same->execute([$now->format('Y-m-d H:i:s'), $id]);
        $this->assertSame(0, $same->rowCount(), 'The premise: this engine counts changed rows.');

        $this->assertTrue($rules->updateManual($id, ['bulk' => 1], 7, $now));
        $this->assertSame(1, $rules->find($id)?->providerFor(MailLane::Bulk));
        $this->assertFalse($rules->updateManual($id + 1000, ['bulk' => 1], 7, $now), 'No such exception.');
    }

    /**
     * Issue #1844: counting the manual exceptions and inserting one are two
     * statements, so two superadmins saving at the same instant could both
     * pass the ceiling. The exclusion is a server-side named lock, so it is
     * judged with a second genuine connection to the same database — the
     * way a concurrent request looks from here.
     */
    public function testANewExceptionIsRefusedWhileAnotherConnectionIsSavingOne(): void
    {
        [$rules, $holder] = $this->rulesAndAConcurrentConnection();
        $this->assertTrue(AdvisoryLock::acquire($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK));

        try {
            $rules->createManual(MailRoutingTarget::domain('famille.be'), [], 7, new \DateTimeImmutable());
            $this->fail('A save that cannot have the lock must stand down.');
        } catch (MailRoutingRuleException $busy) {
            $this->assertStringContainsString('réessayez', $busy->getMessage());
        } finally {
            AdvisoryLock::release($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK);
        }

        $this->assertSame(0, $rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL), 'Nothing was written.');
    }

    public function testTheSaveGoesThroughOnceTheOtherConnectionHasLetGo(): void
    {
        [$rules, $holder] = $this->rulesAndAConcurrentConnection();
        $this->assertTrue(AdvisoryLock::acquire($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK));
        AdvisoryLock::release($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK);

        $rules->createManual(MailRoutingTarget::domain('famille.be'), [], 7, new \DateTimeImmutable());

        $this->assertSame(1, $rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL));
    }

    /**
     * The lock lives for the save and not a moment longer — whatever the
     * save ended with: a stuck lock would refuse every later exception.
     */
    public function testTheLockIsReleasedWhateverTheSaveEndsWith(): void
    {
        [$rules, $holder] = $this->rulesAndAConcurrentConnection();
        $now = new \DateTimeImmutable();
        $target = MailRoutingTarget::domain('famille.be');

        $rules->createManual($target, [], 7, $now);
        $this->assertLockIsFree($holder, 'after a save');

        try {
            $rules->createManual($target, [], 7, $now);
            $this->fail('The same target twice must be refused.');
        } catch (MailRoutingRuleException) {
        }
        $this->assertLockIsFree($holder, 'after a duplicate');

        for ($i = 1; $i < MailRoutingRuleRepository::MANUAL_MAXIMUM; $i++) {
            $rules->createManual(MailRoutingTarget::domain('d' . $i . '.be'), [], 7, $now);
        }
        try {
            $rules->createManual(MailRoutingTarget::domain('un-de-trop.be'), [], 7, $now);
            $this->fail('The ceiling must refuse.');
        } catch (MailRoutingRuleException) {
        }
        $this->assertLockIsFree($holder, 'after the ceiling refused');
    }

    /**
     * The journal line and the proposal a new exception replaces are written
     * with it, in one transaction — and the lock must outlast that commit:
     * let go at the insert, a second save could count before this row is
     * visible to it, and the ceiling would fail as before #1844.
     */
    public function testTheLockIsHeldUntilTheWritesAlongsideAreCommitted(): void
    {
        [$rules, $holder] = $this->rulesAndAConcurrentConnection();
        $seen = null;

        $id = $rules->createManual(
            MailRoutingTarget::domain('famille.be'),
            [],
            7,
            new \DateTimeImmutable(),
            function (int $id) use ($holder, &$seen): void {
                $seen = $id;
                $this->assertFalse(
                    AdvisoryLock::acquire($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK),
                    'Another save must stand down while this one is not yet committed.'
                );
                $stillHidden = $holder->query("SELECT COUNT(*) FROM mail_routing_rules WHERE origin = 'manual'");
                $this->assertSame(0, (int) $stillHidden->fetchColumn(), 'The row is not committed yet.');
            }
        );

        $this->assertSame($id, $seen);
        $this->assertLockIsFree($holder, 'once the writes alongside are committed');
        $this->assertSame(1, $rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL));
    }

    public function testAFailureAlongsideTakesTheNewExceptionBackAndLetsGo(): void
    {
        [$rules, $holder] = $this->rulesAndAConcurrentConnection();

        try {
            $rules->createManual(
                MailRoutingTarget::domain('famille.be'),
                [],
                7,
                new \DateTimeImmutable(),
                static function (): void {
                    throw new \RuntimeException('The journal could not record it.');
                }
            );
            $this->fail('The failure alongside must propagate.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('The journal could not record it.', $failure->getMessage());
        }

        $this->assertSame(0, $rules->countByOrigin(MailRoutingRule::ORIGIN_MANUAL), 'Rolled back.');
        $this->assertLockIsFree($holder, 'after a failure alongside');
    }

    private function assertLockIsFree(\PDO $holder, string $when): void
    {
        $this->assertTrue(AdvisoryLock::acquire($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK), 'The lock is free ' . $when . '.');
        AdvisoryLock::release($holder, MailRoutingRuleRepository::MANUAL_CEILING_LOCK);
    }

    /**
     * The repository on this class's own database, and a second session on
     * that same database — `AdvisoryLock` scopes a name to the connection's
     * database, so a holder elsewhere would hold nothing.
     *
     * @return array{0: MailRoutingRuleRepository, 1: \PDO}
     */
    private function rulesAndAConcurrentConnection(): array
    {
        $pdo = $this->productionEngine();
        $holder = self::productionEngineConnection((string) $pdo->query('SELECT DATABASE()')->fetchColumn())->getPdo();

        return [
            new MailRoutingRuleRepository($pdo, new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))),
            $holder,
        ];
    }
}
