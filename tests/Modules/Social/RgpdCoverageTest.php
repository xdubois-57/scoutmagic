<?php

declare(strict_types=1);

namespace Tests\Modules\Social;

use PHPUnit\Framework\TestCase;

/**
 * A new recipient of data: the module's privacy documentation
 * (`modules/social/PRIVACY.md`, where IT-05 of the RGPD chantier moved the
 * former default page) says so (AGENTS.md § RGPD — documenting what the
 * site processes) — in the same change — and the notice names Meta among
 * the sub-processors while an account is connected. The assertions on the
 * former generation prompt's rules for this module went with those rules
 * (#616).
 */
final class RgpdCoverageTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path));
    }

    public function testThePrivacyDocumentDescribesTheModuleAndMeta(): void
    {
        $page = self::read('modules/social/PRIVACY.md');

        $this->assertStringContainsString('# Réseaux sociaux — protection des données', $page);
        // Publishing is a chief's decision, public, and a gallery cover leaves blurred (IT-03).
        $this->assertStringContainsString('**ne publie jamais de lui-même**', $page);
        $this->assertStringContainsString('**systématiquement floutée**', $page);
        $this->assertStringContainsString('**Meta Platforms Ireland Limited**', $page);
        $this->assertStringContainsString('- **Raccordement à Facebook et Instagram**', $page);
    }
}
