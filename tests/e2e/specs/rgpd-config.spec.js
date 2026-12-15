// End-to-end: Configuration › RGPD › Politique (chantier RGPD, IT-07, and
// the single draft of issue #1756) — the living notice, a draft written by
// hand that the public page does NOT show, its publication, and
// « Réinitialiser » back again, with /rgpd following each step.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// IT-07 retired the three modes: the page now says which ONE document is
// in force, and the public page shows exactly that. Each half is tested
// alone — the controller and the service by PHPUnit, rgpd-config.js by
// Vitest against a stand-in page — but only a browser joins them: the
// shared rich-text modal with this page's own « Enregistrer le brouillon »
// grafted on, the reload that shows the draft with « Publier » above it,
// the confirmation dialogs in front of « Publier » and « Réinitialiser »,
// and /rgpd rendering what was published — a table included — and nothing
// before. The AI half is not here: no scenario calls a provider.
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
 * Back to the living notice if a unit text is in force, and no draft left
 * waiting — idempotent, so a run that failed halfway cannot leave the next
 * spec reading our text.
 *
 * @param {import('@playwright/test').Page} page
 */
async function resetToNotice(page) {
    await page.goto('/config/rgpd', { waitUntil: 'load' });
    const discard = page.locator('#discard-draft-btn');
    if (await discard.count() > 0) {
        await discard.click();
        await expect(page.locator('#discard-draft-btn')).toHaveCount(0);
    }
    const reset = page.locator('#reset-btn');
    if (await reset.count() > 0) {
        // « Politique publiée » is folded by default (issue #1838).
        await page.locator('#rgpd-policy-state > summary').click();
        await reset.click();
        await expect(page.locator('#rgpd-policy-state')).toContainText('Notice remplie par le site');
    }
}

test('a text saved from the editor is a draft until « Publier », and « Réinitialiser » brings the notice back', async ({ page }) => {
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
        // The two secondary cards are folded by default, independently.
        await expect(state).not.toHaveAttribute('open', '');
        await expect(page.locator('#ai-prompt-card')).not.toHaveAttribute('open', '');

        // « Modifier »: the shared editor, saved as a DRAFT through this
        // page's route — a table in it, which the rich text now keeps.
        const dialog = await openModal(page, 'richTextEditorModal', () =>
            page.locator('#edit-content-btn').click());
        await dialog.locator('#richTextEditorContent').evaluate((surface, text) => {
            surface.innerHTML = '<p>' + text + '</p>'
                + '<table><tbody><tr><th scope="row">Donnée</th><td>Finalité</td></tr></tbody></table>';
        }, UNIT_TEXT);
        const saved = waitForServerResponse(page, (response) =>
            response.url().endsWith('/config/rgpd/save') && response.request().method() === 'POST');
        const reloaded = page.waitForEvent('load');
        await dialog.getByRole('button', { name: 'Enregistrer le brouillon', exact: true }).click();
        // The status, not the body: the page reloads on success, and a body
        // is gone with the document that fetched it.
        expect((await saved).status()).toBe(200);
        await reloaded;

        // A draft: shown in the box, with « Publier » above it — and the
        // notice still in force.
        await expect(page.locator('#rgpd-document-status')).toContainText('Brouillon non publié');
        await expect(page.locator('#rgpd-current-text')).toContainText(UNIT_TEXT);
        await expect(page.locator('#rgpd-current-text table td')).toHaveText('Finalité');
        await expect(state).toContainText('Notice remplie par le site');

        // Nothing public before « Publier ».
        await page.goto('/rgpd', { waitUntil: 'load' });
        await expect(page.locator('#main-content')).not.toContainText(UNIT_TEXT);

        // « Publier », through its confirmation dialog.
        await page.goto('/config/rgpd', { waitUntil: 'load' });
        await page.locator('#publish-draft-btn').click();
        await expect(state).toContainText('Texte de l\'unité');
        await expect(page.locator('#rgpd-document-status')).toContainText('Texte publié');
        await expect(page.locator('#publish-draft-btn')).toHaveCount(0);

        // The public page shows what was published, the table kept.
        await page.goto('/rgpd', { waitUntil: 'load' });
        await expect(page.locator('#main-content')).toContainText(UNIT_TEXT);
        await expect(page.locator('#main-content table th[scope="row"]')).toHaveText('Donnée');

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
