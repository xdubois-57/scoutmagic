<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall\SecondOpinion;

use Core\Security\EncryptionService;
use Core\Security\Firewall\SecondOpinion\CredentialRepository;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * What keeps a list that arrives late from coming back after « Retirer »
 * (#2108): the access's row, read with a lock. On the engine, because SQLite
 * has neither that lock nor the snapshot it sees past.
 */
#[Group('database')]
final class CrowdSecAccessLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $mine;
    private CredentialRepository $refresh;
    private CredentialRepository $removal;

    protected function setUp(): void
    {
        $this->mine = $this->productionEngine();
        $database = (string) $this->mine->query('SELECT DATABASE()')->fetchColumn();
        $theirs = self::productionEngineConnection($database)->getPdo();
        $theirs->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->refresh = new CredentialRepository($this->mine, $encryption);
        $this->removal = new CredentialRepository($theirs, $encryption);
        $this->refresh->save(SecondOpinion::CROWDSEC, 'un accès');
    }

    public function testARemovalWaitsForTheListBeingPutInPlace(): void
    {
        $this->mine->beginTransaction();
        $this->assertSame('un accès', $this->refresh->readLocked(SecondOpinion::CROWDSEC));
        $hasWaited = false;
        try {
            $this->removal->delete(SecondOpinion::CROWDSEC);
        } catch (\PDOException) {
            $hasWaited = true;
        }
        $this->mine->commit();

        $this->assertTrue($hasWaited, 'the access was removed while its list was being put in place');
        $this->removal->delete(SecondOpinion::CROWDSEC);
        $this->assertFalse($this->refresh->has(SecondOpinion::CROWDSEC));
    }

    public function testARemovalIsSeenEvenByATransactionAlreadyOpen(): void
    {
        $this->mine->beginTransaction();
        $this->assertTrue($this->refresh->has(SecondOpinion::CROWDSEC));
        $this->removal->delete(SecondOpinion::CROWDSEC);

        $this->assertTrue($this->refresh->has(SecondOpinion::CROWDSEC), 'the premise: a plain read is a snapshot');
        $this->assertNull($this->refresh->readLocked(SecondOpinion::CROWDSEC));
        $this->mine->commit();
    }
}
