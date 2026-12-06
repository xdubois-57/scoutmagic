<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Notice;

use Core\Config\SettingService;
use Core\Module\SubProcessorView;
use Core\Privacy\Notice\PrivacyNotice;
use Core\Privacy\PrivacyOrchestrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Privacy\BuildsPrivacyOrchestrator;

/**
 * The short privacy notice (chantier RGPD, IT-05): what it must say, what
 * it must leave out, and how long it may grow.
 */
final class PrivacyNoticeTest extends TestCase
{
    use BuildsPrivacyOrchestrator;

    /** @var array<string, string> */
    private array $settings = [];

    /**
     * The guard against the notice swelling back into the 30 000-word page
     * it replaced: every module active, every kind of sub-processor
     * engaged, a delegate designated, notifications on.
     */
    public function testTheNoticeStaysUnder1500WordsWithEveryModuleActive(): void
    {
        $text = self::plainText($this->notice(self::everyModuleId(), self::everyKindOfProcessor(), 'Jeanne Dupont, '
            . 'rue de la Loi 1, 1000 Bruxelles, dpo@example.be')->render());

        $words = count(preg_split('/\s+/u', trim($text)) ?: []);

        $this->assertLessThan(1500, $words, "The notice has {$words} words.");
    }

    /**
     * One mention of the articles 13 and 14 table each, with every module
     * active — read in the rendered text, never in the code that writes it.
     *
     * @return array<string, array{string}>
     */
    public static function mandatoryMentions(): array
    {
        return [
            'the controller (13.1.a)' => ['L\'unité scoute Unité Saint-Test, affiliée à la fédération Les Scouts ASBL '
                . 'et représentée par son Staff d\'unité, est responsable du traitement'],
            'the contact (13.1.a)' => ['Pour toute question ou pour exercer vos droits : contact@unite.be'],
            'the purposes (13.1.c)' => ['Pourquoi nous les utilisons'],
            'the legal bases (13.1.c)' => ['Base légale'],
            'the legitimate interest pursued (13.1.d)' => ['Intérêt légitime de l\'unité à organiser ses activités'],
            'the categories of data (14.1.d)' => ['Identité, coordonnées, date de naissance, section, fonction'],
            'the recipients (13.1.e)' => ['Qui reçoit vos données'],
            'the transfers (13.1.f)' => ['Hors de l\'Union européenne'],
            'the retention periods (13.2.a)' => ['Combien de temps'],
            'the right of access, rectification, erasure (13.2.b)' => ['obtenir une copie de vos données, les faire '
                . 'corriger ou effacer'],
            'the rights to restriction, objection, portability (13.2.b)' => ['en limiter l\'usage ou vous y opposer, '
                . 'les recevoir dans un format réutilisable'],
            'the withdrawal of consent (13.2.c)' => ['retirer un consentement que vous avez donné'],
            'the complaint to the authority (13.2.d)' => ['introduire une réclamation auprès de l\'Autorité de '
                . 'protection des données, rue de la Presse 35, 1000 Bruxelles'],
            'what is required (13.2.e)' => ['L\'identité et les coordonnées sont nécessaires pour inscrire un membre'],
            'automated decisions (13.2.f)' => ['Décisions automatisées'],
            'the source of the data (14.2.f)' => ['De Desk, la plateforme de la fédération'],
            'the response time (12.3)' => ['Nous répondons dans un délai d\'un mois, qui peut être prolongé de deux '
                . 'mois'],
            'a personal data breach (33)' => ['dans les 72 heures après en avoir pris connaissance'],
        ];
    }

    #[DataProvider('mandatoryMentions')]
    public function testTheNoticeCarriesEveryMandatoryMention(string $mention): void
    {
        $text = self::plainText($this->notice(self::everyModuleId(), self::everyKindOfProcessor())->render());

        $this->assertStringContainsString($mention, $text);
    }

