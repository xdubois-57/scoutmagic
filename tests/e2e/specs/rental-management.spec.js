// End-to-end: a unit runs one of its halls, from configuring it to
// answering a real request — in a real browser, through the real
// application.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// rental-request.spec.js drives the OTHER half of the module: a stranger
// finding a hall and asking for it. This one is the unit's side, and the
// two are deliberately separate rather than one long test — a failure in
// "the tariff a chief typed reaches the visitor's estimate" and a failure
// in "the request form is accepted" are different bugs, and a single
// scenario would report them as the same red line.
//
// What only a browser on a running install can show here:
//
//   - The configuration page's four independent forms really are
//     independent (§6.4): saving the tariff does not blank the
//     constraints, and saving the constraints does not blank the tariff.
//     PHPUnit sees one $_POST array per controller call and can never
//     catch a form that silently posts a neighbour's fields.
//   - A tariff typed with a French decimal comma survives the round trip
//     to cents and back.
//   - The managed space's availability calendar renders as a calendar.
//     `.daygrid` is styled solely by components.css, which
//     base.html.twig deliberately does NOT load — a page that forgets to
//     link it still passes every PHPUnit assertion about its HTML and is
//     unusable in front of a human. Only a real browser computing real
//     styles can tell the difference, which is exactly why the check is
//     here and not in a controller test.
//   - A manual block entered on that calendar reaches the public
//     calendar as an indistinguishable "occupé" (specifications.md §22.2).
//   - Confirming a request moves it through the real transition table and
//     the real availability re-check.
//   - A hall with nothing to walk has a minimal inventory (#989, lot G):
//     its dashboard step has no disc to tick, its link opens the signing
//     screen, and the signed step is done for good.
//
// LOCATORS
// ----------------------------------------------------------------------------
// Roles and visible text wherever they identify the element (docs/developpement.md
// § Tests de bout en bout), field names only where a control has no
// accessible name of its own.
import { test, expect } from '@playwright/test';
import { loginAsAdmin } from '../support/admin-login.js';
import { expectRendersAsACalendar } from '../support/calendar.js';
import { answerConfirmation, waitForConfirmReady } from '../support/confirm-dialog.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { openSectionEditor } from '../support/section-editor.js';
import { waitOutHumanCheckDelay } from '../support/human-check.js';
import { closeModal, openModal } from '../support/modal.js';
import { signAsManager } from '../support/inventory-signing.js';
import { fillRenterAddress } from '../support/rental-contract.js';
import { scaled } from '../support/timeouts.js';

/** A date far enough out to clear any notice period the asset declares. */
function isoDaysFromNow(days) {
    const date = new Date();
    date.setDate(date.getDate() + days);

    return date.toISOString().slice(0, 10);
}

const ASSET_NAME = 'Ferme de la Hulpe';
const ASSET_SLUG = 'ferme-de-la-hulpe';

const BLOCK_START = isoDaysFromNow(120);

/**
 * The day after `day`, `YYYY-MM-DD`.
 *
 * @param {string} day
 * @returns {string}
 */
function nextDay(day) {
    const date = new Date(day + 'T12:00:00Z');
    date.setUTCDate(date.getUTCDate() + 1);

    return date.toISOString().slice(0, 10);
}

/** What the manager notes on the minimal inventory (#989, lot G). */
const MINIMAL_REMARK = 'Clés remises au responsable du groupe.';

const ARRIVAL = isoDaysFromNow(200);
const DEPARTURE = isoDaysFromNow(203);

