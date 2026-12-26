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
            // Lost once to the word budget below (issue #2094).
            'the categories of a renter\'s data (14.1.d)' => ['Identité, coordonnées, contrat, paiements'],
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
            'rental' => ['rental', [
                'Louer nos locaux',
                'Locations',
                'Le locataire de nos locaux, pour les coordonnées de la personne qui suit sa location.',
            ]],
            'official_documents' => ['official_documents', ['Conserver une fiche santé', 'La fiche santé']],
            'gallery' => ['gallery', [
                'Partager les photos des activités',
                'Photos des activités',
                'D\'autres membres et familles connectés, pour ce qu\'une fonction du site partage avec eux : les '
                    . 'albums photo.',
            ]],
            'groups' => ['groups', ['Messages des groupes de discussion', 'partage avec eux : les groupes de discussion.']],
            'llm_connector' => ['llm_connector', ['une intelligence artificielle']],
            'news' => ['news', [
                'Gérer les inscriptions à un évènement',
                'Le public, pour ce que l\'unité choisit de publier : ses actualités publiques.',
            ]],
            'social' => ['social', ['pour ce que l\'unité choisit de publier : sa page sur les réseaux sociaux.']],
            'covoiturage' => ['covoiturage', ['partage avec eux : le covoiturage.']],
            'trombinoscope' => ['trombinoscope', ['partage avec eux : le trombinoscope du staff.']],
            'calendar' => ['calendar', ['partage avec eux : l\'agenda.']],
            'retro' => ['retro', ['partage avec eux : les rétrospectives.']],
        ];
    }

    // ── The notice read against the register (IT-12) ──────────────────

    /**
     * The words the purposes table uses for each legal basis a declaration
     * may rest on — the notice's own, never LegalBasis::label().
     */
    private const BASIS_WORDING = [
        'legitimate_interest' => 'Intérêt légitime',
        'contract' => ['Exécution du contrat', 'Mesures prises à votre demande'],
        'legal_obligation' => ['Obligation légale', 'obligations comptables'],
        'consent' => 'Votre accord',
        'explicit_consent' => 'Votre consentement explicite',
    ];

    private const MANAGE = 'Gérer l\'unité : membres, sections, présences';
    private const ACCESS = 'Vous donner accès au site';
    private const COMMUNICATE = 'Communiquer avec les familles';
    private const PROTECT = 'Protéger le site';

    /**
     * The purpose line of the notice that covers each declaration, by
     * `module/key` — where its legal basis must be stated. A declaration
     * missing here was never read against the notice: give it the line
     * that covers it, or a new line if none does.
     */
    private const PURPOSE_OF = [
        'core/member_records' => self::MANAGE,
        'core/member_notes' => self::MANAGE,
        'core/member_photos_documents' => self::MANAGE,
        'core/desk_imports' => self::MANAGE,
        'core/user_accounts' => self::ACCESS,
        'core/account_credentials' => self::ACCESS,
        'core/sign_in' => self::ACCESS,
        'core/privacy_policy' => self::ACCESS,
        'core/notifications' => self::COMMUNICATE,
        'core/security' => self::PROTECT,
        'core/backups' => self::PROTECT,
        'core/processing_register' => 'Répondre à vos demandes sur vos données',
        'core/privacy_requests' => 'Répondre à vos demandes sur vos données',
        'attestations/certificate_batches' => self::MANAGE,
        'calendar/unit_agenda' => self::MANAGE,
        'camps/camp_directory' => self::MANAGE,
        'covoiturage/carpools' => self::MANAGE,
        'fees/fee_check' => self::MANAGE,
        'finance/accounts' => 'Percevoir les cotisations et les paiements',
        'finance/receivables' => 'Percevoir les cotisations et les paiements',
        'gallery/activity_photos' => 'Partager les photos des activités dans des espaces réservés',
        'gallery/album_downloads' => 'Partager les photos des activités dans des espaces réservés',
        'groups/group_messages' => self::COMMUNICATE,
        'groups/closed_groups' => self::COMMUNICATE,
        'inbound_mail/inbound_mail' => self::COMMUNICATE,
        'llm_connector/ai_assistance' => self::MANAGE,
        'mass_mail/mailings' => self::COMMUNICATE,
        'mass_mail/mail_merge' => self::COMMUNICATE,
        'mass_mail/unsubscribes' => self::COMMUNICATE,
        'news/articles' => self::COMMUNICATE,
        'news/event_forms' => 'Gérer les inscriptions à un évènement',
        'official_documents/health_sheets' => 'Conserver une fiche santé',
        'official_documents/parental_authorization' => self::MANAGE,
        'presences/attendance' => self::MANAGE,
        'presences/family_absence' => self::MANAGE,
        'registration/registration_requests' => 'Traiter une demande d\'inscription',
        'registration/reenrollments' => self::MANAGE,
        'rental/bookings' => 'Louer nos locaux',
        'rental/asset_managers' => self::MANAGE,
        'rental/ai_assistance' => self::MANAGE,
        'retro/retrospectives' => self::MANAGE,
        'social/social_publications' => 'Publier une photo publiquement',
        'sos_staff/on_call' => self::MANAGE,
        'support_dashboard/support_tickets' => self::PROTECT,
        'test_tools/mail_sandbox' => self::PROTECT,
        'test_tools/mail_sandbox_allowed_recipients' => self::PROTECT,
        'trombinoscope/staff_wall' => self::MANAGE,
        'usage_stats/page_counters' => self::PROTECT,
    ];

    /**
     * Every legal basis the core or a module declares is stated on the
     * purpose line that covers that declaration ({@see PURPOSE_OF}), in its
     * « Base légale » cell, while that module is the only one active: a
     * basis stated on some other line does not count.
     *
     * @return array<string, array{list<string>}>
     */
    public static function eachModuleAlone(): array
    {
        $cases = ['the core alone' => [[]]];
        foreach (self::everyModuleId() as $moduleId) {
            $cases[$moduleId] = [[$moduleId]];
        }

        return $cases;
    }

    /**
     * @param list<string> $enabled
     */
    #[DataProvider('eachModuleAlone')]
    public function testEveryDeclaredLegalBasisIsStatedOnThePurposeLineThatCoversIt(array $enabled): void
    {
        $bases = self::purposeBases($this->notice($enabled, [])->render());

        foreach ($this->declarations($enabled) as $where => $declaration) {
            $this->assertArrayHasKey($where, self::PURPOSE_OF, "{$where} names no purpose line of the notice.");
            $purpose = self::PURPOSE_OF[$where];
            $this->assertArrayHasKey($purpose, $bases, "{$where}: « {$purpose} » is not in the purposes table.");
            foreach ($declaration->legalBases as $basis) {
                $wordings = (array) self::BASIS_WORDING[$basis->value];
                $stated = array_filter($wordings, static fn (string $wording): bool => str_contains($bases[$purpose], $wording));
                $this->assertNotSame([], $stated, "{$where} rests on « {$basis->value} », which « {$purpose} » does not state.");
            }
        }
    }

    /**
     * The purposes table, purpose => its « Base légale » cell.
     *
     * @return array<string, string>
     */
    private static function purposeBases(string $html): array
    {
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>'));
        $bases = [];
        foreach ((new \DOMXPath($dom))->query('//h2[starts-with(., "3. ")]/following-sibling::table[1]/tbody/tr') ?: [] as $row) {
            $cells = $row instanceof \DOMElement ? $row->getElementsByTagName('td') : null;
            if ($cells !== null && $cells->length === 3) {
                $bases[trim((string) $cells->item(0)?->textContent)] = trim((string) $cells->item(2)?->textContent);
            }
        }
        self::assertNotSame([], $bases, 'The purposes table was not found.');

        return $bases;
    }

    /**
     * Who may receive each declared recipient's data, in the notice's
     * section 6 — first matching pattern wins. A recipient none of them
     * matches is one the notice was never read against: classify it, and
     * give the notice its line if it is a new kind.
     */
    private const RECIPIENT_KINDS = [
        // Data the person sees about themselves, or nobody sees.
        '/^(Vous-même|Personne\b|Le membre et sa famille$|La famille de l\'animé)/u' => null,
        '/^Les (membres|personnes à qui|familles connectées|participants)|^D\'autres membres|membres connectés/u'
            => 'D\'autres membres et familles connectés',
        '/public|visiteurs du site/u' => 'Le public, pour ce que l\'unité choisit de publier',
        '/locataire/u' => 'Le locataire de nos locaux',
        '/fournisseur|service d\'envoi|Meta Platforms/u' => 'Nos prestataires techniques',
        '/animateur|[Ss]taff|trésorier|gestionnaire|administrateur|chef d\'unité|mainteneur|adresse choisie/u'
            => 'Les animateurs et le Staff d\'unité, selon leur rôle',
    ];

    /**
     * #1585: « elle propose et une personne décide » is not true of every AI
     * use, so the sentence names the exceptions — those of the active modules
     * only, and none without an AI connector.
     */
    public function testTheAiSentenceNamesTheClassificationsOfTheActiveModulesOnly(): void
    {
        $decisions = fn(array $enabled): string => self::section(
            self::plainText($this->notice($enabled, [])->render()),
            '9. ',
            '10. '
        );

        $this->assertStringNotContainsString('sauf pour', $decisions(['llm_connector']));
        $this->assertStringNotContainsString('intelligence artificielle', $decisions(['finance', 'rental']));

        $all = $decisions(['llm_connector', 'finance', 'rental', 'camps', 'inbound_mail']);
        $this->assertStringContainsString('elle propose et une personne décide, sauf pour', $all);
        $this->assertStringContainsString('réservation de location', $all);
        $this->assertStringContainsString('création d\'un séjour', $all);
        $this->assertStringContainsString('rapprochement d\'un justificatif', $all);
        $this->assertStringContainsString('classement d\'un mouvement bancaire', $all);

        $this->assertStringNotContainsString('refuser seule de publier', $all);
        $moderated = $decisions(['llm_connector', 'groups', 'retro']);
        $this->assertStringContainsString('Dans les rétrospectives, elle refuse un commentaire', $moderated);
        $this->assertStringContainsString('refuser seule de publier', $moderated);
        $this->assertStringNotContainsString('refuser seule de publier', $decisions(['groups']));

        $financeOnly = $decisions(['llm_connector', 'finance']);
        $this->assertStringContainsString('rapprochement d\'un justificatif', $financeOnly);
        $this->assertStringContainsString('classement d\'un mouvement bancaire', $financeOnly);
        $this->assertStringNotContainsString('membre du staff vérifié', $financeOnly);
        $this->assertStringContainsString('membre du staff vérifié', $all);
        $this->assertStringNotContainsString('réservation de location', $financeOnly);
        $this->assertStringNotContainsString('création d\'un séjour', $financeOnly);
    }

    /**
     * @param list<string> $enabled
     */
    #[DataProvider('eachModuleAlone')]
    public function testEveryDeclaredRecipientIsAmongTheNoticesRecipients(array $enabled): void
    {
        $recipients = self::section(self::plainText($this->notice($enabled, [])->render()), '6. ', '7. ');

        foreach ($this->declarations($enabled) as $where => $declaration) {
            foreach ($declaration->recipients as $recipient) {
                $kind = false;
                foreach (self::RECIPIENT_KINDS as $pattern => $line) {
                    if (preg_match($pattern, $recipient) === 1) {
                        $kind = $line;
                        break;
                    }
                }
                $this->assertNotFalse($kind, "{$where}: « {$recipient} » is no kind of recipient the notice knows.");
                if ($kind !== null) {
                    $this->assertStringContainsString($kind, $recipients, "{$where}: « {$recipient} » is not covered.");
                }
            }
        }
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

    /**
     * The declarations of the core and of the enabled modules, by
     * `module/key`.
     *
     * @param list<string> $enabledModuleIds
     * @return array<string, \Core\Privacy\ProcessingDeclaration>
     */
    private function declarations(array $enabledModuleIds): array
    {
        $overview = $this->orchestrator($enabledModuleIds)->processings();
        $this->assertTrue($overview->isComplete(), 'A declaration provider failed: its declarations would go unread.');
        $declarations = [];
        foreach ($overview->modules as $module) {
            foreach ($module->declarations as $declaration) {
                $declarations[$module->moduleId . '/' . $declaration->key] = $declaration;
            }
        }
        $this->assertNotSame([], $declarations);

        return $declarations;
    }

    /** The plain text of the notice from the heading starting with $from to the one starting with $to. */
    private static function section(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        self::assertNotFalse($start);
        $end = strpos($text, $to, $start);
        self::assertNotFalse($end);

        return substr($text, $start, $end - $start);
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
