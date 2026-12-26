<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Config\SettingException;
use Core\Config\SettingService;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\DeskImportYearDates;
use Core\Journal\JournalService;
use Core\Notification\NotificationService;
use Core\Photo\UnitLogoService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\UserAccountRepository;
use Twig\Environment;

class SettingsController extends AbstractController
{
    // Managed exclusively by their own dedicated UI (Core\Http\Controller\
    // MaintenanceController's "Mises à jour automatiques" section — semver
    // explainer, webhook status, danger-zone confirm-keyword flow, none of
    // which fit this page's plain editable-row rendering) — never shown
    // here, editable or not.
    // The statistics/support keys are excluded for the same reason: they are
    // managed from the dedicated Support page (Core\Http\Controller\
    // SupportController), which pairs the switch with the explanation of what
    // actually leaves the site — and several of them (installation id,
    // installation date, last-send bookkeeping) are read-only facts nobody
    // should be invited to hand-edit. `statistics_destination` is the one key
    // no page renders at all any more: it is a project-level fact, changed
    // only by whoever stands up a receiver, and a URL field inviting every
    // unit to redirect its own reports is worth nothing to any of them.
    /** @var string[] */
    private const EXCLUDED_FROM_GENERIC_PAGE = [
        'auto_update_enabled', 'auto_update_level', 'auto_update_day', 'auto_update_time',
        'dev_update_branch',
        'statistics_enabled', 'statistics_destination', 'statistics_installation_id', 'statistics_restored_from',
        'support_email', 'installed_at',
        'statistics_last_success_at', 'statistics_last_failure_at', 'statistics_last_failure_reason',
        'support_package_file_id', 'support_package_generated_at', 'support_package_log_redaction_version',
        // The outbound transport's cadence, and the flag that says the
        // chains have been laid down (Core\Mail\Transport,
        // ARCHITECTURE.md §8.106). Same reason as the six update keys
        // above: a cadence means nothing without the provider it belongs
        // to and the lane it applies to, and this page has room for
        // neither. Configuration > Courrier sortant pairs each number
        // with the fournisseur whose card it sits on, and states the one
        // rule that makes it readable — a cadence applies to the mailing
        // lane and to nothing else. Quotas never appear here at all:
        // they are a column of `mail_providers`, not a setting.
        \Core\Mail\Transport\MailProviderDirectory::SETTING_LOCAL_BATCH_SIZE,
        \Core\Mail\Transport\MailProviderDirectory::SETTING_LOCAL_BATCH_INTERVAL,
        \Core\Mail\Transport\TransportSeeder::SETTING_SEEDED,
        // The contact-synchronisation cut-out (Core\Contact\Device,
        // ARCHITECTURE.md §8.116). Same reason as the keys above: a bare
        // checkbox on this page says nothing about what it stops, while
        // Configuration > Synchronisation des contacts shows it next to
        // the devices it would cut off.
        \Core\Contact\Device\DeviceCredentialService::SETTING_SYNC_ENABLED,
    ];

    /**
     * Checked as a pair whenever either is saved — see update().
     *
     * @var string[]
     */
    private const DESK_IMPORT_DATE_KEYS = [
        DeskImportYearDates::SETTING_NEXT_START,
        DeskImportYearDates::SETTING_ENCODING,
    ];

    public function __construct(
        protected Environment $twig,
        private SettingService $settingService,
        private JournalService $journal,
        private UnitLogoService $unitLogoService,
        private NotificationService $notificationService,
        private UserAccountRepository $userAccountRepository,
        /**
         * Only to name the sections — see index(). Nullable so a test
         * that drives one setting does not have to stand up module
         * discovery; the page then falls back to the id, as it always
         * did.
         */
        private ?\Core\Module\ModuleManager $moduleManager = null,
        /**
         * What a module has to say about the value in force of one of its
         * settings: « module_id::setting_key » => a closure that gets the
         * value and answers a sentence, or null when all is well.
         *
         * @var array<string, \Closure(string): ?string>
         */
        private array $valueWarnings = []
    ) {
    }

