<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\AccountSecurityChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the holder reads about each change to the ways into an account,
 * and where they are sent to check it — the three cases issue #1531
 * added to #1115's five in particular.
 */
final class AccountSecurityChangeTest extends TestCase
{
    /**
     * @return array<string, array{AccountSecurityChange, string}>
     */
    public static function newCases(): array
    {
        return [
            'secondary address added' => [
                AccountSecurityChange::SecondaryEmailAdded,
                'Une adresse e-mail secondaire a été ajoutée à une fiche de membre liée à votre adresse',
            ],
            'secondary address confirmed' => [
                AccountSecurityChange::SecondaryEmailConfirmed,
                'Une adresse e-mail secondaire a été confirmée sur une fiche de membre liée à votre adresse : '
                    . 'elle permet désormais de se connecter avec les accès de ce membre',
            ],
            'secondary address reactivated' => [
                AccountSecurityChange::SecondaryEmailReactivated,
                'Une adresse e-mail secondaire a été réactivée sur une fiche de membre liée à votre adresse : '
                    . 'elle permet de nouveau de se connecter avec les accès de ce membre',
            ],
            'notification device' => [
                AccountSecurityChange::PushDeviceAdded,
                'Un nouvel appareil a été enregistré pour recevoir les notifications de votre compte',
            ],
            'super-admin right granted' => [
                AccountSecurityChange::SuperAdminGranted,
                'Le droit superadmin a été accordé à un compte',
            ],
            'super-admin right withdrawn' => [
                AccountSecurityChange::SuperAdminRevoked,
                'Le droit superadmin a été retiré à un compte',
            ],
            'super-admin account reactivated' => [
                AccountSecurityChange::SuperAdminReactivated,
                'Un compte superadmin désactivé a été réactivé : il peut de nouveau administrer le site',
            ],
        ];
    }

    #[DataProvider('newCases')]
    public function testTheNewCasesSayInFrenchWhatChanged(AccountSecurityChange $change, string $label): void
    {
        $this->assertSame($label, $change->label());
    }

    /**
     * Each of these actions writes its own `security` line (issue #1531);
     * an alert sent to several people must not add one per recipient.
     */
    #[DataProvider('newCases')]
    public function testTheNewCasesLeaveTheJournalToTheActionItself(AccountSecurityChange $change, string $label): void
    {
        $this->assertNull($change->journalEntry(), $label);
    }

    public function testTheSuperAdminCasesSendTheReaderToTheSuperAdminPage(): void
    {
        foreach (AccountSecurityChange::cases() as $change) {
            $aboutOperators = in_array(
                $change,
                [
                    AccountSecurityChange::SuperAdminGranted,
                    AccountSecurityChange::SuperAdminRevoked,
                    AccountSecurityChange::SuperAdminReactivated,
                ],
                true
            );
            $this->assertSame($aboutOperators, $change->concernsSuperAdmins(), $change->value);
            $aboutRequest = $change->concernsRequest();
            if ($aboutOperators || $aboutRequest) {
                $this->assertSame($aboutOperators ? '/config/superadmins' : '/', $change->reviewPath());
            } else {
                $this->assertStringStartsWith('/account/', $change->reviewPath(), $change->value);
            }
            $this->assertStringContainsString(
                $aboutOperators ? 'comptes superadmin' : ($aboutRequest ? 'suivi de votre demande' : '« Mon compte »'),
                $change->advice(),
                $change->value
            );
        }
    }

    /**
     * The reader's own changes lead to the « Mon compte » sub-page that
     * lists what changed (issue #2261), never to the Profil page, which
     * lists none of it.
     */
    public function testEachChangeToTheReadersAccountLeadsToTheSubPageThatListsIt(): void
    {
        $expected = [
            '/account/security' => [
                AccountSecurityChange::PasswordSet,
                AccountSecurityChange::PasswordChanged,
                AccountSecurityChange::PasskeyAdded,
                AccountSecurityChange::PasskeyRemoved,
                AccountSecurityChange::SecondaryEmailAdded,
                AccountSecurityChange::SecondaryEmailConfirmed,
                AccountSecurityChange::SecondaryEmailReactivated,
                AccountSecurityChange::StrongAuthEnabled,
                AccountSecurityChange::StrongAuthDisabled,
            ],
            '/account/notifications' => [AccountSecurityChange::PushDeviceAdded],
            '/account/devices' => [AccountSecurityChange::DeviceCredentialCreated],
        ];
        foreach ($expected as $path => $changes) {
            foreach ($changes as $change) {
                $this->assertSame($path, $change->reviewPath(), $change->value);
            }
        }
    }

    /**
     * The values are what an `account_security_alert_failed` line names:
     * changing one would make older lines unreadable.
     */
    public function testEveryCaseKeepsAStableValue(): void
    {
        $this->assertSame(
            [
                'password_set',
                'password_changed',
                'passkey_added',
                'passkey_removed',
                'device_credential_created',
                'secondary_email_added',
                'secondary_email_confirmed',
                'secondary_email_reactivated',
                'request_email_added',
                'request_email_confirmed',
                'push_device_added',
                'super_admin_granted',
                'super_admin_revoked',
                'super_admin_reactivated',
                'authenticator_app_added',
                'authenticator_app_replaced',
                'authenticator_app_removed',
                'authenticator_app_removed_by_staff',
                'strong_auth_enabled',
                'strong_auth_disabled',
                'strong_auth_no_longer_required',
                'password_reset_by_staff',
            ],
            array_map(static fn(AccountSecurityChange $c): string => $c->value, AccountSecurityChange::cases())
        );
    }

    /**
     * The unit staff's two changes (issue #2261, D9 and D16): the holder is
     * told what changed and, for the reset, who did it; neither alert writes
     * a journal line of its own — the staff's action already does, once.
     */
    public function testTheStaffsChangesSayWhatChangedAndWhoActed(): void
    {
        $lifted = AccountSecurityChange::StrongAuthNoLongerRequired;
        $reset = AccountSecurityChange::PasswordResetByStaff;

        $this->assertStringContainsString('fonctionne de nouveau', $lifted->label());
        $this->assertStringContainsString('Mot de passe oublié', $reset->label());
        $this->assertStringNotContainsString('a été envoyé', $reset->label(), 'the link may not have left');
        $this->assertNull($lifted->detailLabel());
        $this->assertSame('Réinitialisé par', $reset->detailLabel());
        $this->assertNull($lifted->journalEntry());
        $this->assertNull($reset->journalEntry());
        $this->assertSame('/account/security', $lifted->reviewPath());
        $this->assertSame('/account/security', $reset->reviewPath());
    }

    /**
     * Turning the connexion renforcée on or off is journaled by the alert
     * itself (issue #2261): « Mon compte » has no other line to write it.
     */
    public function testTheStrongAuthenticationSwitchSaysWhatChangedAndIsJournaled(): void
    {
        $on = AccountSecurityChange::StrongAuthEnabled;
        $off = AccountSecurityChange::StrongAuthDisabled;

        $this->assertStringContainsString("le lien de connexion par e-mail n'y fonctionne plus", $on->label());
        $this->assertStringContainsString('fonctionne de nouveau', $off->label());
        $this->assertSame('Connexion renforcée activée sur votre compte', $on->subject());
        $this->assertSame('Connexion renforcée désactivée sur votre compte', $off->subject());
        $this->assertSame('strong_auth_enabled', $on->journalEntry()['action'] ?? null);
        $this->assertSame('strong_auth_disabled', $off->journalEntry()['action'] ?? null);
    }
}
