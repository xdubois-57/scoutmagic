<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class UserAccountRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $repo;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('
            CREATE TABLE user_accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email_encrypted BLOB NOT NULL,
                email_blind_index CHAR(64) NOT NULL,
                first_name_encrypted BLOB,
                last_name_encrypted BLOB,
                password_hash VARCHAR(255),
                password_changed_at DATETIME,
                sessions_valid_from DATETIME,
                is_super_admin BOOLEAN NOT NULL DEFAULT 0,
                is_active BOOLEAN NOT NULL DEFAULT 1,
                webauthn_user_handle BLOB UNIQUE,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_login_at DATETIME
            )
        ');

        $this->encryption = new EncryptionService(
            str_repeat('a', 32),
            str_repeat('b', 32)
        );

        $this->repo = new UserAccountRepository($this->pdo, $this->encryption);
    }

    public function testCreateStoresEncryptedEmailAndBlindIndex(): void
    {
        $account = $this->repo->create('Test@Example.com', true);

        $this->assertSame(1, $account->id);
        $this->assertSame('test@example.com', $account->email);
        $this->assertTrue($account->isSuperAdmin);

        // Verify that raw DB content is encrypted
        $stmt = $this->pdo->query('SELECT email_encrypted, email_blind_index FROM user_accounts WHERE id = 1');
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        // email_encrypted should NOT be readable as plaintext
        $this->assertNotSame('test@example.com', $row['email_encrypted']);
        // blind index should be a hex string (64 chars)
        $this->assertSame(64, strlen($row['email_blind_index']));
    }

    public function testFindByEmailFindsAccountViaBlindIndex(): void
    {
        $this->repo->create('user@test.com');

        $found = $this->repo->findByEmail('user@test.com');

        $this->assertNotNull($found);
        $this->assertSame('user@test.com', $found->email);
    }

    public function testFindByEmailIsCaseInsensitive(): void
    {
        $this->repo->create('User@Test.Com');

        $found = $this->repo->findByEmail('user@test.com');
        $this->assertNotNull($found);
    }

    public function testFindByEmailReturnsNullForUnknownEmail(): void
    {
        $found = $this->repo->findByEmail('unknown@example.com');
        $this->assertNull($found);
    }

    public function testFindByIdReturnsAccountWithDecryptedFields(): void
    {
        $created = $this->repo->create('admin@test.com', true);

        $found = $this->repo->findById($created->id);

        $this->assertNotNull($found);
        $this->assertSame($created->id, $found->id);
        $this->assertSame('admin@test.com', $found->email);
        $this->assertTrue($found->isSuperAdmin);
    }

    public function testFindByIdReturnsNullForUnknownId(): void
    {
        $found = $this->repo->findById(999);
        $this->assertNull($found);
    }

    public function testUpdateLastLogin(): void
    {
        $account = $this->repo->create('user@test.com');
        $this->assertNull($account->lastLoginAt);

        $this->repo->updateLastLogin($account->id);

        $found = $this->repo->findById($account->id);
        // SQLite may not support NOW() the same way, just verify it was updated
        $stmt = $this->pdo->query('SELECT last_login_at FROM user_accounts WHERE id = ' . $account->id);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotNull($row['last_login_at']);
    }

    public function testFindByBlindIndex(): void
    {
        $this->repo->create('find@test.com');
        $blindIndex = $this->encryption->blindIndex('find@test.com', 'email');

        $found = $this->repo->findByBlindIndex($blindIndex);

        $this->assertNotNull($found);
        $this->assertSame('find@test.com', $found->email);
    }

    public function testFindFirstSuperAdminReturnsEarliestSuperAdmin(): void
    {
        $this->repo->create('regular@test.com', false);
        $firstAdmin = $this->repo->create('first-admin@test.com', true);
        $this->repo->create('second-admin@test.com', true);

        $found = $this->repo->findFirstSuperAdmin();

        $this->assertNotNull($found);
        $this->assertSame($firstAdmin->id, $found->id);
        $this->assertSame('first-admin@test.com', $found->email);
    }

    /** Only the accounts still active, in the order asked, unknown ids dropped (#2015). */
    public function testFindActiveIdsKeepsTheActiveAccountsInTheOrderAsked(): void
    {
        $first = $this->repo->create('one@test.com');
        $deactivated = $this->repo->create('two@test.com');
        $third = $this->repo->create('three@test.com');
        $this->repo->deactivate($deactivated->id);

        $this->assertSame(
            [$third->id, $first->id],
            $this->repo->findActiveIds([$third->id, $deactivated->id, 4242, $first->id, $third->id])
        );
        $this->assertSame([], $this->repo->findActiveIds([]));
    }

    /** A deactivated super admin is not in the staff audience (issue #1537). */
    public function testTheStaffAudienceLeavesOutADeactivatedSuperAdmin(): void
    {
        $active = $this->repo->create('super@test.com', true);
        $inactive = $this->repo->create('former@test.com', true);
        $this->repo->deactivate($inactive->id);

        $this->assertSame([$active->id], $this->repo->findStaffAndSuperAdminIds([]));
    }

    /** Nor a deactivated chef whose membership is still active. */
    public function testTheStaffAudienceLeavesOutADeactivatedChef(): void
    {
        $this->pdo->exec('CREATE TABLE member_years (id INTEGER PRIMARY KEY, member_id INTEGER, scout_year_id INTEGER,
            email_blind_index CHAR(64), is_active BOOLEAN NOT NULL DEFAULT 1)');
        $this->pdo->exec('CREATE TABLE member_functions (member_year_id INTEGER, function_id INTEGER)');
        $this->pdo->exec('CREATE TABLE functions (id INTEGER PRIMARY KEY, role VARCHAR(20))');
        $this->pdo->exec("INSERT INTO functions (id, role) VALUES (1, 'chief')");
        $active = $this->repo->create('chief@test.com');
        $inactive = $this->repo->create('former-chief@test.com');
        foreach ([$active, $inactive] as $i => $account) {
            $this->pdo->prepare(
                'INSERT INTO member_years (id, member_id, scout_year_id, email_blind_index) VALUES (?, ?, 7, ?)'
            )->execute([$i + 1, $i + 1, $this->encryption->blindIndex($account->email, 'email')]);
            $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id) VALUES (?, 1)')
                ->execute([$i + 1]);
        }
        $this->repo->deactivate($inactive->id);

        $this->assertSame([$active->id], $this->repo->findStaffAndSuperAdminIds([7]));
    }

    public function testFindFirstSuperAdminReturnsNullWhenNoneExists(): void
    {
        $this->repo->create('regular@test.com', false);

        $found = $this->repo->findFirstSuperAdmin();

        $this->assertNull($found);
    }

    public function testFindAllIdsReturnsEveryAccountIdInOrder(): void
    {
        $a = $this->repo->create('a@test.com');
        $b = $this->repo->create('b@test.com');
        $c = $this->repo->create('c@test.com');

        $this->assertSame([$a->id, $b->id, $c->id], $this->repo->findAllIds());
    }

    public function testFindAllIdsReturnsEmptyArrayWhenNoAccounts(): void
    {
        $this->assertSame([], $this->repo->findAllIds());
    }

    /**
     * The bug this replaced: `DELETE FROM user_accounts WHERE
     * is_super_admin = TRUE` followed by a fresh create(). The repair
     * fires when the lookup misses — and a blind-index key problem makes
     * it miss for every row at once, so a single unreadable admin used to
     * take every other super admin down with it, silently.
     */
    public function testRepairSuperAdminLeavesEveryOtherSuperAdminAlone(): void
    {
        $first = $this->repo->create('first-admin@test.com', true);
        $second = $this->repo->create('second-admin@test.com', true);
        $third = $this->repo->create('third-admin@test.com', true);

        // The address secrets['admin_email'] names is no longer findable:
        // its blind index was written under a key that no longer applies.
        $this->pdo->exec(
            "UPDATE user_accounts SET email_blind_index = 'stale-index' WHERE id = " . $third->id
        );
        $this->assertNull($this->repo->findByEmail('third-admin@test.com'));

        $this->repo->repairSuperAdmin('third-admin@test.com');

        $survivors = $this->repo->findAllIds();
        $this->assertContains($first->id, $survivors);
        $this->assertContains($second->id, $survivors);
        $this->assertSame('first-admin@test.com', $this->repo->findById($first->id)?->email);
        $this->assertSame('second-admin@test.com', $this->repo->findById($second->id)?->email);
    }

    public function testRepairSuperAdminRekeysTheExistingRowRatherThanAddingOne(): void
    {
        $admin = $this->repo->create('admin@test.com', true);
        $this->pdo->exec(
            "UPDATE user_accounts SET email_blind_index = 'stale-index' WHERE id = " . $admin->id
        );

        $repaired = $this->repo->repairSuperAdmin('admin@test.com');

        $this->assertSame($admin->id, $repaired->id);
        $this->assertCount(1, $this->repo->findAllIds());

        // Findable again, which is what the repair exists to restore.
        $found = $this->repo->findByEmail('admin@test.com');
        $this->assertNotNull($found);
        $this->assertSame($admin->id, $found->id);
        $this->assertTrue($found->isSuperAdmin);
    }

    public function testRepairSuperAdminCreatesTheAccountWhenNoRowMatches(): void
    {
        $other = $this->repo->create('other-admin@test.com', true);

        $created = $this->repo->repairSuperAdmin('missing-admin@test.com');

        $this->assertNotSame($other->id, $created->id);
        $this->assertSame('missing-admin@test.com', $created->email);
        $this->assertTrue($created->isSuperAdmin);

        // The existing super admin is still there, untouched.
        $this->assertSame('other-admin@test.com', $this->repo->findById($other->id)?->email);
    }

    public function testRepairSuperAdminSkipsRowsItCannotDecrypt(): void
    {
        $unreadable = $this->repo->create('unreadable-admin@test.com', true);
        $this->pdo->exec(
            "UPDATE user_accounts SET email_encrypted = 'not-decryptable' WHERE id = " . $unreadable->id
        );

        $created = $this->repo->repairSuperAdmin('admin@test.com');

        // The row nobody can read is neither claimed nor deleted: it may
        // belong to somebody else, and this code cannot tell.
        $this->assertNotSame($unreadable->id, $created->id);
        $this->assertContains($unreadable->id, $this->repo->findAllIds());
    }

    public function testRepairSuperAdminNormalizesTheAddressLikeCreateDoes(): void
    {
        $admin = $this->repo->create('Mixed@Test.com', true);
        $this->pdo->exec(
            "UPDATE user_accounts SET email_blind_index = 'stale-index' WHERE id = " . $admin->id
        );

        $repaired = $this->repo->repairSuperAdmin('MIXED@TEST.COM');

        $this->assertSame($admin->id, $repaired->id);
        $this->assertNotNull($this->repo->findByEmail('mixed@test.com'));
    }

    public function testDeactivateClearsIsActiveAndStampsSessionsValidFrom(): void
    {
        $account = $this->repo->create('admin@test.com', true);
        $this->assertTrue($this->repo->findById($account->id)?->isActive);

        $this->repo->deactivate($account->id);

        $reloaded = $this->repo->findById($account->id);
        $this->assertNotNull($reloaded);
        $this->assertFalse($reloaded->isActive);
        // The stamp is what drops a session already open, rather than
        // waiting out the 30 days of its cookie.
        $this->assertNotNull($reloaded->sessionsValidFrom);
        $this->assertTrue($reloaded->isSuperAdmin, 'deactivation withdraws access, not the flag');
    }

    /**
     * « Déconnecter partout » (issue #1115): the stamp, and nothing else —
     * the account stays active, the password stays, and only that account
     * is touched.
     */
    public function testRevokeSessionsStampsOnlyThatAccountAndChangesNothingElse(): void
    {
        $account = $this->repo->create('holder@test.com');
        $other = $this->repo->create('other@test.com');
        $this->repo->updatePasswordHash($account->id, password_hash('x', PASSWORD_DEFAULT));
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = NULL, password_changed_at = ? WHERE id = ?')
            ->execute(['2020-01-01 00:00:00', $account->id]);

        $this->repo->revokeSessions($account->id);

        $reloaded = $this->repo->findById($account->id);
        $this->assertNotNull($reloaded?->sessionsValidFrom);
        $this->assertEqualsWithDelta(time(), $reloaded->sessionsValidFrom->getTimestamp(), 5);
        $this->assertTrue($reloaded->isActive);
        $this->assertTrue($this->repo->hasPassword($account->id));
        $changedAt = $this->pdo->prepare('SELECT password_changed_at FROM user_accounts WHERE id = ?');
        $changedAt->execute([$account->id]);
        $this->assertSame('2020-01-01 00:00:00', (string) $changedAt->fetchColumn());
        $this->assertNull($this->repo->findById($other->id)?->sessionsValidFrom);
    }

    /**
     * Issue #1257: « Déconnecter partout » takes the password back too. The
     * account keeps its row and its magic-link login; only the secret goes,
     * and every session already issued ends with it.
     */
    public function testClearPasswordRemovesTheSecretAndEndsTheSessionsOfThatAccountOnly(): void
    {
        $account = $this->repo->create('holder@test.com');
        $other = $this->repo->create('other@test.com');
        $this->repo->updatePasswordHash($account->id, password_hash('x', PASSWORD_DEFAULT));
        $this->repo->updatePasswordHash($other->id, password_hash('y', PASSWORD_DEFAULT));
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = NULL WHERE id = ?')
            ->execute([$account->id]);

        $this->repo->clearPassword($account->id);

        $reloaded = $this->repo->findById($account->id);
        $this->assertNotNull($reloaded);
        $this->assertNull($reloaded->passwordHash);
        $this->assertNull($reloaded->passwordChangedAt);
        $this->assertFalse($this->repo->hasPassword($account->id));
        $this->assertTrue($reloaded->isActive);
        $this->assertNotNull($reloaded->sessionsValidFrom);
        $this->assertEqualsWithDelta(time(), $reloaded->sessionsValidFrom->getTimestamp(), 5);
        $this->assertTrue($this->repo->hasPassword($other->id), 'Another account keeps its password.');
    }

    /** Review of #1374: whether a password was there is decided by the removal itself. */
    public function testClearPasswordReportsWhetherThereWasAPasswordToRemove(): void
    {
        $with = $this->repo->create('with@test.com');
        $without = $this->repo->create('without@test.com');
        $this->repo->updatePasswordHash($with->id, password_hash('x', PASSWORD_DEFAULT));
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = NULL WHERE id = ?')->execute([$without->id]);

        $this->assertTrue($this->repo->clearPassword($with->id));
        $this->assertFalse($this->repo->clearPassword($with->id), 'nothing left to remove');
        $this->assertFalse($this->repo->clearPassword($without->id));
        $this->assertNull($this->repo->findById($without->id)?->sessionsValidFrom, 'an account without one is untouched');
    }

    /**
     * Review of #1374: a password written by a session that « Déconnecter
     * partout » revoked meanwhile is refused — the write itself checks, so the
     * sign-out and the write cannot both win.
     */
    public function testAPasswordWrittenFromARevokedSessionIsRefused(): void
    {
        $account = $this->repo->create('race@test.com');
        $issuedAt = time() - 60;

        $this->repo->revokeSessions($account->id);

        $this->assertNull($this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('Late-write-1', PASSWORD_DEFAULT),
            $issuedAt
        ));
        $this->assertFalse($this->repo->hasPassword($account->id));
    }

    /**
     * Review of #1374: the stamp has the resolution of a second, and
     * SessionRevalidator reads a session issued in the stamp's own second as
     * valid. The sign-out's stamp is dated one second ahead so that a session
     * issued in the second of the sign-out — an in-flight password write
     * included — is revoked too.
     */
    public function testASessionIssuedInTheSecondOfASignOutEverywhereCannotWriteAPasswordAfterIt(): void
    {
        $account = $this->repo->create('same-second@test.com');
        $this->repo->updatePasswordHash($account->id, password_hash('Chosen-1', PASSWORD_DEFAULT));
        $issuedAt = time();

        $this->repo->revokeSessions($account->id);
        $this->assertTrue($this->repo->clearPassword($account->id));

        $this->assertNull($this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('Late-write-1', PASSWORD_DEFAULT),
            $issuedAt
        ));
        $this->assertFalse($this->repo->hasPassword($account->id));
        // A session opened once the stamp is reached is a new sign-in.
        $this->assertNotNull($this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('New-sign-in-1', PASSWORD_DEFAULT),
            time() + 2
        ));
    }

    /**
     * Issue #2099: how far ahead each write dates the revocation. A change
     * from « Mon compte » keeps its tab, re-issued at its stamp; everything
     * that ends every session is dated strictly after that.
     *
     * @param callable(UserAccountRepository, int): mixed $write
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('revocationStamps')]
    public function testEachWriteDatesTheRevocationAhead(callable $write, int $seconds): void
    {
        // Repeated until it runs within one second of the clock, so the
        // distance is read exactly and not to within a second.
        $attempt = 0;
        do {
            $account = $this->repo->create(sprintf('stamp-%d@test.com', ++$attempt));
            $this->pdo->prepare("UPDATE user_accounts SET password_hash = 'x' WHERE id = ?")->execute([$account->id]);
            $before = time();
            $write($this->repo, $account->id);
            $after = time();
        } while ($after !== $before && $attempt < 20);

        $this->assertSame($before, $after, 'No write stayed within one second: the distance cannot be read.');
        $this->assertSame(
            $before + $seconds,
            $this->repo->findById($account->id)?->sessionsValidFrom?->getTimestamp()
        );
    }

    /**
     * @return iterable<string, array{callable(UserAccountRepository, int): mixed, int}>
     */
    public static function revocationStamps(): iterable
    {
        yield 'a change from « Mon compte »' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHashFromSession($id, 'y', time()),
            1,
        ];
        yield 'a reset' => [static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHash($id, 'y'), 2];
        yield 'a deactivation' => [static fn(UserAccountRepository $repo, int $id) => $repo->deactivate($id), 2];
        yield 'a sign-out everywhere' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->revokeSessions($id),
            2,
        ];
        yield 'a password removal' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->clearPassword($id),
            2,
        ];
    }

    public function testAPasswordIsWrittenFromASessionIssuedAtOrAfterTheStamp(): void
    {
        $account = $this->repo->create('fresh@test.com');
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 30), $account->id]);

        // Issued exactly at the stamp: not revoked, as SessionRevalidator reads it.
        $this->assertNotNull($this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('Written-1', PASSWORD_DEFAULT),
            time() - 30
        ));
        $this->assertTrue($this->repo->hasPassword($account->id));
        $this->assertNotNull($this->repo->findById($account->id)?->passwordChangedAt);
    }

    /** The value is the stamp the write stored: the time the writing session is to be re-issued at. */
    public function testTheWriteReturnsTheStampItStored(): void
    {
        $account = $this->repo->create('stamp@test.com');

        $stampedAt = $this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('Written-1', PASSWORD_DEFAULT),
            time() - 600
        );

        $this->assertNotNull($stampedAt);
        $this->assertSame($stampedAt, $this->repo->findById($account->id)?->sessionsValidFrom?->getTimestamp());
    }

    /**
     * Review of #1374: a revocation stamp never moves back. Whichever write
     * comes later — a reset, a deactivation, another sign-out, a password
     * change — it leaves the LATEST stamp, so a stamp dated ahead by a sign-out
     * everywhere cannot be lowered by a write dated « now ».
     *
     * @return iterable<string, array{callable(UserAccountRepository, int): mixed}>
     */
    public static function writesOfTheStamp(): iterable
    {
        yield 'a reset or change of password' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHash($id, password_hash('x', PASSWORD_DEFAULT)),
        ];
        yield 'a password written from a session' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHashFromSession(
                $id,
                password_hash('x', PASSWORD_DEFAULT),
                time() + 7200
            ),
        ];
        yield 'a deactivation' => [static fn(UserAccountRepository $repo, int $id) => $repo->deactivate($id)];
        yield 'another sign-out everywhere' => [static fn(UserAccountRepository $repo, int $id) => $repo->revokeSessions($id)];
        yield 'a password removal' => [
            static function (UserAccountRepository $repo, int $id): void {
                $repo->updatePasswordHash($id, password_hash('y', PASSWORD_DEFAULT));
                $repo->clearPassword($id);
            },
        ];
    }

    /** @param callable(UserAccountRepository, int): mixed $write */
    #[\PHPUnit\Framework\Attributes\DataProvider('writesOfTheStamp')]
    public function testNoWriteOfTheStampMovesItBack(callable $write): void
    {
        $account = $this->repo->create('monotonic@test.com');
        $ahead = date('Y-m-d H:i:s', time() + 3600);
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = ? WHERE id = ?')->execute([$ahead, $account->id]);

        $write($this->repo, $account->id);

        $this->assertSame($ahead, $this->repo->findById($account->id)?->sessionsValidFrom?->format('Y-m-d H:i:s'));
    }

    public function testAPasswordIsWrittenFromASessionWhenNothingWasEverRevoked(): void
    {
        $account = $this->repo->create('never@test.com');
        $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = NULL WHERE id = ?')->execute([$account->id]);

        $this->assertNotNull($this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('Written-1', PASSWORD_DEFAULT),
            time() - 3600
        ));
    }

    /** A session with no issue time cannot be shown to be newer than any stamp. */
    public function testASessionWithNoIssueTimeCannotWriteAPassword(): void
    {
        $account = $this->repo->create('legacy@test.com');

        $this->assertNull($this->repo->updatePasswordHashFromSession(
            $account->id,
            password_hash('x', PASSWORD_DEFAULT),
            null
        ));
        $this->assertFalse($this->repo->hasPassword($account->id));
    }

    public function testDeactivateNeverRemovesTheRow(): void
    {
        $account = $this->repo->create('admin@test.com', true);
        $this->repo->updatePasswordHash($account->id, password_hash('x', PASSWORD_DEFAULT));

        $this->repo->deactivate($account->id);

        $this->assertContains($account->id, $this->repo->findAllIds());
        $this->assertTrue($this->repo->hasPassword($account->id), 'the password survives a deactivation');
    }

    public function testReactivateRestoresIsActiveAndLeavesTheStampAlone(): void
    {
        $account = $this->repo->create('admin@test.com', true);
        $this->repo->deactivate($account->id);
        $stamp = $this->repo->findById($account->id)?->sessionsValidFrom;
        $this->assertNotNull($stamp);

        $this->repo->reactivate($account->id);

        $reloaded = $this->repo->findById($account->id);
        $this->assertNotNull($reloaded);
        $this->assertTrue($reloaded->isActive);
        // Re-stamping on the way back in would revoke sessions issued
        // since, for no reason.
        $this->assertEquals($stamp, $reloaded->sessionsValidFrom);
    }

    public function testAccountsAreActiveByDefault(): void
    {
        $account = $this->repo->create('someone@test.com');

        $this->assertTrue($account->isActive);
        $this->assertTrue($this->repo->findByEmail('someone@test.com')?->isActive);
    }

    public function testAWebAuthnUserHandleIsClaimedOnceAndNeverReplaced(): void
    {
        $account = $this->repo->create('passkey@test.com');
        $this->assertNull($this->repo->findWebAuthnUserHandle($account->id));

        $first = random_bytes(32);
        $this->assertSame($first, $this->repo->claimWebAuthnUserHandle($account->id, $first));
        // A second claim — a racing request — gets the stored one back.
        $this->assertSame($first, $this->repo->claimWebAuthnUserHandle($account->id, random_bytes(32)));
        $this->assertSame($first, $this->repo->findWebAuthnUserHandle($account->id));
    }

    public function testNoWebAuthnUserHandleForAnAccountThatDoesNotExist(): void
    {
        $this->assertNull($this->repo->claimWebAuthnUserHandle(999, random_bytes(32)));
        $this->assertNull($this->repo->findWebAuthnUserHandle(999));
    }
}
