<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Security\AuthService;
use Core\Security\EncryptionService;
use Core\Security\LoginRequestThrottleJournal;
use Core\Security\LoginRequestThrottleRepository;
use Core\Security\PasswordResetService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * A sign-in e-mail refused by its hourly limit says so in the journal —
 * once per address and per hour, never once per attempt, and never with
 * the address (issue #1458).
 *
 * Support used to see five requests for an address and nothing more,
 * while the person was waiting for the sixth: the limit refused it in
 * silence, for the magic link and for « mot de passe oublié » alike.
 */
#[Group('database')]
class LoginRequestThrottleJournalTest extends TestCase
{
    private const KNOWN = 'animateur@test.com';
    private const UNKNOWN = 'personne@test.com';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private AuthService $authService;
    private PasswordResetService $resetService;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        (new UserAccountRepository($this->pdo, $this->encryption))->create(self::KNOWN, false);

        $connection = Connection::withPdo($this->pdo);
        $mailService = $this->createStub(MailService::class);
        $twig = TestTwig::create();
        $twig->addGlobal('site_name', 'Test Unit');
        $renderer = EmailTemplateRendererFactory::overTestDatabase($this->pdo, $twig);
        $journal = new JournalService(new JournalRepository($this->pdo));

        $this->authService = new AuthService($connection, $this->encryption, $mailService, $renderer, 'https://example.test', 'Test Unit');
        $this->authService->setJournalService($journal);
        $this->resetService = new PasswordResetService($connection, $this->encryption, $mailService, $renderer, 'https://example.test', 'Test Unit');
        $this->resetService->setJournalService($journal);
    }

    public function testAMagicLinkPastTheLimitIsJournaledOncePerHourNotPerAttempt(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->authService->requestMagicLink(self::KNOWN)->success);
        }
        $this->assertSame([], $this->throttleLines(), 'five requests are within the limit');

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($this->authService->requestMagicLink(self::KNOWN)->success);
        }

        $this->assertSame([['magic_link', null]], $this->throttleLines());
        $this->assertNoAddressInTheJournal();
    }

    public function testAPasswordResetPastTheLimitIsJournaledOncePerHourNotPerAttempt(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->resetService->requestReset(self::KNOWN);
        }
        $this->assertSame([], $this->throttleLines());

        for ($i = 0; $i < 4; $i++) {
            $this->resetService->requestReset(self::KNOWN);
        }

        $this->assertSame(5, (int) $this->pdo->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn());
        $this->assertSame([['password_reset', null]], $this->throttleLines());
        $this->assertNoAddressInTheJournal();
    }

    /** Once the hour is over, a refusal that is still going on is reported again. */
    public function testTheNextHourGetsItsOwnLine(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->authService->requestMagicLink(self::KNOWN);
        }
        $this->assertCount(1, $this->throttleLines());

        $this->pdo->exec("UPDATE login_request_throttle_notices SET noticed_at = '"
            . (new \DateTimeImmutable('-61 minutes'))->format('Y-m-d H:i:s') . "'");
        $this->authService->requestMagicLink(self::KNOWN);
        $this->authService->requestMagicLink(self::KNOWN);

        $this->assertCount(2, $this->throttleLines());
    }

    /**
     * Aggregated per address and per mechanism: an address without an
     * account is limited, and reported, exactly like one with — the limit
     * says nothing about which has an account — and the two mechanisms
     * keep separate counts.
     */
    public function testEachAddressAndEachMechanismIsReportedOnItsOwn(): void
    {
        foreach ([self::KNOWN, self::UNKNOWN] as $email) {
            for ($i = 0; $i < 7; $i++) {
                $this->authService->requestMagicLink($email);
                $this->resetService->requestReset($email);
            }
        }

        $this->assertSame(
            [['magic_link', null], ['password_reset', null], ['magic_link', null], ['password_reset', null]],
            $this->throttleLines()
        );
        $this->assertNoAddressInTheJournal();
        $this->assertSame(
            4,
            (int) $this->pdo->query('SELECT COUNT(*) FROM login_request_throttle_notices')->fetchColumn()
        );
        $stored = $this->pdo->query('SELECT email_blind_index FROM login_request_throttle_notices')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains($this->encryption->blindIndex(self::KNOWN, 'email'), $stored);
        $this->assertNotContains(self::KNOWN, $stored, 'the aggregation key is the blind index, never the address');
    }

    /** What the visitor is answered past the limit is the same for an address with an account and one without. */
    public function testTheAnswerPastTheLimitSaysNothingAboutTheAccount(): void
    {
        $answers = [];
        foreach ([self::KNOWN, self::UNKNOWN] as $email) {
            for ($i = 0; $i < 5; $i++) {
                $this->authService->requestMagicLink($email);
            }
            $answers[$email] = $this->authService->requestMagicLink($email);
        }

        $this->assertEquals($answers[self::KNOWN], $answers[self::UNKNOWN]);
        $this->assertSame('Trop de demandes. Veuillez réessayer dans une heure.', $answers[self::KNOWN]->error);
    }

    public function testANoticeIsClaimedOnceInItsWindowAndAgainAfterIt(): void
    {
        $repo = new LoginRequestThrottleRepository($this->pdo);
        $index = str_repeat('c', 64);

        $this->assertTrue($repo->claimNotice('magic_link', $index));
        $this->assertFalse($repo->claimNotice('magic_link', $index));
        $this->assertTrue($repo->claimNotice('password_reset', $index), 'each mechanism has its own window');

        $this->pdo->exec("UPDATE login_request_throttle_notices SET noticed_at = '"
            . (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s') . "' WHERE mechanism = 'magic_link'");
        $this->assertTrue($repo->claimNotice('magic_link', $index));
        $this->assertFalse($repo->claimNotice('magic_link', $index));
    }

    /**
     * The request forms answer what they always answered when the journal
     * cannot be written (CodeRabbit on #1609): past the limit, and on the
     * ordinary path whose `*_requested` line is written before the answer.
     */
    public function testAJournalThatCannotBeWrittenChangesNoAnswer(): void
    {
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \RuntimeException('journal down'));
        $this->authService->setJournalService($journal);
        $this->resetService->setJournalService($journal);

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->authService->requestMagicLink(self::KNOWN)->success);
            $this->resetService->requestReset(self::KNOWN);
        }
        $refused = $this->authService->requestMagicLink(self::KNOWN);
        $this->resetService->requestReset(self::KNOWN);

        $this->assertFalse($refused->success);
        $this->assertSame('Trop de demandes. Veuillez réessayer dans une heure.', $refused->error);
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM login_request_throttle_notices')->fetchColumn(),
            'a line that was not written does not spend the hour'
        );
    }

    /**
     * A notice whose line could not be written is given back: the next
     * refusal reports, instead of the hour passing in silence.
     */
    public function testANoticeWhoseLineFailedIsGivenBackForTheNextRefusal(): void
    {
        $failing = $this->createStub(JournalService::class);
        $failing->method('log')->willThrowException(new \RuntimeException('journal down'));
        $throttle = new LoginRequestThrottleJournal(new LoginRequestThrottleRepository($this->pdo));
        $index = str_repeat('e', 64);

        try {
            $throttle->record($failing, LoginRequestThrottleJournal::MECHANISM_MAGIC_LINK, $index);
            $this->fail('the failure reaches the caller, which decides what it costs');
        } catch (\RuntimeException $e) {
            $this->assertSame('journal down', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM login_request_throttle_notices')->fetchColumn());

        $throttle->record(
            new JournalService(new JournalRepository($this->pdo)),
            LoginRequestThrottleJournal::MECHANISM_MAGIC_LINK,
            $index
        );
        $this->assertSame([['magic_link', null]], $this->throttleLines());
    }

    public function testAReleaseThatFailsTooKeepsTheJournalFailure(): void
    {
        $failing = $this->createStub(JournalService::class);
        $failing->method('log')->willThrowException(new \RuntimeException('journal down'));
        $notices = $this->createStub(LoginRequestThrottleRepository::class);
        $notices->method('claimNotice')->willReturn(true);
        $notices->method('release')->willThrowException(new \LogicException('release down'));
        $throttle = new LoginRequestThrottleJournal($notices);

        try {
            $throttle->record($failing, LoginRequestThrottleJournal::MECHANISM_MAGIC_LINK, str_repeat('f', 64));
            $this->fail('the journal failure reaches the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('journal down', $e->getMessage());
        }
    }

    /** @return list<array{mixed, int|null}> [mechanism, account id] per line */
    private function throttleLines(): array
    {
        $rows = $this->pdo->query(
            "SELECT context, user_account_id, level, category FROM event_log WHERE event_type = 'login_request_throttled' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function (array $row): array {
            $this->assertSame('security', $row['level']);
            $this->assertSame('core', $row['category']);
            $context = json_decode((string) $row['context'], true);
            $this->assertIsArray($context);
            $this->assertSame(['mechanism'], array_keys($context));

            return [$context['mechanism'], $row['user_account_id'] === null ? null : (int) $row['user_account_id']];
        }, $rows);
    }

    private function assertNoAddressInTheJournal(): void
    {
        foreach ($this->pdo->query('SELECT event_type, description, context FROM event_log')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $this->assertStringNotContainsString('@', $row['description'] . ' ' . $row['context'], $row['event_type']);
        }
    }
}
