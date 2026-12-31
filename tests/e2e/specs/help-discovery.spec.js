// End-to-end: « Le saviez-vous ? », the discovery dialog (ARCHITECTURE.md
// §8.95).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// Every other layer tests one half of this feature and cannot reach the
// other. The PHP tests decide which topics are eligible and what the
// endpoint writes; the Vitest spec walks the cards in a jsdom with a fake
// fetch. Neither ever puts the two together, and the join is where this
// feature actually lives: a server that decides there is a dialog, a
// template that renders it, a script the CSP has to allow, a Bootstrap
// modal that really opens, and ONE call back that has to reach a route
// wired in the composition root with a CSRF token the page carries. Any
// one of those can be wrong while both suites stay green.
//
// It is also the one place the *closing* is provable end to end: the tips
// come back on every page load until the dialog is closed once, so
// « the second page has no dialog » is the assertion that says the write
// happened, travelled and was read back.
//
// THE FIXTURE HAS THE FEATURE OFF, AND THIS SPEC TURNS IT ON FOR ITSELF.
// scripts/e2e-support.php sets `help_discovery_enabled` to 0 when it
// provisions the instance: a modal's backdrop intercepts pointer events,
// and with it on, forty-four scenarios that have nothing to do with the
// help could no longer click anything at all. This one switches it back
// through the application's own settings endpoint — the same call the
// Réglages page makes — so nothing here bypasses the site to set up.
import { test, expect } from '@playwright/test';
import { loginAsAdmin, loginWithCredentials, logoutControl } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { answerConfirmation, waitForConfirmReady } from '../support/confirm-dialog.js';
import { closeModal, openModal } from '../support/modal.js';
import { seedIncompleteProfileAccount } from '../support/incomplete-profile.js';

const DIALOG_ID = 'help-discovery-modal';

/**
 * Turns the tips on (or off) through `POST /config/settings/update`, the
 * endpoint the Réglages page itself posts to — CSRF token included, read
 * from the page the browser is already on.
 *
 * @param {import('@playwright/test').Page} page
 * @param {boolean} enabled
 */
async function setDiscoveryEnabled(page, enabled) {
    const answer = await page.evaluate(async (value) => {
        const token = document.querySelector('meta[name="csrf-token"]');
        const response = await fetch('/config/settings/update', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                key: 'help_discovery_enabled',
                value,
                _csrf_token: token instanceof HTMLMetaElement ? token.content : '',
            }),
        });
        return { status: response.status, body: await response.json() };
    }, enabled ? '1' : '0');

    expect(answer.status, 'the settings endpoint answered').toBe(200);
    expect(answer.body.success, 'the setting was accepted').toBe(true);
}

