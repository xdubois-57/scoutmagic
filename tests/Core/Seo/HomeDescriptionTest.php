<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Config\UnitAddresses;
use Core\Seo\HomeDescription;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The home page's description (#2191, D4): the unit's own sentence, or one
 * made of what the site already says publicly — nothing else.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class HomeDescriptionTest extends TestCase
{
    private SettingService $settings;

    protected function setUp(): void
    {
        $this->settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        $this->settings->register('site_name', '', 'text', 'Nom de l\'unité', '');
        UnitAddresses::register($this->settings);
        HomeDescription::register($this->settings);
    }

    public function testTheUnitsOwnSentenceWins(): void
    {
        $this->settings->set('site_name', 'Unité Saint-Exemple');
        $this->settings->set(HomeDescription::SETTING, '  Scouts et guides du quartier, chaque samedi.  ');

        $this->assertSame('Scouts et guides du quartier, chaque samedi.', HomeDescription::of($this->settings));
    }

    public function testWithoutItASentenceFromPublicFactsOnly(): void
    {
        $this->assertSame('Unité de la fédération Les Scouts.', HomeDescription::of($this->settings));

        $this->settings->set('site_name', 'Unité Saint-Exemple');
        $this->assertSame(
            'Unité Saint-Exemple, unité de la fédération Les Scouts.',
            HomeDescription::of($this->settings)
        );

        $this->settings->set(UnitAddresses::POSTAL_ADDRESS, "Rue de l'Exemple 1\n1000 Bruxelles");
        $this->assertSame(
            'Unité Saint-Exemple, unité de la fédération Les Scouts, à Bruxelles.',
            HomeDescription::of($this->settings)
        );

        $this->settings->set(UnitAddresses::PREMISES_ADDRESS, "Chemin du Bois\nB-1348 Louvain-la-Neuve");
        $this->assertSame(
            'Unité Saint-Exemple, unité de la fédération Les Scouts, à Louvain-la-Neuve.',
            HomeDescription::of($this->settings),
            'the premises are where the unit is found'
        );
    }

    public function testTheLocalityIsReadOnlyWhenTheAddressSaysIt(): void
    {
        $this->assertSame('Namur', HomeDescription::locality("Rue X 3\n5000 Namur"));
        $this->assertSame("Braine-l'Alleud", HomeDescription::locality("1420 Braine-l'Alleud"));
        $this->assertSame(
            'Braine-l’Alleud',
            HomeDescription::locality('1420 Braine-l’Alleud'),
            'typographic apostrophe'
        );
        $this->assertSame('Liège', HomeDescription::locality("1000 Bruxelles\n4000 Liège\nBelgique"));
        foreach ([null, '', 'Au fond du bois', 'Boîte 12', 'Rue X 3, 5000 Namur', '75001 Paris'] as $address) {
            $this->assertNull(HomeDescription::locality($address), var_export($address, true));
        }
    }

    public function testALongerSentenceIsCutAtAWordAndKeptAsWritten(): void
    {
        $this->settings->set(HomeDescription::SETTING, str_repeat('Scouts & guides <du> quartier. ', 10));

        $description = HomeDescription::of($this->settings);

        $this->assertLessThanOrEqual(160, mb_strlen($description));
        $this->assertStringStartsWith('Scouts & guides <du> quartier. Scouts', $description, 'text, not markup');
        $this->assertStringEndsWith('…', $description);
    }

    public function testTheSettingIsPlainTextWithNoPatternTheBrowserCannotRead(): void
    {
        $this->settings->set(HomeDescription::SETTING, str_repeat('é', 400));

        $this->assertSame(str_repeat('é', 400), $this->settings->get(HomeDescription::SETTING));
    }
}
