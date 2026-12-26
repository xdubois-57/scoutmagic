<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Notice;

use Core\ExternalSource\ExternalSources;
use Core\Module\SubProcessorView;
use Core\Privacy\ProcessingDeclaration;
use Core\Privacy\ProcessingOverview;
use Core\Privacy\PrivacyProviderRegistry;

/**
 * The short privacy notice the `/rgpd` page publishes by default (chantier
 * RGPD, IT-05) — the articles 13 and 14 information, filled in by the site.
 *
 * **Nothing in it is copied.** The unit's name and contact come from the
 * settings, the active modules and the durations from the processing
 * declarations (each duration through the setting that carries it), the
 * sub-processors from those the site really engages. A line proper to a
 * module appears only when that module is active, and the paragraph on
 * transfers outside Europe is deduced from the list of sub-processors.
 *
 * **It stands on its own.** Every duration it owes is in it; the link to
 * the documentation (docs/privacy/README.md, at the installed version) is
 * there for whoever wants the detail, never to complete it.
 *
 * **It stays short.** Under 1,500 words with every module active —
 * Tests\Core\Privacy\Notice\PrivacyNoticeTest keeps it so. A new category
 * of data, purpose or recipient may add a line; a detail goes into the
 * module's PRIVACY.md.
 *
 * Pure: no database, no setting read. Everything it says is handed in, and
 * everything it prints is escaped.
 */
final class PrivacyNotice
{
    public const REPOSITORY_URL = 'https://github.com/xdubois-57/scoutmagic';

    public const DOCUMENTATION_PATH = 'docs/privacy/README.md';

    /**
     * Replaced with the date of the version shown
     * (Core\Privacy\Policy\PrivacyPolicyVersion::renderedHtml(), chantier
     * RGPD IT-06): the text is hashed with this placeholder still in it, so
     * a date never makes a new version.
     */
    public const LAST_UPDATED_PLACEHOLDER = '<span id="rgpd-last-updated">Date de publication</span>';

    /**
     * The purposes table: a module id (null for core, always shown), the
     * purpose, the data, the legal basis — the starting text of the
     * chantier, section 3.
     */
    private const PURPOSES = [
        [null, 'Gérer l\'unité : membres, sections, présences',
            'Identité, coordonnées, date de naissance, section, fonction',
            'Intérêt légitime de l\'unité à organiser ses activités'],
        [null, 'Vous donner accès au site',
            'Adresse e-mail, mot de passe ou clé d\'accès, version de cette politique dont vous avez pris '
                . 'connaissance',
            'Intérêt légitime'],
        [null, 'Communiquer avec les familles', 'Adresse e-mail, téléphone',
            'Intérêt légitime ; vous pouvez vous désinscrire des envois groupés'],
        ['registration', 'Traiter une demande d\'inscription', 'Identité de l\'enfant et des parents, coordonnées',
            'Mesures prises à votre demande avant l\'inscription'],
        ['finance', 'Percevoir les cotisations et les paiements', 'Identité, montants, références de paiement',
            'Intérêt légitime ; obligations comptables'],
        ['rental', 'Louer nos locaux', 'Identité, coordonnées, contrat, paiements',
            'Exécution du contrat ; obligations comptables ; Intérêt légitime'],
        ['official_documents', 'Conserver une fiche santé',
            'Allergies, traitements, personnes à prévenir, médecin', 'Votre consentement explicite'],
        ['gallery', 'Partager les photos des activités dans des espaces réservés', 'Photos et vidéos',
            'Intérêt légitime ; vous pouvez vous y opposer ou demander un retrait'],
        ['news', 'Gérer les inscriptions à un évènement', 'Adresse e-mail, réponses au formulaire, billet',
            'Exécution du contrat ou mesures prises à votre demande'],
        [null, 'Publier une photo publiquement', 'Photos', 'Votre accord'],
        [null, 'Protéger le site', 'Adresse IP, journal des actions sensibles', 'Intérêt légitime'],
        [null, 'Répondre à vos demandes sur vos données', 'Votre demande, son suivi et notre réponse',
            'Obligation légale'],
    ];

