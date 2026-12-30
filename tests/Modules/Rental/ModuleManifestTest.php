<?php

declare(strict_types=1);

namespace Tests\Modules\Rental;

use Core\Module\ModuleManifest;
use PHPUnit\Framework\TestCase;

/**
 * The manifest is validated at load time by Core\Module\ModuleManager, so a
 * mistake here takes the module out of every menu with only a badge on the
 * Modules page to show for it. Same precedent as
 * Tests\Modules\Groups\ModuleManifestTest.
 */
class ModuleManifestTest extends TestCase
{
    private ModuleManifest $manifest;

    protected function setUp(): void
    {
        $this->manifest = ModuleManifest::fromFile(dirname(__DIR__, 3) . '/modules/rental/module.json');
    }

    public function testTheManifestParsesAndValidates(): void
    {
        $this->assertSame('rental', $this->manifest->id);
        $this->assertSame('Locations', $this->manifest->name);
        $this->assertFalse(
            $this->manifest->enabledByDefault,
            'Renting out assets is not something every unit does — this must stay opt-in.'
        );
    }

    /**
     * Pinned deliberately, so that moving the version is a conscious act.
     *
     * The rule this pin was written for is gone: `schema.sql` no longer
     * needs a bump to take effect, because the whole declared schema is
     * migrated in one pass by whatever deploys the code (AGENTS.md
     * § Schema, `Core\Database\SchemaFiles`). What is left is the reason
     * AGENTS.md still gives for bumping — the module changed in a way its
     * users should see, or its manifest stopped declaring a setting the
     * previous one did — and this assertion keeps that judgement visible in
     * a diff instead of letting the number drift.
     *
     * 1.23.0 has one behind it — `rental_asset_reminders`, the per-asset
     * reminder overrides (§6.29) — and the manifest also stops declaring
     * `rental.new_request`, a notification type nothing ever dispatched.
     * That pruning is what the version comparison still drives, and the
     * twelve `reminder_*_days` settings and the « Rappels » route arrive
     * with it.
     *
     * It follows 1.22.0 rather than sharing it: that number belongs to the
     * tracking page's own iteration, which merged first, and two branches
     * of one worksite claiming a single version is how one of them ends up
     * being the no-op the comparison above describes.
     *
     * 1.18.0 is a bump with no schema change behind it: the module now
     * names its own receivables on « Contrôle des créances »
     * (Finance\RentalReceivableDescriber), which is something a unit sees.
     *
     * 1.21.0 is another: an asset's rental conditions moved out of the
     * configuration mode and into its own settings section (§22.5), which
     * is a new route and a new screen — something a unit sees.
     *
     * 1.22.0 adds a route too: the renter fills in their own billing
     * coordinates from their tracking page (§22.6).
     *
     * 1.24.0 adds three: a booking's file is spread over four pages, each
     * with its own chip (issue #462, IT-01).
     *
     * 1.25.0 is a schema change again: the steps a manager ticks by hand
     * are stored (`rental_booking_milestone_marks`, issue #462, IT-02).
     *
     * 1.26.0 replaces the booking's mail box with the triage screen shared
     * with the camps, and its routes (issue #462, IT-03).
     *
     * 1.27.0 renames what a unit sees: « Gérer mes locations » moves to
     * « L'unité » and « Gérer les locations » becomes « Biens à louer »
     * (docs/chantiers/covoiturage.md, IT-06).
     *
     * 1.28.0 offers the booking's « Courrier » page only with exactly one mailbox dedicated to
     * rentals, and replies to it (issue #462, IT-04).
     *
     * 1.29.0 archives every wording of an asset's conditions
     * (`rental_conditions_versions`) and publishes each one at its own
     * address (issue #494).
     *
     * 1.30.0 ends every e-mail to the renter with a link to the version of
     * the conditions they accepted (issue #494).
     *
     * 1.31.0 names the landlord of a contract and an invoice: three new
     * settings (`landlord_*`) and three keywords, and the unit's legal
     * address in place of a setting nothing declared (issue #497).
     *
     * 1.32.0 lets one asset name its own landlord (three `rental_assets`
     * columns, a « Bailleur » section and its route), and warns on the
     * Documents page when the landlord has no address (issue #497).
     *
     * 1.32.1 states the legal basis in the default VAT mention of an
     * invoice, and stops reading an undeclared unit-wide one (issue #613).
     *
     * 1.32.2 loads components.css on the two pages whose select bar and
     * rich-text surface used its classes without it (issue #602).
     *
     * 1.34.0 gives each inventory item a sort and an expected count, in the
     * asset's template and in the booking's copy (`kind`,
     * `expected_count`), and moves the Gabarits page to lists edited in
     * place (#708, IT-10).
     *
     * 1.35.0 retires the `reviewing` status (#708, IT-11) — a row still
     * carrying it reads back as `received` — and goes on through the rest
     * of #708's fourth lot: the automatic hold in days, the « Contrat
     * envoyé » status, and steps completed by hand.
     *
     * 1.36.0 drops `rental_blocks.units` — a period the unit blocks takes
     * the whole asset — and blocks dates by a gesture on the calendar,
     * with its own route and a route for a period's reason (#708, IT-07).
     *
     * 1.37.0 brings the contract's two signatures (#708, IT-16): a refused
     * signed copy keeps its reason, and each manager's own signature is
     * kept encrypted.
     *
     * 1.38.0 voids a contract the booking has outgrown (#708, IT-20): its
     * fingerprint at generation, and when it stopped holding.
     *
     * 1.39.0 replaces the inventory's states with what was found
     * (`arrival_value`, `departure_value`) and freezes each phase once
     * validated (`rental_inventory_validations`) (#708, IT-17).
     *
     * 1.40.0 draws a booking reference at random and drops the counter it
     * used to come from (`rental_reference_sequences`) (#720, step 9).
     *
     * 1.41.0 makes « Courrier » one booking's own mail on every booking, with
     * « Détacher » final for it, and retires the triage screen, the
     * propositions and their notification (#720, steps 1 and 7).
     *
     * 1.42.0 announces a message filed under a booking
     * (`rental.new_message`) and counts, per person, what they have not
     * read yet (`rental_booking_mail_reads`, dropped in 1.62.0) (#720, step 7).
     *
     * 1.43.0 keeps what the site sent the renter, sent or failed, with
     * « Renvoyer » (`rental_booking_sent_emails`) (#720, step 2).
     *
     * 1.44.0 files what the unit wrote to the renter from its own box,
     * read in its « Envoyés » and matched on the recipients (#720, steps
     * 3 and 4).
     *
     * 1.45.0 remembers which message taught a booking one of its « Autres
     * adresses du locataire » (`rental_booking_emails.learned_from_message_id`),
     * so « Détacher » takes it back (#720, step 5).
     *
     * 1.46.0 names the Finances category a rental's receivables carry
     * (`rental_assets.finance_category_id`) (#838).
     *
     * 1.49.0 drops `rental_manager_signatures` and the four
     * « Ma signature » routes: a manager countersigns with the personal
     * signature of their account, in the core (issue #926).
     *
     * 1.50.0 declares `rental.document_signed`, the notification the
     * signing account receives (issue #926, decision Q1) — no schema change.
     *
     * 1.51.0 keeps up to five photos per incident (`rental_incident_photos`,
     * `rental_incidents.file_id` dropped) and declares the three routes that
     * add and remove them (#989, lot A).
     *
     * 1.52.0 signs the inventory on the spot (#989, lot E):
     * `rental_inventory_validations` gains `renter_signing`,
     * `validated_by_account_id` and `document_sha256`, the signing screen
     * gets its route, and `rental.document_signed` reads « Document signé
     * avec votre signature ».
     *
     * 1.53.0 prints the blank checklist and takes an inventory « Signé sur
     * papier » (#989, lot F): `rental_inventory_validations` gains
     * `paper_sheet_document_id`, and the checklist gets its route.
     *
     * 1.54.0 replaces the hand-ticked inventory with a minimal one, signed
     * (#989, lot G): `rental_inventory_validations` gains `scope` and
     * `remark_encrypted`.
     *
     * 1.54.1 keeps Unicode PDF generation working after relocation (#1057).
     *
     * 1.55.0 counts the running automatic holds on the source of a public
     * request and on the address without its « +tag » too (#1263):
     * `rental_bookings` gains `request_source_blind_index` and
     * `renter_email_base_blind_index`.
     *
     * 1.56.0 draws and frees the unit's days on the calendar only (#1657):
     * no list of periods under it, so `/mes-locations/blocage-motif` and
     * `/mes-locations/blocage-supprimer` are gone.
     *
     * 1.57.0 rewrites the renter's e-mails that looked like phishing
     * (#1765): the new tracking link says why, an attached document is
     * named after the booking and says what it holds, a payment is written
     * in the e-mail and its QR is on the tracking page.
     *
     * 1.58.0 files a message by the renter's address alone only on the box
     * the unit reserved to rentals, and only inside the booking's window
     * (#1523): on the unit's general box it takes a reply to the signed
     * address, the thread or the reference the renter quotes.
     *
     * 1.59.0 purges a booking on its last fact rather than its departure,
     * bounds a manager's change of dates to the previous scout year and
     * journals a stay moved into the past (#1533).
     *
     * 1.60.0 declares the `asset_manager` tip audience: the management
     * topics are offered as « Le saviez-vous ? » tips to the managers of an
     * asset only, and five of them are offered again (#1813).
     *
     * 1.61.0 names a superadmin's comments, ticked steps, modifications and
     * the module's other authored actions by their account, never a member
     * (#1418).
     *
     * 1.62.0 keeps the renter's messages from their tracking page
     * (`rental_booking_renter_messages`), « Écrire au locataire » with its
     * author, and a « lu » state for the whole unit
     * (`rental_booking_unread_messages`) in place of the per-person one;
     * « Demander une précision » is gone (#1966, lot C).
     *
     * 1.63.0 lets a manager show a message to the renter or hide it
     * (`rental_booking_message_visibility`, #1998).
     *
     * 1.65.0 refuses to cancel a booking whose stay is under way, and makes
     * the invoice say what is left to pay (issue #2140). 1.64.4 bills every
     * item of a stock priced per item and day, and keeps the year's prices
     * when a season is added (#2151).
     *
     * 1.65.1 refuses an amount that reads two ways, « 1.250 » (#2152).
     *
     * 1.66.0 offers its public assets to search engines (`seo`, #2191).
     * 1.66.1 settles a per-person price on the real head count (#2218).
     * 1.66.2 records one request for a double tap on its form (#2217).
     */
    public function testTheVersionIncludesPortableUnicodePdfs(): void
    {
        $this->assertSame('1.66.2', $this->manifest->version);
    }

