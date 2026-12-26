// End-to-end: a renter's PDF, signed on screen, flattened in the manager's
// browser and countersigned (#1947), under the worker's own
// Content-Security-Policy (#1955).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// Where Ghostscript is absent from the host or fails on a file, the review
// copy is made by MuPDF.js in the manager's browser: a module Web Worker
// (modules/rental/assets/js/pdf-flatten-worker.js, served by
// GET /mes-locations/aplatissement-pdf.js) loads the library and its 10 MB
// of WebAssembly from public/assets/vendor/mupdf/ — downloaded at build
// time, never committed — and the page posts the result back. Each piece is
// unit-tested on its own (tests/js/pdf-flatten-worker.test.js runs the real
// MuPDF.js in Node; the controller and service tests the endpoints). What
// only a real browser on a running install decides is whether they meet:
// the worker starts as a module from the page's origin, the library and its
// WebAssembly load under the headers the server sends, the worker's PDF
// reaches the server, and the countersignature then goes through with the
// review copy the manager opened. And whether the worker's own policy, on
// the real response, lets MuPDF.js and its WebAssembly load while it
// refuses every other connection — the second test, which a check of the
// header's text alone could not prove.
//
// Ghostscript is installed where this suite usually runs, so the server
// would prepare the copy itself. The one stand-in is therefore the server's FIRST
// answer to « Ouvrir la copie reçue », rewritten to say the browser must do
// it — the request itself still reaches the server, and everything after
// it is real. With Ghostscript the server then keeps its own drawing rather
// than the bytes posted (RentalSignedContractService::keepBrowserReview());
// without it — the dynamic scan's host — it keeps the browser's pages, and
// the countersignature asks the manager to confirm they compared them.
//
// What this does NOT cover: iPhone and Safari, where the issue says the
// fallback matters most. Chromium only — the checks owed on a real device
// are listed in docs/rental-browser-flattening-checks.md.
import { expect, test } from '@playwright/test';
import * as mupdf from 'mupdf';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin, loginAsMember } from '../support/admin-login.js';
import { openModal } from '../support/modal.js';
import { openSectionEditor } from '../support/section-editor.js';
import { pngBuffer } from '../support/png.js';
import {
    expectRequestSent, fillRenterAddress, giveAssetAddress, giveOnSiteContact, openTrackingFromMail,
} from '../support/rental-contract.js';
import { scaled } from '../support/timeouts.js';

/** A date far enough out to clear any notice period the asset declares. */
function isoDaysFromNow(days) {
    const date = new Date();
    date.setDate(date.getDate() + days);

    return date.toISOString().slice(0, 10);
}

const ASSET_NAME = 'Ferme du Moulin';
const ASSET_SLUG = 'ferme-du-moulin';

// Far from the ranges the other rental specs use.
const ARRIVAL = isoDaysFromNow(330);
const DEPARTURE = isoDaysFromNow(332);

const RENTER_ADDRESS = 'Rue Haute 12, 1000 Bruxelles';

const DONE = 'Fait :';

