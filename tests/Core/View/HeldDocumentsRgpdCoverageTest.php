<?php

declare(strict_types=1);

namespace Tests\Core\View;

use Core\File\Held\HeldDocumentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The documents the installed application puts aside (issue #502) are
 * personal data kept for a while — a health sheet, a parental
 * authorisation — so the core's privacy documentation
 * (`docs/privacy/core.md`, where IT-05 of the RGPD chantier moved the
 * former default notice) says so, and says for how long (AGENTS.md § RGPD
 * — documenting what the site processes). The generation prompt that
 * repeated it no longer carries per-feature rules (#616).
 *
 * The durations are pinned to the constants that apply them: a lifetime
 * changed in HeldDocumentService without the documentation is a
 * documentation that lies.
 */
final class HeldDocumentsRgpdCoverageTest extends TestCase
{
    private const NOTICE = 'docs/privacy/core.md';

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function factProvider(): array
    {
        return [
            'it exists, and where' => [['application installée']],
            'it is encrypted at rest' => [['chiffré au repos']],
            'the browser address works once, for five minutes' => [['cinq minutes']],
            'it is gone within the hour and a half, opened or not' => [['une heure et demie']],
        ];
    }

    /**
     * @param list<string> $needles
     */
    #[DataProvider('factProvider')]
    public function testThePrivacyDocumentCarriesTheFact(array $needles): void
    {
        $content = self::read(self::NOTICE);
        foreach ($needles as $needle) {
            $this->assertStringContainsStringIgnoringCase(
                $needle,
                $content,
                self::NOTICE . ' no longer says this about the documents the installed application puts aside.'
            );
        }
    }

    /**
     * « cinq minutes » and « une heure et demie » are what the code does:
     * the browser key's lifetime, and the document's lifetime plus the
     * hourly purge that deletes it.
     */
    public function testTheDurationsWrittenAreTheOnesApplied(): void
    {
        $this->assertSame(5, HeldDocumentService::BROWSER_LIFETIME_MINUTES, 'Update « cinq minutes » in docs/privacy/core.md.');
        $this->assertSame(
            90,
            HeldDocumentService::LIFETIME_MINUTES + 60,
            'The lifetime plus the hourly purge is no longer « une heure et demie »: update docs/privacy/core.md.'
        );
    }
}
