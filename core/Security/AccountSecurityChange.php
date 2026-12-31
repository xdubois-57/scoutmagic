<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * A change to the ways into an account that its holder must hear about
 * (issue #1115, audit SEC-018): each one is a way an attacker holding a
 * stolen session could make that access outlive the session.
 *
 * Issue #1531 added the three that #1115 had left out: a secondary
 * address on a member's record (a login identity of its own, carrying the
 * member's role), a device registered for push notifications (it receives
 * the title and excerpt of every notification), and the super-admin
 * right (an operator access nothing in Desk takes away).
 *
 * What the holder reads, and what the journal records, is decided here
 * once, so the e-mail, the in-app notification and the journal entry can
 * never describe the same event in three different ways.
 */
enum AccountSecurityChange: string
{
    case PasswordSet = 'password_set';
    case PasswordChanged = 'password_changed';
    case PasskeyAdded = 'passkey_added';
    case PasskeyRemoved = 'passkey_removed';
    case DeviceCredentialCreated = 'device_credential_created';
    case SecondaryEmailAdded = 'secondary_email_added';
    case SecondaryEmailConfirmed = 'secondary_email_confirmed';
    case SecondaryEmailReactivated = 'secondary_email_reactivated';
    case RequestEmailAdded = 'request_email_added';
    case RequestEmailConfirmed = 'request_email_confirmed';
    case PushDeviceAdded = 'push_device_added';
    case SuperAdminGranted = 'super_admin_granted';
    case SuperAdminRevoked = 'super_admin_revoked';
    case SuperAdminReactivated = 'super_admin_reactivated';
    // Issue #2261: the authenticator app asked after the password.
    case AuthenticatorAppAdded = 'authenticator_app_added';
    case AuthenticatorAppReplaced = 'authenticator_app_replaced';
    case AuthenticatorAppRemoved = 'authenticator_app_removed';
    case AuthenticatorAppRemovedByStaff = 'authenticator_app_removed_by_staff';
    // The connexion renforcée turned on or off by the holder (issue #2261, D6).
    case StrongAuthEnabled = 'strong_auth_enabled';
    case StrongAuthDisabled = 'strong_auth_disabled';
    // The unit staff unticked the holder's role on Membres › Sécurité de la
    // connexion (decision D9): the link works again, nothing else changed.
    case StrongAuthNoLongerRequired = 'strong_auth_no_longer_required';
    // The unit staff reset the holder's password from the member's page
    // (decision D16): the old one no longer opens the account.
    case PasswordResetByStaff = 'password_reset_by_staff';