    /**
     * Every route that CHANGES something is POST — never GET, which a
     * crawler, a prefetch or an <img src> could trigger without the visitor
     * ever meaning to, and which carries no CSRF token.
     */
    public function testEveryStateChangingRouteIsPostOnly(): void
    {
        $writePaths = [
            '/mes-locations/statut',
            '/mes-locations/cloturer-non-recouvre',
            '/mes-locations/option',
            '/mes-locations/commentaire',
            '/mes-locations/messages/visibilite',
            '/mes-locations/modification',
            '/mes-locations/modification-envoyer',
            '/mes-locations/modification-annuler',
            '/mes-locations/{slug}/calendrier/jours',
            '/mes-locations/caution',
            '/mes-locations/remboursement-rapprocher',
            '/mes-locations/virement-chercher',
            '/mes-locations/virement-rapprocher',
            '/mes-locations/virement-detacher',
            '/mes-locations/gabarit',
            '/mes-locations/document-texte',
            '/mes-locations/document-generer',
            '/mes-locations/document-envoyer',
            '/mes-locations/document-ajouter',
            '/mes-locations/document-supprimer',
            '/mes-locations/facturation',
            '/mes-locations/{slug}/gabarits/compteurs',
            '/mes-locations/{slug}/gabarits/compteurs/retirer',
            '/mes-locations/{slug}/gabarits/etat-des-lieux',
            '/mes-locations/{slug}/gabarits/etat-des-lieux/modifier',
            '/mes-locations/{slug}/gabarits/etat-des-lieux/ordre',
            '/mes-locations/{slug}/gabarits/etat-des-lieux/retirer',
            '/mes-locations/releve',
            '/mes-locations/etat-des-lieux/ligne',
            '/mes-locations/etat-des-lieux/valider',
            '/mes-locations/incident',
            '/mes-locations/incident/photo',
            '/mes-locations/incident/photo/retirer',
            '/mes-locations/releve/photo/retirer',
            '/mes-locations/incident-decision',
            '/mes-locations/decompte',
            '/mes-locations/decompte-valider',
            '/mes-locations/decompte-actualiser',
            '/mes-locations/facture-complementaire',
            '/mes-locations/calendrier-publication',
            '/mes-locations/{slug}/reglages/regles',
            '/mes-locations/{slug}/reglages/tarif',
            '/mes-locations/{slug}/reglages/periode',
            '/mes-locations/{slug}/reglages/periode-supprimer',
            '/mes-locations/{slug}/reglages/categorie',
            '/mes-locations/{slug}/reglages/categorie-supprimer',
            '/mes-locations/{slug}/reglages/grille',
            '/mes-locations/{slug}/reglages/frais',
            '/mes-locations/{slug}/reglages/frais-supprimer',
            '/mes-locations/{slug}/reglages/suivi-paiements',
            '/mes-locations/{slug}/reglages/acompte',
            '/mes-locations/{slug}/reglages/caution',
            '/mes-locations/{slug}/gabarits/conditions',
            '/admin/locations/compte',
            '/admin/locations/create',
            '/admin/locations/general',
            '/admin/locations/managers',
            '/admin/locations/archive',
            '/admin/locations/restore',
            '/admin/locations/delete',
        ];

        $seen = [];
        foreach ($this->manifest->routes as $route) {
            if (in_array($route['path'], $writePaths, true)) {
                $seen[] = $route['path'];
                $this->assertSame('POST', $route['method'], $route['path'] . ' changes state and must be POST.');
            }
        }

        sort($seen);
        $expected = $writePaths;
        sort($expected);
        $this->assertSame($expected, $seen, 'A write route disappeared from the manifest without this list moving.');
    }