test('a tip is offered, walked and closed — and then leaves the reader alone', async ({ page }) => {
    await loginAsAdmin(page);

    // Deliberately BEFORE answering the cookie banner: the setting is
    // turned on through a fetch, which needs no click, so the next
    // navigation is the state every account really meets on its first
    // page after signing in — tips armed, banner still up.
    await page.goto('/config/settings', { waitUntil: 'domcontentloaded' });
    await setDiscoveryEnabled(page, true);

    // ---- Nothing is offered over the consent banner -------------------
    // The banner is at z-index 1035 and a modal backdrop at 1050, so a
    // dialog here would cover the decision the site is asking for AND
    // swallow every click aimed at it — and dismissing it to get through
    // is a close, which consumes the batch and snoozes the account for a
    // day. Asserted before the click below, because otherwise this
    // regression surfaces as an unexplained timeout on « Tout accepter ».
    await page.goto('/', { waitUntil: 'load' });
    await expect(
        page.locator('#help-discovery-modal'),
        'no tip may stack on top of the cookie banner',
    ).toHaveCount(0);

    await answerCookieBanner(page, { accept: true });

    // ---- The dialog opens on an ordinary page -------------------------
    // The tip offers itself on load, so the gesture that opens it is the
    // visit.
    const dialog = await openModal(page, DIALOG_ID, () => page.goto('/', { waitUntil: 'load' }));
    await expect(dialog.getByText('Le saviez-vous ?')).toBeVisible();

    const position = dialog.locator('[data-discovery-position]');
    const cards = dialog.locator('[data-discovery-card]');
    const total = await cards.count();
    expect(total, 'the batch is not empty and is bounded by help_discovery_batch_size')
        .toBeGreaterThan(1);
    await expect(position).toHaveText(`1 / ${total}`);

    // One card at a time — the walk is the whole component.
    await expect(cards.nth(0)).toBeVisible();
    await expect(cards.nth(1)).toBeHidden();

    const firstId = await cards.nth(0).getAttribute('data-discovery-id');
    const secondId = await cards.nth(1).getAttribute('data-discovery-id');
    expect(firstId, 'a card names the topic it shows').toBeTruthy();
    expect(secondId).not.toBe(firstId);

    await dialog.getByRole('button', { name: 'Suivant' }).click();
    await expect(position).toHaveText(`2 / ${total}`);
    await expect(cards.nth(0)).toBeHidden();
    await expect(cards.nth(1)).toBeVisible();

    // ---- Closing writes, once ----------------------------------------
    // Walk to the last card, where « Suivant » becomes « Terminé ».
    for (let step = 2; step < total; step++) {
        await dialog.getByRole('button', { name: 'Suivant' }).click();
    }
    await expect(position).toHaveText(`${total} / ${total}`);

    const recorded = page.waitForResponse(
        (response) => response.url().includes('/api/aide/decouverte') && response.request().method() === 'POST',
    );
    await closeModal(page, DIALOG_ID, () => dialog.getByRole('button', { name: 'Terminé' }).click());
    const written = await recorded;
    expect(written.status(), 'the close reached the endpoint').toBe(200);
    expect(JSON.parse(written.request().postData() || '{}').action).toBe('close');

    // ---- And it stays closed ------------------------------------------
    // The delay is `help_discovery_interval_hours` (24 by default), so the
    // very next page must carry no dialog at all — not a hidden one. That
    // is a server decision: the global is simply not set.
    await page.goto('/notifications', { waitUntil: 'load' });
    await expect(page.locator('#help-discovery-modal')).toHaveCount(0);

    // ---- Never on the help itself -------------------------------------
    await page.goto('/aide', { waitUntil: 'load' });
    await expect(page.locator('#help-discovery-modal')).toHaveCount(0);

    // ---- « Revoir les astuces » puts it all back ----------------------
    await page.goto('/account/preferences', { waitUntil: 'load' });
    await waitForConfirmReady(page);

    const revoir = page.getByRole('button', { name: 'Revoir les astuces' });
    await expect(revoir, 'offered because this account has now seen some').toBeVisible();
    // The reset clears the delay too: the tip is offered again at once.
    const offeredAgain = await openModal(page, DIALOG_ID, async () => {
        await revoir.click();
        await answerConfirmation(page);
    });
    await expect(
        page.getByRole('alert').filter({ hasText: 'Les astuces vous seront proposées à nouveau' })
    ).toBeVisible();

    // A failed snooze is visible and retryable; only the acknowledged
    // HTTP/application success may dismiss it and persist seven days.
    const submittedActions = [];
    const interceptDiscovery = async (route) => {
        submittedActions.push(route.request().postDataJSON().action);
        if (submittedActions.length === 1) {
            await route.fulfill({ status: 503, json: { success: false, error: 'Le report ne peut pas être enregistré. Réessayez.' } });
        } else {
            await route.continue();
        }
    };
    await page.route('**/api/aide/decouverte', interceptDiscovery);
    const snooze = offeredAgain.getByRole('button', { name: 'Pas avant une semaine', exact: true });
    await snooze.click();
    await expect(offeredAgain.locator('[data-discovery-error]')).toHaveText(/Le report ne peut pas être enregistré\. Réessayez\./);
    await expect(offeredAgain.locator('[data-discovery-error]')).toBeVisible();
    await expect(offeredAgain.locator('.btn-primary:visible')).toHaveCount(1);
    await expect(offeredAgain).toBeVisible();
    await expect(snooze).toBeEnabled();
    const retry = page.getByRole('button', { name: 'Réessayer', exact: true });
    await offeredAgain.locator('[data-bs-dismiss="modal"]').first().focus();
    await page.keyboard.press('Tab');
    await expect(retry, 'retry must be reachable inside the modal focus trap').toBeFocused();
    // Dismissing an already-failed choice must not silently replace the
    // requested week with an ordinary close: the dialog comes back with its
    // error and « Réessayer » — a toast carries no action (#1657).
    const reopened = await openModal(page, DIALOG_ID, () =>
        offeredAgain.locator('[data-bs-dismiss="modal"]').first().click());
    await expect(reopened.locator('[data-discovery-error]')).toBeVisible();
    await expect(page.locator('.toast button', { hasText: 'Réessayer' })).toHaveCount(0);
    const reopenedRetry = reopened.getByRole('button', { name: 'Réessayer', exact: true });
    const snoozed = page.waitForResponse((response) =>
        response.url().includes('/api/aide/decouverte') && response.request().method() === 'POST');
    await closeModal(page, DIALOG_ID, () => reopenedRetry.press('Enter'));
    const saved = await snoozed;
    expect(saved.status(), 'a real retry reached the server successfully').toBe(200);
    expect(await saved.json()).toEqual({ success: true });
    expect(submittedActions, 'hiding must not overwrite snooze with close').toEqual(['snooze', 'snooze']);
    await page.unroute('**/api/aide/decouverte', interceptDiscovery);
    await page.goto('/notifications', { waitUntil: 'load' });
    await expect(page.locator('#help-discovery-modal')).toHaveCount(0);

    // Leave the instance as the fixture provisioned it. Reset once more,
    // then consume the tips before disabling discovery for the other specs.
    await page.goto('/account/preferences', { waitUntil: 'load' });
    await waitForConfirmReady(page);
    const finalBatch = await openModal(page, DIALOG_ID, async () => {
        await page.getByRole('button', { name: 'Revoir les astuces' }).click();
        await answerConfirmation(page);
    });
    await closeModal(page, DIALOG_ID, () =>
        finalBatch.getByRole('button', { name: 'Ne plus me proposer' }).click());
    await page.goto('/config/settings', { waitUntil: 'domcontentloaded' });
    await setDiscoveryEnabled(page, false);
});