test.describe('Rentals — a signed PDF flattened in the manager\'s browser', () => {
    const title = 'the browser draws the renter\'s annotations into the copy, which is then countersigned';
    test(title, async ({ page, browser }) => {
        test.setTimeout(scaled(240_000));

        /** @type {string[]} */
        const pageErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        /** @type {string[]} */
        const consoleErrors = [];
        page.on('console', (message) => {
            if (message.type() === 'error') consoleErrors.push(message.text());
        });
        /** @type {string[]} */
        const serverErrors = [];
        page.on('response', (response) => {
            if (response.status() >= 500) {
                serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
            }
        });
        await autoConfirm(page);

        // ── SETUP — the other rental specs' subject, without assertions ───
        await loginAsAdmin(page);
        await answerCookieBanner(page);

        await page.goto('/admin/locations/nouveau', { waitUntil: 'load' });
        const creation = page.locator('form[action="/admin/locations/create"]');
        await creation.locator('input[name="name"]').fill(ASSET_NAME);
        await creation.locator('select[name="asset_type"]').selectOption('Local');
        await creation.locator('input[name="capacity"]').fill('40');
        await creation.locator('input[name="is_public"]').check();
        await creation.getByRole('button', { name: 'Créer le bien' }).click();
        await expect(page).toHaveURL(/\/admin\/locations\/\d+$/);
        await grantManagerBySearch(page);
        await giveAssetAddress(page, ASSET_SLUG, 'Rue du Moulin 2, 6900 Marche');

        const renter = await (await browser.newContext()).newPage();
        const reference = await requestTheFarm(renter);
        const trackingUrl = renter.url();

        await page.goto(`/mes-locations/${ASSET_SLUG}/reservations`, { waitUntil: 'load' });
        await page.getByRole('link', { name: new RegExp(reference) }).first().click();
        await page.waitForURL(/\/reservations\/\d+$/, { waitUntil: 'load' });
        const dashboard = page.url();
        await page.getByRole('button', { name: 'Générer le contrat' }).first().click();
        const send = page.getByRole('button', { name: 'Envoyer le contrat' }).first();
        await expect(send).toBeVisible({ timeout: scaled(45_000) });
        await send.click();
        await expect(milestone(page, 'Contrat envoyé')).toContainText(DONE);

        // The renter's copy: a PDF they signed on screen — an annotation
        // over the page, which a page imported as it is would not show.
        await renter.goto(trackingUrl, { waitUntil: 'load' });
        await renter.locator('#signed-copy').setInputFiles({
            name: 'contrat-signe.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from(signedOnScreen()),
        });
        await renter.getByRole('button', { name: 'Envoyer ma copie signée' }).click();
        await renter.waitForLoadState('load');
        await expect(renter.locator('#contrat')).toContainText('Votre copie signée est bien reçue');
        await renter.context().close();

        // ── The server says the browser must prepare it ──────────────────
        // Rewritten in the page, so the browser itself sends the request.
        // `route.fetch()` sent it from Playwright's own HTTP client instead,
        // on a tunnel of its own through the dynamic scan's proxy, which
        // now and then dropped it (« socket hang up »).
        await page.addInitScript(() => {
            const send = window.fetch;
            window.fetch = async (...request) => {
                const response = await send(...request);
                const state = document.documentElement.dataset;
                if (!response.url.endsWith('/mes-locations/copie-preparer') || state.e2eRewritten) {
                    return response;
                }
                const answer = await response.clone().json();
                if (!answer.success) {
                    return response;
                }
                state.e2eRewritten = 'yes';
                Object.assign(answer, { state: 'browser', review_file_id: null, review_url: null, flattened: false });
                return new Response(JSON.stringify(answer), { status: response.status, headers: response.headers });
            };
        });

        // Sent on untouched: only an intercepted request shows the bytes of
        // the copy it carries, which are read below.
        await page.route('**/mes-locations/copie-aplatie', (route) => route.continue());

        await page.goto(dashboard, { waitUntil: 'load' });
        await expect(milestone(page, 'Contrat signé reçu')).toContainText(DONE);
        const flattened = page.waitForResponse((response) => response.url().endsWith('/mes-locations/copie-aplatie'));
        const library = page.waitForResponse((response) => response.url().endsWith('/mupdf-wasm.wasm'));
        const workerScript = page.waitForResponse((response) => response.url().includes('/mes-locations/aplatissement-pdf.js'));
        await page.getByRole('link', { name: 'Ouvrir la copie reçue' }).click();

        // The worker's script carries its own policy (#1955): MuPDF.js's
        // directory and its WebAssembly, nothing else.
        const script = await workerScript;
        expect(script.ok()).toBe(true);
        expect(script.headers()['content-type']).toContain('text/javascript');
        const policy = script.headers()['content-security-policy'];
        const origin = new URL(page.url()).origin;
        expect(policy).toContain("default-src 'none'");
        expect(policy).toContain(`script-src ${origin}/assets/vendor/mupdf/ 'wasm-unsafe-eval'`);
        expect(policy).toContain(`connect-src ${origin}/assets/vendor/mupdf/mupdf-wasm.wasm;`);
        expect(policy).not.toContain("'unsafe-eval'");

        // The WebAssembly arrives as such, and the worker's work reaches the
        // server, which accepts it as a PDF of this copy.
        const wasm = await library;
        expect(wasm.ok()).toBe(true);
        expect(wasm.headers()['content-type']).toContain('application/wasm');
        const kept = await flattened;
        expect(kept.request().postData()?.length ?? kept.request().postDataBuffer()?.length).toBeGreaterThan(0);
        const keptAnswer = await kept.json();
        expect(keptAnswer).toMatchObject({ success: true, state: 'ready', flattened: true });
        // The browser's pages where the host has no Ghostscript (the
        // dynamic scan's), Ghostscript's own drawing where it has one.
        const drawnByTheBrowser = keptAnswer.confirmation === 'browser';
        expect([null, 'browser']).toContain(keptAnswer.confirmation);
        await expect(page.locator('html')).toHaveAttribute('data-e2e-rewritten', 'yes');

        const area = page.locator('[data-review-copy]');
        await expect(area.locator('[data-review-copy-status]'))
            .toContainText(drawnByTheBrowser
                ? 'Votre navigateur a préparé la copie à contresigner'
                : 'La copie à contresigner est prête', { timeout: scaled(60_000) });
        await expect(area.locator('[data-review-copy-failed]')).toBeHidden();
        const review = area.getByRole('link', { name: 'Ouvrir la copie à contresigner' });
        const opened = await page.request.get(String(await review.getAttribute('href')));
        expect(opened.ok()).toBe(true);
        expect((await opened.body()).subarray(0, 5).toString('latin1')).toBe('%PDF-');
        await expect(area.getByRole('link', { name: 'Ouvrir la copie reçue telle quelle' })).toBeVisible();

        // ── Countersigned with the copy opened ──────────────
        const trigger = page.getByRole('button', { name: 'Valider et contresigner' });
        const target = String(await trigger.getAttribute('data-bs-target'));
        const dialog = await openModal(page, target.slice(1), () => trigger.click());
        expect(Number(await dialog.locator('input[name="review_file_id"]').inputValue())).toBeGreaterThan(0);
        // Pages a browser drew are confirmed as compared with the copy
        // received, and the server checks it; Ghostscript's ask nothing.
        const confirmation = dialog.locator('[data-signature-confirmation]');
        if (drawnByTheBrowser) {
            await expect(confirmation).toBeVisible();
            await expect(confirmation).toContainText('préparée par un navigateur');
            await confirmation.locator('input[type="checkbox"]').check();
        } else {
            await expect(confirmation).toBeHidden();
        }
        // The account's own signature when an earlier spec left one on the
        // shared account, a file otherwise: this spec assumes neither.
        if (await dialog.locator('form[data-signature-mode]').getAttribute('data-signature-mode') !== 'stored') {
            await dialog.locator('input[name="signature_file"]').setInputFiles({
                name: 'signature.png',
                mimeType: 'image/png',
                buffer: pngBuffer(600, 200),
            });
        }
        await dialog.getByRole('button', { name: 'Signer le document' }).click();
        await expect(milestone(page, 'Contrat contresigné')).toContainText(DONE);

        expect(pageErrors, 'no uncaught error on the page').toEqual([]);
        expect(consoleErrors.filter((text) => /Content Security Policy|wasm|Worker/i.test(text)),
            'nothing refused the worker or its WebAssembly').toEqual([]);
        expect(serverErrors, 'no server error').toEqual([]);
    });

    test('the worker\'s own policy refuses every connection but MuPDF.js\'s', async ({ page }) => {
        test.setTimeout(scaled(60_000));
        await loginAsAdmin(page);
        await answerCookieBanner(page);
        await page.goto('/', { waitUntil: 'load' });

        // The script is no longer a static file (RentalFlattenWorkerControllerTest
        // checks public/assets/js/ holds none): its route is the only way. Not
        // requested here — a 404 for a missing asset carries no
        // Content-Security-Policy, which the DAST job's passive scan of this
        // run's traffic counts as a blocking finding.
        // The real response — its headers untouched — with a probe added at
        // its end: what the worker may reach is the browser's decision
        // under that policy, which is the point of this test.
        await page.route('**/mes-locations/aplatissement-pdf.js*', async (route) => {
            const response = await route.fetch();
            const probe = `
                const attempt = (what, work) => work().then(() => [what, 'allowed'], () => [what, 'refused']);
                Promise.all([
                    attempt('library', () => import('${MUPDF_PATH}')),
                    attempt('wasm', () => fetch('${MUPDF_PATH.replace('mupdf.js', 'mupdf-wasm.wasm')}')),
                    attempt('route', () => fetch('/mes-locations')),
                    attempt('elsewhere', () => fetch('https://example.org/')),
                    attempt('script elsewhere', () => import('https://example.org/x.js')),
                ]).then((results) => postMessage({ probe: Object.fromEntries(results) }));
            `;
            await route.fulfill({ response, body: (await response.text()) + probe });
        });

        const results = await page.evaluate(() => new Promise((resolve, reject) => {
            const worker = new Worker('/mes-locations/aplatissement-pdf.js?v=probe', { type: 'module' });
            worker.addEventListener('message', (event) => {
                if (event.data?.probe) {
                    worker.terminate();
                    resolve(event.data.probe);
                }
            });
            worker.addEventListener('error', () => reject(new Error('the worker did not start')));
        }));

        expect(results).toEqual({
            library: 'allowed',
            wasm: 'allowed',
            route: 'refused',
            elsewhere: 'refused',
            'script elsewhere': 'refused',
        });
    });
});

