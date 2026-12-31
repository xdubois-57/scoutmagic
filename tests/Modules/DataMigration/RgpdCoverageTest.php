<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration;

use Modules\DataMigration\Service\RunService;
use PHPUnit\Framework\TestCase;

/**
 * The deposited file holds the unit's personal data for as long as it is
 * on the server: the module's privacy documentation
 * (`modules/data_migration/PRIVACY.md`, where IT-05 of the RGPD chantier
 * moved the former default page) says what is processed and for how long
 * (AGENTS.md § RGPD — documenting what the site processes), and the
 * duration it states is the one the purge applies. The assertions on the
 * former generation prompt's rules for this module went with those rules
 * (#616).
 */
final class RgpdCoverageTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path));
    }

    public function testThePrivacyDocumentDescribesTheModuleAndTheFileRetention(): void
    {
        $page = self::read('modules/data_migration/PRIVACY.md');

        $this->assertStringContainsString('# Migration de données — protection des données', $page);
        $this->assertStringContainsString('au plus tard **24 heures**', $page);
        $this->assertStringContainsString('- **Fichiers déposés pour la migration de données**', $page);
        $this->assertStringContainsString('**jamais le nom d\'une personne**', $page);
        // Only the site's administrator reaches the page (Configuration menu).
        $this->assertStringContainsString('Le fichier déposé par l\'administrateur du site', $page);
        $this->assertStringNotContainsString('déposé par un chef d\'unité', $page);
        // The gallery import reads each album's page on its host (lot F).
        $this->assertStringContainsString('**Galeries photo** : pour chaque album importé', $page);
    }

    /**
     * The ICS import is the module's one outbound request (AGENTS.md
     * § RGPD — a new outbound flow is a documentation change): the
     * documentation says where it goes, that nothing of the unit's is sent,
     * and that the address is not kept.
     */
    public function testThePrivacyDocumentDescribesTheCalendarDownload(): void
    {
        $page = self::read('modules/data_migration/PRIVACY.md');

        $this->assertStringContainsString('**Copie d\'un calendrier en ligne**', $page);
        $this->assertStringContainsString('**aucune donnée de l\'unité**', $page);
        $this->assertStringContainsString('L\'adresse elle-même n\'est pas conservée', $page);
    }

    /**
     * The email history import stores personal data in mass_mail that no
     * native send does: the sender as the former site recorded it. Told
     * where the messages live, in the mailing module's documentation.
     */
    public function testTheImportedEmailsAndTheirOriginalSenderAreDescribed(): void
    {
        $page = self::read('modules/mass_mail/PRIVACY.md');

        $this->assertStringContainsString('**Courriels importés de l\'ancien site**', $page);
        $this->assertStringContainsString(
            '**adresse et le nom de son expéditeur d\'origine** (chiffrés au repos)',
            $page,
        );
    }

    /** What a payment campaign brings about a family (issue #2273). */
    public function testThePrivacyDocumentDescribesTheImportedPaymentCampaigns(): void
    {
        $page = self::read('modules/data_migration/PRIVACY.md');

        $this->assertStringContainsString('**Campagnes de paiement** : l\'import du même nom', $page);
        foreach (['**identifiant Desk**', '**montant**', '**note du trésorier**', '**champs de publipostage**'] as $data) {
            $this->assertStringContainsString($data, $page);
        }
        $this->assertStringContainsString('ces deux derniers **chiffrés**', $page);
    }

    public function testThePromisedDurationIsTheOneThePurgeApplies(): void
    {
        $this->assertSame(24 * 3600, RunService::FILE_RETENTION_SECONDS);
    }
}
