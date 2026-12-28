// End-to-end: a double tap on « Créer la campagne » is one campaign
// (issue #2144).
//
// WHY A BROWSER. PHPUnit proves that two requests carrying the same token
// create one campaign, and Vitest that the shared script disables a
// button. What neither sees is the page itself: that the form really
// carries the token and really loads the script, that the browser still
// sends the file once the button is locked, and that public/index.php
// hands the controller its guard — a constructor argument that is optional,
// and silent when it is missing.
//
// The two halves are exercised apart, because the first hides the second:
// with the button locked, the second tap never leaves.
import { expect, test } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { loginAsAdmin } from '../support/admin-login.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { scaled } from '../support/timeouts.js';

const FIXTURE = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../fixtures/campagne-etiquettes.xlsx'
);
const STAMP = Date.now();
const ACCOUNT_NAME = `Compte double appui E2E ${STAMP}`;

/** @type {string[]} the campaigns created, for the hook below */
let campaigns = [];

// Both undone whatever happened. A campaign left open keeps « Reste à
// payer » on the administrator's home page, which public-home-page.spec.js
// expects to clear; an active account sorted before another spec's becomes
// the one that spec finds selected (see the same hook in
// finance-payment-labels.spec.js). Never throws over a real failure.
test.afterEach(async ({ page }) => {
    for (const campaign of campaigns) {
        try {
            await page.goto(campaign, { waitUntil: 'load' });
            await page.getByRole('button', { name: 'Clôturer', exact: true }).click({ timeout: scaled(5_000) });
            await expect(page.getByRole('button', { name: 'Rouvrir', exact: true }))
                .toBeVisible({ timeout: scaled(15_000) });
        } catch {
            // Deliberately swallowed — see above.
        }
    }
    campaigns = [];
    try {
        await page.goto('/config/finance/accounts', { waitUntil: 'domcontentloaded' });
        const row = page.getByRole('row', { name: new RegExp(ACCOUNT_NAME) });
        await row.getByRole('button', { name: 'Actif — cliquer pour désactiver' })
            .click({ timeout: scaled(5_000) });
        await expect(row.getByRole('button', { name: 'Inactif — cliquer pour activer' }))
            .toBeVisible({ timeout: scaled(15_000) });
    } catch {
        // Deliberately swallowed — see above.
    }
});

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} label
 */
async function fillCampaign(page, label) {
    await page.goto('/finance/campaigns/new', { waitUntil: 'load' });
    await page.getByLabel(/^Nom de la campagne \*$/).fill(label);
    await page.getByLabel(/^Compte destinataire \*$/).selectOption({ label: ACCOUNT_NAME });
    await page.getByLabel(/^Catégorie \*$/).selectOption({ label: 'Cotisations' });
    await page.getByLabel(/^Fichier Excel \*$/).setInputFiles(FIXTURE);
}

/**
 * How many campaigns of that name the list shows.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} label
 */
async function campaignsNamed(page, label) {
    const html = await (await page.request.get('/finance/campaigns')).text();

    return new Set(
        [...html.matchAll(/<a[^>]+href="(\/finance\/campaigns\/\d+)[^"]*"[^>]*>([\s\S]*?)<\/a>/g)]
            .filter((link) => link[2].includes(label))
            .map((link) => link[1])
    ).size;
}

test('a double tap on « Créer la campagne » creates one campaign', async ({ page }) => {
    test.setTimeout(scaled(90_000));
    await autoConfirm(page);
    await loginAsAdmin(page);
    await answerCookieBanner(page);

    await page.goto('/config/finance/accounts', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'Nouveau compte' }).click();
    await page.getByLabel(/^Nom \*$/).fill(ACCOUNT_NAME);
    await page.getByLabel('IBAN').fill('BE71 0961 2345 6769');
    await page.getByLabel('Nom du titulaire').fill('Unité de test E2E');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('row', { name: new RegExp(ACCOUNT_NAME) })).toBeVisible();

    // --- the browser: two taps 60 ms apart, one request -------------------
    const tapped = `Double appui E2E ${STAMP}`;
    await fillCampaign(page, tapped);
    let posts = 0;
    page.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/finance/campaigns') {
            posts += 1;
        }
    });
    await page.getByRole('button', { name: 'Créer la campagne' }).evaluate((button) => {
        button.click();
        setTimeout(() => button.click(), 60);
    });
    await page.waitForURL(/\/finance\/campaigns\/\d+$/, { waitUntil: 'load', timeout: scaled(20_000) });
    campaigns.push(new URL(page.url()).pathname);
    expect(posts, 'the second tap sent nothing').toBe(1);
    expect(await campaignsNamed(page, tapped)).toBe(1);

    // --- the server: both requests leave, one campaign ---------------------
    const sentTwice = `Double envoi E2E ${STAMP}`;
    await fillCampaign(page, sentTwice);
    const landed = await page.locator('form[action="/finance/campaigns"]').evaluate(async (form) => {
        const send = async () => (await fetch('/finance/campaigns', {
            method: 'POST',
            body: new FormData(/** @type {HTMLFormElement} */ (form)),
        })).url;

        return Promise.all([send(), send()]);
    });
    campaigns.push(...new Set(landed.map((url) => new URL(url).pathname)));
    expect(landed[0]).toMatch(/\/finance\/campaigns\/\d+$/);
    expect(landed[1], 'the second send is led to the campaign of the first').toBe(landed[0]);
    expect(await campaignsNamed(page, sentTwice)).toBe(1);
});
