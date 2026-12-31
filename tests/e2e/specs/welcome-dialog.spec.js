// End-to-end: « Bienvenue dans votre application ! », the welcome dialog
// the installed application offers after a first sign-in (ARCHITECTURE.md
// §8.111, #1810).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The PHP tests decide which proposals ship and what the answer writes; the
// Vitest spec drives the dialog in a jsdom with a fake WebAuthn. Only a
// browser puts the real pieces together: the server's offer, the order of
// the first-sign-in obligations (cookie banner, then the profile), the real
// key ceremony against /account/passkey/register with its recent-sign-in
// and CSRF checks, and the one answer back that has to stop the dialog
// coming again.
//
// THE INSTALLED APPLICATION, AND ONE PROPOSAL AT A TIME
// ----------------------------------------------------------------------------
// Chromium cannot be put in `display: standalone`, so the page is made to
// believe it is, as installed-app-document-viewer.spec.js does. The
// notification permission is granted up front: that takes the push
// proposal off this device (welcome-dialog.js drops it once the device has
// decided), so the dialog carries the key alone and the scenario does not
// depend on what a headless browser answers about notifications. The key
// is Chrome's own virtual authenticator (the CDP WebAuthn domain): the
// credential is genuine, and Core\Security\WebAuthnService verifies it with
// no knowledge that it is virtual — as auth-methods.spec.js does.
//
// LOCATORS
// ----------------------------------------------------------------------------
// Roles and visible text (docs/developpement.md § Tests de bout en bout).
import { test, expect } from '@playwright/test';
import { loginWithCredentials, logoutControl } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { closeModal, openModal } from '../support/modal.js';
import { seedIncompleteProfileAccount } from '../support/incomplete-profile.js';

const DIALOG_ID = 'welcome-modal';

/**
 * A fresh browser context that believes it is the installed application,
 * with the notifications already decided and a virtual authenticator.
 *
 * @param {import('@playwright/test').Browser} browser
 * @param {string|undefined} baseURL
 */