    public function testEveryRouteDeclaresARoleMin(): void
    {
        // ModuleManager rejects a route without one (fail-safe: no access by
        // default), so this catches the mistake here rather than as a module
        // that silently refuses to load.
        foreach ($this->manifest->routes as $route) {
            $this->assertArrayHasKey('role_min', $route);
            $this->assertNotSame('', $route['role_min'], $route['path'] . ' must declare a role_min.');
        }
    }

    /**
     * The two role boundaries this module's design rests on.
     *
     * `Espace chefs d'U > Locations` is `admin`: it is the structural
     * configuration of the unit's assets. The managed space is
     * `identified` — deliberately as low as a logged-in visitor gets,
     * because a manager is explicitly not required to be a chief (§6.3) —
     * and Service\RentalAuthorizationService is what actually protects it.
     * Raising it would lock ordinary managers out of their own assets;
     * lowering the config routes would hand asset configuration to anyone.
     */
    public function testTheConfigurationSpaceIsAdminAndTheManagedSpaceIsIdentified(): void
    {
        $roles = [];
        foreach ($this->manifest->routes as $route) {
            $roles[$route['path']] = $route['role_min'];
        }

        foreach ($roles as $path => $role) {
            if (str_starts_with($path, '/admin/locations')) {
                $this->assertSame('admin', $role, $path . ' configures assets and must require admin.');
            }
        }

        $this->assertSame('identified', $roles['/mes-locations']);
        // The whole managed space sits at the same floor: raising one route
        // would lock ordinary managers out of part of their own asset,
        // lowering one would open it to any logged-in visitor.
        foreach ($roles as $path => $role) {
            if (str_starts_with($path, '/mes-locations')) {
                $this->assertSame('identified', $role, $path . ' is part of the managed space.');
            }
        }

        $this->assertSame('public', $roles['/locations']);
        $this->assertSame('public', $roles['/locations/{slug}']);
    }

