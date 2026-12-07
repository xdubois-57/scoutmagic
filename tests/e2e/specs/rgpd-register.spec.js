// End-to-end: Configuration › RGPD › Registre (chantier RGPD, IT-08) — what
// the site declares, the unit's complement beside it, a processing of the
// unit's own, and the two exports.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The service, the controller and the spreadsheet are each tested by
// PHPUnit. Only a browser joins them: the rail that now carries two
// sub-pages, the <details> forms that open in place, the required fields
// and the closed legal-basis list as the browser submits them, the
// confirmation dialog in front of « Supprimer », and the two downloads
// served to a logged-in session.
//
// ORDERING
// ----------------------------------------------------------------------------
// The scenario removes what it added — its own processing, its complement —
// so a rerun, or any spec reading the register, meets the page as it was.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin } from '../support/admin-login.js';

const STAMP = Date.now();
const PROCESSING_NAME = `Dossier partagé des autorisations ${STAMP}`;
const COMPLEMENT = `Copie papier au local ${STAMP}`;
const DECLARED = '#registre-core-member_records';

/**
 * Empties the complement of the member records, if one is there —
 * idempotent, so a run that failed halfway leaves nothing behind.
 *
 * @param {import('@playwright/test').Page} page
 */
async function clearComplement(page) {
    await page.goto('/config/rgpd/registre', { waitUntil: 'load' });
    const card = page.locator(DECLARED);
    if (await card.locator('.rgpd-register-complement').count() === 0) {
        return;
    }
    await card.locator('summary', { hasText: 'Modifier le complément' }).click();
    for (const field of await card.locator('textarea').all()) {
        await field.fill('');
    }
    await card.getByRole('button', { name: 'Enregistrer le complément' }).click();
    await page.waitForLoadState('load');
}

/**
 * Deletes every processing this scenario may have added.
 *
 * @param {import('@playwright/test').Page} page
 */
async function deleteOwnProcessings(page) {
    await page.goto('/config/rgpd/registre', { waitUntil: 'load' });
    const own = page.locator('.rgpd-register-unit-processing', { hasText: PROCESSING_NAME });
    while (await own.count() > 0) {
        await own.first().getByRole('button', { name: 'Supprimer' }).click();
        await page.waitForLoadState('load');
    }
}

test('the register shows the site\'s declarations, keeps the unit\'s additions beside them, and exports both files', async ({ page }) => {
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
        await page.goto('/config/rgpd/registre', { waitUntil: 'load' });

        // The rail carries both sub-pages, this one current.
        const rail = page.getByRole('navigation', { name: 'Pages RGPD' });
        await expect(rail.getByText('Politique')).toBeVisible();
        await expect(rail.getByText('Registre')).toBeVisible();

        // What the site declares is shown, and has no field of its own to edit.
        const declared = page.locator(DECLARED);
        await expect(declared).toContainText('Finalité');
        await expect(declared.locator('details form')).toBeHidden();

        // « Compléter »: the complement appears beside the declaration.
        await declared.locator('summary', { hasText: 'Compléter' }).click();
        await declared.getByLabel('Données ajoutées par l\'unité').fill(COMPLEMENT);
        await declared.getByRole('button', { name: 'Enregistrer le complément' }).click();
        await page.waitForLoadState('load');
        await expect(page.locator(`${DECLARED} .rgpd-register-complement`)).toContainText(COMPLEMENT);
        await expect(page.locator(`${DECLARED} dl`).first()).not.toContainText(COMPLEMENT);

        // « Ajouter un traitement »: the browser holds the required fields.
        const add = page.locator('#rgpd-register-add');
        if (await add.getAttribute('open') === null) {
            await add.locator('summary').click();
        }
        await add.getByLabel('Nom du traitement').fill(PROCESSING_NAME);
        // A « Finalité » of spaces passes the browser and is refused by the
        // site: the form comes back open on what was typed, with the reason.
        await add.getByLabel('Finalité').fill('   ');
        await add.getByLabel('Base légale').selectOption('consent');
        await add.getByRole('button', { name: 'Ajouter au registre' }).click();
        await page.waitForLoadState('load');
        await expect(add.locator('.rgpd-register-refused')).toContainText('Finalité');
        await expect(add.getByLabel('Nom du traitement')).toHaveValue(PROCESSING_NAME);
        await expect(add.getByLabel('Base légale')).toHaveValue('consent');
        await expect(page.locator('.rgpd-register-unit-processing', { hasText: PROCESSING_NAME })).toHaveCount(0);

        await add.getByLabel('Finalité').fill('Recueillir les autorisations parentales');
        await add.getByLabel('Base légale').selectOption('consent');
        await add.getByRole('button', { name: 'Ajouter au registre' }).click();
        await page.waitForLoadState('load');
        const own = page.locator('.rgpd-register-unit-processing', { hasText: PROCESSING_NAME });
        await expect(own).toHaveCount(1);
        await expect(own).toContainText('Votre accord');

        // Both exports are downloads served to this session.
        for (const [path, type] of [
            ['/config/rgpd/registre/excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            ['/config/rgpd/registre/pdf', 'application/pdf'],
        ]) {
            const response = await page.request.get(path);
            expect(response.status(), path).toBe(200);
            expect(response.headers()['content-type'], path).toContain(type);
            expect(response.headers()['content-disposition'], path).toContain('registre-rgpd-');
        }

        // « Supprimer », through the confirmation dialog.
        await own.getByRole('button', { name: 'Supprimer' }).click();
        await page.waitForLoadState('load');
        await expect(page.locator('.rgpd-register-unit-processing', { hasText: PROCESSING_NAME })).toHaveCount(0);
    } finally {
        await deleteOwnProcessings(page).catch(() => null);
        await clearComplement(page).catch(() => null);
    }

    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
