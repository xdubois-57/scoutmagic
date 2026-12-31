<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Contact\Device\DeviceCredentialRepository;
use Core\Database\Connection;
use Core\Import\ImportJournalRepository;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberEmailRepository;
use Core\ScoutYear\AuthorizationYearService;
use Core\Security\AccountAccessRevoker;
use Core\Security\DetachedCredentialsService;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasswordAuthMethod;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Issue #2043: an address handed on opened again to its former holder, whose
 * password had never been removed, with the new holder's role.
 */
#[Group('database')]
final class DetachedCredentialsServiceTest extends TestCase
{
    private const ADDRESS = 'animateur.loups@example.be';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $accounts;
    private DeviceCredentialRepository $devices;
    private WebAuthnCredentialRepository $passkeys;
    private RoleResolver $roles;
    private int $yearId;
    private int $accountId;
    private ?string $recordedPass = null;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $this->devices = new DeviceCredentialRepository($this->pdo);
        $this->passkeys = new WebAuthnCredentialRepository($this->pdo);
        $this->roles = new RoleResolver(
            new MemberYearRepository($this->pdo),
            $this->encryption,
            $this->pdo,
            new MemberEmailRepository($this->pdo, $this->encryption)
        );
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date) VALUES ('2026-2027', '2026-09-01', '2027-08-31')"
        );
        $this->yearId = (int) $this->pdo->lastInsertId();

        $this->accountId = $this->accounts->create(self::ADDRESS)->id;
        $this->accounts->updatePasswordHash($this->accountId, password_hash('Ancien1!', PASSWORD_DEFAULT));
        $this->passkeys->create($this->accountId, 'cred', 'key', 'Téléphone');
        $this->devices->create($this->accountId, 'Contacts', 'secret');
    }

    public function testNothingIsJudgedNorMarkedBeforeTheYearsFirstImport(): void
    {
        $this->assertSame(0, $this->runOn('2026-09-05'));
        $this->assertSame(0, $this->runOn('2026-12-05'));

        $this->assertNull($this->unreferencedSince());
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
    }

    public function testTheCredentialsStayDuringTheDelayAndGoAfterIt(): void
    {
        $this->import('2026-09-20 10:00:00');

        $this->assertSame(0, $this->runOn('2026-10-01'));
        $this->assertSame(0, $this->runOn('2026-10-30'), 'twenty-nine days');
        $this->assertTrue($this->accounts->hasPassword($this->accountId));

        $this->assertSame(1, $this->runOn('2026-10-31'));
        $this->assertFalse($this->accounts->hasPassword($this->accountId));
        $this->assertSame([], $this->passkeys->findByUserAccountId($this->accountId));
        $this->assertSame(0, $this->devices->countLiveForAccount($this->accountId));
        $this->assertNull($this->unreferencedSince());
        $this->assertSame(0, $this->runOn('2026-12-31'), 'once');

        $entries = array_values(array_filter(
            (new JournalRepository($this->pdo))->search(),
            static fn(array $entry): bool => $entry['event_type'] === 'account_accesses_revoked'
        ));
        $this->assertCount(1, $entries);
        $context = (array) json_decode((string) $entries[0]['context'], true);
        $this->assertSame('no_member', $context['reason']);
        $this->assertSame($this->accountId, $context['user_account_id']);
        $this->assertTrue($context['password_removed']);
        $this->assertCount(1, $context['passkey_ids']);
        $this->assertCount(1, $context['device_credential_ids']);
        $this->assertStringNotContainsString(self::ADDRESS, (string) $entries[0]['context']);
    }

    /** The line must not say a password went when there was none. */
    public function testTheJournalClaimsNoPasswordForAnAccountThatHadNone(): void
    {
        $this->accounts->clearPassword($this->accountId);
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');

        $this->assertSame(1, $this->runOn('2026-10-31'));

        $entries = array_values(array_filter(
            (new JournalRepository($this->pdo))->search(),
            static fn(array $entry): bool => $entry['event_type'] === 'account_accesses_revoked'
        ));
        $this->assertCount(1, $entries);
        $context = (array) json_decode((string) $entries[0]['context'], true);
        $this->assertFalse($context['password_removed']);
        $this->assertCount(1, $context['passkey_ids']);
        $this->assertStringNotContainsStringIgnoringCase('mot de passe', (string) $entries[0]['description']);
    }

    /** A mark older than the import does not shorten what the import gives. */
    public function testTheDelayAlsoRunsFromTheFirstImport(): void
    {
        $this->import('2026-11-01 10:00:00');
        $this->accounts->setUnreferencedSince($this->accountId, new \DateTimeImmutable('2026-08-01'));

        $this->assertSame(0, $this->runOn('2026-11-25'));
        $this->assertSame(1, $this->runOn('2026-12-02'));
    }

    public function testAnAddressThatComesBackInTimeKeepsEverythingAndStartsAgain(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');
        $memberId = $this->memberWith(self::ADDRESS);

        $this->assertSame(0, $this->runOn('2026-11-15'));
        $this->assertNull($this->unreferencedSince());
        $this->assertTrue($this->accounts->hasPassword($this->accountId));

        $this->pdo->prepare('UPDATE member_years SET email_blind_index = NULL WHERE member_id = ?')
            ->execute([$memberId]);
        $this->assertSame(0, $this->runOn('2026-11-16'), 'a new delay, not the old one');
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
    }

    /** A confirmed secondary address signs in too: it is carried by its member. */
    public function testASecondaryAddressIsCarried(): void
    {
        $this->import('2026-09-20 10:00:00');
        $memberId = $this->memberWith('autre@example.be');
        (new MemberEmailRepository($this->pdo, $this->encryption))->createConfirmed(
            $memberId,
            self::ADDRESS,
            new \DateTimeImmutable('2026-09-20'),
            new \DateTimeImmutable('2026-09-20')
        );

        $this->runOn('2026-10-01');
        $this->assertSame(0, $this->runOn('2026-12-01'));
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
    }

    public function testASuperAdminIsNeverConcernedNorAMarkFromBefore(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');
        $this->accounts->grantSuperAdmin($this->accountId);

        $this->assertSame(0, $this->runOn('2026-12-01'));
        $this->assertTrue($this->accounts->hasPassword($this->accountId));

        $this->accounts->revokeSuperAdmin($this->accountId);
        $this->assertSame(0, $this->runOn('2026-12-02'), 'the delay starts when the right goes');
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
    }

    /** The scenario the audit replayed, from the lost address to the next holder. */
    public function testTheFormerHoldersPasswordDoesNotOpenTheNextHoldersAccount(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');
        $this->runOn('2026-11-01');
        $this->memberWith(self::ADDRESS);

        $this->assertTrue($this->roles->isEmailAuthorizedToLogin(self::ADDRESS, $this->yearId));
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $login = new PasswordAuthMethod($this->accounts, $this->encryption, new LoginThrottler($connection));
        $this->assertNull($login->attempt(['email' => self::ADDRESS, 'password' => 'Ancien1!'])['account']);
    }

    /**
     * The former holder's connexion renforcée and app (issue #2261): left
     * behind, the next holder's first password would make the account ask
     * for a code only the former holder's phone has, with no link left.
     */
    public function testTheFormerHoldersConnexionRenforceeAndAppGoWithThePassword(): void
    {
        (new \Core\Security\AuthenticatorAppRepository($this->pdo, $this->encryption))
            ->save($this->accountId, random_bytes(\Core\Security\Totp::SECRET_BYTES), 1);
        $choices = new \Core\Security\StrongAuthRepository($this->pdo);
        $choices->choose($this->accountId, new \DateTimeImmutable('2026-09-15 10:00:00'));
        $this->import('2026-09-20 10:00:00');

        $this->runOn('2026-10-01');
        $this->assertTrue((bool) $choices->factsOf($this->accountId)['chosen'], 'Kept during the delay.');
        $this->runOn('2026-11-01');

        $this->assertSame(
            ['chosen' => false, 'has_password' => false, 'has_app' => false],
            $choices->factsOf($this->accountId)
        );
    }

    /** Nothing else left — « Déconnecter partout » took the password —: the choice and the app alone are looked at. */
    public function testTheConnexionRenforceeAndAppAloneAreLookedAtToo(): void
    {
        $this->accounts->clearPassword($this->accountId);
        $this->pdo->prepare('DELETE FROM webauthn_credentials WHERE user_account_id = ?')->execute([$this->accountId]);
        $this->pdo->prepare('DELETE FROM device_credentials WHERE user_account_id = ?')->execute([$this->accountId]);
        (new \Core\Security\AuthenticatorAppRepository($this->pdo, $this->encryption))
            ->save($this->accountId, random_bytes(\Core\Security\Totp::SECRET_BYTES), 1);
        $choices = new \Core\Security\StrongAuthRepository($this->pdo);
        $choices->choose($this->accountId, new \DateTimeImmutable('2026-09-15 10:00:00'));
        $this->import('2026-09-20 10:00:00');

        $this->runOn('2026-10-01');
        $this->runOn('2026-11-01');

        $this->assertSame(
            ['chosen' => false, 'has_password' => false, 'has_app' => false],
            $choices->factsOf($this->accountId)
        );
    }

    /**
     * The address came back and went again while the scheduler was stopped:
     * the mark of the first loss does not count for the second.
     */
    public function testAGapInThePassesStartsTheDelayAgain(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-11-01');

        $this->assertSame(0, $this->runOn('2026-12-10', '2026-11-01 03:00:00'));
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
        $this->assertSame('2026-12-10 03:00:00', $this->unreferencedSince());

        $this->assertSame(0, $this->runOn('2027-01-08'));
        $this->assertSame(1, $this->runOn('2027-01-09'));
    }

    /** The list of accounts is read first: what changed since then is asked again. */
    #[\PHPUnit\Framework\Attributes\TestWith(['superadmin'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['member'])]
    public function testWhatChangedSinceTheListWasReadKeepsEverything(string $change): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');
        $before = $change === 'superadmin'
            ? function (): void {
                (new UserAccountRepository($this->pdo, $this->encryption))->grantSuperAdmin($this->accountId);
            }
            : function (): void {
                $this->memberWith(self::ADDRESS);
            };
        $this->accounts = new class ($this->pdo, $this->encryption, $before) extends UserAccountRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private \Closure $before)
            {
                parent::__construct($pdo, $encryption);
            }

            public function lockUnlessSuperAdmin(int $id): bool
            {
                ($this->before)();

                return parent::lockUnlessSuperAdmin($id);
            }
        };

        $this->assertSame(0, $this->runOn('2026-11-15'));
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
        $this->assertCount(1, $this->passkeys->findByUserAccountId($this->accountId));
    }

    /** The marks go together or not at all: a pass that could not start the delays over leaves no time behind. */
    public function testAResetThatFailsIsTriedAgain(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-11-01');
        $real = $this->accounts;
        $this->recordedPass = null;
        $this->accounts = new class ($this->pdo, $this->encryption) extends UserAccountRepository {
            public function clearUnreferencedSince(): void
            {
                throw new \PDOException('refused');
            }
        };

        try {
            $this->runOn('2026-12-10', '2026-11-01 03:00:00');
            $this->fail('the failure is for the scheduler to record');
        } catch (\PDOException) {
            $this->assertNull($this->recordedPass);
        }

        $this->accounts = $real;
        $this->assertSame(0, $this->runOn('2026-12-11', '2026-11-01 03:00:00'));
        $this->assertTrue($this->accounts->hasPassword($this->accountId));
    }

    /** One account failing at every pass neither stops the others nor starts their delay over. */
    public function testAnAccountThatKeepsFailingDoesNotHoldTheOthersBack(): void
    {
        $this->import('2026-09-20 10:00:00');
        $failing = $this->accountId;
        $this->accountId = $this->accounts->create('autre@example.be')->id;
        $this->accounts->updatePasswordHash($this->accountId, password_hash('Ancien1!', PASSWORD_DEFAULT));
        $this->accounts = new class ($this->pdo, $this->encryption, $failing) extends UserAccountRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private int $failing)
            {
                parent::__construct($pdo, $encryption);
            }

            public function setUnreferencedSince(int $id, ?\DateTimeImmutable $since): void
            {
                if ($id === $this->failing) {
                    throw new \PDOException('refused');
                }
                parent::setUnreferencedSince($id, $since);
            }
        };

        $previous = null;
        for ($i = 0; $i <= 30; $i++) {
            $day = new \DateTimeImmutable('2026-10-01 +' . $i . ' days');
            try {
                $this->runOn($day->format('Y-m-d'), $previous);
                $this->fail('the failure is for the scheduler to record');
            } catch (\PDOException) {
                $previous = $this->recordedPass;
                $this->assertSame($day->format('Y-m-d') . ' 03:00:00', $previous);
            }
            $this->assertSame($i < 30, $this->accounts->hasPassword($this->accountId));
        }

        $this->assertTrue($this->accounts->hasPassword($failing));
    }

    public function testAPassMissedForAWeekChangesNothing(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');

        $this->assertSame(1, $this->runOn('2026-11-01', '2026-10-25 03:00:00'));
    }

    public function testEachPassLeavesItsTimeBehind(): void
    {
        $this->import('2026-09-20 10:00:00');
        $this->runOn('2026-10-01');

        $this->assertSame('2026-10-01 03:00:00', $this->recordedPass);
    }

    /** @param string|null $previousPass the day before when null: the passes follow one another */
    private function runOn(string $day, ?string $previousPass = null): int
    {
        $now = new \DateTimeImmutable($day . ' 03:00:00');
        $previousPass ??= $now->modify('-1 day')->format('Y-m-d H:i:s');
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key): string => $key === DetachedCredentialsService::LAST_PASS_SETTING
                ? $previousPass
                : (string) $this->yearId
        );
        $settings->method('setInternal')->willReturnCallback(function (string $key, string $value): void {
            $this->assertSame(DetachedCredentialsService::LAST_PASS_SETTING, $key);
            $this->recordedPass = $value;
        });

        return (new DetachedCredentialsService(
            $this->pdo,
            $this->accounts,
            $this->roles,
            new AuthorizationYearService(new ScoutYearService($this->pdo), $settings, $now),
            new ImportJournalRepository($this->pdo),
            new AccountAccessRevoker(
                $this->passkeys,
                $this->devices,
                new JournalService(new JournalRepository($this->pdo))
            ),
            $settings,
            $now
        ))->run();
    }

    private function import(string $at): void
    {
        $this->pdo->prepare(
            'INSERT INTO import_journal (scout_year_id, user_account_id, line_count, member_count, imported_at)
             VALUES (?, ?, 1, 1, ?)'
        )->execute([$this->yearId, $this->accountId, $at]);
    }

    private function memberWith(string $email): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([uniqid('D', true)]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                       email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->yearId,
            $this->encryption->encrypt('Jo', 'member_years.first_name'),
            $this->encryption->encrypt('Test', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);

        return $memberId;
    }

    private function unreferencedSince(): ?string
    {
        $stmt = $this->pdo->prepare('SELECT unreferenced_since FROM user_accounts WHERE id = ?');
        $stmt->execute([$this->accountId]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? $value : null;
    }

    /** The pages a member or the unit reads in Markdown cannot take the constant: they must not drift from it. */
    #[\PHPUnit\Framework\Attributes\TestWith(['docs/privacy/core.md', 'Au plus tôt %d jours après cette date'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['docs/privacy/inventory.md', 'retirés après %d jours sans membre'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['docs/help/se-connecter.md', 'aucun membre pendant %d jours'])]
    public function testTheWrittenDelayIsTheOneApplied(string $page, string $sentence): void
    {
        $text = preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $page));

        $this->assertStringContainsString(sprintf($sentence, DetachedCredentialsService::GRACE_DAYS), (string) $text);
    }
}
