// End-to-end: the SOS Staff d'U pages (/admin/sos and its two sub-pages,
// issue #1026) — the dashboard's one-click correction of the redirection,
// the duty grid's three-state cell cycle whose every click re-posts the
// whole month, and the phone's full-screen day sheet (issue #1024).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The grid's state lives in a JS object seeded from Twig (the
// `sos-admin-data` island), mutated in place on every click, and saved by
// serialising the ENTIRE month back to /admin/sos/oncall — there is no
// per-cell endpoint and no save button. A serialization drift, a CSP
// regression or a listener mishap silently turns the roster read-only,
// while PHPUnit — posting its own arrays — stays green. The on-call
// roster is what the unit's public emergency number redirects to, so
// "the grid still saves" is worth its own scenario.
//
// The DESKTOP grid and the PHONE layout are two scenarios of their own: the
// phone layout is not a second rendering of the same cells — it is a list
// of days plus one edit sheet, at a viewport where the grid does not exist
// at all.
//
// WHAT IT DELIBERATELY LEAVES ALONE
// ----------------------------------------------------------------------------
// /config/sos (the OVH credential wizard) — every step of it calls the
// real OVH API, which a hermetic suite cannot depend on. The redirect
// application task is Tests\Modules\SosStaff territory.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { waitForSosJsReady } from '../support/sos.js';
import { waitForServerResponse } from '../support/response.js';

/**
 * Puts the roster back the way the harness provisioned it — empty.
 *
 * Every scenario here writes to the SAME shared instance, and each one
 * already clears up after itself on the happy path. This exists for the
 * unhappy one: an assertion that stops a scenario half-way leaves a duty
 * behind, and a duty is not local to this page — it decides who the SOS
 * number rings, it schedules redirect transitions, and the calendar
 * renders it as a virtual event for every later spec to trip over.
 *
 * It reuses the page's own endpoint rather than reaching into the
 * database: /admin/sos/oncall replaces a whole month in one call (module
 * spec §2.6), so posting an empty month IS the reset. Going through
 * `window.ScoutMagicApi` means the real CSRF token and the real session,
 * with no second copy of either.
 *
 * Silent when there is nothing to clean: a scenario that failed before
 * signing in lands on /login, where the island does not exist.
 *
 * @param {import('@playwright/test').Page} page
 */
async function resetOnCallRoster(page) {
    // Wrapped whole: clean-up must never be what turns a passing scenario
    // red, nor add a second, confusing failure on top of a real one. A
    // closed context, a session that expired, a page that never loaded —
    // all of them mean "nothing to restore", not "something went wrong".
    try {
        await page.goto('/admin/sos/planning', { waitUntil: 'domcontentloaded' });
        await waitForSosJsReady(page);

        // The two months these scenarios can have written to: the one the
        // page opens on, and the next one. Read off the island rather than
        // computed from this process's clock, which need not agree with
        // the server's date.
        const months = await page.evaluate(() => {
            const island = window.ScoutMagicApi && window.ScoutMagicApi.pageData('sos-admin-data');
            if (!island) {
                return null;
            }
            return [
                { year: island.year, month: island.month },
                island.month === 12
                    ? { year: island.year + 1, month: 1 }
                    : { year: island.year, month: island.month + 1 },
            ];
        });
        if (months === null) {
            return;
        }

        // Each month is opened before it is emptied: a save carries the
        // version of the month it replaces (issue #1520), which only that
        // month's own page knows.
        for (const month of months) {
            const param = `${month.year}-${String(month.month).padStart(2, '0')}`;
            await page.goto(`/admin/sos/planning?month=${param}`, { waitUntil: 'domcontentloaded' });
            await waitForSosJsReady(page);
            await page.evaluate(() => {
                const island = window.ScoutMagicApi.pageData('sos-admin-data');
                return window.ScoutMagicApi.postJson('/admin/sos/oncall', {
                    year: island.year,
                    month: island.month,
                    version: island.version,
                    cells: [],
                });
            });
        }
    } catch {
        // Deliberately swallowed — see above.
    }
}

test.afterEach(async ({ page }) => {
    await resetOnCallRoster(page);
});