/** Where the worker loads MuPDF.js from (its MUPDF_URL). */
const MUPDF_PATH = '/assets/vendor/mupdf/mupdf.js';

/**
 * A one-page PDF whose signature is an annotation drawn over the page — the
 * way a phone's PDF viewer signs one — built with the same MuPDF.js the
 * browser flattens it with.
 *
 * @returns {Uint8Array}
 */
function signedOnScreen() {
    const doc = new mupdf.PDFDocument();
    const content = 'BT /F1 14 Tf 72 760 Td (Contrat de location - copie du locataire) Tj ET';
    const font = doc.addSimpleFont(new mupdf.Font('Helvetica'));
    const resources = doc.addObject({ Font: { F1: font } });
    doc.insertPage(-1, doc.addPage([0, 0, 595, 842], 0, resources, content));
    const page = doc.loadPage(0);
    const signature = page.createAnnotation('Ink');
    signature.setColor([0, 0, 0.6]);
    signature.setBorderWidth(2);
    signature.setInkList([[[120, 700], [160, 660], [200, 700], [240, 660]]]);
    signature.update();

    return doc.saveToBuffer('').asUint8Array().slice();
}

function milestone(page, label) {
    return page.locator('[data-booking-panel="milestones"] li')
        .filter({ has: page.getByText(label, { exact: true }) });
}

