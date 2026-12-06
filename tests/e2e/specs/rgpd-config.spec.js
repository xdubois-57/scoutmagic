// End-to-end: Configuration › RGPD › Politique (chantier RGPD, IT-07) — the
// living notice, the unit's own text, and « Réinitialiser » back again,
// with the public page /rgpd following each step.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// IT-07 retired the three modes: the page now says which ONE document is
// in force, and the public page shows exactly that. Each half is tested
// alone — the controller and the service by PHPUnit, rgpd-config.js by
// Vitest against a stand-in page — but only a browser joins them: the
// shared rich-text modal with this page's own save button grafted on, the
// reload that makes the state card say « Texte de l'unité », the
// confirmation dialog in front of « Réinitialiser », and /rgpd rendering
// what was saved. The AI half is not here: no scenario calls a provider.
//
// ORDERING
// ----------------------------------------------------------------------------
// The scenario ends where it started — the living notice in force — so
// the specs that read /rgpd (login-page, installed-app-document-reader)
// meet the page they were written against, whatever order they run in.
// The saved text does leave one archived version behind, as any save on a
// real site does.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { openModal } from '../support/modal.js';
import { waitForServerResponse } from '../support/response.js';

const UNIT_TEXT = `Texte de l'unité écrit à la main ${Date.now()}`;

/**
 * Back to the living notice if a unit text is in force — idempotent, so a
 * run that failed halfway cannot leave the next spec reading our text.
 *
 * @param {import('@playwright/test').Page} page
 */
async function resetToNotice(page) {
    await page.goto('/config/rgpd', { waitUntil: 'load' });
    const reset = page.locator('#reset-btn');
    if (await reset.count() > 0) {
        await reset.click();
        await expect(page.locator('#rgpd-policy-state')).toContainText('Notice remplie par le site');
    }
}

test('the policy page shows the one document in force, a saved text becomes the unit\'s, and « Réinitialiser » brings the notice back', async ({ page }) => {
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
    await autoConfirm(page);

    await loginAsAdmin(page);
    await answerCookieBanner(page);

    try {
        await resetToNotice(page);

        // The rail carries the one sub-page, and the state says which
        // document is in force — no mode selector any more.
        await expect(page.getByRole('navigation', { name: 'Pages RGPD' }).getByText('Politique')).toBeVisible();
        const state = page.locator('#rgpd-policy-state');
        await expect(state).toContainText('Notice remplie par le site');
        await expect(page.locator('#reset-btn')).toHaveCount(0);

        // « Modifier »: the shared editor, saved through this page's route.
        const dialog = await openModal(page, 'richTextEditorModal', () =>
            page.locator('#edit-content-btn').click());
        await dialog.locator('#richTextEditorContent').evaluate((surface, text) => {
            surface.innerHTML = '<p>' + text + '</p>';
        }, UNIT_TEXT);
        const saved = waitForServerResponse(page, (response) =>
            response.url().endsWith('/config/rgpd/save') && response.request().method() === 'POST');
        const reloaded = page.waitForEvent('load');
        await dialog.getByRole('button', { name: 'Enregistrer', exact: true }).filter({ visible: true }).click();
        // The status, not the body: the page reloads on success, and a body
        // is gone with the document that fetched it.
        expect((await saved).status()).toBe(200);
        await reloaded;

        await expect(state).toContainText('Texte de l\'unité');
        await expect(page.locator('#rgpd-current-text')).toContainText(UNIT_TEXT);

        // The public page shows what was saved.
        await page.goto('/rgpd', { waitUntil: 'load' });
        await expect(page.locator('#main-content')).toContainText(UNIT_TEXT);

        // « Réinitialiser », through the confirmation dialog.
        await resetToNotice(page);
        await expect(page.locator('#rgpd-current-text')).not.toContainText(UNIT_TEXT);

        await page.goto('/rgpd', { waitUntil: 'load' });
        await expect(page.locator('#main-content')).not.toContainText(UNIT_TEXT);
    } finally {
        await resetToNotice(page).catch(() => null);
    }

    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