async function installedApplication(browser, baseURL) {
    const context = await browser.newContext({ baseURL });
    await context.grantPermissions(['notifications']);
    await context.addInitScript(() => {
        const original = window.matchMedia.bind(window);
        window.matchMedia = (query) => (query === '(display-mode: standalone)'
            ? /** @type {MediaQueryList} */ ({
                matches: true,
                media: query,
                onchange: null,
                addEventListener() {},
                removeEventListener() {},
                addListener() {},
                removeListener() {},
                dispatchEvent() { return false; },
            })
            : original(query));
    });

    const page = await context.newPage();
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true,
        },
    });

    /** @type {string[]} */
    const failures = [];
    page.on('pageerror', (error) => failures.push(`uncaught: ${error.message}`));
    page.on('response', (response) => {
        if (response.status() >= 500) {
            failures.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    return { context, page, failures };
}

/**
 * Signs in a fresh account, answers the banner and completes the profile —
 * the obligations that come first — and returns once the welcome dialog
 * the completion lands on has opened.
 *
 * @param {import('@playwright/test').Page} page
 * @param {{ email: string, password: string }} account
 */
async function firstSignIn(page, account) {
    await loginWithCredentials(page, account.email, account.password);
    await answerCookieBanner(page, { accept: true });

    // ---- Nothing before the obligations (#1777) ------------------------
    await page.goto('/', { waitUntil: 'load' });
    await expect(page.locator('#welcome-modal'), 'no welcome over an incomplete profile').toHaveCount(0);

    await page.goto('/notifications', { waitUntil: 'load' });
    await expect(page).toHaveURL(/\/account\/complete-profile$/);
    await page.getByLabel(/^Prénom \*$/).fill('Camille');
    await page.getByLabel(/^Nom \*$/).fill('Renard');

    return openModal(page, DIALOG_ID, async () => {
        await page.getByRole('button', { name: 'Enregistrer et continuer' }).click();
        await page.waitForURL('**/', { waitUntil: 'load' });
    });
}

/**
 * The server no longer ships the key proposal, and nothing opens. The
 * dialog's markup may still be in the page — the account has not answered
 * the notifications, which this device has already decided — so what is
 * read is the proposal, and the decision welcome-dialog.js took.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} message
 */
async function expectNoKeyProposalOpening(page, message) {
    await expect(page.locator('[data-welcome-proposal="passkey"]'), message).toHaveCount(0);
    await page.waitForFunction(() => (/** @type {any} */ (window)).ScoutMagicWelcome !== undefined);
    expect(await page.evaluate(() => (/** @type {any} */ (window)).ScoutMagicWelcome.showing), message).toBe(false);
}

test('a first sign-in in the installed application is offered a key, adds it, and is not asked again', async ({ browser, baseURL }) => {
    const account = await seedIncompleteProfileAccount(`w${Date.now().toString(36)}`);
    const { context, page, failures } = await installedApplication(browser, baseURL);
    try {
        const dialog = await firstSignIn(page, account);

        await expect(dialog.getByRole('heading', { name: 'Bienvenue dans votre application !' })).toBeVisible();
        await expect(dialog.getByRole('heading', { name: /Connexion simplifiée/ })).toBeVisible();
        // Decided on this device: the proposal is absent, not greyed out.
        await expect(dialog.getByRole('button', { name: 'Activer les notifications' })).toHaveCount(0);

        // ---- The real ceremony, named ----------------------------------
        // The name is required (#2110): without one, nothing is registered.
        await dialog.getByRole('button', { name: 'Configurer une clé numérique' }).click();
        await expect(dialog.getByText('Donnez un nom à cette clé.')).toBeVisible();
        await dialog.getByLabel('Nom de cette clé').fill('Téléphone de Camille');
        await dialog.getByRole('button', { name: 'Configurer une clé numérique' }).click();
        await expect(dialog.getByText('C\'est fait : vous pourrez vous connecter avec cette clé.')).toBeVisible();

        // Nothing left to configure: « Terminé » alone.
        await expect(dialog.getByRole('button', { name: /Plus tard/ })).toBeHidden();
        const recorded = page.waitForResponse(
            (response) => response.url().endsWith('/api/welcome/answer') && response.request().method() === 'POST',
        );
        await closeModal(page, DIALOG_ID, () => dialog.getByRole('button', { name: 'Terminé' }).click());
        const answer = await recorded;
        expect(answer.status(), 'the answer reached the endpoint').toBe(200);
        expect(JSON.parse(answer.request().postData() || '{}').declined, 'a key added is not a refusal').toEqual([]);

        // ---- Not again, and the key is really there ---------------------
        await page.goto('/notifications', { waitUntil: 'load' });
        await expectNoKeyProposalOpening(page, 'no key proposal once the key exists');
        await page.goto('/account/security', { waitUntil: 'load' });
        await expect(page.getByText('Téléphone de Camille')).toBeVisible();

        expect(failures, 'a server error or an uncaught error in the browser').toEqual([]);
    } finally {
        await context.close();
    }
});

test('« Plus tard » is remembered for the account, across a new sign-in', async ({ browser, baseURL }) => {
    const account = await seedIncompleteProfileAccount(`l${Date.now().toString(36)}`);
    const { context, page, failures } = await installedApplication(browser, baseURL);
    try {
        const dialog = await firstSignIn(page, account);

        const recorded = page.waitForResponse(
            (response) => response.url().endsWith('/api/welcome/answer') && response.request().method() === 'POST',
        );
        await closeModal(page, DIALOG_ID, () => dialog.getByRole('button', { name: /^Plus tard/ }).click());
        const answer = await recorded;
        expect(answer.status(), 'the answer reached the endpoint').toBe(200);
        expect(JSON.parse(answer.request().postData() || '{}').declined).toEqual(['passkey']);

        // A fresh sign-in is exactly when the key would be offered again —
        // and it is not, because the refusal is the account's.
        await logoutControl(page).click();
        await expect(page.getByText('Vous avez été déconnecté.')).toBeVisible();
        await loginWithCredentials(page, account.email, account.password);
        await page.goto('/notifications', { waitUntil: 'load' });
        await expectNoKeyProposalOpening(page, 'no key proposal after « Plus tard »');

        // « Mon compte » still offers it, whatever the dialog was told.
        await page.goto('/account/security', { waitUntil: 'load' });
        await expect(page.getByRole('button', { name: /Ajouter une clé/ })).toBeVisible();

        expect(failures, 'a server error or an uncaught error in the browser').toEqual([]);
    } finally {
        await context.close();
    }
});
