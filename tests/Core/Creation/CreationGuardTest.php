<?php

declare(strict_types=1);

namespace Tests\Core\Creation;

use Core\Creation\CreationClaim;
use Core\Creation\CreationClaimRepository;
use Core\Creation\CreationGuard;
use Core\Creation\CreationOwner;
use Core\Creation\CreationToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/** One send, one object (issue #2144). */
#[Group('database')]
final class CreationGuardTest extends TestCase
{
    private const TOKEN = '3f0c1f9e-7f0a-4a56-9a3e-0b1c2d3e4f50';

    private \PDO $pdo;
    private CreationGuard $guard;
    private int $created = 0;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->guard = new CreationGuard(new CreationClaimRepository($this->pdo));
    }

    public function testTheSecondSendIsLedToTheObjectOfTheFirst(): void
    {
        $this->assertSame('created 1', $this->send());
        $this->assertSame('existing 1', $this->send());
        $this->assertSame('existing 1', $this->send(strtoupper(self::TOKEN)));
        $this->assertSame(1, $this->created);
    }

    /** Two pages opened on purpose, two people, two kinds of object: nothing is shared. */
    public function testAnotherTokenAnotherOwnerOrAnotherActionCreatesAnother(): void
    {
        $this->assertSame('created 1', $this->send());
        $this->assertSame('created 2', $this->send(CreationToken::draw()));
        $this->assertSame('created 3', $this->send(owner: 'account:8'));
        $this->assertSame('created 4', $this->send(action: 'other.thing'));
    }

    #[DataProvider('unusableTokens')]
    public function testWithoutAUsableTokenEverySendCreatesAsBefore(mixed $token): void
    {
        $this->assertSame('created 1', $this->send($token));
        $this->assertSame('created 2', $this->send($token));
        $this->assertSame(0, $this->claims());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableTokens(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'not a UUID' => ['3f0c1f9e'];
        yield 'trailing newline' => [self::TOKEN . "\n"];
        yield 'an array' => [[self::TOKEN]];
    }

    public function testAGuardWithoutStorageSimplyCreates(): void
    {
        $this->guard = new CreationGuard();
        $this->assertSame('created 1', $this->send());
        $this->assertSame('created 2', $this->send());
    }

    public function testARefusalGivesTheTokenBack(): void
    {
        $refused = $this->guard->once(
            'test.thing',
            'account:7',
            self::TOKEN,
            static fn (CreationClaim $claim): string => 'refused',
            static fn (int $id): string => 'existing ' . $id,
            static fn (): string => 'running'
        );

        $this->assertSame('refused', $refused);
        $this->assertSame('created 1', $this->send(), 'corrected and sent again from the same page');
    }

    public function testAFailureBeforeTheObjectExistsGivesTheTokenBack(): void
    {
        $this->sendFailing(static function (CreationClaim $claim): never {
            throw new \RuntimeException('halfway');
        });

        $this->assertSame(0, $this->claims());
        $this->assertSame('created 1', $this->send());
    }

    /** The object exists: an e-mail that fails afterwards must not make a second one. */
    public function testAFailureAfterTheObjectExistsKeepsIt(): void
    {
        $this->sendFailing(static function (CreationClaim $claim): never {
            $claim->created(12);
            throw new \RuntimeException('the mail server is down');
        });

        $this->assertSame('existing 12', $this->send());
    }

    public function testAnObjectRolledBackIsNoObject(): void
    {
        $this->sendFailing(function (CreationClaim $claim): never {
            $this->pdo->beginTransaction();
            $claim->created(12);
            $this->pdo->rollBack();
            throw new \RuntimeException('rolled back');
        });

        $this->assertSame('created 1', $this->send());
    }

    /** A process killed on the way leaves its row; nobody holds the lock any more. */
    public function testASendWhoseProcessDiedIsTakenOver(): void
    {
        (new CreationClaimRepository($this->pdo))->insert('account:7', 'test.thing', self::TOKEN);

        $this->assertSame('created 1', $this->send());
        $this->assertSame('existing 1', $this->send());
    }

    /** Dated from the takeover, or the purge would drop it while the object is being created. */
    public function testATakenOverSendIsNotPurgedWhileItCreates(): void
    {
        $claims = new CreationClaimRepository($this->pdo);
        $claims->insert('account:7', 'test.thing', self::TOKEN);
        $this->pdo->exec("UPDATE creation_claims SET claimed_at = '2020-01-01 00:00:00'");

        $this->sendFailing(static function (CreationClaim $claim) use ($claims): never {
            self::assertSame(0, $claims->deleteClaimedBefore('2021-01-01 00:00:00'));
            $claim->created(1);
            throw new \RuntimeException('halfway');
        });

        $this->assertSame('existing 1', $this->send());
    }

    /** The failure that broke the connection is the one to report, not the clean-up it broke too. */
    public function testAFailingCleanUpNeverHidesTheFailure(): void
    {
        $this->sendFailing(function (CreationClaim $claim): never {
            $this->pdo->exec('ALTER TABLE creation_claims RENAME TO creation_claims_away');
            throw new \RuntimeException('halfway');
        });

        $this->pdo->exec('ALTER TABLE creation_claims_away RENAME TO creation_claims');
        $this->assertSame('created 1', $this->send());
    }

    public function testAnotherDatabaseErrorIsNotReadAsAUsedToken(): void
    {
        $this->pdo->exec('DROP TABLE creation_claims');

        $this->expectException(\PDOException::class);
        $this->send();
    }

    public function testTheOwnerIsTheAccountAndTheSessionOtherwise(): void
    {
        $_SESSION['_csrf_token'] = 'one-session';
        $first = CreationOwner::account(null);
        $this->assertSame('account:7', CreationOwner::account(7));
        $this->assertSame($first, CreationOwner::session());
        $this->assertStringNotContainsString('one-session', $first);
        $this->assertLessThanOrEqual(80, strlen($first), 'fits creation_claims.owner_key');

        $_SESSION['_csrf_token'] = 'another-session';
        $this->assertNotSame($first, CreationOwner::session());
        unset($_SESSION['_csrf_token']);
    }

    public function testEveryPageDrawsItsOwnToken(): void
    {
        $first = CreationToken::draw();
        $this->assertSame($first, CreationToken::from($first));
        $this->assertNotSame($first, CreationToken::draw());
        $this->assertMatchesRegularExpression(
            '/^<input type="hidden" name="creation_token" value="[0-9a-f-]{36}" autocomplete="off">$/',
            CreationToken::field()
        );
    }

    private function send(
        mixed $token = self::TOKEN,
        string $owner = 'account:7',
        string $action = 'test.thing'
    ): string {
        return $this->guard->once(
            $action,
            $owner,
            $token,
            function (CreationClaim $claim): string {
                $claim->created(++$this->created);

                return 'created ' . $this->created;
            },
            static fn (int $id): string => 'existing ' . $id,
            static fn (): string => 'running'
        );
    }

    /** @param callable(CreationClaim): never $create */
    private function sendFailing(callable $create): void
    {
        try {
            $this->guard->once(
                'test.thing',
                'account:7',
                self::TOKEN,
                $create,
                static fn (int $id): string => 'existing ' . $id,
                static fn (): string => 'running'
            );
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(\PDOException::class, $e);

            return;
        }
        $this->fail('the failure must reach the caller');
    }

    private function claims(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM creation_claims')->fetchColumn();
    }
}