    public function testTheDelegateIsNamedOnlyWhenTheUnitDesignatedOne(): void
    {
        $without = self::plainText($this->notice([], [])->render());
        $with = self::plainText($this->notice([], [], 'Jeanne Dupont, dpo@example.be')->render());

        $this->assertStringNotContainsString('Délégué à la protection des données', $without);
        $this->assertStringContainsString('Délégué à la protection des données : Jeanne Dupont, dpo@example.be', $with);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function moduleLines(): array
    {
        return [
            'registration' => ['registration', [
                'Traiter une demande d\'inscription',
                'Demande d\'inscription',
                'accepter automatiquement une demande d\'inscription',
            ]],
            'finance' => ['finance', ['Percevoir les cotisations et les paiements', 'Comptes et justificatifs']],
            'rental' => ['rental', ['Louer nos locaux', 'Locations']],
            'official_documents' => ['official_documents', ['Conserver une fiche santé', 'La fiche santé']],
            'gallery' => ['gallery', ['Partager les photos des activités', 'Photos des activités']],
            'groups' => ['groups', ['Messages des groupes de discussion']],
            'llm_connector' => ['llm_connector', ['une intelligence artificielle']],
        ];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('moduleLines')]
    public function testALineProperToAModuleAppearsOnlyWhileItIsActive(string $moduleId, array $lines): void
    {
        $inactive = self::plainText($this->notice([], [])->render());
        $active = self::plainText($this->notice([$moduleId], [])->render());

        foreach ($lines as $line) {
            $this->assertStringNotContainsString($line, $inactive, "{$moduleId} is inactive.");
            $this->assertStringContainsString($line, $active, "{$moduleId} is active.");
        }
    }

    public function testWithNoModuleTheNoticeSaysNoDecisionIsAutomated(): void
    {
        $text = self::plainText($this->notice([], [])->render());

        $this->assertStringContainsString('Le site ne prend aucune décision automatisée vous concernant.', $text);
    }

    // ── Transfers outside Europe ────────────────────────────────────────

    public function testWithEveryProcessorInEuropeTheParagraphSaysSoAndNamesNoTransfer(): void
    {
        $text = self::plainText($this->notice([], [
            self::processor('Hetzner Object Storage (Allemagne/Finlande, UE)', false),
            self::processor('L\'hébergeur du site', false),
        ], '', false)->render());

        $this->assertStringContainsString(
            'Nos prestataires traitent vos données dans l\'Espace économique européen.',
            $text
        );
        $this->assertStringNotContainsString('hors de l\'Espace économique européen', $text);
        $this->assertStringNotContainsString('clauses contractuelles types', $text);
    }

    public function testAProcessorOutsideEuropeIsNamedWithTheSafeguards(): void
    {
        $text = self::plainText($this->notice([], [
            self::processor('L\'hébergeur du site', false),
            self::processor('Anthropic (États-Unis, hors UE)', true),
        ])->render());

        $this->assertStringContainsString(
            'Certaines données peuvent être traitées hors de l\'Espace économique européen par : Anthropic '
                . '(États-Unis, hors UE).',
            $text
        );
        $this->assertStringContainsString('clauses contractuelles types de la Commission européenne', $text);
        $this->assertStringContainsString('Vous pouvez en demander une copie', $text);
        $this->assertStringNotContainsString('Nos prestataires traitent vos données dans l\'Espace', $text);
        $this->assertStringNotContainsString('hébergeur du site.', $text);
    }

    /**
     * The sentence on the browser's push service appears only with
     * notifications on, and the first variant never says « aucun
     * transfert » — it would contradict that sentence.
     */
    public function testThePushSentenceFollowsTheNotificationsAndNeverContradictsTheFirstVariant(): void
    {
        $eea = [self::processor('L\'hébergeur du site', false)];
        $withPush = self::plainText($this->notice([], $eea, '', true)->render());
        $withoutPush = self::plainText($this->notice([], $eea, '', false)->render());

        $this->assertStringContainsString('par le service de votre navigateur (Google, Apple ou Mozilla)', $withPush);
        $this->assertStringNotContainsString('service de votre navigateur', $withoutPush);
        foreach ([$withPush, $withoutPush] as $text) {
            $this->assertStringNotContainsStringIgnoringCase('aucun transfert', $text);
        }
    }

    public function testEverySubProcessorIsListedAmongTheRecipients(): void
    {
        $text = self::plainText($this->notice([], [
            self::processor('L\'hébergeur du site', false),
            self::processor('Relais d\'envoi smtp.example.org', true),
        ])->render());

        $this->assertStringContainsString('L\'hébergeur du site — Un usage', $text);
        $this->assertStringContainsString('Relais d\'envoi smtp.example.org — Un usage', $text);
    }

    // ── Durations ───────────────────────────────────────────────────────

    /**
     * Every duration the notice prints is a declaration's, through the
     * orchestrator that reads its setting — none is written in the notice.
     */
    public function testEveryDisplayedDurationComesFromADeclaration(): void
    {
        $orchestrator = $this->orchestrator(self::everyModuleId());
        $declared = [];
        foreach ($orchestrator->processings()->modules as $module) {
            foreach ($module->declarations as $declaration) {
                $declared[] = $orchestrator->retentionText($module->moduleId, $declaration);
            }
        }

        $rows = self::retentionRows($this->notice(self::everyModuleId(), [])->render());

        $this->assertCount(count(PrivacyNotice::RETENTION_ROWS), $rows, 'Every module is active.');
        foreach ($rows as $label => $duration) {
            $this->assertContains($duration, $declared, "{$label}: « {$duration} » is no declaration's duration.");
        }
    }

    public function testADurationFollowsTheSettingThatCarriesIt(): void
    {
        $before = self::retentionRows($this->notice([], [])->render());
        $this->settings['privacy_former_member_retention_years'] = '7';
        $after = self::retentionRows($this->notice([], [])->render());

        $this->assertStringContainsString('puis 5 ans après', $before['Fiche d\'un membre']);
        $this->assertStringContainsString('puis 7 ans après', $after['Fiche d\'un membre']);
        $this->assertStringContainsString('sinon 7 ans après la dernière connexion', $after['Compte']);
    }

    // ── The link to the documentation ───────────────────────────────────

    public function testTheLinkTargetsTheInstalledVersionsTag(): void
    {
        $html = $this->notice([], [], '', true, '1.2.0')->render();

        $this->assertStringContainsString(
            'href="https://github.com/xdubois-57/scoutmagic/blob/v1.2.0/docs/privacy/README.md"',
            $html
        );
        $this->assertStringContainsString('tous modules confondus', self::plainText($html));
    }

    /**
     * A development build has no tag, and `/api/version` hides its commit
     * on purpose (#1271): the link targets the main branch and never
     * carries the commit. Nor does an unknown version invent a tag.
     *
     * @return array<string, array{string}>
     */
    public static function versionsWithoutATag(): array
    {
        return [
            'a development build' => ['dev-1a2b3c4d5e6f'],
            'an unknown version' => ['0.0.0'],
            'a branch build' => ['1.3.0-rc1'],
        ];
    }

    #[DataProvider('versionsWithoutATag')]
    public function testWithoutATagTheLinkTargetsTheMainBranchAndNeverTheCommit(string $version): void
    {
        $html = $this->notice([], [], '', true, $version)->render();

        $this->assertStringContainsString(
            'href="https://github.com/xdubois-57/scoutmagic/blob/main/docs/privacy/README.md"',
            $html
        );
        $this->assertStringNotContainsString('1a2b3c4d5e6f', $html);
    }

    /**
     * The date is the archived version's (chantier RGPD, IT-06): the notice
     * carries the placeholder, never a date of its own, and says — now that
     * it is true — that the earlier versions stay readable at /rgpd/{version}.
     */
    public function testTheNoticeKeepsThePublicationDatePlaceholderAndTheArchiveSentence(): void
    {
        $html = $this->notice([], [])->render();

        $this->assertStringContainsString(PrivacyNotice::LAST_UPDATED_PLACEHOLDER, $html);
        $this->assertStringContainsString(
            'Les versions précédentes restent consultables tant qu\'elles sont conservées.',
            self::plainText($html)
        );
        $this->assertDoesNotMatchRegularExpression('#\d{2}/\d{2}/\d{4}#', $html, 'No date of its own.');
    }

    /**
     * Nothing in the notice varies from one rendering to the next — no
     * date, no token: PrivacyPolicyService archives the text on read, and
     * a text that changed with every request would make a version each time.
     */
    public function testTwoRenderingsAreIdentical(): void
    {
        $this->assertSame(
            $this->notice(self::everyModuleId(), self::everyKindOfProcessor())->render(),
            $this->notice(self::everyModuleId(), self::everyKindOfProcessor())->render()
        );
    }

    /**
     * The notice is read by families: an internal module identifier
     * (`official_documents`, `llm_connector`…) must never leak into it. The
     * module names a reader sees are the declared French ones.
     */
    public function testNoInternalModuleIdentifierReachesTheReader(): void
    {
        $text = self::plainText($this->notice(self::everyModuleId(), self::everyKindOfProcessor())->render());

        foreach (self::everyModuleId() as $moduleId) {
            if (!str_contains($moduleId, '_')) {
                continue;
            }
            $this->assertStringNotContainsString($moduleId, $text, "Module id {$moduleId} reached the notice.");
        }
    }

    public function testEverythingTheSiteHandsInIsEscaped(): void
    {
        $this->settings = [];
        $html = (new PrivacyNotice(
            'Unité <script>alert(1)</script>',
            'contact@unite.be',
            '<b>DPO</b>',
            $this->orchestrator([])->processings(),
            fn($moduleId, $declaration): string => $declaration->retention->describe(),
            [self::processor('Hôte <img src=x>', true)],
            true,
            '1.2.0'
        ))->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>DPO</b>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('Unité &lt;script&gt;', $html);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * @param list<string> $enabledModuleIds
     * @param list<SubProcessorView> $processors
     */
    private function notice(
        array $enabledModuleIds,
        array $processors,
        string $dpo = '',
        bool $push = true,
        string $version = '1.2.0'
    ): PrivacyNotice {
        $orchestrator = $this->orchestrator($enabledModuleIds);

        return new PrivacyNotice(
            'Unité Saint-Test',
            'contact@unite.be',
            $dpo,
            $orchestrator->processings(),
            $orchestrator->retentionText(...),
            $processors,
            $push,
            $version
        );
    }

    /**
     * @param list<string> $enabledModuleIds
     */
    private function orchestrator(array $enabledModuleIds): PrivacyOrchestrator
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn(string $key): ?string => $this->settings[$key] ?? null
        );

        return self::privacyOrchestrator($settings, $enabledModuleIds);
    }