    /**
     * ARCHITECTURE.md §7.1: the Router matches in registration order and
     * stops at the first pattern match, so a `{param}` segment happily
     * swallows a literal word declared later. ModuleManifest validates this
     * at load time; asserting it here turns a silently unreachable route
     * into a failing test instead of a 404 nobody can explain.
     */
    /**
     * The managed space's breadcrumbs stop repeating themselves.
     *
     * Eight route groups declared `parents: ["Espace membres", "Mes
     * locations"]` while their controller already emitted « Mes
     * locations » as a real ancestor link — so every page inside an
     * asset read « Espace membres › Mes locations › Mes locations › Le
     * Chalet › … ». `parents` is for menu sections; ancestor PAGES are
     * `breadcrumb_trail`'s job (design.md §7.3).
     */
    public function testTheManagedSpaceDeclaresOnlyItsMenuSectionAsAParent(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/modules/rental/module.json'),
            true
        );
        $this->assertIsArray($manifest);

        $managed = [];
        foreach ($manifest['routes'] as $route) {
            if (!str_starts_with((string) $route['path'], '/mes-locations') || !isset($route['breadcrumb'])) {
                continue;
            }
            $managed[(string) $route['path']] = $route['breadcrumb']['parents'] ?? [];
        }

        $this->assertNotEmpty($managed);
        foreach ($managed as $path => $parents) {
            $this->assertSame(['Espace membres'], $parents, $path);
        }
        // Including the compliance register, which used to hang off
        // « Espace chefs d'U › Locations » — neither of which is where it
        // lives or how a manager reaches it.
        $this->assertArrayHasKey('/mes-locations/{slug}/conformite', $managed);
    }

    public function testNoRouteIsShadowedByAnEarlierOne(): void
    {
        // fromFile() runs validateNoShadowedRoutes() (among every other
        // manifest rule) and throws on any violation, so parsing the real
        // file IS the assertion — there is no separate accessor to query,
        // and inventing one here would test a copy of the rule rather than
        // the rule the loader actually applies.
        $manifest = ModuleManifest::fromFile(dirname(__DIR__, 3) . '/modules/rental/module.json');

        $this->assertNotSame([], $manifest->routes);
        $this->assertCount(
            count($manifest->routes),
            array_unique(array_map(
                fn(array $route) => $route['method'] . ' ' . $route['path'],
                $manifest->routes
            )),
            'Two routes share a method and path — the second is unreachable.'
        );
    }

    /**
     * The public asset page is `/locations/{slug}`, and the index is
     * `/locations`. Declaring the wildcard route BEFORE the index would be
     * harmless (different segment counts), but a future `/locations/xyz`
     * literal route would not be — this pins the ordering that keeps that
     * safe.
     */
    public function testTheWildcardAssetRouteIsDeclaredAfterTheIndex(): void
    {
        $paths = array_column($this->manifest->routes, 'path');

        $this->assertLessThan(
            array_search('/locations/{slug}', $paths, true),
            array_search('/locations', $paths, true)
        );
    }

    public function testEverySettingDeclaresANonEmptyDescription(): void
    {
        // AGENTS.md § Module creation checklist: description is NOT NULL on
        // every parameter, because the settings page renders it as the only
        // explanation an admin ever gets.
        $this->assertNotSame([], $this->manifest->settings);

        foreach ($this->manifest->settings as $setting) {
            $this->assertArrayHasKey('description', $setting);
            $this->assertNotSame('', trim((string) $setting['description']), $setting['key'] . ' needs a description.');
        }
    }

    public function testEveryDeclaredScheduledTaskHasARealHandlerClass(): void
    {
        // A key declared here with no class behind it fails at run time as
        // "No handler registered", from a background pass nobody is
        // watching — the worst place to discover a typo.
        $this->assertNotSame([], $this->manifest->scheduledTasks);

        foreach ($this->manifest->scheduledTasks as $task) {
            $this->assertArrayHasKey('key', $task);
            $this->assertArrayHasKey('handler', $task);
            $this->assertTrue(
                class_exists((string) $task['handler']),
                $task['handler'] . ' is declared in module.json but does not exist.'
            );
            $this->assertContains(
                \Core\Scheduler\TaskHandlerInterface::class,
                class_implements((string) $task['handler']) ?: [],
                $task['handler'] . ' must implement TaskHandlerInterface.'
            );
        }
    }

    public function testTheHoldExpiryTaskIsDeclaredUnderTheKeyItsHandlerUses(): void
    {
        // The handler re-schedules itself under its own TASK_KEY; if that
        // ever drifts from the manifest, the first run works (it was
        // bootstrapped by hand) and every later one silently fails.
        $keys = array_column($this->manifest->scheduledTasks, 'key');

        $this->assertContains(\Modules\Rental\Task\ExpireRentalHoldsHandler::TASK_KEY, $keys);
    }

    /**
     * §6.23 is explicit: the meter and inventory pages are WRITE pages and
     * must never be cached for offline use.
     *
     * The `offline` section is opt-in, so the exclusion is achieved by the
     * module declaring nothing at all — and this test is what stops a
     * future iteration from casually adding "/mes-locations" to it and
     * silently making an inventory form fillable in a cellar with no
     * signal, to be lost on the way home.
     */
    public function testNoPageOfThisModuleIsEverCachedForOfflineUse(): void
    {
        $this->assertSame([], $this->manifest->offline);
    }

    public function testTheModuleDeclaresNoCookies(): void
    {
        // Nothing here sets a cookie yet. If that changes, the declaration
        // has to change with it (AGENTS.md § Cookie consent) — this test is
        // what makes that impossible to forget silently.
        $this->assertSame([], $this->manifest->cookies);
    }

    /**
     * Every reminder this module dispatches must be declared here.
     *
     * `NotificationService::dispatch()` throws on an undeclared type — a
     * runtime failure for a code-level mistake, and one that would surface
     * only on the day that particular reminder first came due, in a
     * background task nobody is watching.
     */
    public function testEveryReminderTypeIsDeclared(): void
    {
        $declared = array_column($this->manifest->notifications, 'id');

        foreach (\Modules\Rental\Service\RentalReminderService::declaredNotificationTypeIds() as $typeId) {
            $this->assertContains($typeId, $declared, $typeId . ' is dispatched but never declared.');
        }
    }

    /**
     * The notification the signing account receives (issue #926, decision
     * Q1) is declared — `dispatch()` throws on an undeclared type, after the
     * contract is countersigned, where only the journal would see it — and
     * it is no e-mail unless its recipient asks for one: the maintainer
     * chose a notification over an e-mail receipt.
     */
    public function testTheSignersNotificationIsDeclared(): void
    {
        $declared = array_column($this->manifest->notifications, null, 'id');
        $type = $declared[\Modules\Rental\Service\RentalSignedContractService::SIGNED_NOTIFICATION] ?? null;

        $this->assertNotNull($type);
        $this->assertSame('identified', $type['role_min']);
        $this->assertSame('Locations', $type['group']);
        $this->assertSame('default_on', $type['channels']['in_app']);
        $this->assertSame('default_off', $type['channels']['email']);
        // The contract and, since #989 (lot E), the inventory: a label that
        // names one of them only would misname the other.
        $this->assertSame('Document signé avec votre signature', $type['label']);
    }

    /**
     * Pushed by default: the alert that reaches the signer's devices when
     * their signature is applied from a session they did not hold
     * (SECURITY.md §5). The maintainer kept it on for #989 (lot H); the
     * recipient can still turn it off in their preferences.
     */
    public function testTheSignersNotificationIsPushedByDefault(): void
    {
        $declared = array_column($this->manifest->notifications, null, 'id');
        $type = $declared[\Modules\Rental\Service\RentalSignedContractService::SIGNED_NOTIFICATION] ?? null;

        $this->assertNotNull($type);
        $this->assertSame(
            ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'default_off'],
            $type['channels']
        );
    }

    /**
     * The signing screen of the inventory (#989, lot E) is a page of the
     * managed space, readable only by those `bookingAction()`'s manager
     * check lets through — `identified` here, the asset's managers there.
     */
    public function testTheInventorySigningScreenIsDeclared(): void
    {
        $routes = array_column($this->manifest->routes, null, 'path');
        $route = $routes['/mes-locations/{slug}/reservations/{id}/etat-des-lieux/signer'] ?? null;

        $this->assertNotNull($route);
        $this->assertSame('GET', $route['method']);
        $this->assertSame('signInventory', $route['action']);
        $this->assertSame('identified', $route['role_min']);
    }

    /**
     * The blank checklist (#989, lot F) is a GET of the managed space,
     * like the inventory page it is printed from: `identified` here, the
     * asset's managers in the controller.
     */
    public function testTheBlankChecklistIsDeclared(): void
    {
        $routes = array_column($this->manifest->routes, null, 'path');
        $route = $routes['/mes-locations/{slug}/reservations/{id}/etat-des-lieux/liste.pdf'] ?? null;

        $this->assertNotNull($route);
        $this->assertSame('GET', $route['method']);
        $this->assertSame('inventorySheet', $route['action']);
        $this->assertSame('identified', $route['role_min']);
    }

    /**
     * And the renter's own reminder must NOT be declared: a renter has no
     * `user_account`, so a notification type for them would be an invitation
     * to dispatch something that reaches nobody (§6.29).
     */
    public function testTheRentersReminderIsNotANotificationType(): void
    {
        $declared = array_column($this->manifest->notifications, 'id');

        $this->assertNotContains(
            \Modules\Rental\Reminder\ReminderKind::PRACTICAL_INFO->notificationTypeId(),
            $declared
        );
    }

    public function testTheDailyReminderTaskIsDeclared(): void
    {
        $keys = array_column($this->manifest->scheduledTasks, 'key');

        $this->assertContains(\Modules\Rental\Task\SendRentalRemindersHandler::TASK_KEY, $keys);
    }

    /**
     * The compliance label suggestions live in configuration, never in the
     * code (§6.33): a label that a commune or the federation renames must
     * cost a unit one text field, not a software release.
     */
    public function testTheComplianceLabelSuggestionsAreASetting(): void
    {
        $keys = array_column($this->manifest->settings, 'key');

        $this->assertContains(
            \Modules\Rental\Service\RentalComplianceService::SETTING_LABEL_SUGGESTIONS,
            $keys
        );
    }
}
