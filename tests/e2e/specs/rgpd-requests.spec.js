// End-to-end: Configuration › RGPD › Demandes (chantier RGPD, IT-10) — a
// request received by e-mail is filed, its overdue deadline raises an
// attention point that names nobody, a note is added, and closing the
// request ends the point.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The service, the attention provider and the controller are each tested
// by PHPUnit. Only a browser joins them: the rail's fourth tab, the create
// form as the page posts it (radios, the date input, the member picker
// left alone), the redirect to the request's own page, the attention page
// of the composition root listing the new provider, and the follow-up form
// posting the revision its page showed.
//
// ORDERING
// ----------------------------------------------------------------------------
// The request is closed at the end, in a finally block too, so a rerun or
// a later spec meets no overdue request: a closed request stays three
// years and is never shown on the attention page.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin } from '../support/admin-login.js';

const STAMP = Date.now();
const ADDRESS = `demande-${STAMP}@example.org`;
const DETAILS = `Merci de supprimer mes données (${STAMP})`;
const NOTE = `Réponse envoyée par e-mail (${STAMP})`;

/**
 * A date written as a date input takes it, `days` days before today.
 *
 * @param {number} days
 * @returns {string}
 */
function daysAgo(days) {
    const date = new Date();
    date.setDate(date.getDate() - days);
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
}

/**
 * Closes the request this scenario filed, if it is still open.
 *
 * @param {import('@playwright/test').Page} page
 */
async function closeOwnRequest(page) {
    await page.goto('/config/rgpd/demandes', { waitUntil: 'load' });
    const link = page.locator('#rgpd-requests-list a', { hasText: ADDRESS });
    if (await link.count() === 0) {
        return;
    }
    await link.first().click();
    await page.waitForLoadState('load');
    const form = page.locator('#rgpd-request-follow-up');
    if (await form.getByLabel('Statut').inputValue() === 'completed') {
        return;
    }
    await form.getByLabel('Statut').selectOption('completed');
    await form.getByRole('button', { name: 'Enregistrer le suivi' }).click();
    await page.waitForLoadState('load');
}

test('a request received by e-mail is filed, flagged when overdue, and closed', async ({ page }) => {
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

    try {
        await page.goto('/config/rgpd/demandes', { waitUntil: 'load' });
        const rail = page.getByRole('navigation', { name: 'Pages RGPD' });
        await expect(rail.getByText('Demandes')).toBeVisible();

        // Received forty days ago: one month is past, whatever the months.
        const add = page.locator('#rgpd-request-add');
        if (await add.getAttribute('open') === null) {
            await add.locator('summary').click();
        }
        await add.getByRole('radio', { name: 'Une adresse e-mail' }).check();
        await add.getByLabel('Adresse e-mail (si « Un compte du site » ou « Une adresse e-mail »)').fill(ADDRESS);
        await add.getByLabel('Type de demande').selectOption('erasure');
        await add.getByLabel('Date de réception').fill(daysAgo(40));
        await add.getByLabel('Contenu de la demande').fill(DETAILS);
        await add.getByRole('button', { name: 'Enregistrer la demande' }).click();
        await page.waitForLoadState('load');

        // Its own page: the content, the deadline passed, the revision.
        await expect(page).toHaveURL(/\/config\/rgpd\/demandes\/\d+$/);
        await expect(page.locator('#rgpd-request-summary')).toContainText(DETAILS);
        await expect(page.locator('#rgpd-request-due')).toContainText('En retard');

        // The attention page counts it, and names nobody.
        await page.goto('/admin/points-attention', { waitUntil: 'load' });
        const point = page.locator('article', { has: page.getByRole('heading', { name: /RGPD (a|ont) dépassé (son|leur) échéance/ }) });
        await expect(point).toHaveCount(1);
        await expect(point).not.toContainText(ADDRESS);
        await expect(point).not.toContainText(DETAILS);
        await point.getByRole('link', { name: 'Voir les demandes' }).click();
        await page.waitForLoadState('load');
        await expect(page).toHaveURL(/\/config\/rgpd\/demandes$/);

        // A note, then the closing.
        await page.locator('#rgpd-requests-list a', { hasText: ADDRESS }).first().click();
        await page.waitForLoadState('load');
        const notes = page.locator('#rgpd-request-notes');
        await notes.getByLabel('Nouvelle note').fill(NOTE);
        await notes.getByRole('button', { name: 'Ajouter la note' }).click();
        await page.waitForLoadState('load');
        await expect(page.locator('#rgpd-request-notes')).toContainText(NOTE);

        const followUp = page.locator('#rgpd-request-follow-up');
        await followUp.getByLabel('Statut').selectOption('completed');
        await followUp.getByRole('button', { name: 'Enregistrer le suivi' }).click();
        await page.waitForLoadState('load');
        await expect(page.locator('#rgpd-request-summary')).toContainText('clôturée le');

        await page.goto('/admin/points-attention', { waitUntil: 'load' });
        await expect(page.getByRole('heading', { name: /RGPD (a|ont) dépassé (son|leur) échéance/ })).toHaveCount(0);
    } finally {
        await closeOwnRequest(page).catch(() => null);
    }

    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});

// IT-12: a request filed by mistake — « Reçue », no note — is deleted from
// its own page, behind the site's confirmation dialog; nothing of it is
// left in the list. The refusals (any other status, a note, a stale page)
// are PHPUnit's: PrivacyRequestControllerOnMysqlTest.
test('a request filed by mistake is deleted while it is received and has no note', async ({ page }) => {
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
    const mistaken = `erreur-${STAMP}@example.org`;

    await autoConfirm(page);
    await loginAsAdmin(page);
    await answerCookieBanner(page);

    await page.goto('/config/rgpd/demandes', { waitUntil: 'load' });
    const add = page.locator('#rgpd-request-add');
    if (await add.getAttribute('open') === null) {
        await add.locator('summary').click();
    }
    await add.getByRole('radio', { name: 'Une adresse e-mail' }).check();
    await add.getByLabel('Adresse e-mail (si « Un compte du site » ou « Une adresse e-mail »)').fill(mistaken);
    await add.getByLabel('Type de demande').selectOption('access');
    await add.getByLabel('Date de réception').fill(daysAgo(0));
    await add.getByRole('button', { name: 'Enregistrer la demande' }).click();
    await page.waitForLoadState('load');
    await expect(page).toHaveURL(/\/config\/rgpd\/demandes\/\d+$/);

    await page.locator('#rgpd-request-delete').getByRole('button', { name: 'Supprimer la demande' }).click();
    await page.waitForURL(/\/config\/rgpd\/demandes$/);

    await expect(page.locator('#rgpd-requests-list a', { hasText: mistaken })).toHaveCount(0);
    expect(pageErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});