    /**
     * The recipients beyond the unit's staff, the federation and the
     * technical providers (chantier RGPD, IT-12, the notice read again
     * against the register): who else a feature shows personal data to,
     * each named only while its module is active. Group => the sentence's
     * opening and, per module, what it shares.
     */
    private const OTHER_RECIPIENTS = [
        'members' => ['D\'autres membres et familles connectés, pour ce qu\'une fonction du site partage avec eux', [
            'groups' => 'les groupes de discussion',
            'covoiturage' => 'le covoiturage',
            'gallery' => 'les albums photo',
            'trombinoscope' => 'le trombinoscope du staff',
            'calendar' => 'l\'agenda',
            'retro' => 'les rétrospectives',
        ]],
        'public' => ['Le public, pour ce que l\'unité choisit de publier', [
            'news' => 'ses actualités publiques',
            'social' => 'sa page sur les réseaux sociaux',
        ]],
        'renter' => ['Le locataire de nos locaux, pour les coordonnées de la personne qui suit sa location', [
            'rental' => null,
        ]],
    ];

    /**
     * The retention table: what the reader recognises, and the declaration
     * whose duration it shows (module id, declaration key). A row whose
     * module is inactive is left out; its duration is never written here.
     */
    public const RETENTION_ROWS = [
        ['Fiche d\'un membre', PrivacyProviderRegistry::CORE_MODULE_ID, 'member_records'],
        ['Compte', PrivacyProviderRegistry::CORE_MODULE_ID, 'user_accounts'],
        ['Demande d\'inscription', 'registration', 'registration_requests'],
        ['Fiche santé', 'official_documents', 'health_sheets'],
        ['Comptes et justificatifs', 'finance', 'accounts'],
        ['Locations', 'rental', 'bookings'],
        ['Messages des groupes de discussion', 'groups', 'group_messages'],
        ['Photos des activités', 'gallery', 'activity_photos'],
        ['Journal de sécurité', PrivacyProviderRegistry::CORE_MODULE_ID, 'security'],
        ['Liens de connexion', PrivacyProviderRegistry::CORE_MODULE_ID, 'sign_in'],
        ['Sauvegardes', PrivacyProviderRegistry::CORE_MODULE_ID, 'backups'],
        ['Prises de connaissance de cette politique', PrivacyProviderRegistry::CORE_MODULE_ID, 'privacy_policy'],
        ['Vos demandes d\'exercice de vos droits', PrivacyProviderRegistry::CORE_MODULE_ID, 'privacy_requests'],
    ];

    /** @var \Closure(string, ProcessingDeclaration): string */
    private \Closure $retentionText;

    /**
     * @param string $unitName the unit, as the site names it
     * @param string $contact the address to write to; empty when none is
     *        configured
     * @param string $dpoContact the data protection officer's details, as
     *        the unit wrote them; empty when it designated none, and the
     *        notice then says nothing about one
     * @param ProcessingOverview $processings core and the enabled modules
     * @param callable(string, ProcessingDeclaration): string $retentionText
     *        a declaration's duration in force — PrivacyOrchestrator::
     *        retentionText(), which reads the setting
     * @param list<SubProcessorView> $subProcessors those the site engages
     * @param bool $pushActive whether the site offers notifications on
     *        the device
     * @param string $version the installed version (VERSION)
     */
    public function __construct(
        private readonly string $unitName,
        private readonly string $contact,
        private readonly string $dpoContact,
        private readonly ProcessingOverview $processings,
        callable $retentionText,
        private readonly array $subProcessors,
        private readonly bool $pushActive,
        private readonly string $version
    ) {
        $this->retentionText = \Closure::fromCallable($retentionText);
    }

    /**
     * The link to the documentation, at the installed version's tag
     * (`v1.2.0`). A development build has no tag and an unknown version
     * none either: the link then targets the main branch. It never carries
     * a commit — `/api/version` hides it on purpose (#1271).
     */
    public static function documentationUrl(string $version): string
    {
        return self::repositoryFileUrl($version, self::DOCUMENTATION_PATH);
    }

    /**
     * Any file of the repository at the installed version, by the same rule
     * — the register (chantier RGPD, IT-08) links each module's PRIVACY.md
     * this way.
     *
     * @param string $path relative to the repository root
     */
    public static function repositoryFileUrl(string $version, string $path): string
    {
        $reference = preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 && $version !== '0.0.0'
            ? 'v' . $version
            : 'main';

        return self::REPOSITORY_URL . '/blob/' . $reference . '/' . ltrim($path, '/');
    }

