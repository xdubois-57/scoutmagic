<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;

/**
 * The weekly host security check (issue #1358) is a new outbound flow:
 * the site now asks php.net, endoflife.date and the NIST's NVD about the
 * versions it runs. AGENTS.md § « RGPD — a new outbound flow is a
 * documentation change » requires the privacy documentation to say so,
 * even with no personal data involved — and to say that part truthfully,
 * without turning these services into processors. It is section 1.7 of
 * `docs/privacy/core.md`, where IT-05 of the RGPD chantier moved the former
 * default notice; the prompt rule that kept the section went with the
 * prompt's per-feature rules (#616).
 */
final class HostSecurityCheckRgpdCoverageTest extends TestCase
{
    private const DOCUMENT = 'docs/privacy/core.md';

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testThePrivacyDocumentNamesTheThreeSourcesAndWhatTheyReceive(): void
    {
        $content = self::read(self::DOCUMENT);
        foreach (['php.net', 'endoflife.date', 'NVD', 'NIST', 'Contrôle de sécurité de l\'hébergement'] as $needle) {
            $this->assertStringContainsString($needle, $content, self::DOCUMENT . ' must name ' . $needle);
        }
    }

    /** No personal data, so not a processor. */
    public function testTheFlowIsDescribedAsCarryingNoPersonalData(): void
    {
        $this->assertMatchesRegularExpression(
            '~### 1\.7\. Contrôle de sécurité de l\'hébergement\s*[^#]*Aucune donnée personnelle[^#]*pas des sous-traitants~u',
            self::read(self::DOCUMENT)
        );
    }
}