    /**
     * The sentence the holder reads, in the e-mail and in the
     * notification alike.
     */
    public function label(): string
    {
        return match ($this) {
            self::PasswordSet => 'Un mot de passe a été défini pour votre compte',
            self::PasswordChanged => 'Le mot de passe de votre compte a été modifié',
            self::PasskeyAdded => 'Une clé d\'accès (passkey) a été ajoutée à votre compte',
            self::PasskeyRemoved => 'Une clé d\'accès (passkey) a été retirée de votre compte',
            self::DeviceCredentialCreated => 'Un identifiant d\'appareil pour la synchronisation des contacts '
                . 'a été créé pour votre compte',
            self::SecondaryEmailAdded => 'Une adresse e-mail secondaire a été ajoutée à une fiche de membre '
                . 'liée à votre adresse',
            self::SecondaryEmailConfirmed => 'Une adresse e-mail secondaire a été confirmée sur une fiche de membre '
                . 'liée à votre adresse : elle permet désormais de se connecter avec les accès de ce membre',
            self::SecondaryEmailReactivated => 'Une adresse e-mail secondaire a été réactivée sur une fiche '
                . 'de membre liée à votre adresse : elle permet de nouveau de se connecter avec les accès de ce membre',
            self::RequestEmailAdded => 'Une adresse e-mail secondaire a été ajoutée à une demande d\'inscription '
                . 'liée à votre adresse : elle pourra se connecter avec les accès de l\'enfant une fois la '
                . 'demande encodée',
            self::RequestEmailConfirmed => 'Une adresse e-mail secondaire a été confirmée sur une demande '
                . 'd\'inscription liée à votre adresse',
            self::PushDeviceAdded => 'Un nouvel appareil a été enregistré pour recevoir les notifications '
                . 'de votre compte',
            self::SuperAdminGranted => 'Le droit superadmin a été accordé à un compte',
            self::SuperAdminRevoked => 'Le droit superadmin a été retiré à un compte',
            self::SuperAdminReactivated => 'Un compte superadmin désactivé a été réactivé : il peut de nouveau '
                . 'administrer le site',
            self::AuthenticatorAppAdded => 'Une application d\'authentification a été ajoutée à votre compte : '
                . 'son code sera demandé après votre mot de passe',
            self::AuthenticatorAppReplaced => 'L\'application d\'authentification de votre compte a été remplacée '
                . 'par une autre : l\'ancienne ne donne plus de code valable',
            self::AuthenticatorAppRemoved => 'L\'application d\'authentification a été retirée de votre compte : '
                . 'aucun code n\'est plus demandé après votre mot de passe',
            self::AuthenticatorAppRemovedByStaff => 'L\'application d\'authentification de votre compte a été '
                . 'retirée par le staff d\'unité : aucun code n\'est plus demandé après votre mot de passe',
            self::StrongAuthEnabled => 'La connexion renforcée a été activée sur votre compte : le lien de '
                . 'connexion par e-mail n\'y fonctionne plus',
            self::StrongAuthDisabled => 'La connexion renforcée a été désactivée sur votre compte : le lien de '
                . 'connexion par e-mail fonctionne de nouveau',
            self::StrongAuthNoLongerRequired => 'L\'unité n\'exige plus la connexion renforcée pour votre rôle : '
                . 'le lien de connexion par e-mail fonctionne de nouveau sur votre compte',
            // Never « a link was sent »: the reset link may hit its hourly cap
            // after this alert is decided, and the alert would then promise it.
            self::PasswordResetByStaff => 'Le mot de passe de votre compte a été réinitialisé par le staff '
                . 'd\'unité : l\'ancien ne fonctionne plus. Choisissez-en un nouveau avec le lien de '
                . 'réinitialisation reçu par e-mail ou, sans lien, avec « Mot de passe oublié »',
        };
    }

    /**
     * The e-mail's subject: what changed, said plainly (issue #1765).
     *
     * Never an alarm. « Alerte de sécurité sur votre compte » is the
     * subject line of account phishing, and Gmail filed the real one with
     * it. A subject that says what happened is also what people are taught
     * to expect from a genuine security notice; the word « sécurité » stays
     * in the body.
     */
    public function subject(): string
    {
        return match ($this) {
            self::PasswordSet => 'Un mot de passe a été défini pour votre compte',
            self::PasswordChanged => 'Le mot de passe de votre compte a été modifié',
            self::PasskeyAdded => 'Nouvelle clé d\'accès sur votre compte',
            self::PasskeyRemoved => 'Une clé d\'accès a été retirée de votre compte',
            self::DeviceCredentialCreated => 'Nouvel identifiant d\'appareil pour la synchronisation des contacts',
            self::SecondaryEmailAdded => 'Une adresse e-mail a été ajoutée à une fiche de membre',
            self::SecondaryEmailConfirmed => 'Une adresse e-mail a été confirmée sur une fiche de membre',
            self::SecondaryEmailReactivated => 'Une adresse e-mail a été réactivée sur une fiche de membre',
            self::RequestEmailAdded => 'Une adresse e-mail a été ajoutée à une demande d\'inscription',
            self::RequestEmailConfirmed => 'Une adresse e-mail a été confirmée sur une demande d\'inscription',
            self::PushDeviceAdded => 'Nouvel appareil pour les notifications de votre compte',
            self::SuperAdminGranted => 'Le droit superadmin a été accordé à un compte',
            self::SuperAdminRevoked => 'Le droit superadmin a été retiré à un compte',
            self::SuperAdminReactivated => 'Un compte superadmin a été réactivé',
            self::AuthenticatorAppAdded => 'Nouvelle application d\'authentification sur votre compte',
            self::AuthenticatorAppReplaced => 'L\'application d\'authentification de votre compte a été remplacée',
            self::AuthenticatorAppRemoved => 'L\'application d\'authentification a été retirée de votre compte',
            self::AuthenticatorAppRemovedByStaff => 'Un responsable a retiré l\'application d\'authentification '
                . 'de votre compte',
            self::StrongAuthEnabled => 'Connexion renforcée activée sur votre compte',
            self::StrongAuthDisabled => 'Connexion renforcée désactivée sur votre compte',
            self::StrongAuthNoLongerRequired => 'La connexion renforcée n\'est plus exigée pour votre rôle',
            self::PasswordResetByStaff => 'Un responsable a réinitialisé le mot de passe de votre compte',
        };
    }