    public function render(): string
    {
        return implode("\n", [
            '<p class="text-body-secondary"><em>Dernière mise à jour : ' . self::LAST_UPDATED_PLACEHOLDER
                . '</em></p>',
            $this->controller(),
            $this->sources(),
            $this->purposes(),
            $this->mandatory(),
            $this->children(),
            $this->recipients(),
            $this->transfers(),
            $this->retention(),
            $this->automatedDecisions(),
            $this->security(),
            $this->rights(),
            $this->cookies(),
            $this->furtherReading(),
        ]) . "\n";
    }

    private function controller(): string
    {
        $html = '<h2>1. Qui est responsable de vos données</h2>'
            . '<p>L\'unité scoute ' . self::e($this->unitName) . ', affiliée à la fédération Les Scouts ASBL et '
            . 'représentée par son Staff d\'unité, est responsable du traitement de vos données sur ce site.</p>'
            . '<p>Pour toute question ou pour exercer vos droits : ' . $this->contactLink() . '.</p>';
        if (trim($this->dpoContact) !== '') {
            $html .= '<p>Délégué à la protection des données : ' . self::e(trim($this->dpoContact)) . '.</p>';
        }

        return $html;
    }

    private function sources(): string
    {
        return '<h2>2. D\'où viennent vos données</h2><ul>'
            . '<li>De Desk, la plateforme de la fédération, où l\'unité inscrit ses membres : identité, '
            . 'coordonnées, section, fonction. La fédération les traite selon <a href="'
            . self::e(ExternalSources::DATA_PROTECTION_PAGE) . '" target="_blank" rel="noopener">sa propre '
            . 'politique</a>.</li>'
            . '<li>De vous, quand vous créez un compte, remplissez un formulaire ou complétez votre espace '
            . 'personnel.</li>'
            . '<li>De l\'usage du site : connexions et actions sensibles, pour la sécurité.</li></ul>';
    }

    private function purposes(): string
    {
        $rows = '';
        foreach (self::PURPOSES as [$moduleId, $purpose, $data, $basis]) {
            if ($moduleId !== null && !$this->isActive($moduleId)) {
                continue;
            }
            $rows .= '<tr><td>' . self::e($purpose) . '</td><td>' . self::e($data) . '</td><td>'
                . self::e($basis) . '</td></tr>';
        }

        return '<h2>3. Pourquoi nous les utilisons</h2>'
            . '<table class="table"><thead><tr><th>Finalité</th><th>Données</th><th>Base légale</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table>';
    }

    private function mandatory(): string
    {
        $optional = $this->isActive('official_documents') ? ['la fiche santé'] : [];
        $optional[] = 'la photo de compte';
        $optional[] = 'la signature enregistrée';
        $optional[] = 'les notifications';

        return '<h2>4. Ce qui est obligatoire</h2>'
            . '<p>L\'identité et les coordonnées sont nécessaires pour inscrire un membre. '
            . self::ucfirst(self::enumerate($optional)) . ' sont facultatives : le site fonctionne sans elles.</p>';
    }

    private function children(): string
    {
        return '<h2>5. Enfants</h2>'
            . '<p>La plupart des membres sont mineurs. Leurs données sont fournies par leurs parents ou '
            . 'représentants légaux, qui exercent leurs droits pour eux. À partir de 13 ans, un enfant peut créer '
            . 'son propre compte.</p>';
    }

    private function recipients(): string
    {
        $processors = '';
        foreach ($this->subProcessors as $processor) {
            $processors .= '<li>' . self::e($processor->name) . ' — ' . self::e($processor->purpose) . '</li>';
        }

        $others = '';
        foreach (self::OTHER_RECIPIENTS as [$opening, $features]) {
            $active = array_filter(
                $features,
                fn (string $moduleId): bool => $this->isActive($moduleId),
                ARRAY_FILTER_USE_KEY
            );
            if ($active === []) {
                continue;
            }
            $named = array_values(array_filter($active, static fn (?string $feature): bool => $feature !== null));
            $others .= '<li>' . self::e($opening . ($named === [] ? '' : ' : ' . self::enumerate($named))) . '.</li>';
        }

        return '<h2>6. Qui reçoit vos données</h2><ul>'
            . '<li>Les animateurs et le Staff d\'unité, selon leur rôle : un animateur voit sa section, un trésorier '
            . 'les comptes dont il a la charge.</li>'
            . $others
            . '<li>La fédération Les Scouts, pour l\'affiliation et l\'assurance.</li>'
            . '<li>Nos prestataires techniques, qui agissent sur nos instructions'
            . ($processors === '' ? '.' : ' :<ul>' . $processors . '</ul>')
            . '</li></ul>'
            . '<p>Vos données ne sont ni vendues ni utilisées à des fins publicitaires.</p>';
    }

