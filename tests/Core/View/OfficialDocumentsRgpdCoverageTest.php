<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use Modules\OfficialDocuments\Service\MemberDocumentsSummaryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the site tells a family about the official documents it pre-fills
 * for them.
 *
 * AGENTS.md § RGPD — documenting what the site processes is blunt about
 * it — « A PR that adds personal data processing without updating its
 * declaration […] is incomplete » — and this module writes a member's legal name, their
 * section responsable's name and postal address, and the signing parent's
 * own name onto a document. So the facts have to be in the module's privacy
 * documentation, `modules/official_documents/PRIVACY.md` — where IT-05 of
 * the RGPD chantier moved the section of the former default notice — and
 * the health sheet's purpose, legal basis and duration in the short notice
 * (Tests\Core\Privacy\Notice\PrivacyNoticeTest). The prompt's rule 33bis,
 * which repeated the section, went with the prompt's per-module rules
 * (#616), and its assertions with it.
 *
 * **Deliberately about the words.** What a family reads is not enforced by
 * a unit test of a service; it is enforced by the sentence being there and
 * being true. What is mechanical — and what this catches — is the sentence
 * deleted in a refactor, or the one a later iteration quietly made false.
 * Three of the four facts below are promises the module's own design makes
 * (§44.1), so the day one stops holding, this test is where the notice and
 * the code are forced back into agreement.
 */
final class OfficialDocumentsRgpdCoverageTest extends TestCase
{
    private const NOTICE = 'modules/official_documents/PRIVACY.md';

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /**
     * Only the section that describes what the module processes — not the
     * file's introduction, which names the module's id and its declaration,
     * nor the sections on durations and providers.
     *
     * What this pins is that the sentence is in the section a reader
     * looking for THIS module would land on.
     */
    private static function officialDocumentsSectionOf(string $path): string
    {
        $content = self::read($path);

        $from = strpos($content, '## Ce que le module traite');
        self::assertNotFalse($from, $path . ' — the « Documents officiels » section is gone.');

        $to = strpos($content, "\n## ", $from + 1);
        $to = $to === false ? strlen($content) : $to;

        // Whitespace collapsed: where a paragraph happens to break is not
        // one of the facts this test is about.
        return (string) preg_replace('/\s+/u', ' ', substr($content, $from, $to - $from));
    }

    /**
     * The facts a family reads.
     *
     * @return array<string, array{string}>
     */
    public static function factProvider(): array
    {
        return [
            'only the signed paper counts' => ['signée'],
            'nothing the parent types is stored' => ['enregistré'],
            'no staff view, no chief bypass' => ['chef d\'unité'],
            'no sub-processor and no AI call' => ['aucun sous-traitant'],
        ];
    }

    #[DataProvider('factProvider')]
    public function testTheDocumentCarriesTheFact(string $needle): void
    {
        $this->assertStringContainsStringIgnoringCase(
            $needle,
            self::officialDocumentsSectionOf(self::NOTICE),
            self::NOTICE . ' no longer says this about official documents, so a family reading it would know '
            . 'less than what actually happens to its data.'
        );
    }

    /**
     * The document exists at all, under the name the module carries in the
     * interface.
     */
    public function testTheDocumentIsTitledWithTheModulesName(): void
    {
        $this->assertStringStartsWith('# Documents officiels — protection des données', self::read(self::NOTICE));
    }

    /**
     * The one sentence that must never migrate onto the PDF, said on the
     * web page and in the notice alike. If the module's own wording and the
     * privacy notice ever disagree about it, one of them is wrong.
     */
    public function testTheNoticeAndTheModuleAgreeThatAnUnsignedDocumentIsWorthless(): void
    {
        $this->assertStringContainsString('signé', MemberDocumentsSummaryService::WARNING);
        $this->assertStringContainsString(
            'Seule la version signée sur papier a une valeur',
            self::officialDocumentsSectionOf(self::NOTICE)
        );
    }

    /**
     * The authorization keeps nothing, and the notice must keep saying so:
     * no stored answers, no stored PDF.
     *
     * The wording is deliberately narrow — « sur l'autorisation parentale »
     * — because it stopped being true of the module as a whole the day the
     * health sheet got a table. This test is what forced that sentence to
     * be corrected rather than left standing as a promise the site no
     * longer keeps.
     */
    public function testTheNoticeStillSaysTheAuthorizationKeepsNothing(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsString('sans jamais toucher le disque', $section);
        $this->assertStringContainsString(
            'Rien de ce que le parent tape sur l\'autorisation parentale n\'est enregistré',
            $section
        );
    }

    /**
     * **The retention rule.**
     *
     * A privacy notice that says data is kept and never says for how long
     * is missing the one fact a family asks about first, and art. 5.1.e is
     * about exactly that. It also has to say what restarts the clock —
     * printing counts — because a family that only ever prints would
     * otherwise read this as « erased in eighteen months whatever I do ».
     */
    public function testTheNoticeSaysHowLongTheHealthSheetIsKeptAndWhatRestartsTheClock(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsString('dix-huit mois', $section);
        // The clock restarts on a print, not only on an edit.
        $this->assertStringContainsStringIgnoringCase('imprime', $section);
        // And it is the unit's setting, not a constant of the software.
        $this->assertStringContainsString('réglage', $section);
    }

    /**
     * And that the erasure is silent, which is a promise about what the
     * site will NOT do: no warning e-mail about a child's medical record.
     */
    public function testTheDocumentSaysTheErasureIsSilentAndFinal(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsString('silencieux', $section);
        $this->assertStringContainsStringIgnoringCase('avertissement préalable', $section);
    }

    /**
     * The purge writes the member id and nothing else — the same rule as
     * the « Tout effacer » button, and the notice must not describe one
     * without the other.
     */
    public function testTheNoticeSaysThePurgeIsJournalledWithoutItsContent(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsString('jamais le contenu effacé', $section);
        $this->assertStringContainsString('identifiant du membre', $section);
    }

    /**
     * And the health sheet, which IS kept, must say so in the same breath.
     *
     * A privacy notice that described only the half keeping nothing would
     * be worse than one saying nothing at all: a family would read it and
     * conclude the site holds no health data about their child.
     */
    public function testTheNoticeSaysTheHealthSheetIsKeptAndHow(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsString('La fiche santé, elle, est conservée', $section);
        $this->assertStringContainsString('chiffrées au repos', $section);
        // The two things a family most needs to know about data they
        // cannot see: nobody at the unit reads it, and they can destroy it.
        $this->assertStringContainsString('tout effacer', $section);
        $this->assertStringContainsStringIgnoringCase(
            'aucun animateur, aucun chef d\'unité et aucun administrateur',
            $section
        );
    }

    /**
     * **The legal basis of the health sheet is consent** (issue #1671):
     * health data is a special category (GDPR art. 9), which a legitimate
     * interest — an art. 6 basis — does not lift. The documentation names
     * the explicit consent as the basis, says it is withdrawn at any time by
     * « Tout effacer », and no longer offers a legitimate interest for
     * keeping the sheet; the short notice says « Votre consentement
     * explicite » (Core\Privacy\Notice\PrivacyNotice).
     */
    public function testTheDocumentRestsTheHealthSheetOnExplicitConsent(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsStringIgnoringCase('consentement explicite', $section);
        $this->assertStringContainsString('« Tout effacer »', $section);
        $this->assertMatchesRegularExpression('/retir/u', $section);
    }

    public function testTheNoticeNamesTheArticleAndNoLongerBasesTheStorageOnALegitimateInterest(): void
    {
        $section = self::officialDocumentsSectionOf(self::NOTICE);

        $this->assertStringContainsString('article 9, paragraphe 2, point a', $section);
        $this->assertStringContainsString(
            'Consentement explicite (article 9, paragraphe 2, point a, du RGPD) pour la conservation de la fiche santé',
            $section
        );
        // The legitimate interest survives only for the authorization, which stores nothing.
        $this->assertStringContainsString(
            'pour le seul pré-remplissage de l\'autorisation parentale, qui ne conserve aucune donnée',
            $section
        );
        // Read what a family reads, not the markup around it.
        // Every sentence that names a legitimate interest must be about the
        // authorization, which stores nothing — whatever its wording, and
        // never about keeping the health sheet.
        $text = (string) preg_replace('/\s+/u', ' ', strip_tags($section));
        $this->assertSame(1, preg_match_all('/[^.]*intérêt légitime[^.]*\./iu', $text, $sentences));
        foreach ($sentences[0] as $sentence) {
            $this->assertStringContainsString('autorisation parentale', $sentence);
            $this->assertStringNotContainsString('fiche santé', $sentence);
        }
        // The sheets that predate the box are disclosed, not left implied.
        $this->assertStringContainsString('enregistrées avant l\'introduction de cette case', $section);
        $this->assertStringContainsString('jamais cochée d\'avance', $section);
        $this->assertStringContainsString('rien n\'est enregistré', $section);
    }
}