    /**
     * What the detail line names, or null when the change carries none
     * (issue #1765): an address is not a « nom », and « Nom indiqué :
     * xavier@… » under an added address read like a mistake — the kind
     * a reader distrusts.
     */
    public function detailLabel(): ?string
    {
        return match ($this) {
            self::PasskeyAdded, self::PasskeyRemoved => 'Nom de la clé',
            self::DeviceCredentialCreated, self::PushDeviceAdded => 'Appareil',
            self::SecondaryEmailAdded, self::SecondaryEmailConfirmed, self::SecondaryEmailReactivated,
            self::RequestEmailAdded, self::RequestEmailConfirmed => 'Adresse',
            self::SuperAdminGranted, self::SuperAdminRevoked, self::SuperAdminReactivated => 'Compte',
            // Who acted (decision D16): the holder must be able to tell the
            // staff member they asked from somebody they did not.
            self::AuthenticatorAppRemovedByStaff => 'Retirée par',
            self::PasswordResetByStaff => 'Réinitialisé par',
            self::PasswordSet, self::PasswordChanged, self::AuthenticatorAppAdded, self::AuthenticatorAppReplaced,
            self::AuthenticatorAppRemoved, self::StrongAuthEnabled, self::StrongAuthDisabled,
            self::StrongAuthNoLongerRequired => null,
        };
    }

    /**
     * Whether the change is about the site's operators rather than about
     * the reader's own account: what to check, and where, is then the
     * « Comptes superadmin » page, not « Mon compte ».
     */
    public function concernsSuperAdmins(): bool
    {
        return $this === self::SuperAdminGranted
            || $this === self::SuperAdminRevoked
            || $this === self::SuperAdminReactivated;
    }

    /** Whether the change is to a registration request, checked on its tracking page. */
    public function concernsRequest(): bool
    {
        return $this === self::RequestEmailAdded || $this === self::RequestEmailConfirmed;
    }

    /**
     * The page where the reader checks what changed: for the reader's own
     * account, the « Mon compte » sub-page that lists it (issue #2261) —
     * the e-mail's link and the notification's both lead there.
     */
    public function reviewPath(): string
    {
        return match ($this) {
            // The request's own page needs its id, which the caller passes
            // (AccountSecurityAlertService::reportToAddresses()).
            self::RequestEmailAdded, self::RequestEmailConfirmed => '/',
            self::SuperAdminGranted, self::SuperAdminRevoked, self::SuperAdminReactivated => '/config/superadmins',
            self::PushDeviceAdded => '/account/notifications',
            self::DeviceCredentialCreated => '/account/devices',
            self::PasswordSet, self::PasswordChanged, self::PasskeyAdded, self::PasskeyRemoved,
            self::SecondaryEmailAdded, self::SecondaryEmailConfirmed,
            self::SecondaryEmailReactivated, self::AuthenticatorAppAdded, self::AuthenticatorAppReplaced,
            self::AuthenticatorAppRemoved, self::AuthenticatorAppRemovedByStaff, self::StrongAuthEnabled,
            self::StrongAuthDisabled, self::StrongAuthNoLongerRequired,
            self::PasswordResetByStaff => '/account/security',
        };
    }