// ============================================================================
// The dashboard corrects a wrong redirection in ONE click (issue #1026).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The correction is a button, a POST that asks the provider to change and
// then READS IT BACK, and a block redrawn from the answer — three pieces of
// browser-side wiring (the script loaded on a page with no grid, the CSRF
// token, the swap) that PHPUnit sees only as strings and Vitest only in
// jsdom. The harness's simulated line (scripts/e2e-support.php) starts with
// no forwarding while the unit chief, the roster's only member and so the
// default number, is the expected destination: a redirection that is
// INACTIVE where one is expected, which is exactly the « Réactiver » case.
//
// IT RUNS FIRST ON PURPOSE. The simulated line keeps what was written to it
// for the whole run, and the scenarios below move it (saving a duty for a
// day already due applies the redirection). Run later, this one would find
// a redirection that is already right and nothing to correct.
// ============================================================================
test('the dashboard reactivates an inactive redirection in one click, and moves between the three sub-pages', async ({ page }) => {
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    /** @type {string[]} */
    const serverErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.goto('/admin/sos', { waitUntil: 'load' });
    await waitForSosJsReady(page);

    // The page opens on the dashboard, with the same rail as the site's
    // other sub-pages: three tabs, in this order.
    const rail = page.locator('#sos-page-picker');
    await expect(rail.getByRole('link')).toHaveText(['Tableau de bord', 'Planning', 'Réglages']);
    await expect(rail.getByRole('link', { name: 'Tableau de bord' })).toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.locator('#planned-transitions-list')).toBeVisible();

    const block = page.locator('#sos-status-banner');
    await expect(block.getByRole('heading', { level: 2 })).toContainText('Redirection simulée inactive');
    await expect(page.locator('#sos-simulation-notice')).toContainText("la vraie ligne n'est pas pilotée");
    const button = block.getByRole('button', { name: 'Réactiver la redirection' });
    await expect(button).toBeVisible();

    // One click. No dialog is asked for, and the outcome is the site's
    // toast, with the verification behind it.
    const answered = waitForServerResponse(page, (response) => response.url().includes('/admin/sos/redirection'));
    await button.click();
    expect((await answered).ok()).toBe(true);
    await expect(page.locator('.toast-body', { hasText: 'Opérateur simulé' }).last()).toBeVisible();

    // The block was redrawn from what the provider now says; nothing is
    // left to correct, and no success text was written into the page.
    await expect(block.getByRole('heading', { level: 2 })).toContainText('Redirection simulée active');
    await expect(page.locator('#sos-redirect-sync')).toHaveCount(0);
    await page.reload({ waitUntil: 'load' });
    await expect(page.locator('#sos-redirect-sync'), 'the provider really changed').toHaveCount(0);

    // The two other sub-pages, one click each way.
    await rail.getByRole('link', { name: 'Planning' }).click();
    await waitForSosJsReady(page);
    await expect(page).toHaveURL(/\/admin\/sos\/planning$/);
    await expect(page.locator('#sos-page-picker').getByRole('link', { name: 'Planning' }))
        .toHaveAttribute('aria-current', 'page');
    await expect(page.locator('#oncall-save-status')).toBeAttached();

    await page.locator('#sos-page-picker').getByRole('link', { name: 'Réglages' }).click();
    await waitForSosJsReady(page);
    await expect(page).toHaveURL(/\/admin\/sos\/reglages$/);
    await expect(page.locator('#default-number-member')).toBeVisible();
    await expect(page.locator('#transition-hour')).toBeVisible();
    await expect(page.locator('#email-notifications-toggle')).toBeAttached();

    expect(serverErrors, 'the application returned a server error').toEqual([]);
    expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
});

