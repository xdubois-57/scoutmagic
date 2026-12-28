/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Réinscription, at a phone's width (#2153): a family of three fills every
// card and presses the one button at the bottom. With one form per child,
// only the child whose button was pressed was saved and the others' typing
// was thrown away.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { loginAsAdmin, loginWithCredentials } from '../support/admin-login.js';
import { seedSharedAddressSiblings } from '../support/shared-address.js';
import { scaled } from '../support/timeouts.js';

/** @returns {string} */
function newStamp() {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`;
}

/**
 * The manual switch of the campaign, through the endpoint the Réglages page
 * itself posts to.
 *
 * @param {import('@playwright/test').Page} page an administrator's
 * @param {boolean} open
 */
async function setCampaign(page, open) {
    const status = await page.evaluate(async (value) => {
        const token = document.querySelector('meta[name="csrf-token"]');
        const response = await fetch('/config/settings/update', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                module_id: 'registration',
                key: 'registration_reenrollment_open',
                value,
                _csrf_token: token instanceof HTMLMetaElement ? token.content : '',
            }),
        });
        return (await response.json()).success;
    }, open ? '1' : '0');
    expect(status, 'the campaign switch was accepted').toBe(true);
}

test('one button saves the answers of all three children of a family, on a phone', async ({ page, browser }) => {
    test.setTimeout(scaled(120_000));

    /** @type {string[]} */
    const failures = [];
    /** @param {import('@playwright/test').Page} watched */
    const watch = (watched) => {
        watched.on('pageerror', (error) => failures.push(error.message));
        watched.on('response', (response) => {
            if (response.status() >= 500) {
                failures.push(`HTTP ${response.status()} on ${response.url()}`);
            }
        });
    };
    watch(page);

    const household = await seedSharedAddressSiblings(newStamp(), true);
    const adminContext = await browser.newContext();
    const admin = await adminContext.newPage();
    watch(admin);
    await loginAsAdmin(admin);
    await setCampaign(admin, true);

    try {
        await loginWithCredentials(page, household.family_email, household.family_password);
        await answerCookieBanner(page);
        // A phone from here on; signing in is not what this scenario judges.
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/reinscription', { waitUntil: 'domcontentloaded' });

        const cards = page.locator('.reenrollment-child');
        await expect(cards).toHaveCount(3);
        const submit = page.getByRole('button', { name: 'Enregistrer mes réponses' });
        await expect(submit).toHaveCount(1);

        // A word without an answer on the second child: nothing is saved and
        // everything typed stays.
        await cards.nth(0).getByLabel('Je le/la réinscris').check();
        await cards.nth(0).getByLabel(/Un mot pour le Staff/).fill('Très contente');
        await cards.nth(1).getByLabel(/Un mot pour le Staff/).fill('Nous hésitons');
        await submit.click();

        await expect(page.getByText('Rien n\'a été enregistré')).toBeVisible();
        await expect(cards.nth(1).getByRole('alert')).toContainText('Choisissez une réponse pour');
        await expect(cards.nth(0).getByLabel('Je le/la réinscris')).toBeChecked();
        await expect(cards.nth(0).getByLabel(/Un mot pour le Staff/)).toHaveValue('Très contente');
        await expect(cards.nth(1).getByLabel(/Un mot pour le Staff/)).toHaveValue('Nous hésitons');

        await cards.nth(1).getByLabel('Il/elle quitte l\'unité').check();
        await cards.nth(2).getByLabel('Je le/la réinscris').check();
        await submit.click();

        await expect(page.getByText(/Réponses enregistrées pour .*Merci !/)).toBeVisible();
        await expect(page.locator('main .badge', { hasText: 'Sans réponse' })).toHaveCount(0);
        await expect(cards).toHaveCount(3);
    } finally {
        await setCampaign(admin, false);
        await adminContext.close();
    }

    // After the clean-up, so that an error raised while closing the campaign counts too.
    expect(failures).toEqual([]);
});
