<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental;

use PHPUnit\Framework\TestCase;

/**
 * What the module's privacy documentation (`modules/rental/PRIVACY.md`,
 * moved there from the former default page at IT-05 of the RGPD chantier)
 * says of the stay's photos (#989) is what the code does: re-encoded with
 * no metadata by `Core\Image\PhotoNormalizer`, refused rather than kept as
 * they came, and deleted with the booking by `RentalRetentionService`. The
 * assertions on the former generation prompt's rule went with the rule.
 */
final class RgpdCoverageTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path));
    }

    public function testTheModulesPrivacyDocumentSaysWhatHappensToTheStaysPhotos(): void
    {
        $page = self::read('modules/rental/PRIVACY.md');

        $this->assertStringContainsString("**réencodées par le site avant d'être enregistrées**", $page);
        $this->assertStringContainsString('**aucune métadonnée** — ni position GPS', $page);
        $this->assertStringContainsString('est refusée, jamais enregistrée telle quelle', $page);
        $this->assertStringContainsString("jusqu'à cinq photos, traitées comme celles des relevés", $page);
        $this->assertStringContainsString('les photos des relevés et des incidents, son décompte', $page);
        // They travel to the renter inside the inventory's PDF (#989, lot C).
        $this->assertStringContainsString("**figurent en annexe du PDF de l'état des lieux qui vous est envoyé**", $page);
        // The renter's signature on the inventory (#989, lot E).
        $this->assertStringContainsString(
            "**le nom que vous tapez et votre signature manuscrite ne figurent que dans le PDF de l'état des lieux**",
            $page
        );
        $this->assertStringContainsString('conservé avec la réservation ; le site ne les garde nulle part ailleurs', $page);
        // The photo of a sheet signed on paper (#989, lot F).
        $this->assertStringContainsString(
            '**la photo de la feuille signée**, qui porte votre nom et votre signature manuscrite',
            $page
        );
        // A minimal inventory's free remark, encrypted (#989, lot G).
        $this->assertStringContainsString(
            'une remarque libre du gestionnaire : cette remarque, qui peut parler de votre groupe, est **chiffrée au repos**',
            $page
        );
    }
}
