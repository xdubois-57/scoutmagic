<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\AuthenticatorAppRepository;
use Core\Security\AuthenticatorAppService;
use Core\Security\Base32;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\Totp;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The authenticator app of an account (issue #2261, § 5 of the chantier):
 * adding it only on a right code, replacing it atomically, a code accepted
 * once, every code counted before it is compared on both axes, and the
 * secret never readable in the database, the journal or an alert.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AuthenticatorAppServiceTest extends TestCase
{
    private const IP = '203.0.113.7';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $accounts;
    private LoginThrottler $throttler;
    private AuthenticatorAppRepository $repository;
    private AuthenticatorAppService $service;

    /** @var list<array{int, AccountSecurityChange, ?string}> */
    private array $reported = [];

    protected function setUp(): void
    {
        $_SERVER['REMOTE_ADDR'] = self::IP;
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $this->throttler = new LoginThrottler($connection, $this->encryption);
        $this->repository = new AuthenticatorAppRepository($this->pdo, $this->encryption);

        $alerts = $this->createStub(AccountSecurityAlertService::class);
        $alerts->method('report')->willReturnCallback(
            function (int $account, AccountSecurityChange $change, ?int $id = null, ?string $label = null): bool {
                $this->reported[] = [$account, $change, $label];

                return true;
            }
        );

        $this->service = new AuthenticatorAppService(
            $this->repository,
            $this->throttler,
            $this->encryption,
            '25 SV',
            $alerts,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testARightCodeSavesTheAppAndTellsTheHolder(): void
    {
        $account = $this->accounts->create('lea@example.org')->id;
        $secret = random_bytes(Totp::SECRET_BYTES);
        $now = 1_800_000_000;

        $check = $this->service->enrol($account, $secret, self::code($secret, $now), self::IP, $now);

        $this->assertTrue($check->accepted);
        $this->assertFalse($check->replaced);
        $this->assertTrue($this->service->isConfigured($account));
        $this->assertSame($secret, $this->repository->secretOf($account)['secret'] ?? null);
        $this->assertSame([[$account, AccountSecurityChange::AuthenticatorAppAdded, null]], $this->reported);
    }

    /** « L'enrôlement interrompu sans effet »: a wrong code, or none, writes nothing. */
    public function testAWrongCodeSavesNothing(): void
    {
        $account = $this->accounts->create('lea@example.org')->id;
        $secret = random_bytes(Totp::SECRET_BYTES);

        $check = $this->service->enrol($account, $secret, self::wrongCode($secret, 1_800_000_000), self::IP, 1_800_000_000);

        $this->assertFalse($check->accepted);
        $this->assertFalse($this->service->isConfigured($account));
        $this->assertSame([], $this->reported);
    }

    /** « Changer de téléphone » keeps the old app until the new code is right. */
    public function testChangingPhoneKeepsTheOldAppUntilTheNewCodeIsRight(): void
    {
        $account = $this->accounts->create('lea@example.org')->id;
        $old = random_bytes(Totp::SECRET_BYTES);
        $new = random_bytes(Totp::SECRET_BYTES);
        $now = 1_800_000_000;
        $this->service->enrol($account, $old, self::code($old, $now), self::IP, $now);

        $this->assertFalse($this->service->enrol($account, $new, self::wrongCode($new, $now + 60), self::IP, $now + 60)->accepted);
        $this->assertSame($old, $this->repository->secretOf($account)['secret'] ?? null);
        $this->assertTrue($this->service->verifyLoginCode($account, self::code($old, $now + 90), self::IP, $now + 90)->accepted);

        $check = $this->service->enrol($account, $new, self::code($new, $now + 120), self::IP, $now + 120);
        $this->assertTrue($check->accepted);
        $this->assertTrue($check->replaced);
        $this->assertSame($new, $this->repository->secretOf($account)['secret'] ?? null);
        $this->assertFalse($this->service->verifyLoginCode($account, self::code($old, $now + 180), self::IP, $now + 180)->accepted);
        $this->assertSame(AccountSecurityChange::AuthenticatorAppReplaced, end($this->reported)[1]);
    }

    public function testALoginCodeIsAcceptedOnceOnly(): void
    {
        [$account, $secret, $now] = $this->enrolled();
        $code = self::code($secret, $now + 300);

        $this->assertTrue($this->service->verifyLoginCode($account, $code, self::IP, $now + 300)->accepted);
        $this->assertFalse($this->service->verifyLoginCode($account, $code, self::IP, $now + 300)->accepted);
        $this->assertFalse($this->service->verifyLoginCode($account, $code, self::IP, $now + 310)->accepted);
    }

    /** An earlier period, once a later one is used, is a replay too. */
    public function testAnEarlierPeriodIsRefusedOnceALaterOneWasAccepted(): void
    {
        [$account, $secret, $now] = $this->enrolled();
        $later = $now + 300;

        $this->assertTrue($this->service->verifyLoginCode($account, self::code($secret, $later), self::IP, $later)->accepted);
        $this->assertFalse(
            $this->service->verifyLoginCode($account, self::codeAt($secret, Totp::periodAt($later) - 1), self::IP, $later)->accepted
        );
    }

    /** The code that proved the app at enrolment cannot be replayed to sign in. */
    public function testTheEnrolmentCodeCannotBeReplayedAtLogin(): void
    {
        $account = $this->accounts->create('lea@example.org')->id;
        $secret = random_bytes(Totp::SECRET_BYTES);
        $now = 1_800_000_000;
        $code = self::code($secret, $now);
        $this->service->enrol($account, $secret, $code, self::IP, $now);

        $this->assertFalse($this->service->verifyLoginCode($account, $code, self::IP, $now + 5)->accepted);
    }

    public function testOnePeriodOfDriftIsAcceptedTwoAreNot(): void
    {
        [$account, $secret, $now] = $this->enrolled();
        $at = $now + 3000;
        $period = Totp::periodAt($at);

        $this->assertFalse($this->service->verifyLoginCode($account, self::codeAt($secret, $period - 2), self::IP, $at)->accepted);
        $this->assertTrue($this->service->verifyLoginCode($account, self::codeAt($secret, $period - 1), self::IP, $at)->accepted);
    }

    /** Wrong codes lock the ACCOUNT out, whatever the source. */
    public function testWrongCodesLockTheAccountOut(): void
    {
        [$account, $secret, $now] = $this->enrolled();
        for ($i = 0; $i < 5; $i++) {
            $source = '198.51.100.' . ($i + 1);
            $this->assertFalse($this->service->verifyLoginCode($account, self::wrongCode($secret, $now), $source, $now)->isLocked());
        }

        $check = $this->service->verifyLoginCode($account, self::code($secret, $now + 30), '192.0.2.99', $now + 30);

        $this->assertTrue($check->isLocked(), 'Counted before the comparison: the right code is not even compared.');
        $this->assertFalse($check->accepted);
        $this->assertSame(1, $this->journalCount('totp_lockout'));
    }

    /** Wrong codes from one source across many accounts lock the SOURCE out. */
    public function testWrongCodesAcrossAccountsLockTheSourceOut(): void
    {
        $secret = random_bytes(Totp::SECRET_BYTES);
        $now = 1_800_000_000;
        for ($i = 0; $i < 30; $i++) {
            $account = $this->accounts->create('spray' . $i . '@example.org')->id;
            $this->repository->save($account, $secret, Totp::periodAt($now) - 10);
            $this->service->verifyLoginCode($account, self::wrongCode($secret, $now), self::IP, $now);
        }
        $fresh = $this->accounts->create('fresh@example.org')->id;
        $this->repository->save($fresh, $secret, Totp::periodAt($now) - 10);

        $this->assertTrue($this->service->verifyLoginCode($fresh, self::code($secret, $now), self::IP, $now)->isLocked());
        $this->assertTrue($this->service->verifyLoginCode($fresh, self::code($secret, $now), '192.0.2.1', $now)->accepted);
    }

    /**
     * The code's failures are not the address's: a right password clears
     * the address's count and must leave the code's alone, or knowing the
     * password would buy unlimited guesses at the code.
     */
    public function testARightPasswordDoesNotClearTheCodesFailures(): void
    {
        [$account, $secret, $now] = $this->enrolled();
        $this->accounts->updatePasswordHash($account, password_hash('Correct-horse-1', PASSWORD_DEFAULT));
        $passwords = new PasswordAuthMethod($this->accounts, $this->encryption, $this->throttler);
        for ($i = 0; $i < 5; $i++) {
            $this->service->verifyLoginCode($account, self::wrongCode($secret, $now), self::IP . '9', $now);
            $this->assertNotNull($passwords->attempt(['email' => 'lea@example.org', 'password' => 'Correct-horse-1'])['account']);
        }

        $this->assertTrue($this->service->verifyLoginCode($account, self::code($secret, $now + 30), self::IP, $now + 30)->isLocked());
    }

    public function testARightCodeTakesBackItsOwnFailures(): void
    {
        [$account, $secret, $now] = $this->enrolled();
        for ($i = 0; $i < 4; $i++) {
            $this->service->verifyLoginCode($account, self::wrongCode($secret, $now + 30), self::IP, $now + 30);
        }
        $this->assertTrue($this->service->verifyLoginCode($account, self::code($secret, $now + 60), self::IP, $now + 60)->accepted);

        $this->assertFalse($this->service->verifyLoginCode($account, self::wrongCode($secret, $now + 90), self::IP, $now + 90)->isLocked());
        $this->assertTrue($this->service->verifyLoginCode($account, self::code($secret, $now + 120), self::IP, $now + 120)->accepted);
    }

    public function testAnAccountWithoutAnAppIsRefused(): void
    {
        $account = $this->accounts->create('noapp@example.org')->id;

        $this->assertFalse($this->service->verifyLoginCode($account, '123456', self::IP, 1_800_000_000)->accepted);
        $this->assertFalse($this->service->isConfigured($account));
    }

    /** The secret is in no column in clear, in no journal line, in no alert. */
    public function testTheSecretIsNeverReadableOnceSaved(): void
    {
        [$account, $secret] = $this->enrolled();
        $key = Base32::encode($secret);

        $row = $this->pdo->query('SELECT * FROM account_totp_secrets')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString($secret, (string) $value, $column);
            $this->assertStringNotContainsString($key, (string) $value, $column);
        }
        $this->assertSame(
            $secret,
            $this->encryption->decrypt((string) $row['secret_encrypted'], AuthenticatorAppRepository::SECRET_CONTEXT),
            'Encrypted under its own context.'
        );

        $this->service->remove($account);
        $journal = (string) json_encode($this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertStringNotContainsString($key, $journal);
        $this->assertStringNotContainsString(bin2hex($secret), $journal);
        foreach ($this->reported as [, , $label]) {
            $this->assertNull($label);
        }
    }

    public function testTheQrCodeAndTheLinkNameTheSiteAndTheAddress(): void
    {
        $secret = str_repeat("\x01", Totp::SECRET_BYTES);

        $provisioning = $this->service->provisioning($secret, 'lea+scout@example.org');

        $this->assertSame(
            'otpauth://totp/25%20SV:lea%2Bscout%40example.org?secret=' . Base32::encode($secret) . '&issuer=25%20SV',
            $provisioning['uri']
        );
        $this->assertSame(Base32::grouped(Base32::encode($secret)), $provisioning['key']);
        $this->assertStringStartsWith('data:image/png;base64,', $provisioning['qr_data_uri']);
    }

    public function testTheHolderRemovesTheirApp(): void
    {
        [$account] = $this->enrolled();
        $this->reported = [];

        $this->assertTrue($this->service->remove($account));
        $this->assertFalse($this->service->remove($account));
        $this->assertFalse($this->service->isConfigured($account));
        $this->assertSame([[$account, AccountSecurityChange::AuthenticatorAppRemoved, null]], $this->reported);
    }

    /** Decision D16: the staff's removal names the actor to the holder, and journals both identifiers. */
    public function testTheStaffRemovalNamesTheActorAndJournalsIdentifiersOnly(): void
    {
        [$account] = $this->enrolled();
        $actor = $this->accounts->create('staff@example.org')->id;
        $this->reported = [];

        $this->assertTrue($this->service->removeByStaff($account, $actor, 'Claire Lambert'));

        $this->assertSame([[$account, AccountSecurityChange::AuthenticatorAppRemovedByStaff, 'Claire Lambert']], $this->reported);
        $line = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'authenticator_app_removed_by_staff'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($line);
        $this->assertSame('security', $line['level']);
        $this->assertSame($actor, (int) $line['user_account_id']);
        $this->assertSame(['user_account_id' => $account, 'actor_account_id' => $actor], json_decode((string) $line['context'], true));
        $this->assertStringNotContainsString('Claire', (string) json_encode($line));
    }

    /** @return array{int, string, int} the account, its secret, the instant it was added */
    private function enrolled(): array
    {
        $account = $this->accounts->create('lea@example.org')->id;
        $secret = random_bytes(Totp::SECRET_BYTES);
        $now = 1_800_000_000;
        $this->assertTrue($this->service->enrol($account, $secret, self::code($secret, $now), self::IP, $now)->accepted);

        return [$account, $secret, $now];
    }

    private function journalCount(string $type): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute([$type]);

        return (int) $stmt->fetchColumn();
    }

    private static function code(string $secret, int $time): string
    {
        return Totp::codeAt($secret, Totp::periodAt($time));
    }

    private static function codeAt(string $secret, int $period): string
    {
        return Totp::codeAt($secret, $period);
    }

    /** Six digits none of the three accepted periods would give. */
    private static function wrongCode(string $secret, int $time): string
    {
        $accepted = array_map(
            static fn(int $d): string => Totp::codeAt($secret, Totp::periodAt($time) + $d),
            [-1, 0, 1]
        );
        $code = '000000';
        while (in_array($code, $accepted, true)) {
            $code = str_pad((string) ((int) $code + 1), 6, '0', STR_PAD_LEFT);
        }

        return $code;
    }
}