    /**
     * What the in-app notification tells the reader to do when it was not
     * them — the e-mail says the same, at more length.
     */
    public function advice(): string
    {
        if ($this->concernsSuperAdmins()) {
            return 'Si personne de confiance ne l\'a fait, vérifiez la liste des comptes superadmin '
                . 'et réinitialisez votre mot de passe.';
        }

        if ($this->concernsRequest()) {
            return 'Si ce n\'est pas vous, retirez l\'adresse sur la page de suivi de votre demande '
                . '(ou sur la fiche du membre si la demande est déjà encodée) et contactez l\'unité.';
        }

        return 'Si ce n\'est pas vous, réinitialisez votre mot de passe et retirez ce que '
            . 'vous ne reconnaissez pas dans « Mon compte ».';
    }

    /**
     * The journal entry the alert writes, or null when the action already
     * writes its own: Core\Contact\Device\DeviceCredentialService journals
     * `device_credential_created` itself, Core\Member\MemberEmailService
     * `member_email_added` and `member_email_confirmed`,
     * Core\Member\EmailAddressReactivationService `member_email_reactivated`, Core\Http\
     * Controller\PushSubscriptionController `push_subscription_created`
     * and Core\Security\SuperAdminService `super_admin_granted`,
     * `super_admin_revoked` and `super_admin_reactivated`, each at level
     * `security` — a second line for the same event would only make the
     * journal harder to read, and an
     * alert sent to several people would write it once per recipient.
     *
     * @return array{action: string, description: string}|null
     */
    public function journalEntry(): ?array
    {
        return match ($this) {
            self::PasswordSet => [
                'action' => 'password_set',
                'description' => 'Mot de passe défini depuis « Mon compte »',
            ],
            self::PasswordChanged => [
                'action' => 'password_changed',
                'description' => 'Mot de passe modifié depuis « Mon compte »',
            ],
            self::PasskeyAdded => [
                'action' => 'passkey_registered',
                'description' => 'Clé d\'accès (passkey) ajoutée depuis « Mon compte »',
            ],
            self::PasskeyRemoved => [
                'action' => 'passkey_deleted',
                'description' => 'Clé d\'accès (passkey) retirée depuis « Mon compte »',
            ],
            self::AuthenticatorAppAdded => [
                'action' => 'authenticator_app_added',
                'description' => 'Application d\'authentification ajoutée depuis « Mon compte »',
            ],
            self::AuthenticatorAppReplaced => [
                'action' => 'authenticator_app_replaced',
                'description' => 'Application d\'authentification remplacée depuis « Mon compte »',
            ],
            self::AuthenticatorAppRemoved => [
                'action' => 'authenticator_app_removed',
                'description' => 'Application d\'authentification retirée depuis « Mon compte »',
            ],
            self::StrongAuthEnabled => [
                'action' => 'strong_auth_enabled',
                'description' => 'Connexion renforcée activée depuis « Mon compte »',
            ],
            self::StrongAuthDisabled => [
                'action' => 'strong_auth_disabled',
                'description' => 'Connexion renforcée désactivée depuis « Mon compte »',
            ],
            self::DeviceCredentialCreated,
            self::SecondaryEmailAdded,
            self::SecondaryEmailConfirmed,
            self::SecondaryEmailReactivated,
            self::RequestEmailAdded,
            self::RequestEmailConfirmed,
            self::PushDeviceAdded,
            self::SuperAdminGranted,
            self::SuperAdminRevoked,
            self::SuperAdminReactivated,
            // Journaled by AuthenticatorAppService::removeByStaff(), with the
            // actor as the author of the line.
            self::AuthenticatorAppRemovedByStaff => null,
            // One `strong_auth_requirement_changed` line for the whole change,
            // by StrongAuthRequirementService, rather than one per account.
            self::StrongAuthNoLongerRequired => null,
            // Journaled by MemberSignInService::resetPassword(), with the actor.
            self::PasswordResetByStaff => null,
        };
    }
}
