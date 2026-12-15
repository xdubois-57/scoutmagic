// End-to-end: « Dupliquer » an article (issue #1775).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
//   The button lives in the editor's « Affiche & QR code » card but submits
//   a form of its own, outside the editor's (`form="news-duplicate-form"`),
//   through the site's confirmation dialog and submit-once.js. Only a
//   browser walks that path: the click, the dialog, the one-time token, the
//   redirect to the copy's editor, the flash, and the copy's dates shown
//   empty rather than as the editor's today / +6 months defaults.
import { expect, test } from '@playwright/test';

import { answerConfirmation, waitForConfirmReady } from '../support/confirm-dialog.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { pngBuffer } from '../support/png.js';

const ARTICLE_TITLE = `Souper d'unité ${Date.now()}`;
const PLACES_LABEL = 'Nombre de convives';

test('an article is duplicated into a new draft with its form and empty dates', async ({ page }) => {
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

    await page.goto('/news/create', { waitUntil: 'domcontentloaded' });
    await page.getByLabel("Titre de l'article").fill(ARTICLE_TITLE);
    await page.getByLabel('Résumé en une phrase').fill('Le repas qui finance le camp.');
    await page.locator('#image').setInputFiles({
        name: 'affiche.png',
        mimeType: 'image/png',
        buffer: pngBuffer(2, 2),
    });
    await page.locator('#news-fields-list > [data-key]').nth(0)
        .getByRole('textbox', { name: 'Contenu' })
        .fill('Rendez-vous au réfectoire.');
    await page.getByRole('button', { name: 'Ajouter un champ' }).click();
    await page.getByRole('button', { name: 'Nombre' }).click();
    const placesPanel = page.locator('#news-fields-list > [data-key]').nth(1);
    await placesPanel.getByLabel('Libellé du champ').fill(PLACES_LABEL);
    await placesPanel.getByLabel('Limiter la capacité').check();
    await placesPanel.getByLabel('Capacité maximale').fill('40');

    await page.getByRole('button', { name: 'Enregistrer le brouillon' }).click();
    await page.waitForURL(/\/news\/\d+\/gerer$/, { waitUntil: 'domcontentloaded' });
    const sourcePath = new URL(page.url()).pathname;

    // « Dupliquer » asks first, then opens the copy's editor.
    await waitForConfirmReady(page);
    await page.getByRole('button', { name: 'Dupliquer' }).click();
    await answerConfirmation(page);
    await page.waitForURL(
        (url) => /\/news\/\d+\/gerer$/.test(url.pathname) && url.pathname !== sourcePath,
        { waitUntil: 'domcontentloaded' }
    );

    await expect(page.getByRole('alert').filter({ hasText: 'Copie créée en brouillon' })).toBeVisible();
    await expect(page.getByLabel("Titre de l'article")).toHaveValue(`Copie de — ${ARTICLE_TITLE}`);
    await expect(page.locator('#form_opens_at')).toHaveValue('');
    await expect(page.locator('#form_closes_at')).toHaveValue('');
    // The copied field, folded as in any re-opened editor: its row opens it.
    const copiedPanel = page.locator('#news-fields-list > [data-key]').nth(1);
    await copiedPanel.getByText(PLACES_LABEL).first().click();
    await expect(copiedPanel.getByLabel('Libellé du champ')).toHaveValue(PLACES_LABEL);
    await expect(copiedPanel.getByLabel('Capacité maximale')).toHaveValue('40');

    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
