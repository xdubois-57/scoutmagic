<?php

declare(strict_types=1);

namespace Tests\Modules\Covoiturage;

use PHPUnit\Framework\TestCase;

/**
 * A new table of personal data and a new processing: the module's privacy
 * documentation says so (AGENTS.md § RGPD — documenting what the site
 * processes) — in the same change, or the change is incomplete. The page
 * it was first written in moved to `modules/covoiturage/PRIVACY.md` at
 * IT-05 of the RGPD chantier; the prompt rules it was mirrored in went
 * with those rules (#616).
 */
final class RgpdCoverageTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path));
    }

    public function testThePrivacyDocumentDescribesTheModuleAndItsRetention(): void
    {
        $page = self::read('modules/covoiturage/PRIVACY.md');

        $this->assertStringContainsString('# Covoiturage — protection des données', $page);
        $this->assertStringContainsString('chiffrés en base', $page);
        // #703: the family's phone reaches the driver from the request on,
        // the driver's reaches the family once it is accepted.
        $this->assertStringContainsString('celui de la famille au conducteur **dès la demande**', $page);
        $this->assertStringContainsString('**une fois la demande acceptée**', $page);
        $this->assertStringContainsString('- **Covoiturages** : Un covoiturage est **effacé automatiquement**', $page);
        // The map background both modules use is described once, with camps.
        $this->assertStringContainsString('modules camps, covoiturage et calendrier', self::read('modules/camps/PRIVACY.md'));
        $this->assertStringContainsString('../camps/PRIVACY.md', $page);
    }
}