    /**
     * GET /config/settings
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $groups = $this->settingService->getAllGrouped();
        if (isset($groups['core'])) {
            $groups['core']['settings'] = array_values(array_filter(
                $groups['core']['settings'],
                fn(array $setting) => !in_array($setting['setting_key'], self::EXCLUDED_FROM_GENERIC_PAGE, true)
            ));
        }

        // A setting the application maintains for itself is not shown here
        // at all (#510). `editable = false` already means « nothing an
        // administrator can do with this »: SettingService::set() refuses
        // to write one, and only setInternal() — the application's own
        // door — gets through. Rendering it anyway offered a reader a row
        // that looks like a control, greyed out, with a full label and
        // description, in the middle of the rows that ARE controls.
        //
        // What that hid: `finance` alone declares five such flags —
        // seeded, running, legacy-running, last-result, backfilled — and
        // `leadership` and `support_dashboard` one each. They are
        // bookkeeping, and the page reads as if the unit had eight
        // settings it must not touch.
        //
        // EXCLUDED_FROM_GENERIC_PAGE stays: it hides EDITABLE settings
        // that belong on a page of their own, which is a different rule
        // and only covers `core`.
        //
        // A setting declared `secret` (AGENTS.md § Database) is never shown
        // here, in any module's group. This page renders a value as plain
        // text next to its key, so displaying one would defeat the very
        // point of the type — the support package redacts it for exactly
        // the same reason (ARCHITECTURE.md §8.48). No setting carries the
        // type today; the filter exists before the first one does.
        foreach ($groups as $groupId => $group) {
            $groups[$groupId]['settings'] = array_values(array_filter(
                $group['settings'],
                static fn(array $setting): bool => ($setting['setting_type'] ?? 'text') !== 'secret'
                    && (bool) ($setting['editable'] ?? true)
            ));

            // A group left with nothing is not rendered as an empty
            // accordion: a section announcing « 0 » is a promise of
            // something to configure, and there is nothing behind it.
            if ($groups[$groupId]['settings'] === []) {
                unset($groups[$groupId]);
            }
        }

        // One section per module, named the way its own menu entry names
        // it. The repository has no business knowing a module's name and
        // fell back to `ucfirst(module_id)`, which is how this page came
        // to offer « Inbound_mail », « Mass_mail », « Sos_staff » and
        // « Llm_connector » to somebody who has only ever read
        // « Courrier entrant », « Envoi de mails », « SOS Staff d'U » and
        // « Intelligence artificielle » in the menu. The map is the manifests' own
        // answer, and a module whose settings outlived its removal from
        // disk keeps the id it had.
        $moduleNames = $this->moduleManager?->moduleNames();
        foreach ($moduleNames ?? [] as $moduleId => $name) {
            if (isset($groups[$moduleId])) {
                $groups[$moduleId]['label'] = $name;
            }
        }

        $warnings = [];
        foreach ($groups as $groupId => $group) {
            if ($moduleNames !== null && $groupId !== 'core' && !isset($moduleNames[$groupId])) {
                // Its code left the disk with it: nothing can be asked of it.
                continue;
            }
            foreach ($group['settings'] as $setting) {
                $name = $groupId . '::' . $setting['setting_key'];
                $warning = ($this->valueWarnings[$name] ?? null)?->__invoke((string) $setting['setting_value']);
                if ($warning !== null) {
                    $warnings[$name] = $warning;
                }
            }
        }

        $html = $this->twig->render('config/settings.html.twig', [
            'setting_groups' => $groups,
            'setting_warnings' => $warnings,
        ]);
        return new Response($html);
    }

    /**
     * POST /config/settings/update — update a single setting (AJAX, JSON).
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $csrfToken = $data['_csrf_token'] ?? '';
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $key = $data['key'] ?? '';
        $value = $data['value'] ?? '';
        $moduleId = $data['module_id'] ?? null;
        if ($moduleId === '') {
            $moduleId = null;
        }

        if ($key === '') {
            return $this->json(['success' => false, 'error' => 'Clé manquante.'], 400);
        }

        // Get old value for journal context
        $oldValue = $this->settingService->get($key, $moduleId);

        // The two days that decide which years a Desk import may target
        // only mean something together (Core\Import\DeskImportYearDates):
        // the one typed is checked against the one already stored, and an
        // incoherent pair is refused here, through this page's own JSON
        // answer, rather than saved and then silently replaced by the
        // defaults the import policy falls back on.
        if ($moduleId === null && in_array($key, self::DESK_IMPORT_DATE_KEYS, true)) {
            $nextStart = $key === DeskImportYearDates::SETTING_NEXT_START
                ? trim((string) $value)
                : trim((string) $this->settingService->get(
                    DeskImportYearDates::SETTING_NEXT_START,
                    null,
                    DeskImportYearDates::DEFAULT_NEXT_START
                ));
            $encoding = $key === DeskImportYearDates::SETTING_ENCODING
                ? trim((string) $value)
                : trim((string) $this->settingService->get(
                    DeskImportYearDates::SETTING_ENCODING,
                    null,
                    DeskImportYearDates::DEFAULT_ENCODING
                ));
            $error = DeskImportYearDates::coherenceError($nextStart, $encoding);
            if ($error !== null) {
                return $this->json(['success' => false, 'error' => $error]);
            }
        }

        try {
            $this->settingService->set($key, $value, $moduleId);
        } catch (SettingException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()]);
        }

        // The maskable icon and icon-180 are baked onto pwa_background_color
        // at derivation time (Core\Photo\UnitLogoProcessor::flattenOpaque())
        // — without this, changing the color here would update the theme
        // and the manifest's own background_color immediately but leave
        // those two icons showing whatever color was in effect at the last
        // upload. A no-op when no custom logo was ever uploaded (nothing
        // to re-derive from).
        if ($moduleId === null && $key === 'pwa_background_color') {
            $this->unitLogoService->rederiveFromSource();
        }

        $this->journal->log(
            'core',
            'setting_changed',
            'info',
            "Paramètre « {$key} » modifié",
            // WHAT changed, never the two values — a switch and a time of
            // day excepted (self::valuesFitForTheJournal()). A setting is free text
            // and several of them hold an address — the unit's alert
            // e-mail, the SOS number, a contact — and `event_log.context`
            // is a plain column any chief reads on /admin/journal and the
            // support package exports (SECURITY.md §11: « No personal data
            // in entries — reference `member_id` only »). Whether it
            // changed is what an audit needs; the value itself is on the
            // settings page, for whoever may open it.
            //
            // No `ip` either: JournalService::log() already writes the
            // address into `event_log.ip_address`, and a second copy in the
            // JSON is the same personal datum stored twice in one row
            // (ARCHITECTURE.md §8.49sexies).
            [
                'key' => $key,
                'module_id' => $moduleId,
                'changed' => $oldValue !== $value,
            ] + self::valuesFitForTheJournal($oldValue, $value),
            AuthSession::getUserAccountId()
        );

        return $this->json(['success' => true]);
    }

    /**
     * Before and after, when neither can be personal data by its shape alone:
     * a switch (`0`, `1`, empty) or a time of day. The changeover hour of the
     * emergency phone and its notifications switch are saved here as well as
     * on the module's page, and both say what they were (issue #2039).
     *
     * @return array{}|array{before: string, after: string}
     */
    private static function valuesFitForTheJournal(mixed $before, mixed $after): array
    {
        foreach ([$before, $after] as $value) {
            if (!is_string($value) || preg_match('/^(?:[01]?|(?:[01]\d|2[0-3]):[0-5]\d)\z/', $value) !== 1) {
                return [];
            }
        }

        return ['before' => $before, 'after' => $after];
    }