test.describe('Rentals — the park', () => {
    /**
     * The park is a list, an asset a page of its own (issue #748): created
     * from the header's one action, found again on the list, opened, and
     * archived from its page — after which the list shows it apart.
     */
    test('a chief adds an asset, finds it on the list, opens it and archives it', async ({ page }) => {
        const name = 'Remorque de camp';
        await loginAsAdmin(page);

        await page.goto('/admin/locations');
        await page.getByRole('link', { name: 'Ajouter un bien' }).click();
        await expect(page).toHaveURL(/\/admin\/locations\/nouveau$/);

        const creation = page.locator('form[action="/admin/locations/create"]');
        await creation.locator('input[name="name"]').fill(name);
        await creation.locator('select[name="asset_type"]').selectOption('Matériel');
        await creation.getByRole('button', { name: 'Créer le bien' }).click();
        await expect(page).toHaveURL(/\/admin\/locations\/\d+$/);
        await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();

        // Back to the list through the breadcrumb, and into the asset again
        // from its own line.
        await page.getByRole('navigation', { name: "Fil d'Ariane" }).getByRole('link', { name: 'Biens à louer' }).click();
        await expect(page).toHaveURL(/\/admin\/locations$/);
        await page.locator('[data-active-assets]').getByRole('link', { name, exact: true }).click();
        await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();

        // Archiving asks first, and says nothing is deleted.
        await waitForConfirmReady(page);
        await page.locator('#cycle-de-vie').getByRole('button', { name: 'Archiver' }).click();
        const question = await answerConfirmation(page);
        expect(question).toContain("Rien n'est supprimé.");
        await expect(page.getByText('Le bien a été archivé.')).toBeVisible();

        await page.goto('/admin/locations');
        const archived = page.locator('[data-archived-assets]');
        await expect(archived.getByRole('link', { name, exact: true })).toBeVisible();
        await expect(archived.getByText('Archivé')).toBeVisible();
        await expect(archived.getByRole('button', { name: `Désarchiver « ${name} »` })).toBeVisible();
    });
});

