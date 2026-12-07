<?php

declare(strict_types=1);

namespace Tests\Modules\TestTools;

use Core\Database\AdvisoryLock;
use Core\Security\EncryptionService;
use Modules\TestTools\Repository\AllowedRecipientRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The allowed-recipient list (issue #1702) on the production engine and
 * its real schema: the address is never stored in clear, a duplicate is
 * impossible rather than merely avoided, and a save that fails half-way
 * leaves the previous list in force.
 */
#[Group('database')]
final class AllowedRecipientsOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testTheListRoundTripsEncryptedOnTheRealSchema(): void
    {
        $pdo = $this->productionEngine();
        $repository = new AllowedRecipientRepository($pdo, TestToolsTestHelper::encryption());

        $this->assertSame(['added' => 2, 'removed' => 0], $repository->replaceAll(['b@example.org', 'a@example.org']));

        $this->assertSame(['a@example.org', 'b@example.org'], $repository->addresses());
        $this->assertTrue($repository->allowsAll(['B@example.org']));
        $stored = $pdo->query('SELECT address FROM mail_capture_allowed_recipients')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(2, $stored);
        foreach ($stored as $cipher) {
            $this->assertStringNotContainsString('@example.org', (string) $cipher);
        }
    }

    public function testTheEngineRefusesASecondRowForTheSameAddress(): void
    {
        $pdo = $this->productionEngine();
        $encryption = TestToolsTestHelper::encryption();
        (new AllowedRecipientRepository($pdo, $encryption))->replaceAll(['a@example.org']);

        $this->expectException(\PDOException::class);
        $pdo->prepare(
            'INSERT INTO mail_capture_allowed_recipients (address, address_blind_index, created_at)
             VALUES (?, ?, NOW())'
        )->execute([
            $encryption->encrypt('a@example.org', 'mail_capture_allowed_recipients.address'),
            $encryption->blindIndex('a@example.org', AllowedRecipientRepository::BLIND_INDEX_PURPOSE),
        ]);
    }

    public function testASaveThatFailsHalfWayLeavesThePreviousListInForce(): void
    {
        $pdo = $this->productionEngine();
        $encryption = TestToolsTestHelper::encryption();
        (new AllowedRecipientRepository($pdo, $encryption))->replaceAll(['kept@example.org', 'old@example.org']);

        // Deletes `old@`, inserts `first@`, then fails on `second@`.
        $failing = new class (str_repeat('a', 32), str_repeat('b', 32)) extends EncryptionService {
            public function encrypt(string $plaintext, string $context = ''): string
            {
                if ($plaintext === 'second@example.org') {
                    throw new \RuntimeException('encryption unavailable');
                }

                return parent::encrypt($plaintext, $context);
            }
        };

        try {
            (new AllowedRecipientRepository($pdo, $failing))
                ->replaceAll(['kept@example.org', 'first@example.org', 'second@example.org']);
            $this->fail('the failing save must surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('encryption unavailable', $e->getMessage());
        }

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(
            ['kept@example.org', 'old@example.org'],
            (new AllowedRecipientRepository($pdo, $encryption))->addresses()
        );
    }

    /**
     * Two saves at once would each keep the other's additions. While one
     * connection holds the save lock, a save on another changes nothing
     * and says so; once it is released, the save goes through.
     */
    public function testASaveStandsDownWhileAnotherHoldsTheLock(): void
    {
        $pdo = $this->productionEngine();
        $repository = new AllowedRecipientRepository($pdo, TestToolsTestHelper::encryption());
        $repository->replaceAll(['before@example.org']);

        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $this->assertTrue(AdvisoryLock::acquire($other, AllowedRecipientRepository::SAVE_LOCK));

        try {
            $this->assertNull($repository->replaceAll(['after@example.org']));
            $this->assertSame(['before@example.org'], $repository->addresses());
        } finally {
            AdvisoryLock::release($other, AllowedRecipientRepository::SAVE_LOCK);
        }

        $this->assertSame(['added' => 1, 'removed' => 1], $repository->replaceAll(['after@example.org']));
    }
}