test('the duty grid cycles a cell through its three states, saving the month on every click', async ({ page }) => {
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    /** @type {string[]} */
    const serverErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.goto('/admin/sos/planning', { waitUntil: 'load' });
    await waitForSosJsReady(page);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

    // The desktop table renders one clickable cell per staff member per
    // day; the harness's unit chief (Baden Powell) is its one column.
    // A mid-month day keeps the assertion independent of month edges.
    const cell = page.locator('td.sos-oncall-cell[data-date$="-15"]').first();
    await expect(cell).toBeVisible();
    const cellDate = await cell.getAttribute('data-date');
    const cellMember = await cell.getAttribute('data-member-id');
    /** The same cell, re-located after a reload. */
    const cellAgain = () => page.locator(`td.sos-oncall-cell[data-date="${cellDate}"][data-member-id="${cellMember}"]`);

    const saveStatus = page.locator('#oncall-save-status');

    /** Click the cell once and wait for the full-month save to answer. */
    async function clickAndSave() {
        const saved = waitForServerResponse(page, (response) => response.url().includes('/admin/sos/oncall'));
        await cellAgain().click();
        expect((await saved).ok()).toBe(true);
        // The outcome is a toast (issue #739); the line under the grid only
        // says a save is under way, and empties once it has answered.
        await expect(saveStatus).toHaveText('');
        await expect(page.locator('.toast-body', { hasText: 'Enregistré.' }).last()).toBeVisible();
    }

    // ---------------------------------------------------------------
    // First click: on call. The reload proves the month really landed.
    // ---------------------------------------------------------------
    await expect(cellAgain()).toHaveText('');
    await clickAndSave();
    await expect(cellAgain()).toHaveText('✓');

    await page.reload({ waitUntil: 'load' });
    await waitForSosJsReady(page);
    await expect(cellAgain(), 'the on-call mark must survive a reload').toHaveText('✓');

    // There used to be an assertion here that the phone rendering of this
    // same cell had moved with it (`#sos-mobile-grid .sos-oncall-cell`,
    // one class shared by a <td> and a <button>). That markup is gone: the
    // phone layout now lists days and edits them through a sheet, and for
    // the CURRENT month it starts at today — so this mid-month day has no
    // phone row at all after the 15th. Keeping the two in step is the next
    // scenario's job, at the viewport where the phone layout exists.

    // ---------------------------------------------------------------
    // Second click: unavailable. Third: back to blank — which also
    // leaves the shared instance's roster exactly as provisioned.
    // ---------------------------------------------------------------
    await clickAndSave();
    await expect(cellAgain()).toHaveText('✗');

    await clickAndSave();
    await expect(cellAgain()).toHaveText('');

    await page.reload({ waitUntil: 'load' });
    await waitForSosJsReady(page);
    await expect(cellAgain(), 'the cleared cell must survive a reload too').toHaveText('');

    expect(serverErrors, 'the application returned a server error').toEqual([]);
    expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
});

// ============================================================================
// The phone layout — a list of days, and ONE edit sheet for the whole month.
//
// WHY THIS SECOND SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The phone layout used to render every Staff d'U member inside every day of
// the month: roughly 250 stacked buttons, first names cut to one word at
// 0.65rem, and a ✓ / ✗ / — code with no legend anywhere. The members moved
// into a single sheet the day rows open, which means the two things this
// screen now promises are both invisible to the other two test stacks:
//
//  - the sheet is filled from the row that was tapped and stamped with that
//    day, so its three named buttons write the right member/day pair. Vitest
//    sees the wiring in jsdom, never against a real month rendered by Twig;
//  - a day row names the person who ACTUALLY receives the calls — the first
//    roster member marked on call (module spec §2.6). The server resolves it
//    on render, the browser re-resolves it after an edit, and only a real
//    round trip can show the two agreeing.
//
// It also needs a real viewport: the day list is `d-md-none` and the desktop
// grid is `d-none d-md-block`, so at desktop width the whole layout under
// test does not exist. Phone-sized emulation is the same approach
// specs/groups-discussion.spec.js and specs/breadcrumb-separator.spec.js take.
// ============================================================================
const PHONE = { width: 390, height: 844 };

