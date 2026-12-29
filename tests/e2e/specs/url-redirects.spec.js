// End-to-end: an old link of the site, pointed at one of its pages
// (issue #2201).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The rule is written by a dialog that never decides anything — the server
// reads the pasted link and refuses — and followed by the front controller
// when no route answers, behind the real web server's rewriting. Only a real
// browser over the real server sees the whole chain: paste, title of the
// destination, refusal of a page's own address, the old link opened by
// somebody who is not signed in, the count, and « page introuvable » again
// once the rule is gone. It deletes what it created.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { openModal } from '../support/modal.js';
import { waitForServerResponse } from '../support/response.js';

const OLD_PATH = `/v4-e2e-${Date.now()}/nouvelles.php`;

test('an old link pasted in the dialog leads to its page until the redirection is deleted', async ({ page, playwright, baseURL }) => {
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    // A 500 on the destination's title is hidden by the script's fallback.
    /** @type {string[]} */
    const serverErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`${response.status()} ${response.url()}`);
        }
    });

    await autoConfirm(page);
    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.goto('/config/redirections', { waitUntil: 'domcontentloaded' });

    const dialog = await openModal(page, 'redirect-modal', () =>
        page.getByRole('button', { name: 'Ajouter une redirection' }).click());

    // The address of a page is refused, in the field it was typed in.
    const source = dialog.getByLabel('Chemin de l\'ancienne adresse');
    await source.fill('/login');
    await source.blur();
    await expect(dialog.getByText('Cette adresse appartient à une page du site')).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();

    // The path alone is read whatever `base_url` this server was given.
    const link = dialog.getByLabel('Coller un ancien lien');
    await link.fill(`${OLD_PATH}?xsrf_token=abc&uuid=A1`);
    await link.blur();
    await expect(source).toHaveValue(OLD_PATH);
    await expect(dialog.getByLabel('Nom du paramètre')).toHaveValue('uuid');
    await expect(dialog.getByLabel('Valeur du paramètre')).toHaveValue('A1');

    const destination = dialog.getByLabel('Chemin de la destination');
    await destination.fill('/login');
    await destination.blur();
    await expect(dialog.getByText('Page du site : «')).toBeVisible();

    const saved = waitForServerResponse(page, (response) => response.url().endsWith('/config/redirections/enregistrement'));
    await dialog.getByRole('button', { name: 'Enregistrer' }).click();
    expect((await saved).status()).toBe(200);
    const row = page.locator('#redirect-table tbody tr', { hasText: OLD_PATH });
    await expect(row.getByText('Active', { exact: true })).toBeVisible();

    // Somebody who is not signed in follows the old link.
    const visitor = await playwright.request.newContext({ baseURL });
    const followed = await visitor.get(`${OLD_PATH}?uuid=A1&utm_source=x`, { maxRedirects: 0 });
    expect(followed.status()).toBe(302);
    expect(followed.headers().location).toMatch(/\/login$/);
    expect((await visitor.get(`${OLD_PATH}?uuid=B2`, { maxRedirects: 0 })).status()).toBe(404);

    await expect(async () => {
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(row).toContainText('utilisée 1 fois', { timeout: 1000 });
    }).toPass();

    await Promise.all([
        waitForServerResponse(page, (response) => response.url().endsWith('/config/redirections/suppression')),
        row.getByRole('button', { name: /^Supprimer la redirection/ }).click(),
    ]);
    await expect(row).toHaveCount(0);
    expect((await visitor.get(`${OLD_PATH}?uuid=A1`, { maxRedirects: 0 })).status()).toBe(404);
    await visitor.dispose();

    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