    private static function processor(string $name, bool $outside): SubProcessorView
    {
        return new SubProcessorView(SubProcessorView::CATEGORY_HOSTING, $name, 'Un usage', null, $outside);
    }

    /**
     * @return list<SubProcessorView>
     */
    private static function everyKindOfProcessor(): array
    {
        return [
            self::processor('L\'hébergeur du site', false),
            self::processor('Relais d\'envoi smtp-relay.brevo.com', false),
            self::processor('Google Drive — Google Ireland Limited (transferts hors UE possibles)', true),
            self::processor('Anthropic (États-Unis, hors UE)', true),
            self::processor('Cloudflare R2 (réseau mondial, région selon configuration du bucket : auto)', true),
            self::processor('Meta Platforms Ireland Limited (Irlande, UE ; transferts possibles vers Meta Platforms, '
                . 'Inc., États-Unis)', true),
            self::processor('OVH Télécom (France, UE)', false),
            self::processor('GitHub, Inc. (États-Unis, hors UE) et Anthropic, PBC (États-Unis, hors UE), fournisseur '
                . 'd\'IA du triage automatique des signalements', true),
        ];
    }

    /**
     * The retention table, label => duration.
     *
     * @return array<string, string>
     */
    private static function retentionRows(string $html): array
    {
        $section = substr($html, (int) strpos($html, '8. Combien de temps'));
        $section = substr($section, 0, (int) strpos($section, '</table>'));
        preg_match_all('#<tr><td>(.*?)</td><td>(.*?)</td></tr>#su', $section, $matches, PREG_SET_ORDER);
        $rows = [];
        foreach ($matches as $match) {
            $rows[html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5)] = html_entity_decode(
                $match[2],
                ENT_QUOTES | ENT_HTML5
            );
        }

        return $rows;
    }

    private static function plainText(string $html): string
    {
        $spaced = (string) preg_replace('#<(/?)(p|li|h2|td|th|tr)\b[^>]*>#', ' <$1$2> ', $html);
        $text = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
