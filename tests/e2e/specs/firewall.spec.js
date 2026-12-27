// End-to-end: the application firewall, from the probe to the way out.
//
// Its rules, tiers and pages each have their PHPUnit tests. What only a
// browser proves is the wiring of public/index.php around them: the guard
// answering before the session and the router, the puzzle really solved by
// the worker, the visitor back on the page they asked for, and the
// superadmin's buttons changing what that visitor gets.
import { expect, test } from '@playwright/test';

import { loginAsAdmin } from '../support/admin-login.js';
import { answerConfirmation, waitForConfirmReady } from '../support/confirm-dialog.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { letTenMinutesPass, probe, visitorFrom } from '../support/firewall.js';
import { scaled } from '../support/timeouts.js';

const PAGE = '/config/maintenance/pare-feu';
const VISITOR = '203.0.113.24';
const NEIGHBOUR = '198.51.100.7';
const ASKED_FOR = '/contact';

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} name the radio button's id, after `firewall-mode-`
 */
async function chooseMode(page, name) {
    await page.goto(PAGE, { waitUntil: 'domcontentloaded' });
    await page.locator(`#firewall-mode-${name}`).check();
    await page.locator('#firewall-mode').getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.locator(`#firewall-mode-${name}`)).toBeChecked();
}

test('the firewall watches, holds back a robot, lets a person through and obeys', async ({ page, browser }) => {
    test.setTimeout(scaled(120_000));

    await loginAsAdmin(page);
    await answerCookieBanner(page);

    const { context, page: visitor } = await visitorFrom(browser, VISITOR);
    const check = visitor.getByRole('heading', { name: 'Vérification rapide' });
    const suspended = visitor.getByRole('heading', { name: 'Accès momentanément suspendu' });
    const row = page.locator('#firewall-held-back tbody tr').filter({ hasText: VISITOR });

    try {
        // --- Observation: seen, and never held back -----------------------
        await chooseMode(page, 'observe');
        await probe(context);
        expect((await visitor.goto(ASKED_FOR))?.status()).toBe(200);
        await expect(check).toHaveCount(0);
        await page.goto(PAGE);
        await expect(row).toContainText('Vérification');
        await expect(row.getByRole('button')).toHaveCount(0);

        // --- Active: everybody starts afresh ------------------------------
        await chooseMode(page, 'active');
        await expect(row).toHaveCount(0);
        expect((await visitor.goto(ASKED_FOR))?.status()).toBe(200);

        // --- A probe, the check passed, and back to the page asked for ----
        await probe(context);
        expect((await visitor.goto(ASKED_FOR))?.status()).toBe(403);
        await expect(check).toBeVisible();
        const goOn = visitor.getByRole('button', { name: 'Continuer vers le site' });
        await expect(goOn).toBeEnabled({ timeout: scaled(30_000) });
        await goOn.click();
        await visitor.waitForURL(`**${ASKED_FOR}`);
        await expect(check).toHaveCount(0);

        // --- What a program calls answers the same source, held back or not
        await letTenMinutesPass();
        await probe(context);
        expect((await visitor.goto(ASKED_FOR))?.status()).toBe(403);
        await expect(suspended).toBeVisible();
        const robots = await context.request.get('/robots.txt');
        expect(robots.status()).toBe(200);
        expect(await robots.text()).toContain('Disallow: /login');
        const webhook = await context.request.post('/api/webhook/github', { data: {} });
        expect(webhook.status()).toBe(403);
        expect(await webhook.json()).toEqual({ status: 'forbidden' });

        // --- The superadmin lifts it --------------------------------------
        await page.goto(PAGE);
        await expect(row).toContainText('Bloquée 1 h');
        await row.getByRole('button', { name: `Lever le blocage de ${VISITOR}` }).click();
        await expect(row).toHaveCount(0);
        expect((await visitor.goto(ASKED_FOR))?.status()).toBe(200);

        // --- An address on the list is never examined ---------------------
        const { context: friend, page: neighbour } = await visitorFrom(browser, NEIGHBOUR);
        await page.getByLabel(/^Adresse ou bloc/).fill('198.51.100.0/24');
        await page.locator('#firewall-allowlist').getByRole('button', { name: 'Ajouter' }).click();
        await expect(page.locator('[data-allowlist-entry]')).toContainText('198.51.100.0/24');
        await probe(friend);
        expect((await neighbour.goto(ASKED_FOR))?.status()).toBe(200);
        await friend.close();
    } finally {
        // The rest of the suite runs on the default mode and an empty list.
        await chooseMode(page, 'observe');
        const entry = page.locator('[data-allowlist-entry]');
        if (await entry.count() > 0) {
            await waitForConfirmReady(page);
            await entry.getByRole('button').click();
            await answerConfirmation(page);
            await expect(entry).toHaveCount(0);
        }
        await context.close();
    }
});