test.describe('Rentals — running an asset', () => {
    test('a chief configures a hall, blocks a week and answers a request', async ({ page }) => {
        // One booking followed through a dozen screens: 35 to 45 seconds on a
        // CI runner before the thread's own steps (#1998), past the default
        // minute with them.
        test.setTimeout(scaled(150_000));

        // ── The hall, and a tariff ──────────────────────────────────────
        await loginAsAdmin(page);
        // Creating an asset has its own page (issue #748), reached from the
        // park's one primary action.
        await page.goto('/admin/locations');
        await page.getByRole('link', { name: 'Ajouter un bien' }).click();
        await expect(page).toHaveURL(/\/admin\/locations\/nouveau$/);

        const creation = page.locator('form[action="/admin/locations/create"]');
        await creation.locator('input[name="name"]').fill(ASSET_NAME);
        // A closed list now, not a free field: the type is what the
        // public index groups by and what a contract prints.
        await creation.locator('select[name="asset_type"]').selectOption('Terrain');
        await creation.locator('input[name="capacity"]').fill('80');
        await creation.locator('input[name="is_public"]').check();
        await creation.getByRole('button', { name: 'Créer le bien' }).click();

        // The controller redirects to the new asset's own page, so every
        // form below is the new hall's own.
        await expect(page).toHaveURL(/\/admin\/locations\/\d+$/);
        await expect(page.getByRole('heading', { level: 1, name: ASSET_NAME })).toBeVisible();

        // The manager grant, which creating the hall does NOT confer —
        // not even on the superadmin who created it (§6.3).
        await grantManagerBySearch(page);

        // ── The asset's own settings, in the managed space ──────────────
        // The tariff and the booking rules used to sit on the admin page
        // above, at `role_min: admin` — which made a chief d'unité the only
        // person able to price a hall somebody else runs. They belong with
        // the bookings now, reachable by the asset's managers.
        await page.goto('/mes-locations');
        await page.getByRole('link', { name: ASSET_NAME }).first().click();
        await page.locator('main').getByRole('link', { name: 'Réglages' }).first().click();

        await expect(page.getByRole('heading', { name: 'Tarification' })).toBeVisible();

        // Every section of this screen is a read card now (design.md
        // §1.9), so the fields live in a dialog its « Modifier » opens.
        // A French decimal comma, the way a chief types it. It has to
        // survive the round trip through integer cents.
        const pricing = await openSectionEditor(page, 'tarification-edit');
        await pricing.locator('select[name="billing_unit"]').selectOption('per_night');
        await pricing.locator('input[name="default_unit_price"]').fill('125,50');
        await pricing.getByRole('button', { name: 'Enregistrer la tarification' }).click();

        // The read card states it, in French money, without opening
        // anything — which is what the card exists for.
        await expect(page.locator('#tarification')).toContainText('125,50');

        // ── And its own booking rules ───────────────────────────────────
        const constraints = await openSectionEditor(page, 'regles-edit');
        await constraints.locator('input[name="min_nights"]').fill('2');
        await constraints.locator('input[name="min_notice_days"]').fill('7');
        await constraints.getByRole('button', { name: 'Enregistrer les règles' }).click();

        await expect(page.locator('#regles')).toContainText('2 nuits');
        // §6.4: each block is its own form, so saving one must not blank
        // its neighbour. A single shared form would fail exactly here.
        await expect(page.locator('#tarification')).toContainText('125,50');

        // ── The calendar ────────────────────────────────────────────────
        await page.locator('main').getByRole('link', { name: 'Disponibilité' }).first().click();

        await expect(page.getByRole('heading', { name: `Disponibilité — ${ASSET_NAME}` })).toBeVisible();
        await expectRendersAsACalendar(page.locator('.daygrid').first());

        // ── A day taken off the market, straight on the calendar (#708,
        //    IT-07): a tap blocks it, and the toast only reports it — no
        //    « Annuler », no list of periods under the grid (#1657). ────
        await page.goto(`/mes-locations/${ASSET_SLUG}/calendrier?month=${BLOCK_START.slice(0, 7)}`);
        const blockDay = page.locator(`#rental-block-calendar [data-date="${BLOCK_START}"]`);
        await blockDay.click();
        await expect(blockDay).toHaveAttribute('data-unit-block', '1');
        const toast = page.locator('.toast').filter({ hasText: '1 jour bloqué' });
        await expect(toast).toBeVisible();
        await expect(toast.getByRole('button')).toHaveCount(1);
        await expect(toast.getByRole('button', { name: 'Fermer' })).toBeVisible();
        await expect(page.getByRole('heading', { name: "Périodes réservées par l'unité" })).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Réservations sur la période' })).toBeVisible();

        // ── Where the occupancy shows (#1988): the choices follow the box
        //    at once, and a stop keeps them for the next time. ───────────
        // The first visit to the calendar is what creates the unit's own.
        await page.goto('/calendar');
        await page.goto(`/mes-locations/${ASSET_SLUG}`);
        await page.locator('main').getByRole('link', { name: 'Visibilité' }).first().click();
        await expect(page.getByRole('heading', { name: `Visibilité — ${ASSET_NAME}` })).toBeVisible();
        const publish = page.getByLabel("Publier l'occupation de ce bien dans un calendrier");
        const savePublication = page.getByRole('button', { name: 'Enregistrer la publication' });
        const choices = page.locator('#publication-options');
        await expect(choices).toBeHidden();
        await publish.check();
        await expect(choices).toBeVisible();
        await choices.getByRole('checkbox').first().check();
        await choices.getByLabel('Publier à partir de').selectOption('hold');
        await savePublication.click();
        await expect(page.locator('main')).toContainText('Publication activée');
        await expect(choices).toBeVisible();

        await publish.uncheck();
        await expect(choices).toBeHidden();
        await savePublication.click();
        await expect(page.locator('main')).toContainText('Publication désactivée');
        await expect(choices).toBeHidden();
        await publish.check();
        await expect(choices.getByRole('checkbox').first()).toBeChecked();
        await expect(choices.getByLabel('Publier à partir de')).toHaveValue('hold');

        // Without JavaScript nothing could open them: they always show.
        const scriptless = await page.context().browser()?.newContext({
            javaScriptEnabled: false,
            storageState: await page.context().storageState(),
        });
        const plainPage = await scriptless?.newPage();
        await plainPage?.goto(page.url());
        await expect(/** @type {import('@playwright/test').Page} */ (plainPage).locator('#publication-options'))
            .toBeVisible();
        await scriptless?.close();

        // ── What the public sees of it: that the day is taken, and not
        //    one word about why (specifications.md §22.2). ───────────────────────────────────
        await page.context().clearCookies();
        await page.goto(`/locations/${ASSET_SLUG}?month=${BLOCK_START.slice(0, 7)}`);

        const publicGrid = page.locator('#rental-calendar .daygrid');
        await expectRendersAsACalendar(publicGrid);

        const blockedDay = publicGrid.locator(`[data-date="${BLOCK_START}"]`);
        await expect(blockedDay).toHaveClass(/daygrid-day--occupied/);

        // ── A visitor asks for other dates, and is quoted the tariff the
        //    chief typed. ──────────────────────────────────────────────────
        // `month` is explicit, and it has to be. Without it the grid renders
        // the CURRENT month, and the rules saved above set a seven-day
        // minimum notice: run this spec in the last week of any month and
        // not one day of the month on screen is selectable, so the calendar
        // tap below waits ten seconds for an element that cannot exist. The
        // month the visitor asked about is also the honest one to show them.
        await page.goto(
            `/locations/${ASSET_SLUG}?arrival=${ARRIVAL}&departure=${DEPARTURE}&persons=40`
                + `&month=${ARRIVAL.slice(0, 7)}`,
        );

        // 3 nights × 125,50 €. The estimate comes from the same engine
        // that prices the contract, so this is the tariff arriving at the
        // visitor, not a template repeating it. The total row rather than
        // the page: the same figure is also the base line's amount, and
        // the total is the one the visitor actually reads.
        await expect(
            page.getByRole('row', { name: /Total estimé/ }).getByRole('cell', { name: /376,50/ }),
        ).toBeVisible();

        // --- And « Estimer » recomputes it WITHOUT reloading the page. ---
        // A marker planted on the live document: if the browser navigates,
        // the document is replaced and the marker goes with it. That is the
        // only way to tell "the page was re-rendered" from "the page was
        // reloaded" from the outside.
        await page.evaluate(() => { window.__notReloaded = true; });

        await page.locator('input[name="persons"]').fill('12');
        await page.getByRole('button', { name: 'Estimer' }).click();

        // The address bar followed, so a reload or a shared link lands on
        // exactly what is on screen…
        await expect(page).toHaveURL(/persons=12/);
        // …the block really was re-rendered by the server (the form comes
        // back holding what was asked for, not what the page first had)…
        await expect(page.locator('#rental-estimate-fragment input[name="persons"]')).toHaveValue('12');
        await expect(
            page.getByRole('row', { name: /Total estimé/ }).getByRole('cell', { name: /376,50/ }),
        ).toBeVisible();
        // …and the document was never replaced.
        expect(await page.evaluate(() => window.__notReloaded === true)).toBe(true);

        // A calendar tap is the same story: it repaints, it does not reload.
        // A SELECTABLE day — the grid's first cells are padding days from
        // the previous month, which are deliberately inert.
        await page.locator('#rental-calendar .daygrid-day--selectable').first().click();
        await expect(page).toHaveURL(/arrival=/);
        expect(await page.evaluate(() => window.__notReloaded === true)).toBe(true);

        await page.getByRole('link', { name: /demande/i }).first().click();
        await page.locator('input[name="arrival"]').fill(ARRIVAL);
        await page.locator('input[name="departure"]').fill(DEPARTURE);
        await page.locator('input[name="persons"]').fill('40');
        await page.locator('input[name="name"]').fill('Pierre Lambert');
        await page.locator('input[name="email"]').fill('pierre.lambert@example.be');
        // Required since §22.5, in the browser as well as on the server.
        await page.locator('input[name="phone"]').fill('0470 12 34 56');
        await page.locator('input[name="purpose"]').fill('Week-end de section');
        // The address the contract needs, asked with the request (#1944).
        await fillRenterAddress(page, 'Rue Haute 12, 1000 Bruxelles');
        await page.locator('input[name="accept_conditions"]').check();
        await page.locator('input[name="accept_privacy"]').check();

        // Core\Security\HumanCheck refuses a form submitted faster than a
        // human could have filled it. Cleared the way a visitor does, not
        // configured away — and waited out from the token rather than by a
        // copy of the server's threshold, which is a setting
        // (`human_check_min_delay_seconds`) and not a constant.
        await waitOutHumanCheckDelay(page);
        await page.getByRole('button', { name: 'Envoyer ma demande' }).click();

        const heading = page.getByRole('heading', { name: /Votre demande LOC-[2-9A-HJKMNP-Z]{6}/ });
        await expect(heading).toBeVisible();
        const reference = (await heading.textContent()).match(/LOC-[2-9A-HJKMNP-Z]{6}/)[0];

        // ── And the unit answers it ─────────────────────────────────────
        await loginAsAdmin(page);
        await page.goto(`/mes-locations/${ASSET_SLUG}/reservations`);
        // The scan's intermittent failure on the discs below (issue #912)
        // was sampled with the banner still up — `fixed-bottom`, in front of
        // the foot of a long page. Answered here, as a visitor would, and
        // HERE rather than on the reservation page: goto() has waited for
        // `load`, so cookie-consent.js — a deferred script — has wired the
        // buttons. Clicked on a page still loading, « Tout refuser » did
        // nothing and the banner stayed. The choice is a cookie, so it holds
        // for the reservation page too.
        await answerCookieBanner(page);

        await page.getByRole('link', { name: new RegExp(reference) }).first().click();
        await expect(page.getByText('Pierre Lambert').first()).toBeVisible();

        // confirm.js must have installed its submit listener before this
        // click: without it the form submits natively and unasked, the
        // page navigates, and the dialog answerConfirmation() waits for is
        // never built. See waitForConfirmReady()'s own comment.
        await waitForConfirmReady(page);

        // The unit answers with its contract, and confirms at the end of
        // the agreement (#708, IT-13). Here the contract was written and
        // sent outside the site and signed on paper by both parties, so its
        // four steps (IT-16) are ticked by hand from their disc (IT-14) —
        // each asks first, saying it is not the practice the site prefers.
        //
        // Every answer reloads the page, so confirm.js is waited for again
        // before each click, not just once above (issue #912): « Rouvrir »
        // is drawn by the server long before the script at the foot of the
        // page has armed the next disc, and toBeVisible() on it says
        // nothing about that.
        for (const step of ['Contrat généré', 'Contrat envoyé', 'Contrat signé reçu', 'Contrat contresigné']) {
            const disc = page.getByRole('button', { name: `Marquer « ${step} » comme fait` });
            await expect(disc).toBeVisible();
            await waitForConfirmReady(page);
            await disc.click();
            const warning = await answerConfirmation(page);
            expect(warning).toContain('sans que le site ait pu le vérifier');
            await expect(page.getByRole('button', { name: `Rouvrir « ${step} »` })).toBeVisible();
        }

        await waitForConfirmReady(page);
        await page.getByRole('button', { name: 'Confirmer la réservation' }).first().click();

        // Confirming now asks first, and the dialog is where the manager
        // writes the word that travels with the decision — the field
        // exists nowhere else on the page.
        const question = await answerConfirmation(page, {
            note: 'Les clés sont à récupérer chez le trésorier la veille.',
        });
        expect(question).toContain('recevra la confirmation par email');

        // Confirming goes through the real transition table and the real
        // availability re-check, both of which can refuse. The flash is
        // the proof it actually happened: a page that merely re-rendered
        // would show the journey unchanged and no flash at all.
        await expect(page.getByText('Réservation confirmée.')).toBeVisible();
        await expect(page.getByText('Le locataire a été prévenu par email.')).toBeVisible();

        // « Messages » is on every booking (#720, #1966 D8), right after the
        // dashboard, whatever the mailboxes: the booking's own exchange,
        // nothing to sort — and what the site sent the renter is there,
        // the acknowledgement and the confirmation among it, in bubbles
        // opened like any message.
        await page.locator('a[href*="/reservations/"][href$="/messages"]').first().click();
        await expect(page).toHaveURL(/\/reservations\/\d+\/messages$/);
        const sent = page.locator('[data-sent-entry][data-automatic]');
        // A retrying assertion: the page may still be arriving when the
        // URL already matches.
        await expect(sent.nth(1)).toBeVisible();
        await expect(sent.filter({ hasText: 'Votre demande de location' }).first()).toBeVisible();
        // The dialog's script is deferred: its listener may not be bound
        // yet when Bootstrap already is.
        await page.waitForFunction(() => document.documentElement.classList.contains('mail-message-js'));
        const dialog = await openModal(page, 'mail-message-modal', () =>
            sent.first().getByRole('button', { name: /^Voir « / }).click()
        );
        await expect(dialog.locator('#mail-message-modal-body')).not.toContainText(/[0-9a-f]{64}/);
        await closeModal(page, 'mail-message-modal', () =>
            dialog.locator('.modal-footer').getByRole('button', { name: 'Fermer' }).click());

        // The last message's menu works on a phone (#1998): nothing lies over
        // its last entry, which hides the message from the renter and back.
        const desktop = page.viewportSize();
        await page.setViewportSize({ width: 390, height: 664 });
        const last = page.locator('.rental-thread-msg').last();
        await expect(last.locator('[data-not-visible-to-renter]')).toHaveCount(0);
        await last.getByRole('button', { name: 'Actions du message' }).click();
        await last.getByRole('button', { name: 'Masquer au locataire' }).click();
        await expect(last.locator('[data-not-visible-to-renter]')).toHaveCount(1);
        // The list was replaced without a reload: the menu still answers.
        await last.getByRole('button', { name: 'Actions du message' }).click();
        await last.getByRole('button', { name: 'Afficher au locataire' }).click();
        expect(await answerConfirmation(page)).toContain('locataire');
        await expect(last.locator('[data-not-visible-to-renter]')).toHaveCount(0);
        await page.setViewportSize(desktop);

        // « Écrire au locataire »: cancelled, the words are kept for the next
        // opening; the dashboard's link opens the same dialog.
        const openWriting = () => openModal(page, 'write-to-renter-modal', () =>
            page.locator('[data-write-open]').click());
        const writing = await openWriting();
        await writing.getByLabel('Votre message').fill('Les clés sont au numéro 12.');
        await closeModal(page, 'write-to-renter-modal', () =>
            writing.getByRole('button', { name: 'Annuler' }).click());
        await openWriting();
        await expect(writing.getByLabel('Votre message')).toHaveValue('Les clés sont au numéro 12.');
        // Sent without leaving the page (#2003): the dialog closes by itself,
        // its field empty for the next message.
        await page.evaluate(() => { document.documentElement.dataset.stayed = '1'; });
        await closeModal(page, 'write-to-renter-modal', () =>
            writing.getByRole('button', { name: 'Envoyer', exact: true }).click());
        await expect(page.locator('.rental-thread-msg').last()).toContainText('Les clés sont au numéro 12.');
        await expect(page.locator('.rental-thread-msg').last()).toBeInViewport();
        expect(await page.evaluate(() => document.documentElement.dataset.stayed)).toBe('1');
        await openWriting();
        await expect(writing.getByLabel('Votre message')).toHaveValue('');
        await closeModal(page, 'write-to-renter-modal', () =>
            writing.getByRole('button', { name: 'Annuler' }).click());
        await page.goto(page.url().replace(/\/messages.*$/, ''), { waitUntil: 'load' });
        const fromDashboard = await openModal(page, 'write-to-renter-modal', () =>
            page.locator('a[href$="/messages#ecrire-au-locataire"]').first().click());
        await expect(fromDashboard.getByLabel('Votre message')).toBeFocused();
        await page.goto(page.url().replace(/#.*$/, ''), { waitUntil: 'load' });

        // « Adresses du locataire » (#720, step 5), folded (#1966, D9):
        // added and removed in place, through the page's own asynchronous
        // forms.
        await page.locator('[data-renter-addresses] > summary').click();
        await page.getByLabel('Ajouter une adresse').fill('tresorier@groupe.example');
        await page.getByRole('button', { name: 'Ajouter', exact: true }).click();
        await expect(page.getByText('Adresse ajoutée.')).toBeVisible();
        const other = page.locator('[data-other-renter-email]');
        await expect(other).toHaveCount(1);
        await expect(other).toContainText('tresorier@groupe.example');
        await page.getByRole('button', { name: 'Retirer tresorier@groupe.example' }).click();
        expect(await answerConfirmation(page)).toContain('Les messages déjà rattachés restent');
        await expect(other).toHaveCount(0);

        // ── The hall keeps no inventory: its walk-through is a minimal
        //    one, signed from the dashboard's step (#989, lot G). ─────────
        // No disc ticks it; the step's link opens the signing screen.
        const dashboard = page.url().replace(/\/messages$/, '');
        await page.goto(dashboard, { waitUntil: 'load' });
        const arrivalStep = page.locator('[data-milestone="arrival_inventory"]');
        await expect(arrivalStep.locator('form[action="/mes-locations/etape"]')).toHaveCount(0);
        await page.getByRole('link', { name: "Signer l'état des lieux d'entrée" }).first().click();
        await page.waitForURL(/\/etat-des-lieux\/signer\?phase=arrival$/, { waitUntil: 'load' });
        const signing = page.locator('form[data-inventory-signing-form]');
        await expect(signing.getByLabel('Remarque (facultatif)'))
            .toHaveAttribute('placeholder', 'Bien remis en bon état, sans remarque');
        await signing.getByLabel('Remarque (facultatif)').fill(MINIMAL_REMARK);
        await signing.getByLabel('Le locataire est absent').check();
        await signAsManager(page, signing);
        await signing.getByRole('button', { name: 'Valider, signer et envoyer' }).click();
        await page.waitForURL(/\/etat-des-lieux$/, { waitUntil: 'load' });
        await expect(page.getByRole('alert').filter({ hasText: 'signé et rangé dans les documents' })).toHaveCount(1);
        // The remark, kept encrypted, read back in clear on the page.
        await expect(page.locator('[data-inventory-remark]')).toContainText(MINIMAL_REMARK);
        await page.goto(dashboard, { waitUntil: 'load' });
        await expect(arrivalStep).toContainText('Fait :');
        await expect(arrivalStep).toContainText('minimal, validé le');
        // Signed, it never reopens.
        await expect(arrivalStep.locator('form[action="/mes-locations/etape"]')).toHaveCount(0);

        // ── The confirmed stay now holds its dates against everybody
        //    else, with no more reason given than the block was. ──────────
        await page.context().clearCookies();
        await page.goto(`/locations/${ASSET_SLUG}?month=${ARRIVAL.slice(0, 7)}`);

        // The arrival day itself is free in the morning (#708, IT-08); the
        // night after it is the one the stay holds outright.
        await expect(
            page.locator(`#rental-calendar [data-date="${ARRIVAL}"]`),
        ).toHaveClass(/daygrid-day--arriving/);
        await expect(
            page.locator(`#rental-calendar [data-date="${nextDay(ARRIVAL)}"]`),
        ).toHaveClass(/daygrid-day--occupied/);
        await expect(page.locator('#rental-calendar')).not.toContainText('Lambert');
    });
});

/**
 * Name the seeded member (Baden Powell) manager of the currently selected
 * asset, through the real search box.
 *
 * Exercises the whole contract in one go: the debounce, the fetch against
 * `/admin/locations/gestionnaire-recherche`, the row the script builds, and
 * the field name that row has to carry for
 * RentalConfigController::saveManagers() to honour it.
 *
 * @param {import('@playwright/test').Page} page
 */
async function grantManagerBySearch(page) {
    // The section is a read card; its form lives in the dialog behind
    // « Modifier » (design.md §1.9).
    const dialog = await openSectionEditor(page, 'gestionnaires-edit');

    const managers = page.locator('form[action="/admin/locations/managers"]');
    await expect(managers).toBeVisible();

    // The plain <select> is still rendered — it is the no-JavaScript
    // control — and the script hides it. Seeing it hidden is how we know
    // the enhancement actually ran rather than silently doing nothing.
    await expect(page.locator('#rental-manager-select-wrapper')).toBeHidden();

    await page.locator('#rental-manager-search').fill('Powell');
    const result = page.locator('#rental-manager-results button').first();
    await expect(result).toBeVisible();
    await result.click();

    // The row the script built posts the same field the select would have.
    await expect(
        managers.locator('input[name="manager_member_ids[]"][value]').first(),
    ).toBeChecked();

    // The submit sits in the dialog's footer and reaches the form through
    // `form="rental-managers-form"` — outside the <form> element itself,
    // which is why it is located on the dialog rather than on the form.
    await dialog.getByRole('button', { name: 'Enregistrer les gestionnaires' }).click();
    await expect(page.getByText('Les gestionnaires ont été enregistrés.')).toBeVisible();
}
