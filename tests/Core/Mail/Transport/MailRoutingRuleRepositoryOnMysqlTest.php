<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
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
}
