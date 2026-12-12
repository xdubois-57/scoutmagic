<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Mail\SenderNameCoherence;
use PHPUnit\Framework\TestCase;

/**
 * The sender's name next to the subject's `[short_name]` (issue #1765):
 * a warning when they plainly name two units, silence otherwise.
 */
final class SenderNameCoherenceTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function pairs(): array
    {
        return [
            'the case the issue reports' => ['Unité du Petit Ry', '25SV', false],
            'unrelated names' => ['Unité Saint-Exemple', 'Baladins', false],
            'the tag inside the name' => ['Unité Saint-Exemple', 'Saint-Exemple', true],
            'accents and case' => ['Unité Saint-Géry', 'SAINT GERY', true],
            'every initial' => ['Unité Saint-Exemple', 'USE', true],
            'initials without small words' => ['Unité du Petit Ry', 'UPR', true],
            'initials without the kind of group' => ['Unité du Petit Ry', 'PR', true],
            'an apostrophe stays a separator' => ["Unité de l'Étoile", 'Étoile', true],
            'a tag straddling two words is not in the name' => ['Unité du Petit Ry', 'TED', false],
            'part of a word is not the name' => ['Unité Saint-Exemple', 'XEMP', false],
            'one whole word' => ['Unité du Petit Ry', 'Petit', true],
            'no tag' => ['Unité du Petit Ry', '', true],
            'no name' => ['', '25SV', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pairs')]
    public function testCoherence(string $fromName, string $shortName, bool $expected): void
    {
        $this->assertSame($expected, SenderNameCoherence::isCoherent($fromName, $shortName));
    }
}
