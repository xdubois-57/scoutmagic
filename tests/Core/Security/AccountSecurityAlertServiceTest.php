<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Mail\Template\EmailTemplateRegistry;
use Core\Notification\NotificationService;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * The alert an account's holder gets when a way into their account changes
 * (issue #1115, audit SEC-018): one e-mail to the account's own address,
 * one in-app notification, one `security` journal entry with identifiers
 * only — and never an exception for the action it reports.
 *
 * Rendered through the real register and the real templates, so a sentence
 * asserted here is a sentence the holder reads.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AccountSecurityAlertServiceTest extends TestCase
{
    private const ADDRESS = 'titulaire@example.com';

    private \PDO $pdo;
    private UserAccountRepository $userRepo;
    private int $accountId;

    /** @var list<array{to: string, subject: string, html: string, text: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->userRepo = new UserAccountRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->accountId = $this->userRepo->create(self::ADDRESS)->id;
        $this->sent = [];
    }

    private function service(
        ?MailService $mailService = null,
        ?NotificationService $notifications = null
    ): AccountSecurityAlertService {
        if ($mailService === null) {
            $mailService = $this->createStub(MailService::class);
            $mailService->method('send')->willReturnCallback(
                function (string $to, string $subject, string $bodyHtml, string $bodyText): void {
                    $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $bodyHtml, 'text' => $bodyText];
                }
            );
        }

        return new AccountSecurityAlertService(
            $this->userRepo,
            $mailService,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, TestTwig::create()),
            'Unité Test',
            'https://unite.example/',
            new JournalService(new JournalRepository($this->pdo)),
            $notifications
        );
    }

    /** @return list<array<string, mixed>> */
    private function journalEntries(): array
    {
        return $this->pdo->query('SELECT * FROM event_log ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, array{AccountSecurityChange, ?int, ?string, ?string}>
     */
    public static function changes(): array
    {
        return [
            'first password' => [AccountSecurityChange::PasswordSet, null, null, 'password_set'],
            'password changed' => [AccountSecurityChange::PasswordChanged, null, null, 'password_changed'],
            'passkey added' => [AccountSecurityChange::PasskeyAdded, 7, 'iPhone de Camille', 'passkey_registered'],
            'passkey removed' => [AccountSecurityChange::PasskeyRemoved, 7, 'iPhone de Camille', 'passkey_deleted'],
            // Journaled by DeviceCredentialService itself, never twice.
            'device credential' => [AccountSecurityChange::DeviceCredentialCreated, 3, 'Thunderbird', null],
            // Issue #2261, D16: the e-mail names who acted; the staff action journals itself.
            'password reset by the staff' => [AccountSecurityChange::PasswordResetByStaff, null, 'Akela Synthétique', null],
        ];
    }

    /**
     * Issue #2261: the connexion renforcée's switch can be flipped as often
     * as a recent sign-in lasts — four alerts a day, both ways together,
     * and every flip still journaled.
     */
    public function testTheConnexionRenforceesSwitchAlertsWithinABudget(): void
    {
        $service = $this->service();
        $service->setPushDeviceAlertSlots(new \Core\Security\SecurityAlertSlotRepository($this->pdo));

        $reached = [];
        for ($i = 0; $i < 6; $i++) {
            $reached[] = $service->report(
                $this->accountId,
                $i % 2 === 0 ? AccountSecurityChange::StrongAuthEnabled : AccountSecurityChange::StrongAuthDisabled
            );
        }

        $this->assertSame([true, true, true, true, false, false], $reached);
        $this->assertCount(AccountSecurityAlertService::STRONG_AUTH_ALERTS_PER_WINDOW, $this->sent);
        $actions = array_column($this->journalEntries(), 'event_type');
        $this->assertSame(3, count(array_keys($actions, 'strong_auth_enabled', true)));
        $this->assertSame(3, count(array_keys($actions, 'strong_auth_disabled', true)));
        $this->assertSame(2, count(array_keys($actions, 'strong_auth_alert_suppressed', true)));
    }

    /** D9: a role the staff ticks and unticks over and over floods nobody either. */
    public function testTheLiftedRequirementCountsInTheSwitchBudget(): void
    {
        $service = $this->service();
        $service->setPushDeviceAlertSlots(new \Core\Security\SecurityAlertSlotRepository($this->pdo));
        for ($i = 0; $i < AccountSecurityAlertService::STRONG_AUTH_ALERTS_PER_WINDOW; $i++) {
            $this->assertTrue($service->report($this->accountId, AccountSecurityChange::StrongAuthNoLongerRequired));
        }

        $this->assertFalse($service->report($this->accountId, AccountSecurityChange::StrongAuthNoLongerRequired));
        $this->assertFalse($service->report($this->accountId, AccountSecurityChange::StrongAuthDisabled));
        $this->assertFalse(
            $service->report($this->accountId, AccountSecurityChange::PasswordResetByStaff, null, 'Akela'),
            'D16: « Réinitialiser » pressed again and again floods nobody'
        );
    }

    /** The other changes are not counted against it. */
    public function testThePasswordAlertsAreNotInTheSwitchBudget(): void
    {
        $service = $this->service();
        $service->setPushDeviceAlertSlots(new \Core\Security\SecurityAlertSlotRepository($this->pdo));
        for ($i = 0; $i < 5; $i++) {
            $service->report($this->accountId, AccountSecurityChange::StrongAuthEnabled);
        }

        $this->assertTrue($service->report($this->accountId, AccountSecurityChange::PasswordChanged));
    }

    #[DataProvider('changes')]
    public function testEachChangeSendsOneEmailToTheAccountsOwnAddress(
        AccountSecurityChange $change,
        ?int $credentialId,
        ?string $label,
        ?string $journalAction
    ): void {
        $this->service()->report($this->accountId, $change, $credentialId, $label);

        $this->assertCount(1, $this->sent);
        $email = $this->sent[0];
        $this->assertSame(self::ADDRESS, $email['to']);
        // Issue #1765: the subject says what changed, never an alarm.
        $this->assertSame($change->subject(), $email['subject']);
        $this->assertStringNotContainsString('Alerte', $email['subject']);

        foreach (['html' => $email['html'], 'text' => $email['text']] as $half => $body) {
            $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->assertStringContainsString($change->label(), $body, "The {$half} half must name what changed.");
            $this->assertStringContainsString('avis de sécurité', $body, "The {$half} half says what it is.");
            // Where to reset the password is written out, never linked.
            $this->assertStringContainsString('unite.example, page de connexion, « Mot de passe oublié ? »', $body);
            $this->assertStringNotContainsString('https://unite.example/login', $body);
            // The « Mon compte » sub-page that lists what changed (issue #2261).
            $this->assertStringContainsString('https://unite.example' . $change->reviewPath(), $body);
            $this->assertMatchesRegularExpression('#\d{2}/\d{2}/\d{4} à \d{2}:\d{2}#', $body);
            $this->assertStringNotContainsString('Nom indiqué', $body);
            if ($label !== null) {
                $this->assertStringContainsString(
                    $change->detailLabel() . ' : ' . $label,
                    strip_tags($body),
                    "The {$half} half must name the key or device."
                );
            }
        }

        // One link only, to the page where the reader checks.
        preg_match_all('#href="([^"]+)"#', $email['html'], $links);
        $this->assertSame(['https://unite.example' . $change->reviewPath()], array_values(array_filter(
            $links[1],
            static fn (string $href): bool => !str_contains($href, '/rgpd') && !str_contains($href, 'unsubscribe')
        )));
    }

    /**
     * Issue #1765: one subject per change, each saying what happened —
     * never the « Alerte de sécurité » of account phishing — and an
     * address is called an address, not a « nom ».
     */
    public function testEveryChangeHasItsOwnPlainSubjectAndTheRightDetailLabel(): void
    {
        $subjects = array_map(static fn (AccountSecurityChange $c): string => $c->subject(), AccountSecurityChange::cases());

        $this->assertSame($subjects, array_values(array_unique($subjects)));
        foreach ($subjects as $subject) {
            $this->assertDoesNotMatchRegularExpression('/alerte|sécurité|urgent|suspendu/iu', $subject);
        }
        $this->assertSame('Adresse', AccountSecurityChange::SecondaryEmailAdded->detailLabel());
        $this->assertSame('Nom de la clé', AccountSecurityChange::PasskeyAdded->detailLabel());
        $this->assertSame('Appareil', AccountSecurityChange::PushDeviceAdded->detailLabel());
        $this->assertNull(AccountSecurityChange::PasswordChanged->detailLabel());
    }

    #[DataProvider('changes')]
    public function testEachChangeWritesOneSecurityEntryWithoutPersonalData(
        AccountSecurityChange $change,
        ?int $credentialId,
        ?string $label,
        ?string $journalAction
    ): void {
        $this->service()->report($this->accountId, $change, $credentialId, $label);

        $entries = $this->journalEntries();
        if ($journalAction === null) {
            $this->assertSame([], $entries, 'The action journals itself; the alert must not add a second line.');

            return;
        }

        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame('core', $entry['category']);
        $this->assertSame($journalAction, $entry['event_type']);
        $this->assertSame('security', $entry['level']);
        $this->assertSame($this->accountId, (int) $entry['user_account_id']);
        $this->assertSame(
            $credentialId !== null ? ['credential_id' => $credentialId] : null,
            $entry['context'] !== null ? json_decode((string) $entry['context'], true) : null
        );

        $row = (string) $entry['context'] . '|' . (string) $entry['description'];
        $this->assertStringNotContainsString(self::ADDRESS, $row);
        if ($label !== null) {
            $this->assertStringNotContainsString($label, $row);
        }
    }

    /**
     * The change has already happened: a mail server being down must not
     * turn it into an error page. The failure is journaled — which alert,
     * which channel, nothing personal.
     */
    public function testAMailFailureNeverThrowsAndIsJournaled(): void
    {
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willThrowException(new MailException('SMTP connect() failed'));

        $this->service($mailService)->report($this->accountId, AccountSecurityChange::PasswordChanged);

        $entries = $this->journalEntries();
        $this->assertSame(['password_changed', 'account_security_alert_failed'], array_column($entries, 'event_type'));
        $this->assertSame('warning', $entries[1]['level']);
        $this->assertSame(
            ['change' => 'password_changed', 'channel' => 'email'],
            json_decode((string) $entries[1]['context'], true)
        );
        $this->assertStringNotContainsString(self::ADDRESS, (string) $entries[1]['description']);
    }

    public function testTheHolderIsAlsoNotifiedInApp(): void
    {
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())
            ->method('notify')
            ->with(
                $this->identicalTo($this->accountId),
                $this->identicalTo(AccountSecurityChange::PasskeyAdded->subject()),
                $this->stringContains(AccountSecurityChange::PasskeyAdded->label()),
                $this->identicalTo('/account/security')
            );

        $this->service(null, $notifications)
            ->report($this->accountId, AccountSecurityChange::PasskeyAdded, 7, 'iPhone de Camille');
    }

    /**
     * A lock screen is read by whoever holds the phone: the notification
     * names what happened, never the key's name.
     */
    public function testTheNotificationNeverCarriesTheCredentialsName(): void
    {
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())
            ->method('notify')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->logicalNot($this->stringContains('Camille')),
                $this->anything()
            );

        $this->service(null, $notifications)
            ->report($this->accountId, AccountSecurityChange::PasskeyAdded, 7, 'iPhone de Camille');
    }

    public function testANotificationFailureNeverThrowsAndTheEmailStillLeaves(): void
    {
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('notify')->willThrowException(new \RuntimeException('push down'));

        $this->service(null, $notifications)->report($this->accountId, AccountSecurityChange::PasswordSet);

        $this->assertCount(1, $this->sent);
        $this->assertSame(
            ['password_set', 'account_security_alert_failed'],
            array_column($this->journalEntries(), 'event_type')
        );
    }

    /**
     * The journal unavailable — its table gone, a restore half-way — must
     * not cost the holder their warning: the change has happened, and the
     * e-mail still leaves for the account's own address.
     */
    public function testAJournalThatCannotBeWrittenStillLetsTheEmailLeave(): void
    {
        $this->pdo->exec('DROP TABLE event_log');

        $this->service()->report($this->accountId, AccountSecurityChange::PasswordChanged);

        $this->assertCount(1, $this->sent);
        $this->assertSame(self::ADDRESS, $this->sent[0]['to']);
    }

    /**
     * Nothing left to report a failed e-mail to: the journal of that
     * failure fails too, and the report still goes on to the in-app
     * notification rather than throwing.
     */
    public function testAFailedEmailWithNoJournalStillReachesTheNotification(): void
    {
        $this->pdo->exec('DROP TABLE event_log');
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willThrowException(new MailException('SMTP connect() failed'));
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())
            ->method('notify')
            ->with(
                $this->identicalTo($this->accountId),
                AccountSecurityChange::PasswordChanged->subject(),
                $this->anything(),
                '/account/security'
            );

        $this->service($mailService, $notifications)->report($this->accountId, AccountSecurityChange::PasswordChanged);
    }

    /**
     * An account deleted in the meantime has no address to warn: nothing is
     * sent, and nothing throws.
     */
    public function testAnUnknownAccountSendsNothing(): void
    {
        $this->service()->report(999999, AccountSecurityChange::PasswordChanged);

        $this->assertSame([], $this->sent);
    }

    /**
     * A secondary address added to a member's record (issue #1531) is told
     * to the member's current addresses — an address is not always an
     * account — and to the account that acted, each once.
     */
    public function testAnAddressAlertReachesEveryAddressAndTheActorOnce(): void
    {
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())
            ->method('notify')
            ->with(
                $this->identicalTo($this->accountId),
                AccountSecurityChange::SecondaryEmailAdded->subject(),
                $this->logicalAnd(
                    $this->stringContains(AccountSecurityChange::SecondaryEmailAdded->label()),
                    $this->logicalNot($this->stringContains('nouvelle@example.com'))
                ),
                '/account/security'
            );

        $this->service(null, $notifications)->reportToAddresses(
            ['Parent2@Example.com', 'parent2@example.com', self::ADDRESS],
            $this->accountId,
            AccountSecurityChange::SecondaryEmailAdded,
            'nouvelle@example.com'
        );

        $this->assertSame(['parent2@example.com', self::ADDRESS], array_column($this->sent, 'to'));
        $body = html_entity_decode($this->sent[0]['html'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString(AccountSecurityChange::SecondaryEmailAdded->label(), $body);
        $this->assertStringContainsString('nouvelle@example.com', $body, 'The reader must recognise the address.');
        $this->assertSame([], $this->journalEntries(), 'MemberEmailService journals the change itself.');
    }

    /**
     * Confirmed by a link, nobody signed in: the addresses are told, and
     * nobody gets an in-app notification.
     */
    public function testAnAddressAlertWithoutAnActorOnlyEmails(): void
    {
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->never())->method('notify');

        $this->service(null, $notifications)->reportToAddresses(
            ['desk@example.com'],
            null,
            AccountSecurityChange::SecondaryEmailConfirmed,
            'nouvelle@example.com'
        );

        $this->assertSame(['desk@example.com'], array_column($this->sent, 'to'));
    }

    public function testAFailedAddressAlertIsJournaledAndTheOthersStillLeave(): void
    {
        $sent = [];
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(function (string $to) use (&$sent): void {
            if ($to === 'broken@example.com') {
                throw new MailException('refused');
            }
            $sent[] = $to;
        });

        $this->service($mailService)->reportToAddresses(
            ['broken@example.com', 'ok@example.com'],
            null,
            AccountSecurityChange::SecondaryEmailAdded
        );

        $this->assertSame(['ok@example.com'], $sent);
        $this->assertSame(['account_security_alert_failed'], array_column($this->journalEntries(), 'event_type'));
    }

    /**
     * A super-admin alert sends its reader to the « Comptes superadmin »
     * page, not to « Mon compte ».
     */
    public function testASuperAdminAlertPointsAtTheSuperAdminPage(): void
    {
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())
            ->method('notify')
            ->with($this->anything(), $this->anything(), $this->anything(), '/config/superadmins');

        $this->service(null, $notifications)
            ->report($this->accountId, AccountSecurityChange::SuperAdminGranted, 12, 'nouveau@example.com');

        $body = html_entity_decode($this->sent[0]['html'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('https://unite.example/config/superadmins', $body);
        $this->assertStringContainsString('la page « Comptes superadmin »', $body);
        $this->assertStringContainsString('nouveau@example.com', $body);

        // The plain-text twin, shipped as AltBody, names the same page as its link.
        $text = $this->sent[0]['text'];
        $this->assertStringContainsString('la page « Comptes superadmin »', $text);
        $this->assertStringContainsString('https://unite.example/config/superadmins', $text);
        $this->assertStringNotContainsString('« Mon compte »', $text);
        $this->assertSame([], $this->journalEntries(), 'SuperAdminService journals the change itself.');
    }

    /**
     * Without a journal there is no counter: the alert is sent rather than
     * silenced (issue #1531).
     */
    public function testANewPushDeviceIsAlwaysAnnouncedWhenNothingCounts(): void
    {
        $service = new AccountSecurityAlertService(
            $this->userRepo,
            $this->mailRecorder(),
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, TestTwig::create()),
            'Unité Test',
            'https://unite.example/'
        );

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($service->reportNewPushDevice($this->accountId, 'Chrome sur Android'));
        }
        $this->assertCount(5, $this->sent);
    }

    private function mailRecorder(): MailService
    {
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(
            function (string $to, string $subject, string $bodyHtml, string $bodyText): void {
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $bodyHtml, 'text' => $bodyText];
            }
        );

        return $mailService;
    }

    /**
     * Declared in the register, and locked: an alarm a unit could reword
     * into silence would be no alarm.
     */
    public function testTheTemplateIsDeclaredAndNotEditable(): void
    {
        $template = (new EmailTemplateRegistry())->find(AccountSecurityAlertService::TEMPLATE_ID);

        $this->assertNotNull($template);
        $this->assertFalse($template->editable);
        $this->assertNull($template->moduleId());
    }
}
