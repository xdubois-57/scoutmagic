// End-to-end: « Bien démarrer dans votre unité », the home page's
// getting-started card for a new parent (ARCHITECTURE.md §8.131, #1812).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The PHP tests decide which lines ship and what an answer writes; the
// Vitest spec decides, in a jsdom, which device lines stay. Only a browser
// puts the real pieces together: the order of the first-sign-in obligations
// (cookie banner, then the profile) that the card waits behind, the home
// page it sits on — under the band, which it must never disturb — the real
// pages its shortcuts lead to, and the form POSTs, with their CSRF token,
// that settle a step and hide the card for the account.
//
// WHAT IS NOT ASSERTED, AND WHY
// ----------------------------------------------------------------------------
// The three device lines (the application, a key, the notifications) depend
// on what a headless Chromium answers about an install prompt, a built-in
// authenticator and the notification permission — facts about the test
// machine, not about the site. The Vitest spec pins each of those
// decisions; this scenario reads only the two lines the account decides.
//
// LOCATORS
// ----------------------------------------------------------------------------
// Roles and visible text (docs/developpement.md § Tests de bout en bout).
import { test, expect } from '@playwright/test';
import { loginWithCredentials, logoutControl } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { answerConfirmation, waitForConfirmReady } from '../support/confirm-dialog.js';
import { seedIncompleteProfileAccount } from '../support/incomplete-profile.js';

const TITLE = 'Bien démarrer dans votre unité';

/**
 * @param {import('@playwright/test').Page} page
 * @returns {string[]} filled as the page runs
 */
function watchFailures(page) {
    /** @type {string[]} */
    const failures = [];
    page.on('pageerror', (error) => failures.push(`uncaught: ${error.message}`));
    page.on('response', (response) => {
        if (response.status() >= 500) {
            failures.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });
    return failures;
}

/** @param {import('@playwright/test').Page} page */
function card(page) {
    return page.getByRole('region', { name: TITLE });
}

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} name the line's heading
 */
function line(page, name) {
    return card(page).getByRole('listitem').filter({ hasText: name });
}

test('a new parent finds the card after the obligations, follows a shortcut, settles a step and hides it', async ({ page }) => {
    const account = await seedIncompleteProfileAccount(`g${Date.now().toString(36)}`);
    const failures = watchFailures(page);

    await loginWithCredentials(page, account.email, account.password);
    await answerCookieBanner(page, { accept: true });

    // ---- Nothing before the profile is complete ----------------------------
    await page.goto('/', { waitUntil: 'load' });
    await expect(page.getByRole('heading', { name: TITLE }), 'no card over an incomplete profile').toHaveCount(0);

    await page.goto('/notifications', { waitUntil: 'load' });
    await expect(page).toHaveURL(/\/account\/complete-profile$/);
    await page.getByLabel(/^Prénom \*$/).fill('Camille');
    await page.getByLabel(/^Nom \*$/).fill('Renard');
    await page.getByRole('button', { name: 'Enregistrer et continuer' }).click();
    await page.waitForURL('**/', { waitUntil: 'load' });

    // ---- The card, and the two lines the account decides -------------------
    await expect(card(page)).toBeVisible();
    await expect(line(page, 'Abonner mon calendrier')).toBeVisible();
    await expect(line(page, 'Ajouter une adresse e-mail familiale')).toBeVisible();

    // ---- A shortcut leads to the screen that already does it ---------------
    await line(page, 'Ajouter une adresse e-mail familiale').getByRole('link', { name: 'Ouvrir la fiche' }).click();
    await expect(page).toHaveURL(/\/members\/\d+#member-emails$/);
    await expect(page.getByRole('heading', { name: 'Adresses email' })).toBeVisible();

    await page.goto('/', { waitUntil: 'load' });
    await line(page, 'Abonner mon calendrier').getByRole('link', { name: 'Voir comment faire' }).click();
    await expect(page).toHaveURL(/\/calendar#calendar-subscribe$/);
    await expect(page.getByRole('heading', { name: 'S\'abonner au calendrier' })).toBeVisible();
    await expect(page.locator('summary', { hasText: 'Comment faire dans mon agenda ?' })).toBeVisible();

    // ---- « C'est fait » settles that step, and that step only --------------
    await page.goto('/', { waitUntil: 'load' });
    await line(page, 'Abonner mon calendrier').getByRole('button', { name: 'C\'est fait' }).click();
    await page.waitForURL('**/', { waitUntil: 'load' });
    await expect(line(page, 'Abonner mon calendrier')).toHaveCount(0);
    await expect(line(page, 'Ajouter une adresse e-mail familiale')).toBeVisible();

    // ---- « Ne plus afficher », for the account ------------------------------
    await card(page).getByRole('button', { name: 'Ne plus afficher' }).click();
    await page.waitForURL('**/', { waitUntil: 'load' });
    await expect(page.getByRole('heading', { name: TITLE })).toHaveCount(0);

    // A new sign-in does not bring it back: the choice is the account's.
    await logoutControl(page).click();
    await expect(page.getByText('Vous avez été déconnecté.')).toBeVisible();
    await loginWithCredentials(page, account.email, account.password);
    await page.goto('/', { waitUntil: 'load' });
    await expect(page.getByRole('heading', { name: TITLE })).toHaveCount(0);

    // ---- « Revoir les astuces » gives the card back (#1829) ----------------
    // This account has seen no tip: the hidden card alone is reason enough
    // to offer the button. Cancelling changes nothing.
    await page.goto('/account/preferences', { waitUntil: 'load' });
    await waitForConfirmReady(page);
    await page.getByRole('button', { name: 'Revoir les astuces' }).click();
    const question = await answerConfirmation(page, { accept: false });
    expect(question).toContain('Vos réglages restent inchangés');
    await page.goto('/', { waitUntil: 'load' });
    await expect(page.getByRole('heading', { name: TITLE }), 'a cancelled reset leaves the card hidden').toHaveCount(0);

    await page.goto('/account/preferences', { waitUntil: 'load' });
    await waitForConfirmReady(page);
    await page.getByRole('button', { name: 'Revoir les astuces' }).click();
    await answerConfirmation(page);
    await page.waitForURL('**/account/preferences', { waitUntil: 'load' });
    // The flash message, not the page's help text, which may say the same.
    await expect(
        page.getByRole('alert').filter({ hasText: /la carte « Bien démarrer » revient sur l'accueil/ })
    ).toBeVisible();

    // Back on the home page, under the unit's photo and above its welcome
    // text, with the step settled by hand offered again.
    await page.goto('/', { waitUntil: 'load' });
    await expect(card(page)).toBeVisible();
    await expect(line(page, 'Abonner mon calendrier')).toBeVisible();
    await expect(line(page, 'Ajouter une adresse e-mail familiale')).toBeVisible();

    expect(failures, 'a server error or an uncaught error in the browser').toEqual([]);
});