test('on a phone the month is a list of days, and one sheet edits any of them', async ({ page }) => {
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    /** @type {string[]} */
    const serverErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    // Signed in at the default size, THEN narrowed: the consent banner is
    // fixed to the bottom of the viewport and covers the login form's own
    // button on an 844px-tall screen. Same order as groups-discussion.spec.js.
    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.setViewportSize(PHONE);

    await page.goto('/admin/sos/planning', { waitUntil: 'load' });
    await waitForSosJsReady(page);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

    // Scoped to the page's own <main>: the navigation renders menu
    // labels at three widths at once (drawer, bar, mega-menu), so a
    // page-wide name lookup can match four nodes for one visible string
    // and fail strict mode.
    const main = page.getByRole('main');

    const dayList = page.locator('#sos-day-list');
    await expect(dayList).toBeVisible();
    // The desktop grid is the other half of the same page and must stay out
    // of the way here — this scenario is about what a phone actually shows.
    await expect(page.locator('table.sos-grid')).toBeHidden();

    // ---------------------------------------------------------------
    // The running month starts at TODAY: past days are not editable in
    // practice, and they used to occupy the first two screens.
    // ---------------------------------------------------------------
    const firstRow = dayList.locator('.sos-day-row').first();
    await expect(firstRow, 'the current month opens on today').toHaveClass(/table-warning/);

    // Today's row must stay READABLE in both themes. Bootstrap's
    // `.table-warning` is a fixed pale yellow, while the row's « Par défaut »
    // line is `text-body-secondary` — light grey in the dark theme, which
    // made it vanish on a phone. Measured as WCAG contrast of the line's
    // colour against the cell's background, in each theme.
    for (const theme of ['light', 'dark']) {
        await page.evaluate((value) => document.documentElement.setAttribute('data-bs-theme', value), theme);
        const contrast = await firstRow.evaluate((row) => {
            const channels = (color) => color.match(/[\d.]+/g).map(Number);
            const luminance = ([r, g, b]) => {
                const [lr, lg, lb] = [r, g, b].map((value) => {
                    const v = value / 255;
                    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
                });
                return 0.2126 * lr + 0.7152 * lg + 0.0722 * lb;
            };
            const line = row.querySelector('[data-day-target]');
            const background = channels(getComputedStyle(row.querySelector('td')).backgroundColor).slice(0, 3);
            // `text-body-secondary` is a 75 %-opaque colour: measuring it as
            // if it were solid would overstate the contrast, so it is
            // composited over the background it is actually drawn on.
            const [fr, fg, fb, alpha = 1] = channels(getComputedStyle(line).color);
            const foreground = [fr, fg, fb].map((value, i) => alpha * value + (1 - alpha) * background[i]);
            const lighter = Math.max(luminance(foreground), luminance(background));
            const darker = Math.min(luminance(foreground), luminance(background));
            return (lighter + 0.05) / (darker + 0.05);
        });
        expect(contrast, `today's row is readable in the ${theme} theme`).toBeGreaterThanOrEqual(4.5);
    }
    // Back to the theme the rest of the scenario was written for.
    await page.evaluate(() => document.documentElement.removeAttribute('data-bs-theme'));
    await expect(main.getByRole('link', { name: "Aller à aujourd'hui" })).toBeVisible();

    // ---------------------------------------------------------------
    // Any other month is shown whole — and gives this scenario a day
    // that is not today, so editing it can never set off the
    // "apply the redirection immediately" path (module spec §3).
    // ---------------------------------------------------------------
    await main.getByRole('link', { name: 'Mois suivant' }).click();
    // « Mois suivant » is an ordinary <a href>, so this is a full page
    // load and sos-admin.js has to run again before any row answers a tap.
    // toBeVisible() below proves the list rendered, which is not the same
    // thing — and this is the exact navigation whose missing wait made the
    // sheet "never open" in CI.
    await waitForSosJsReady(page);
    await expect(dayList).toBeVisible();
    await expect(
        dayList.locator('.sos-day-row.table-warning'),
        'another month has no today to highlight',
    ).toHaveCount(0);

    const row = dayList.locator('.sos-day-row').nth(14);
    const rowDate = await row.getAttribute('data-date');
    const rowLabel = await row.getAttribute('data-date-label');
    /** The same row, re-located after a reload. */
    const rowAgain = () => dayList.locator(`.sos-day-row[data-date="${rowDate}"]`);
    const rowTarget = () => rowAgain().locator('[data-day-target]');

    // ---------------------------------------------------------------
    // Tapping a row fills the single sheet with THAT day.
    // ---------------------------------------------------------------
    const sheet = page.locator('#sos-day-sheet');
    await expect(sheet).toBeHidden();
    await row.click();
    await expect(sheet).toBeVisible();
    // The date written out in full, exactly as the row carries it — read
    // off the page rather than composed here, so this survives any month.
    await expect(page.locator('#sos-day-sheet-title')).toHaveText(rowLabel);

    // ---------------------------------------------------------------
    // Issue #1024: on a phone the sheet is the WHOLE usable screen, not a
    // 30vh strip under a greyed-out planning. Measured, not assumed: the
    // class that asks for it is worth nothing if a rule stops applying.
    // ---------------------------------------------------------------
    const sheetBox = await sheet.boundingBox();
    expect(sheetBox.y, 'the sheet starts at the top of the screen').toBeLessThanOrEqual(1);
    expect(sheetBox.height, 'and reaches the bottom of it').toBeGreaterThanOrEqual(PHONE.height - 1);
    const closeButton = sheet.getByRole('button', { name: 'Fermer' });
    await expect(closeButton, 'an obvious way back to the planning').toBeVisible();
    await expect(closeButton).toContainText('Fermer');
    // At the right edge of the header, not against the title: Bootstrap
    // pushes only its own .btn-close there, a labelled button must ask.
    // Measured with a SHORT title: a long date fills the line and pushes the
    // button to the edge by itself, which hid the defect from this scenario.
    const sheetTitle = page.locator('#sos-day-sheet-title');
    await sheetTitle.evaluate((node) => { node.textContent = 'Jour'; });
    const closeBox = await closeButton.boundingBox();
    expect(
        sheetBox.x + sheetBox.width - (closeBox.x + closeBox.width),
        'the close button sits at the right edge of the header',
    ).toBeLessThanOrEqual(24);
    await sheetTitle.evaluate((node, label) => { node.textContent = label; }, rowLabel);

    // The harness's unit chief is the roster's one member; their full name
    // is compared against itself rather than against a string written here.
    const memberName = (await sheet.locator('[data-member-name]').first().textContent()).trim();
    const memberBlock = sheet.locator('[data-sheet-member-id]').first();

    /** Press one of the three named buttons and wait for the month to land. */
    async function press(label) {
        const saved = waitForServerResponse(page, (response) => response.url().includes('/admin/sos/oncall'));
        await memberBlock.getByRole('button', { name: label, exact: true }).click();
        expect((await saved).ok()).toBe(true);
        await expect(page.locator('#sos-day-sheet-status')).toHaveText('');
        await expect(page.locator('.toast-body', { hasText: 'Enregistré.' }).last()).toBeVisible();
    }

    // ---------------------------------------------------------------
    // « Garde » — a named state, reachable without pressing through the
    // other two, which is what the single cycling button forced.
    // ---------------------------------------------------------------
    await press('Garde');
    await expect(rowTarget(), 'the row now names whoever takes the calls').toHaveText(memberName);

    await page.reload({ waitUntil: 'load' });
    await waitForSosJsReady(page);
    await expect(rowTarget(), 'the duty must survive a reload').toHaveText(memberName);

    // ---------------------------------------------------------------
    // « Indispo », then « Rien » — which also leaves the shared
    // instance's roster exactly as it was provisioned.
    // ---------------------------------------------------------------
    await rowAgain().click();
    await expect(sheet).toBeVisible();
    await press('Indispo');
    await expect(
        rowTarget(),
        'an unavailability is not a duty — the day falls back to the default number',
    ).toContainText('Par défaut');

    await press('Rien');
    await page.reload({ waitUntil: 'load' });
    await waitForSosJsReady(page);
    await expect(rowTarget()).toContainText('Par défaut');

    // ---------------------------------------------------------------
    // Issue #1024: a long roster scrolls INSIDE the sheet and nothing is
    // cut off at the bottom of the screen. The harness has one Staff d'U
    // member, so the roster is made long here by repeating that member's
    // block in the page — the sheet's own behaviour is what is measured,
    // not the data behind it.
    // ---------------------------------------------------------------
    await rowAgain().click();
    await expect(sheet).toBeVisible();
    await sheet.evaluate((node) => {
        const block = node.querySelector('[data-sheet-member-id]');
        for (let i = 0; i < 14; i += 1) {
            block.parentElement.appendChild(block.cloneNode(true));
        }
    });
    const body = sheet.locator('.offcanvas-body');
    expect(
        await body.evaluate((node) => node.scrollHeight > node.clientHeight),
        'a long roster overflows the body, which scrolls',
    ).toBe(true);
    const lastBlock = sheet.locator('[data-sheet-member-id]').last();
    await lastBlock.scrollIntoViewIfNeeded();
    const lastRien = lastBlock.getByRole('button', { name: 'Rien', exact: true });
    await expect(lastRien).toBeInViewport({ ratio: 1 });
    // The header never scrolls away with the roster: the day and the way
    // back stay in view.
    await expect(page.locator('#sos-day-sheet-title')).toBeInViewport({ ratio: 1 });
    await expect(closeButton).toBeInViewport({ ratio: 1 });

    // « Fermer » brings the planning back.
    await closeButton.click();
    await expect(sheet).toBeHidden();
    await expect(dayList).toBeVisible();

    expect(serverErrors, 'the application returned a server error').toEqual([]);
    expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
});