    /**
     * POST /config/settings/logo-delete — remove an uploaded unit logo
     * override, reverting the favicon/PWA icons/footer logo to the
     * shipped defaults (AJAX, JSON). Not part of the generic key/value
     * update() above — a logo has no single settings-table row of its own
     * (see Core\Photo\UnitLogoService's own docblock, "is_file() is the
     * state").
     *
     * @param array<string, string> $params
     */
    public function deleteLogo(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $csrfToken = $data['_csrf_token'] ?? '';
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        $this->unitLogoService->deleteUploadedLogo();

        $this->journal->log(
            'core',
            'unit_logo_deleted',
            'info',
            'Logo de l\'unité supprimé — retour aux icônes par défaut',
            [],
            AuthSession::getUserAccountId()
        );

        return $this->json(['success' => true]);
    }

    /**
     * POST /config/settings/logo-notify-ios — sends the "core.
     * unit_logo_updated_ios" notification (Core\Notification\
     * NotificationRegistry) to every user account. Deliberately
     * superadmin-triggered and manual, never automatic on every upload:
     * a logo retouched three times in a row must not spam the whole unit
     * three times — the button only appears once a custom logo already
     * exists (setup/index.html.twig), and it's up to the admin to decide
     * when the change is "done" and worth notifying about. Uses
     * dispatch() (not the simpler notify()) so the send respects each
     * recipient's own channel preferences/quiet hours like any other
     * declared notification type, rather than bypassing them for a
     * one-off broadcast.
     *
     * @param array<string, string> $params
     */
    public function notifyIosLogoUpdate(Request $request, array $params): Response
    {
        $data = json_decode($request->getRawBody(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $csrfToken = $data['_csrf_token'] ?? '';
        if (($guard = $this->guardCsrfJson($request, $csrfToken)) !== null) {
            return $guard;
        }

        if (!$this->unitLogoService->hasCustomLogo()) {
            return $this->json(['success' => false, 'error' => 'Aucun logo personnalisé actif.'], 400);
        }

        $actorId = AuthSession::getUserAccountId();
        $recipients = array_map(
            static fn(int $id): array => ['userAccountId' => $id, 'memberId' => null],
            $this->userAccountRepository->findAllIds()
        );

        $this->notificationService->dispatch(
            'core.unit_logo_updated_ios',
            $recipients,
            [
                'title' => 'Nouveau logo disponible',
                'body' => 'Le logo de l\'unité a changé. Si tu as installé l\'application sur iPhone/iPad, '
                    . 'supprime-la puis réinstalle-la pour voir le nouveau logo — sur Android, la mise à jour '
                    . 'se fait automatiquement.',
            ],
            $actorId
        );

        $this->journal->log(
            'core',
            'unit_logo_ios_notify_sent',
            'info',
            'Notification de réinstallation iOS envoyée à tous les comptes',
            [],
            $actorId
        );

        return $this->json(['success' => true]);
    }
}
