<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;

/**
 * The daily report carries the unit's Desk vocabulary, and the privacy
 * notice has to say so (issue #356).
 *
 * This is the failure mode AGENTS.md § RGPD names: not a missing feature,
 * but a **false statement to a reader**. The notice listed exactly what
 * leaves the installation — « uniquement des compteurs […] et des
 * informations techniques sur le logiciel et l'hébergement » — and
 * federal labels are neither. The omission predates this chantier, which
 * added the branches and the unresolved list to a flow that already
 * carried functions and fee categories.
 *
 * Written where the report is described: the core's privacy
 * documentation (`docs/privacy/core.md`), where IT-05 of the RGPD chantier
 * moved the former default notice. The prompt that regenerated a tailored
 * page no longer carries this paragraph — it starts from the short notice
 * (#616) — so the assertions on it went with it.
 *
 * Deliberately about the words, like
 * `Tests\Core\View\MergeNotificationRgpdCoverageTest`.
 */
final class DeskVocabularyRgpdCoverageTest extends TestCase
{
    private static function read(string $path): string
    {
        $contents = @file_get_contents(dirname(__DIR__, 3) . '/' . $path);

        self::assertIsString($contents, $path . ' must be readable');

        return $contents;
    }

    private const DOCUMENT = 'docs/privacy/core.md';

    public function testThePrivacyDocumentSaysTheFederalLabelsTravel(): void
    {
        $notice = self::read(self::DOCUMENT);

        $this->assertStringContainsString('vocabulaire Desk', $notice);
        $this->assertStringContainsString(
            "n'est transmis",
            $notice,
            'the documentation must say what is NOT sent as plainly as what is'
        );
        $this->assertStringContainsString('jamais une donnée de personne', $notice);
    }

    /**
     * The one that would be read as a mistake if it were missing: a
     * section's name is the unit's own word and identifies it, so the
     * documentation says outright that it never travels.
     */
    public function testThePrivacyDocumentSaysASectionNameNeverTravels(): void
    {
        $this->assertStringContainsString(
            'nom de section',
            self::read(self::DOCUMENT),
            self::DOCUMENT . ' no longer states that a section name is never transmitted.'
        );
    }

    /**
     * And the claim the report must never make about itself. Checked here
     * because the same paragraph describes more content than it used to,
     * and « anonyme » is the word a well-meaning rewrite reaches for when a
     * paragraph grows.
     */
    public function testTheReportIsStillNeverDescribedAsAnonymous(): void
    {
        $this->assertStringContainsString(
            "n'est pas anonyme",
            self::read(self::DOCUMENT),
            'the report carries the site address; calling it anonymous would be false'
        );
    }
}
