<?php

declare(strict_types=1);

namespace Tests\Modules\Camps;

use PHPUnit\Framework\TestCase;

/**
 * The camps place forms now look an address up while it is typed (#1353):
 * a new moment at which the address of a field leaves for Nominatim. The
 * module's privacy documentation (`modules/camps/PRIVACY.md`, where IT-05
 * of the RGPD chantier moved the former default page) and the setting
 * that turns it off say so (AGENTS.md § RGPD — documenting what the site
 * processes).
 */
final class RgpdAddressLookupTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path));
    }

    public function testThePrivacyDocumentSaysTheLookupAlsoRunsWhileAPlaceIsTyped(): void
    {
        $page = self::read('modules/camps/PRIVACY.md');

        $this->assertStringContainsString(
            'aussi pendant qu\'un animateur saisit l\'adresse d\'un lieu de camp',
            $page
        );
        $this->assertStringContainsString(
            'ce géocodage — en tâche de fond comme pendant la saisie — peut être désactivé',
            $page
        );
    }

    public function testTheSettingThatTurnsItOffSaysItCoversBoth(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/modules/camps/module.json'), true);
        $this->assertIsArray($manifest);

        $description = '';
        foreach ($manifest['settings'] as $setting) {
            if ($setting['key'] === 'camps_geocoding_enabled') {
                $description = $setting['description'];
            }
        }

        $this->assertStringContainsString('pendant la saisie d\'un lieu', $description);
    }
}
