<?php

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The personal signature an account may keep (issue #926) is personal data
 * held without limit until its owner removes it, so the core's privacy
 * documentation (`docs/privacy/core.md`, where IT-05 of the RGPD chantier
 * moved the former default notice) says what is kept, on what basis, and
 * when it goes (AGENTS.md § RGPD — documenting what the site processes;
 * ticket §6c). The short notice names it among what is optional. The
 * prompt's rule 37, which repeated it, went with the prompt's per-feature
 * rules (#616).
 */
final class PersonalSignatureRgpdCoverageTest extends TestCase
{
    private const NOTICE = 'docs/privacy/core.md';

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /**
     * Only the text that speaks of the personal signature, so a fact found
     * elsewhere in the document — « consentement » is in many paragraphs —
     * cannot stand in for it: the list items that name it, one line each.
     */
    private static function disclosure(string $path): string
    {
        preg_match_all('/^- \*\*Signature personnelle\*\*.*$/mu', self::read($path), $items);

        return (string) preg_replace('/\s+/', ' ', implode(' ', $items[0]));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function factProvider(): array
    {
        return [
            'it exists, by that name' => [['Signature personnelle']],
            'the image only, never the stroke' => [['image', 'vitesse, pression, ordre des traits', 'biométrique']],
            'it is encrypted at rest' => [['chiffrée au repos']],
            'its owner alone, no administrator' => [["ne peut la lire ni l'apposer"]],
            'never applied without a confirmation per document' => [['confirmation explicite']],
            'its legal basis is consent' => [['consentement']],
            'erased at deactivation and with the account' => [['compte est désactivé', 'avec votre compte|avec le compte']],
            'a signed document follows its module\'s retention' => [['durée de conservation du module']],
        ];
    }

    /**
     * @param list<string> $needles
     */
    #[DataProvider('factProvider')]
    public function testTheDocumentCarriesTheFact(array $needles): void
    {
        $content = self::disclosure(self::NOTICE);
        foreach ($needles as $needle) {
            // A needle may name alternatives, separated by « | ».
            $found = array_filter(
                explode('|', $needle),
                static fn (string $one): bool => mb_stripos($content, $one) !== false
            );
            $this->assertNotSame(
                [],
                $found,
                self::NOTICE . ' no longer says « ' . $needle . ' » about the personal signature.'
            );
        }
    }

    /** Both sections the rule names carry it: what is collected (2.1) and how long it is kept (3.1). */
    public function testTheNoticeDescribesItInBothSections(): void
    {
        $notice = self::read(self::NOTICE);
        $collected = (string) strstr((string) strstr($notice, '### 2.1.'), '### 2.2.', true);
        $retained = (string) strstr((string) strstr($notice, '### 3.1.'), '### 3.2.', true);

        $this->assertStringContainsString('Signature personnelle', $collected);
        $this->assertStringContainsString('Signature personnelle', $retained);
    }
}
