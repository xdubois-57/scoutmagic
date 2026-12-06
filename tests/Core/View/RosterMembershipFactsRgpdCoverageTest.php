<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RosterMembershipFactsRgpdCoverageTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function disclosures(): iterable
    {
        foreach ([
            'première date de début de fonction connue parmi toutes les fonctions',
            'indication que toutes les dates de début sont connues',
            'présence dans l’année précédente',
            'conservés en clair',
            'même si le module Cotisations est désactivé',
            'anciennes photographies restent inconnues',
            'jamais reconstruites à partir des données actuelles',
            'aucun nom ni aucune date de naissance',
            'deux années scoutes par défaut',
        ] as $text) {
            yield $text => [$text];
        }
    }

    /**
     * The roster snapshots are described in the core's privacy
     * documentation (`docs/privacy/core.md`), where IT-05 of the RGPD
     * chantier moved the former default notice. The prompt paragraph that
     * repeated them went with the prompt's per-feature rules (#616).
     */
    #[DataProvider('disclosures')]
    public function testThePrivacyDocumentDisclosesEachFact(string $text): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/privacy/core.md');
        preg_match('/^\*\*Photographies d’effectifs\*\*(.*)$/mu', $source, $match);
        $paragraph = (string) preg_replace('/\s+/u', ' ', $match[1] ?? '');

        self::assertStringContainsString($text, $paragraph);
    }

    public function testTheScaleNoticeSeparatesMoneyFromGuestEligibility(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/modules/fees/PRIVACY.md');
        self::assertSame(1, preg_match('/^\*\*Recherche des montants de cotisation.*$/mu', $source, $match));
        $notice = $match[0];

        self::assertStringContainsString('les montants chiffrent les écarts en euros', $notice);
        self::assertStringContainsString(
            'les dates déterminent le tarif Invités et le décompte retenu pour Couple/Familial',
            $notice
        );
    }

    public function testTheNoticeDisclosesTheConfirmedSeasonPriceCheck(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/modules/fees/PRIVACY.md');

        self::assertStringContainsString(
            "contrôlent les prix des cotisations pour l'année scoute confirmée",
            $source
        );
    }
}
