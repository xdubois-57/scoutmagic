<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Alert;

/**
 * Every operational alert key, and the French surface it is about.
 *
 * This exists because {@see OperationalAttentionProvider} reads *rows*,
 * not checks: it renders whatever the last pass left in
 * `operational_alerts`, and a row carries a key and a reading but no
 * words. Constructing all fourteen checks just to ask each one its label would
 * mean building a `DiskBudget` and a `CronHealth` on every render of a
 * page that only wants to print « Espace disque ».
 *
 * The keys are `const` on the checks themselves, so this map cannot drift
 * from them without failing to compile — and
 * `Tests\Core\Alert\AlertSurfacesTest` pins that every shipped check
 * appears here, which is the half a constant reference cannot check.
 */
final class AlertSurfaces
{
    /**
     * Every fixed check's key, then the host security family's — one key
     * per component and context ({@see \Core\Maintenance\Health\Security\
     * HostSecurityAlertCheck::labels()}, issue #1358), which lives beside
     * the evaluation it reads rather than under `Check/`.
     *
     * @return array<string, string> alert key => French surface name
     */
    public static function labels(): array
    {
        return self::fixedLabels() + \Core\Maintenance\Health\Security\HostSecurityAlertCheck::labels();
    }

    /**
     * The alerts the « Points d'attention » page (`role_min: admin`) must
     * not show: the host security family (issue #1358), whose reading
     * carries the host's exact component version and its count of CVSS ≥ 7
     * advisories. Every other surface of that data — the Santé box, its
     * help topic, the notification — is restricted to superadmins, and this
     * page would otherwise hand it to every chef d'unité.
     *
     * @return string[]
     */
    public static function superadminOnlyKeys(): array
    {
        return array_keys(\Core\Maintenance\Health\Security\HostSecurityAlertCheck::labels());
    }

    /**
     * The alerts the « Points d'attention » page shows to superadmins only
     * (issue #2104): « Règles du serveur web » says which private files a
     * visitor can download right now, and « Contrôle du serveur web » why
     * that could not be checked. Unlike {@see superadminOnlyKeys()} there is
     * no other surface that lasts — the notification is sent once — so the
     * point stays, for the readers it is meant for. The journal keeps only
     * that the alert moved.
     *
     * @return string[]
     */
    public static function superadminReadingKeys(): array
    {
        return [Check\WebServerRulesCheck::KEY, Check\WebServerSelfCheckCheck::KEY];
    }

    /** @return array<string, string> the one-key checks of `core/Alert/Check/` */
    public static function fixedLabels(): array
    {
        return [
            Check\DiskUsageCheck::KEY => 'Espace disque',
            Check\BackupAgeCheck::KEY => 'Sauvegardes',
            Check\MailDeliveryCheck::KEY => 'Envoi d\'e-mails',
            Check\DevelopmentModeCheck::KEY => 'Mode développement',
            Check\CronSilenceCheck::KEY => 'Tâche planifiée',
            Check\HttpsCheck::KEY => 'Connexion sécurisée',
            Check\BackupIntegrityCheck::KEY => 'Intégrité des sauvegardes',
            Check\PortableBackupLingerCheck::KEY => 'Sauvegarde portable',
            Check\RemoteBackupAgeCheck::KEY => 'Sauvegarde hors site',
            Check\RemotePassphraseNotedCheck::KEY => 'Phrase de passe hors site',
            Check\RemoteQuotaCheck::KEY => 'Espace hors site',
            Check\AuthenticationLaneCheck::KEY => 'Voie d\'authentification',
            Check\DeferredMailBacklogCheck::KEY => 'Messages différés',
            Check\UnsentMailCheck::KEY => 'E-mails jamais partis',
            Check\MailDnsRecordsCheck::KEY => 'Enregistrements DNS de l\'e-mail',
            Check\WebServerRulesCheck::KEY => 'Règles du serveur web',
            Check\WebServerSelfCheckCheck::KEY => 'Contrôle du serveur web',
        ];
    }

    /**
     * The alerts whose attention point must NOT send the reader to the
     * maintenance page, and where it sends them instead.
     *
     * **Only the exceptions are listed.** For eleven of the fourteen checks
     * the maintenance page is the right destination — it is where the
     * backup age and the cron stamp live, so a reader arrives at the thing
     * the alert is about. Three are not:
     *
     * - « Connexion non sécurisée » (issues #352, #751): the maintenance
     *   page only restates the reading the reader has just read; the help
     *   topic says what to check and how the alert clears.
     * - « Espace disque » (issue #649). The disk figure left the maintenance
     *   page for Configuration › Stockage, and this page kept sending the
     *   reader to where it used to be — « la page Maintenance en dit le
     *   détail », of a detail it no longer showed.
     * - « Enregistrements DNS de l'e-mail » (issue #718 § C point 15): the
     *   records to publish, and their exact values, are on Configuration ›
     *   Courrier sortant › Authentification, and nowhere on maintenance.
     * - « Règles du serveur web » and « Contrôle du serveur web » (issue
     *   #2104): what to ask the host is in the help topic; the maintenance
     *   page says nothing about the web server's rules.
     *
     * This map exists for the same reason {@see labels()} does, and it is
     * not a duplicate of what the check declares: the check's own
     * `AlertReading` reaches the **notification**, which
     * {@see OperationalAlertService::notify()} sends once, on the
     * armed→triggered transition. {@see OperationalAttentionProvider}
     * renders stored rows and constructs no check, so nothing a check
     * returns can reach it. An installation already sitting on a
     * triggered alert — precisely #352's population, which cannot re-arm
     * before applying the fix the topic explains — would otherwise never
     * see the new destination on either surface.
     *
     * The values are `const` on the checks themselves, so this cannot
     * drift from what the notification says without failing to compile.
     *
     * @return array<string, array{path: string, label: string, why: string}>
     */
    public static function destinations(): array
    {
        return [
            Check\HttpsCheck::KEY => [
                'path' => Check\HttpsCheck::HELP_PATH,
                'label' => Check\HttpsCheck::HELP_LABEL,
                'why' => Check\HttpsCheck::ATTENTION_WHY,
            ],
            Check\DiskUsageCheck::KEY => [
                'path' => Check\DiskUsageCheck::STORAGE_PATH,
                'label' => Check\DiskUsageCheck::ACTION_LABEL,
                'why' => Check\DiskUsageCheck::ATTENTION_WHY,
            ],
            Check\MailDnsRecordsCheck::KEY => [
                'path' => Check\MailDnsRecordsCheck::AUTHENTICATION_PATH,
                'label' => Check\MailDnsRecordsCheck::ACTION_LABEL,
                'why' => Check\MailDnsRecordsCheck::ATTENTION_WHY,
            ],
            Check\WebServerRulesCheck::KEY => [
                'path' => Check\WebServerRulesCheck::HELP_PATH,
                'label' => Check\WebServerRulesCheck::HELP_LABEL,
                'why' => Check\WebServerRulesCheck::ATTENTION_WHY,
            ],
            Check\WebServerSelfCheckCheck::KEY => [
                'path' => Check\WebServerRulesCheck::HELP_PATH,
                'label' => Check\WebServerRulesCheck::HELP_LABEL,
                'why' => Check\WebServerSelfCheckCheck::ATTENTION_WHY,
            ],
            Check\UnsentMailCheck::KEY => [
                'path' => Check\UnsentMailCheck::ACTION_PATH,
                'label' => Check\UnsentMailCheck::ACTION_LABEL,
                'why' => Check\UnsentMailCheck::ATTENTION_WHY,
            ],
        ];
    }
}