    /**
     * Deduced from the sub-processors the site really engages. The first
     * variant never says « aucun transfert »: with notifications on, the
     * next sentence would contradict it.
     */
    private function transfers(): string
    {
        $outside = [];
        foreach ($this->subProcessors as $processor) {
            if ($processor->transfersOutsideEea) {
                $outside[] = $processor->name;
            }
        }
        $outside = array_values(array_unique($outside));

        $html = '<h2>7. Hors de l\'Union européenne</h2>';
        if ($outside === []) {
            $html .= '<p>Nos prestataires traitent vos données dans l\'Espace économique européen.</p>';
        } else {
            $html .= '<p>Certaines données peuvent être traitées hors de l\'Espace économique européen par : '
                . self::e(implode(' ; ', $outside)) . '. Ces transferts sont encadrés par les clauses '
                . 'contractuelles types de la Commission européenne ou par le cadre de protection des données '
                . 'UE–États-Unis. Vous pouvez en demander une copie à l\'adresse ci-dessus.</p>';
        }
        if ($this->pushActive) {
            $html .= '<p>Si vous activez les notifications sur votre appareil, elles transitent, chiffrées, par le '
                . 'service de votre navigateur (Google, Apple ou Mozilla), qui peut se trouver hors d\'Europe.</p>';
        }

        return $html;
    }

    private function retention(): string
    {
        $rows = '';
        foreach (self::RETENTION_ROWS as [$label, $moduleId, $key]) {
            $declaration = $this->declaration($moduleId, $key);
            if ($declaration === null) {
                continue;
            }
            $rows .= '<tr><td>' . self::e($label) . '</td><td>'
                . self::e(($this->retentionText)($moduleId, $declaration)) . '</td></tr>';
        }

        return '<h2>8. Combien de temps</h2>'
            . '<table class="table"><thead><tr><th>Données</th><th>Durée</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table>';
    }

    /**
     * The classifications an AI makes on its own, each visible and reversible
     * by a person (#1585) — named only for the modules that are active, so
     * the sentence is never wider or narrower than the site. No legal
     * qualification is given here: that is a question for #1738.
     */
    private function aiExceptions(): string
    {
        $mail = $this->isActive('inbound_mail');
        $cases = [];
        if ($this->isActive('rental') && $mail) {
            $cases[] = 'le rattachement d\'un e-mail reçu à une réservation de location';
        }
        if ($this->isActive('camps') && $mail) {
            $cases[] = 'la création d\'un séjour à partir d\'un e-mail reçu';
        }
        if ($this->isActive('finance')) {
            $cases[] = 'le classement d\'un mouvement bancaire';
            $cases[] = 'le rapprochement d\'un justificatif avec un mouvement bancaire (déposé sur '
                . 'le site' . ($mail ? ', ou reçu d\'un membre du staff vérifié' : '') . ')';
        }
        if ($cases === []) {
            return '';
        }

        return ', sauf pour ' . implode(', ', array_slice($cases, 0, -1)) . (count($cases) > 1 ? ' et ' : '')
            . $cases[count($cases) - 1] . ', que l\'intelligence artificielle peut faire seule mais que le site '
            . 'montre et qu\'une personne peut défaire';
    }

    /**
     * The one automatic refusal an AI can make: the moderation of a post, a
     * reply or a retrospective comment before it is published. In groups
     * nobody reviews it; in a retrospective the board either refuses the same
     * way or only warns, and the author may then publish anyway. The author is
     * told at once and keeps the text. Named only for the modules that are
     * active (#1585).
     */
    private function aiModerationSentence(): string
    {
        $sentences = [];
        if ($this->isActive('groups')) {
            $sentences[] = 'Dans les groupes, la modération automatique peut refuser seule de publier un texte ; '
                . 'l\'auteur peut le reformuler, mais personne ne relit ce refus.';
        }
        if ($this->isActive('retro')) {
            $sentences[] = 'Dans les rétrospectives, elle refuse un commentaire ou en avertit l\'auteur, qui peut '
                . 'le publier.';
        }

        return implode(' ', $sentences);
    }