// ---------------------------------------------------------------------------
// #1777 — nothing optional is offered over the mandatory profile completion.
//
// An account created by a first sign-in through a confirmed secondary address
// has no first or last name. Every non-public page then redirects to
// « Avant de continuer », so the dialog's call to /api/aide/decouverte got the
// completion form back instead of JSON and « Ne plus me proposer » answered
// « Votre choix n'a pas pu être enregistré ». The PHP tests decide that the
// dialog is withheld; only a browser can show that the choice is then really
// recorded, by the real endpoint, once the profile is complete.
test('no tip over the profile completion — and the choice is recorded once it is complete', async ({ page, browser, baseURL }) => {
    // Tips armed for the instance, as the scenario above does.
    await loginAsAdmin(page);
    await page.goto('/config/settings', { waitUntil: 'domcontentloaded' });
    try {
        await setDiscoveryEnabled(page, true);

        const account = await seedIncompleteProfileAccount(`p${Date.now().toString(36)}`);
        const visitor = await browser.newContext({ baseURL });
        try {
            const reader = await visitor.newPage();
            /** @type {string[]} */
            const pageErrors = [];
            reader.on('pageerror', (error) => pageErrors.push(error.message));
            /** @type {string[]} */
            const serverErrors = [];
            reader.on('response', (response) => {
                if (response.status() >= 500) {
                    serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
                }
            });

            // The home page is public, so the gate lets the sign-in land there;
            // it is every other page that sends the account to the form.
            await loginWithCredentials(reader, account.email, account.password);
            await answerCookieBanner(reader, { accept: true });

            // ---- Nothing is offered while the profile is incomplete --------
            // On the form itself, then on the public pages the gate lets through,
            // the home page first among them (a tip there would meet the same
            // redirect on its first click).
            // Reloaded after the banner is answered: the banner is the other
            // reason a tip is withheld, and it has to be out of the way for
            // this assertion to mean anything.
            for (const path of ['/', '/account/complete-profile', '/rgpd']) {
                await reader.goto(path, { waitUntil: 'load' });
                await expect(reader.locator('#help-discovery-modal'), `no tip on ${path}`).toHaveCount(0);
                await expect(reader.locator('#welcome-modal'), `no welcome dialog on ${path}`).toHaveCount(0);
            }

            // ---- Completing the profile stays mandatory ---------------------
            await reader.goto('/notifications', { waitUntil: 'load' });
            await expect(reader).toHaveURL(/\/account\/complete-profile$/);

            await reader.getByLabel(/^Prénom \*$/).fill('Camille');
            await reader.getByLabel(/^Nom \*$/).fill('Renard');
            await reader.getByRole('button', { name: 'Enregistrer et continuer' }).click();
            await reader.waitForURL('**/', { waitUntil: 'load' });

            // ---- Withheld, not consumed: the tips are still there -----------
            const dialog = await openModal(reader, DIALOG_ID, () => reader.goto('/', { waitUntil: 'load' }));
            await expect(dialog.getByText('Le saviez-vous ?')).toBeVisible();

            // ---- And the refusal is really recorded -------------------------
            // The real endpoint's JSON, not only the modal going away.
            const recorded = reader.waitForResponse(
                (response) => response.url().includes('/api/aide/decouverte') && response.request().method() === 'POST',
            );
            await closeModal(reader, DIALOG_ID, () =>
                dialog.getByRole('button', { name: 'Ne plus me proposer' }).click());
            const answer = await recorded;
            expect(answer.status(), 'the refusal reached the endpoint').toBe(200);
            expect(await answer.json()).toEqual({ success: true });
            await expect(reader.getByText('Votre choix n\'a pas pu être enregistré')).toHaveCount(0);

            // Gone on the next page, and still gone after signing out and in.
            await reader.goto('/notifications', { waitUntil: 'load' });
            await expect(reader.locator('#help-discovery-modal')).toHaveCount(0);

            await logoutControl(reader).click();
            await expect(reader.getByText('Vous avez été déconnecté.')).toBeVisible();
            await loginWithCredentials(reader, account.email, account.password);
            await expect(reader.locator('#help-discovery-modal')).toHaveCount(0);

            // A broken public page has no modal either: say the pages were fine.
            expect(serverErrors, 'the application returned a server error').toEqual([]);
            expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
        } finally {
            await visitor.close();
        }
    } finally {
        // Leave the instance as the fixture provisioned it — even when an
        // assertion above failed, so a red scenario cannot leave a modal armed
        // for the ones that follow.
        await page.goto('/config/settings', { waitUntil: 'domcontentloaded' });
        await setDiscoveryEnabled(page, false);
    }
});