/**
 * Ask for the farm, with the renter's address, name who is responsible on
 * site, and hand back the reference — the renter's tracking page left open.
 *
 * Signed in as the ordinary member: HumanCheck lets five public requests
 * through per address in ten minutes, and the four other rental specs
 * submit those five (rental-journey.spec.js). An identified visitor
 * clears it without that count, under a ceiling of their own account's.
 *
 * @param {import('@playwright/test').Page} renter
 * @returns {Promise<string>}
 */
async function requestTheFarm(renter) {
    await loginAsMember(renter);
    await renter.goto(`/locations/${ASSET_SLUG}/demande`, { waitUntil: 'load' });
    await answerCookieBanner(renter);
    await renter.locator('input[name="arrival"]').fill(ARRIVAL);
    await renter.locator('input[name="departure"]').fill(DEPARTURE);
    await renter.locator('input[name="persons"]').fill('20');
    await renter.locator('input[name="name"]').fill('Lucie Renard');
    await renter.locator('input[name="email"]').fill('lucie.renard@example.be');
    await renter.locator('input[name="phone"]').fill('0470 11 22 33');
    await renter.locator('input[name="purpose"]').fill('Week-end de patrouille');
    await fillRenterAddress(renter, RENTER_ADDRESS);
    await renter.locator('input[name="accept_conditions"]').check();
    await renter.locator('input[name="accept_privacy"]').check();
    await renter.getByRole('button', { name: 'Envoyer ma demande' }).click();

    // Signed in, but with another address than the one typed: the link still
    // goes to the mailbox only (#2024).
    const reference = await expectRequestSent(renter, 'lucie.renard@example.be');
    await openTrackingFromMail(renter, 'lucie.renard@example.be', reference);
    await giveOnSiteContact(renter, RENTER_ADDRESS);

    return reference;
}

/**
 * Name the seeded member (Baden Powell) manager of the asset on screen —
 * the same helper every rental spec carries, copied rather than shared so a
 * change to the managers screen breaks the spec that asserts on it.
 *
 * @param {import('@playwright/test').Page} page
 */
async function grantManagerBySearch(page) {
    const dialog = await openSectionEditor(page, 'gestionnaires-edit');
    await page.locator('#rental-manager-search').fill('Powell');
    const result = page.locator('#rental-manager-results button').first();
    await expect(result).toBeVisible();
    await result.click();
    await dialog.getByRole('button', { name: 'Enregistrer les gestionnaires' }).click();
    await expect(page.getByText('Les gestionnaires ont été enregistrés.')).toBeVisible();
}