    private function automatedDecisions(): string
    {
        $sentences = [];
        if ($this->isActive('registration')) {
            $sentences[] = 'Si l\'unité l\'active, le site peut accepter automatiquement une demande d\'inscription '
                . 'qui remplit les critères. Il ne refuse jamais automatiquement : un refus est toujours décidé par '
                . 'une personne.';
        }
        if ($this->isActive('llm_connector')) {
            $sentences[] = 'Quand une intelligence artificielle est utilisée, elle propose et une personne décide'
                . $this->aiExceptions() . '.';
            $refusal = $this->aiModerationSentence();
            if ($refusal !== '') {
                $sentences[] = $refusal;
            }
        }
        if ($sentences === []) {
            $sentences[] = 'Le site ne prend aucune décision automatisée vous concernant.';
        }

        return '<h2>9. Décisions automatisées</h2><p>' . self::e(implode(' ', $sentences)) . '</p>';
    }

    private function security(): string
    {
        return '<h2>10. Sécurité</h2>'
            . '<p>Les données personnelles sont chiffrées dans la base de données, les échanges avec le site sont '
            . 'chiffrés, et l\'accès dépend du rôle de chacun. En cas de violation de données devant être notifiée, '
            . 'l\'unité en informe l\'Autorité de protection des données dans les meilleurs délais et, si possible, '
            . 'dans les 72 heures après en avoir pris connaissance.</p>';
    }

    private function rights(): string
    {
        return '<h2>11. Vos droits</h2>'
            . '<p>Vous pouvez à tout moment obtenir une copie de vos données, les faire corriger ou effacer, en '
            . 'limiter l\'usage ou vous y opposer, les recevoir dans un format réutilisable, et retirer un '
            . 'consentement que vous avez donné.</p>'
            . '<p>Écrivez à ' . $this->contactLink() . '. Nous répondons dans un délai d\'un mois, qui peut être '
            . 'prolongé de deux mois si la demande est complexe ; nous vous en informons alors.</p>'
            . '<p>Si vous estimez que vos droits ne sont pas respectés, vous pouvez introduire une réclamation '
            . 'auprès de l\'Autorité de protection des données, rue de la Presse 35, 1000 Bruxelles, '
            . '<a href="https://www.autoriteprotectiondonnees.be" target="_blank" rel="noopener">'
            . 'www.autoriteprotectiondonnees.be</a>.</p>';
    }

    private function cookies(): string
    {
        return '<h2>12. Cookies</h2>'
            . '<p>Le site utilise des cookies nécessaires à son fonctionnement. Les autres ne sont déposés qu\'avec '
            . 'votre accord. La liste et vos choix se trouvent sur <a href="/cookies">la page des préférences '
            . 'cookies</a>.</p>';
    }

    private function furtherReading(): string
    {
        return '<h2>13. Pour aller plus loin</h2>'
            . '<p>Le fonctionnement détaillé du logiciel, tous modules confondus, est documenté publiquement : '
            . '<a href="' . self::e(self::documentationUrl($this->version)) . '" target="_blank" rel="noopener">'
            . 'la documentation de ScoutMagic sur la protection des données</a>. Ce document décrit le logiciel, '
            . 'pas ce site : seuls les modules et les prestataires cités plus haut y sont utilisés. Cette page est '
            . 'mise à jour quand nos pratiques changent. Les versions précédentes restent consultables tant '
            . 'qu\'elles sont conservées.</p>';
    }

    private function contactLink(): string
    {
        $contact = trim($this->contact);
        if ($contact === '') {
            return 'l\'adresse indiquée sur la page de contact du site';
        }
        if (filter_var($contact, FILTER_VALIDATE_EMAIL) !== false) {
            return '<a href="mailto:' . self::e($contact) . '">' . self::e($contact) . '</a>';
        }

        return self::e($contact);
    }

    private function isActive(string $moduleId): bool
    {
        foreach ($this->processings->modules as $module) {
            if ($module->moduleId === $moduleId) {
                return true;
            }
        }

        return false;
    }

    private function declaration(string $moduleId, string $key): ?ProcessingDeclaration
    {
        foreach ($this->processings->modules as $module) {
            if ($module->moduleId !== $moduleId) {
                continue;
            }
            foreach ($module->declarations as $declaration) {
                if ($declaration->key === $key) {
                    return $declaration;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $items
     */
    private static function enumerate(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items) . ' et ' . $last;
    }

    private static function ucfirst(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
