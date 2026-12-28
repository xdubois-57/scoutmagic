// End-to-end: finance — the « Zone de danger » really sends its request.
//
// WHY THIS SCENARIO EXISTS (issue #2160)
// ----------------------------------------------------------------------------
// The two confirmations follow each other: ask() then prompt(). The first
// dialog finishes closing AFTER the second has opened, and its late
// `hidden.bs.modal` used to cancel the second one, leaving it on screen and
// dead: no request ever left. Only Bootstrap's real transitions, in a real
// browser, show it — the unit tests stubbed both answers.
import { expect, test } from '@playwright/test';

import { loginAsAdmin } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { openModal } from '../support/modal.js';

const ACCOUNT_NAME = `Caisse zone de danger E2E ${Date.now()}`;

test('both confirmations of the danger zone lead to one request and a visible result', async ({ page }) => {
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
    /** @type {Array<{action: string, account_id: number}>} */
    const sent = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/config/finance/danger')) {
            sent.push(request.postDataJSON());
        }
    });

    await loginAsAdmin(page);
    await answerCookieBanner(page);

    await page.goto('/config/finance/accounts', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'Nouveau compte' }).click();
    await page.getByLabel(/^Nom \*$/).fill(ACCOUNT_NAME);
    await page.getByLabel('Type').selectOption({ label: 'Caisse' });
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('row', { name: new RegExp(ACCOUNT_NAME) })).toBeVisible();

    await page.goto('/config/finance', { waitUntil: 'load' });
    await page.getByLabel('Compte').selectOption({ label: ACCOUNT_NAME });

    const ask = await openModal(page, 'sm-confirm-modal', () => page
        .getByRole('button', { name: 'Supprimer les mouvements' }).click());
    const prompt = await openModal(page, 'sm-confirm-modal', () => ask
        .getByRole('button', { name: 'Supprimer', exact: true }).click());
    await prompt.getByRole('textbox').fill('SUPPRIMER');
    // No closeModal(): the dialog gives up its id the moment it is answered.
    await prompt.getByRole('button', { name: 'Supprimer', exact: true }).click();

    await expect(page.locator('#danger-status'))
        .toContainText('0 mouvement(s) et 0 solde(s) de référence supprimé(s).');
    expect(sent).toHaveLength(1);
    expect(sent[0].action).toBe('delete_movements');
    // Nothing left in the way: a trial click fails on a button that a leftover
    // dialog or backdrop still covers.
    await page.getByRole('button', { name: 'Supprimer les mouvements' }).click({ trial: true });
    // The keyboard is back where it was, not dropped on the page.
    await expect(page.getByRole('button', { name: 'Supprimer les mouvements' })).toBeFocused();
    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
