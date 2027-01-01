// End-to-end: Configuration › RGPD › Revue (chantier RGPD, IT-09) — a
// change of the register that the policy may have to follow raises an
// attention point citing it, the review page lists it, and the explicit
// confirmation records the year's review and ends both points.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The service, the attention provider and the controller are each tested
// by PHPUnit. Only a browser joins them: the register's form writing the
// note in its own transaction, the attention page of the composition root
// listing the new provider, the rail's third tab, the required checkbox as
// the browser enforces it, and the confirmation as the page posts it with
// the token of the changes it showed.
//
// ORDERING
// ----------------------------------------------------------------------------
// It starts by confirming a review, since any spec that edits the register
// leaves changes waiting for one. It deletes the processing it added — a deletion is itself a
// change the policy may have to follow — and then confirms the review
// once more, so a rerun meets no change waiting. The review stays
// confirmed for the year: no other spec reads it.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin } from '../support/admin-login.js';

const STAMP = Date.now();
const PROCESSING_NAME = `Classeur des fiches de camp ${STAMP}`;
const CHANGE_POINT = 'Le registre a changé : la politique RGPD est peut-être à revoir';
const ANNUAL_POINT = 'Revoir le registre et la politique RGPD';

/**
 * Ticks the confirmation and confirms the review shown on the page.
 *
 * @param {import('@playwright/test').Page} page
 */
async function confirmReview(page) {
    await page.goto('/config/rgpd/revue', { waitUntil: 'load' });
    const form = page.locator('#rgpd-review-confirm');
    await form.getByLabel('Le registre des activités de traitement et la politique RGPD ont été revus').check();
    await form.getByRole('button', { name: 'Confirmer la revue' }).click();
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

test('a change of the register asks for a review of the policy, and the confirmation records the year\'s review', async ({ page }) => {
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
        // Whatever an earlier spec changed in the register (rgpd-register
        // leaves the deletion of its own processing) is reviewed first, so
        // the point below cites this scenario's change alone.
        await confirmReview(page);

        // A processing of the unit's own: a new purpose the policy may have to say.
        await page.goto('/config/rgpd/registre', { waitUntil: 'load' });
        const add = page.locator('#rgpd-register-add');
        if (await add.getAttribute('open') === null) {
            await add.locator('summary').click();
        }
        await add.getByLabel('Nom du traitement').fill(PROCESSING_NAME);
        await add.getByLabel('Finalité').fill('Préparer les camps');
        await add.getByLabel('Base légale').selectOption('consent');
        await add.getByRole('button', { name: 'Ajouter au registre' }).click();
        await page.waitForLoadState('load');
        await expect(page.locator('.rgpd-register-unit-processing', { hasText: PROCESSING_NAME })).toHaveCount(1);

        // The attention page cites what changed — never the unit's own words.
        await page.goto('/admin/points-attention', { waitUntil: 'load' });
        const point = page.locator('article', { has: page.getByRole('heading', { name: CHANGE_POINT }) });
        await expect(point).toHaveCount(1);
        await expect(point).toContainText('la finalité et la base légale d\'un traitement propre à l\'unité');
        await expect(point).not.toContainText(PROCESSING_NAME);

        // The review page: a third tab on the rail, and the processing by its name.
        await page.goto('/config/rgpd/revue', { waitUntil: 'load' });
        const rail = page.getByRole('navigation', { name: 'Pages RGPD' });
        await expect(rail.getByText('Revue')).toBeVisible();
        await expect(page.locator('#rgpd-review-changes')).toContainText(PROCESSING_NAME);
        await expect(page.locator('#rgpd-review-changes')).toContainText('la finalité et la base légale');

        // The box is required: without it, the browser does not post.
        const form = page.locator('#rgpd-review-confirm');
        await form.getByRole('button', { name: 'Confirmer la revue' }).click();
        await expect(page).toHaveURL(/\/config\/rgpd\/revue$/);
        await expect(page.locator('#rgpd-review-changes')).toContainText(PROCESSING_NAME);

        await confirmReview(page);
        // The year on the application clock (Europe/Brussels): the runner is in
        // UTC, and the two disagree for an hour on New Year's Eve.
        const year = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Brussels', year: 'numeric' }).format(new Date());
        await expect(page.locator('#rgpd-review-state')).toContainText(`Revue ${year} confirmée`);
        await expect(page.locator('#rgpd-review-state')).toContainText('À jour');
        await expect(page.locator('#rgpd-review-changes')).not.toContainText(PROCESSING_NAME);

        // Both points are gone from the attention page.
        await page.goto('/admin/points-attention', { waitUntil: 'load' });
        await expect(page.getByRole('heading', { name: CHANGE_POINT })).toHaveCount(0);
        await expect(page.getByRole('heading', { name: ANNUAL_POINT })).toHaveCount(0);
    } finally {
        await deleteOwnProcessings(page).catch(() => null);
        // The deletion is a change of its own: confirmed, so a rerun starts clean.
        await confirmReview(page).catch(() => null);
    }

    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