// ============================================================================
// The default-number warning is CONDITIONAL.
//
// WHY THIS THIRD SCENARIO EXISTS
// ----------------------------------------------------------------------------
// Saving the default number really does re-route the unit's emergency line
// on the spot — but only on a day nobody is on call, since an explicit duty
// governs the day instead (SosAdminController::applyImmediatelyIfTodayUsesDefault()).
// The screen says so before the save, and only when it is true: a permanent
// warning that is wrong half the time ends up ignored, which is worse than
// none. Whether it is true depends on data nothing else in this suite
// changes, so the scenario changes it itself and reads the page back both
// ways round.
// ============================================================================
test('the default-number warning shows only when today has no on-call', async ({ page }) => {
    /** @type {string[]} */
    const serverErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.goto('/admin/sos/planning', { waitUntil: 'load' });
    await waitForSosJsReady(page);

    // Today according to the SERVER, never to this process's clock: the
    // desktop grid marks its own row, and a timezone difference between the
    // two would make this scenario edit the wrong day.
    const todayCell = page.locator('tr.is-today td.sos-oncall-cell').first();
    await expect(todayCell).toBeVisible();
    const today = await todayCell.getAttribute('data-date');
    const cellAgain = () => page.locator(`tr.is-today td.sos-oncall-cell[data-date="${today}"]`).first();

    // The warning belongs to the default-number control, which lives in
    // Réglages since issue #1026: the planning edits, the settings page
    // is where it is read back.
    const warning = page.locator('#default-number-immediate-warning');
    async function openSettings() {
        await page.goto('/admin/sos/reglages', { waitUntil: 'load' });
        await waitForSosJsReady(page);
    }
    async function openPlanning() {
        await page.goto('/admin/sos/planning', { waitUntil: 'load' });
        await waitForSosJsReady(page);
    }

    /** Click today's cell once and wait for the full-month save to answer. */
    async function cycleToday() {
        const saved = waitForServerResponse(page, (response) => response.url().includes('/admin/sos/oncall'));
        await cellAgain().click();
        expect((await saved).ok()).toBe(true);
        // The outcome is a toast (issue #739); the line under the grid only
        // says a save is under way, and empties once it has answered.
        await expect(page.locator('#oncall-save-status')).toHaveText('');
        await expect(page.locator('.toast-body', { hasText: 'Enregistré.' }).last()).toBeVisible();
    }

    // The warning follows the duty IN FORCE NOW (issue #1102), and before the
    // changeover hour that is still yesterday's: put the changeover at
    // midnight for this scenario, so today's duty is the one in force
    // whatever hour CI runs at, and put it back afterwards.
    await openSettings();
    const hourInput = page.locator('#transition-hour');
    const originalHour = await hourInput.inputValue();
    async function setChangeover(hour) {
        const saved = waitForServerResponse(page, (response) => response.url().includes('/admin/sos/settings'));
        await hourInput.fill(hour);
        await hourInput.dispatchEvent('change');
        expect((await saved).ok()).toBe(true);
    }
    await setChangeover('00:00');

    // As provisioned, nobody is on call today — so the save really would
    // re-route the line, and the warning is there to say so.
    await openSettings();
    await expect(warning).toBeVisible();
    await expect(warning).toContainText("Aujourd'hui n'a pas de garde attribuée");

    // Put somebody on call today: the default number no longer governs it,
    // so saving one would change nothing today and the warning must go.
    await openPlanning();
    await cycleToday();
    await openSettings();
    await expect(warning, 'a day with an explicit duty is not re-routed by the default number').toHaveCount(0);

    // Back through « indisponible » to blank — which also leaves the shared
    // instance exactly as it was found.
    await openPlanning();
    await cycleToday();
    await cycleToday();
    await openSettings();
    await expect(warning).toBeVisible();

    await setChangeover(originalHour);
    expect(serverErrors, 'the application returned a server error').toEqual([]);
});

// ============================================================================
// Where the calls go RIGHT NOW comes from the provider, not from the planning.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// Issue #750 put the provider's own reading at the top of the page, apart
// from the planning, because the two can disagree and the reader has to
// know which is the fact. The harness arms test_tools' simulated telephony
// (scripts/e2e-support.php, ARCHITECTURE.md §8.63), so this reading is a
// real round trip through Api\PhoneProviderInterface — a line whose number
// no real provider uses — rather than the « no provider » warning, which
// is all a hermetic suite would otherwise ever see.
// ============================================================================
test('the page says where the calls go, as read from the provider', async ({ page }) => {
    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.goto('/admin/sos', { waitUntil: 'load' });

    const banner = page.locator('#sos-status-banner');
    await expect(banner).toBeVisible();
    await expect(banner.getByRole('heading', { level: 2 })).toContainText('Redirection simulée');
    await expect(page.locator('#sos-simulation-notice')).toContainText("la vraie ligne n'est pas pilotée");
    await expect(banner, 'the SOS number is the simulated line').toContainText('+3220000000');
    await expect(page.getByText('Aucun fournisseur de téléphonie', { exact: false })).toHaveCount(0);
});
