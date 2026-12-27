// A registration request of the calling scenario's own.
//
// registration-grids.spec.js and registration-templates.spec.js both work on
// a request that already exists, and used to take the one
// registration-flow.spec.js had left. That holds only while the three run in
// one go: CI deals spec files out over several jobs, each on a fresh
// instance, and the cut moves with every scenario added (issue #2096).
//
// Filed through the public form and withdrawn from its page, because a
// request inserted straight into the database would be one no family ever
// sent. What the form itself promises is registration-flow.spec.js's
// subject; here it is only the way in.
import { expect } from '@playwright/test';

import { loginAsAdmin } from './admin-login.js';
import { answerConfirmation, waitForConfirmReady } from './confirm-dialog.js';
import { answerCookieBanner } from './cookie-banner.js';
import { waitOutHumanCheckDelay } from './human-check.js';

const SETTINGS_PATH = '/config/inscriptions/reglages';

/**
 * Presses « Ouvrir maintenant » or « Fermer maintenant », waiting for the
 * message the action leaves: it redirects to the address already on screen,
 * so the URL says nothing.
 *
 * @param {import('@playwright/test').Page} page
 * @param {boolean} open
 */
async function setFormOpen(page, open) {
    await page.goto(SETTINGS_PATH, { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: open ? 'Ouvrir maintenant' : 'Fermer maintenant' }).click();
    await expect(
        page.getByRole('alert').filter({ hasText: open ? 'Formulaire ouvert.' : 'Formulaire fermé.' }),
    ).toBeVisible();
}

/**
 * Files a request and withdraws it: a final state, the one that keeps the
 * scout-year transition unvetoed. The form is closed again behind it, as the
 * instance is provisioned.
 *
 * In browsers of its own, the admin's included: a calling scenario may have
 * armed its page to answer every confirmation (autoConfirm()), and the
 * withdrawal below answers the one it causes.
 *
 * @param {import('@playwright/test').Browser} browser
 * @param {{ firstName: string, email: string }} family
 */
export async function fileWithdrawnRequest(browser, { firstName, email }) {
    const admin = await browser.newContext();
    const family = await browser.newContext();
    try {
        const page = await admin.newPage();
        await loginAsAdmin(page);
        await answerCookieBanner(page);
        await setFormOpen(page, true);

        const familyPage = await family.newPage();
        await familyPage.goto('/inscriptions', { waitUntil: 'domcontentloaded' });
        await familyPage.getByRole('button', { name: 'Tout refuser' }).click();
        await expect(familyPage.locator('#cookie-banner')).toBeHidden();

        const form = familyPage.locator('#registration-form');
        await form.getByLabel(/^Nom et prénom du parent/).fill('Camille Verstraeten');
        await form.getByLabel(/^Email/).fill(email);
        await form.getByLabel(/^Téléphone \*/).fill('+32 470 11 22 33');
        await form.getByLabel(/^N° \*/).fill('12');
        await form.getByLabel(/^Rue/).fill('Rue des Écureuils');
        await form.getByLabel(/^Code postal/).fill('1000');
        await form.getByLabel(/^Ville/).fill('Bruxelles');
        await form.getByLabel(/^Prénom \*/).fill(firstName);
        await form.getByLabel(/^Nom \*/).fill('Verstraeten');
        await form.getByLabel(/^Date de naissance/).fill('2015-06-15');
        await form.getByLabel(/^Genre/).selectOption('F');
        await form.getByLabel(/^Déjà membre d'une autre unité/).selectOption('no');
        await form.getByRole('checkbox', { name: /J'ai pris connaissance de la politique/ }).check();
        await waitOutHumanCheckDelay(familyPage, form);
        await form.getByRole('button', { name: 'Envoyer la demande' }).click();
        await expect(familyPage.getByRole('heading', { level: 1, name: 'Demande envoyée' })).toBeVisible();

        await setFormOpen(page, false);

        await page.goto('/config/inscriptions/demandes', { waitUntil: 'domcontentloaded' });
        await page.getByRole('row', { name: new RegExp(firstName) })
            .getByRole('link', { name: new RegExp(firstName) }).click();
        await page.waitForURL(/\/config\/inscriptions\/demandes\/\d+$/, { waitUntil: 'domcontentloaded' });
        // Asked first (#485) by the site's own dialog, whose script loads last.
        await waitForConfirmReady(page);
        await page.getByRole('button', { name: 'Retirer' }).click();
        await answerConfirmation(page);
        await expect(page.getByText('Retirée', { exact: true })).toBeVisible();
    } finally {
        await family.close();
        await admin.close();
    }
}
