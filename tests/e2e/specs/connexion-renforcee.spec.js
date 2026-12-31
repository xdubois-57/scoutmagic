// End-to-end: the « connexion renforcée » (issue #2261), walked the way the
// people it is for meet it — on a computer, and on a phone.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The feature lives between half a dozen places that no other suite sees
// together: the assistant « Protégez votre compte » (account/strong_auth and
// its two scripts), the code that appears under the password on the login
// page (auth.js and AuthController), the limited session that sends every
// other page back to the assistant (Core\Security\StrongAuthGate), the
// e-mail that replaces the magic link (AuthService), the unit staff's
// setting (/admin/members/securite) and the « Connexion » card of a member's
// page. PHPUnit checks each of them one call at a time; only a browser can
// say that a member who turns it on, or an animateur who is made to, really
// gets through — and that whoever lacks the code does not.
//
// WHAT IS ARRANGED, AND WHAT IS NOT
// ----------------------------------------------------------------------------
// The accounts are seeded per scenario (support/strong-auth.js), so that no
// shared account of the harness ever keeps an app, a choice or a password.
// The authenticator app is RFC 6238 computed in the spec from the key the
// assistant shows for manual entry: the code typed is the one a real app
// would show, and the server checks it as any other. The passkey of the
// animateur's assistant comes from Chrome's own virtual authenticator, as in
// auth-methods.spec.js. Everything else is the real thing: CSRF, the human
// check of the magic-link form (waited out), the throttles, the recent
// sign-in the assistant and the staff's actions require.
//
// The unit's requirement is a site-wide setting: each scenario that ticks
// « Animateurs » unticks it in a `finally`, so no later spec meets it.
import { randomBytes } from 'node:crypto';

import { devices, expect, test } from '@playwright/test';

import { loginAsAdmin, logoutControl } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { waitOutHumanCheckDelay } from '../support/human-check.js';
import { linkFromMail, readMailbox, waitForMail } from '../support/maildrop.js';
import { deferAutoBackup, runScheduler } from '../support/scheduler.js';
import { AuthenticatorApp, seedStrongAuthAccounts } from '../support/strong-auth.js';
import { scaled } from '../support/timeouts.js';

/** Bootstrap's `lg`: below it the navigation lives in the drawer. */
const DRAWER_BELOW = 992;

/** The phone the second half runs on — a real device's viewport, touch and coarse pointer. */
const PHONE = devices['Pixel 7'];

/** « Protégez votre compte », whatever query the way in carried. */
const ASSISTANT_URL = /\/account\/strong-auth(\?.*)?$/;

/** @returns {string} [0-9a-z], unique per call, for the seeded addresses */
function stamp() {
    return `${Date.now().toString(36)}${randomBytes(2).toString('hex')}`.slice(0, 16);
}

/** @returns {string} a password Core\Security\PasswordPolicy accepts */
function newPassword() {
    return `Renf-${randomBytes(8).toString('hex')}-A1!`;
}

/**
 * Collect what must never happen on any page of the journey: an uncaught
 * script error, a server error.
 *
 * @param {import('@playwright/test').Page} page
 * @returns {{ pageErrors: string[], serverErrors: string[] }}
 */
function watchForErrors(page) {
    /** @type {string[]} */
    const pageErrors = [];
    /** @type {string[]} */
    const serverErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    return { pageErrors, serverErrors };
}

/**
 * Fail on what watchForErrors() collected (docs/developpement.md: every
 * end-to-end check fails on a 5xx or an uncaught JavaScript error), named
 * after the page it watched.
 *
 * @param {{ pageErrors: string[], serverErrors: string[] }} errors
 * @param {string} where
 */
function expectNoErrors(errors, where) {
    expect(errors.serverErrors, `the application returned a server error (${where})`).toEqual([]);
    expect(errors.pageErrors, `uncaught JavaScript error in the browser (${where})`).toEqual([]);
}

/**
 * The passkey offer (D15) would stand between a sign-in and the page asked
 * for; this browser has already answered it, as admin-login.js does. The
 * assistant's own key step does not read this answer.
 *
 * @param {import('@playwright/test').Page} page
 */
async function declinePasskeyOffer(page) {
    await page.context().addCookies([{ name: 'sm_passkey_offer', value: 'never', url: page.url() }]);
}

/**
 * Whether the page shows a signed-in session: the logout control is in the
 * page, on the bar or in the drawer depending on the viewport.
 *
 * @param {import('@playwright/test').Page} page
 */
async function expectSignedIn(page) {
    // includeHidden: on a phone the control sits in the closed drawer.
    await expect(page.getByRole('button', { name: 'Se déconnecter', includeHidden: true }).first()).toBeAttached();
}

/**
 * Sign out through the navigation — from the drawer on a phone, where the
 * control is only reachable once the menu is open.
 *
 * @param {import('@playwright/test').Page} page
 */
async function signOut(page) {
    if ((page.viewportSize()?.width ?? 1280) < DRAWER_BELOW) {
        await page.locator('header').getByRole('button', { name: 'Menu' }).click();
    }
    await logoutControl(page).click();
    await page.waitForURL('**/', { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('button', { name: 'Se déconnecter', includeHidden: true })).toHaveCount(0);
}

/**
 * Fill the password tab of the login page and send it, leaving what comes
 * next — the code field, a redirect — to the caller.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} email
 * @param {string} password
 */
async function submitPassword(page, email, password) {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });
    await declinePasskeyOffer(page);
    await answerCookieBanner(page);
    const passwordTab = page.locator('#tab-password');
    await page.getByRole('tab', { name: 'Mot de passe' }).click();
    await passwordTab.getByLabel(/^Adresse email \*$/).fill(email);
    await passwordTab.getByLabel('Mot de passe', { exact: true }).fill(password);
    await passwordTab.getByRole('checkbox').check();
    await passwordTab.getByRole('button', { name: 'Se connecter' }).click();

    return passwordTab;
}

/**
 * Ask for a magic link from `page`, and wait for the mail that answers it.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} email
 * @param {(message: { subject: string }) => boolean} expected which mail the request must produce
 */
async function requestMagicLink(page, email, expected) {
    const before = new Set(readMailbox().map((message) => message.raw));
    await page.goto('/login', { waitUntil: 'domcontentloaded' });
    await declinePasskeyOffer(page);
    await answerCookieBanner(page);
    const magicLinkTab = page.locator('#tab-magic-link');
    await page.getByRole('tab', { name: 'Lien magique' }).click();
    await magicLinkTab.getByLabel('Adresse email').fill(email);
    await magicLinkTab.getByRole('checkbox').check();
    await waitOutHumanCheckDelay(page, magicLinkTab);
    await magicLinkTab.getByRole('button', { name: 'Envoyer le lien de connexion' }).click();
    await expect(page.getByRole('heading', { name: 'Vérifiez vos emails' })).toBeVisible();

    const mail = await waitForMail(
        (message) => !before.has(message.raw) && message.to.includes(email) && expected(message),
        { description: `the mail answering a magic link asked for ${email}` },
    );

    return { mail, before };
}

/**
 * Sign in by magic link: asked from `page`, confirmed from another device
 * with the code the asking window shows (issue #1099), collected by the
 * asking window's poll.
 *
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Browser} browser
 * @param {string} email
 */
async function signInByMagicLink(page, browser, email) {
    const { mail } = await requestMagicLink(
        page,
        email,
        (message) => message.subject.includes('Votre lien de connexion'),
    );

    const otherDevice = await browser.newContext();
    try {
        const otherPage = await otherDevice.newPage();
        const otherErrors = watchForErrors(otherPage);
        await otherPage.goto(linkFromMail(mail, '/auth/verify'), { waitUntil: 'domcontentloaded' });
        await expect(otherPage.getByRole('heading', { name: 'Confirmer la connexion' })).toBeVisible();
        const code = (await page.locator('#match-code').innerText()).trim();
        await otherPage.getByLabel('Code de connexion').fill(code);
        await otherPage.getByRole('button', { name: 'Me connecter' }).click();
        await expect(otherPage.getByRole('heading', { name: 'Connexion confirmée' })).toBeVisible();
        expectNoErrors(otherErrors, 'the device confirming the link');
    } finally {
        await otherDevice.close();
    }
}

/**
 * Walk « Protégez votre compte » to its end, whichever entry it was reached
 * from, and give back the app the account now holds.
 *
 * The steps are the missing pieces only (D13): the key when this device can
 * create one, the password when there is none, then the app's three steps.
 *
 * @param {import('@playwright/test').Page} page
 * @param {{ password?: string, createKey?: string, onPhone?: boolean }} options
 *        password: the one to choose when the step is there (it must be);
 *        createKey: the name of the key to create at the optional step
 *        (which must then be offered); onPhone: which way of adding the
 *        account the page must offer
 * @returns {Promise<AuthenticatorApp>}
 */
async function walkAssistant(page, options) {
    await expect(page.getByRole('heading', { name: 'Protégez votre compte' })).toBeVisible();
    const steps = page.locator('#authenticator-app-setup');

    if (options.createKey) {
        // Offered once strong-auth.js has heard from the authenticator:
        // « Commencer » leads to the key only from then on.
        await expect(steps.getByText('Ajouter une clé numérique (facultatif)')).toBeVisible();
    }
    await expect(steps.getByText('Choisir un mot de passe')).toHaveCount(options.password ? 1 : 0);
    await steps.getByRole('button', { name: 'Commencer' }).click();

    const keyHeading = steps.getByRole('heading', { name: 'Ajoutez une clé numérique' });
    if (options.createKey) {
        await expect(keyHeading).toBeVisible();
        await steps.getByLabel('Nom de cette clé').fill(options.createKey);
        await steps.getByRole('button', { name: 'Créer une clé sur cet appareil' }).click();
        // Saved at once by the usual endpoints; the assistant moves on by itself.
        await expect(keyHeading).toBeHidden();
    } else if (await keyHeading.isVisible()) {
        await steps.getByRole('button', { name: 'Passer cette étape' }).click();
    }

    if (options.password) {
        await expect(steps.getByRole('heading', { name: 'Choisissez un mot de passe' })).toBeVisible();
        await steps.getByLabel('Nouveau mot de passe', { exact: true }).fill(options.password);
        await steps.getByLabel('Le même, une deuxième fois').fill(options.password);
        await steps.getByRole('button', { name: 'Continuer' }).click();
    }

    await expect(steps.getByRole('heading', { name: 'Installez une application' })).toBeVisible();
    await steps.getByRole('button', { name: "C'est fait, continuer" }).click();

    await expect(steps.getByRole('heading', { name: "Ajoutez votre compte dans l'application" })).toBeVisible();
    // A phone cannot scan its own screen: it is offered the otpauth:// button,
    // a computer the QR code (authenticator-app.js, on the pointer).
    const qrCode = steps.getByRole('img', { name: "QR code à scanner avec l'application d'authentification" });
    const addButton = steps.getByRole('link', { name: 'Ajouter dans mon application' });
    if (options.onPhone) {
        await expect(addButton).toBeVisible();
        await expect(addButton).toHaveAttribute('href', /^otpauth:\/\/totp\/.+\?secret=[A-Z2-7]+&issuer=/);
        await expect(qrCode).toBeHidden();
    } else {
        await expect(qrCode).toBeVisible();
        await expect(addButton).toBeHidden();
    }
    await steps.getByText('Ça ne marche pas ? Tapez la clé à la main').click();
    const key = (await steps.locator('#authenticator-app-key').innerText()).trim();
    expect(key, 'the key for manual entry is base32').toMatch(/^[A-Z2-7 ]{32,}$/);
    const app = new AuthenticatorApp(key);
    await steps.getByRole('button', { name: 'Continuer' }).click();

    await expect(steps.getByRole('heading', { name: 'Recopiez le code' })).toBeVisible();
    await steps.getByLabel(/Recopiez-le/).fill(await app.code());
    await steps.getByRole('button', { name: 'Terminer' }).click();

    await expect(page.getByRole('heading', { name: "C'est fait !" })).toBeVisible();

    return app;
}

/**
 * Sign in with the password and the app's code (D10): the code field
 * appears in the same card once the password is right.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} email
 * @param {string} password
 * @param {AuthenticatorApp} app
 * @param {{ wrongCodeFirst?: boolean }} [options]
 */
async function signInWithCode(page, email, password, app, options = {}) {
    const passwordTab = await submitPassword(page, email, password);
    const codeField = passwordTab.getByLabel('Code de votre application');
    await expect(codeField).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);

    if (options.wrongCodeFirst) {
        await codeField.fill(app.wrongCode());
        await passwordTab.getByRole('button', { name: 'Se connecter' }).click();
        await expect(passwordTab.getByText('Ce code ne correspond pas')).toBeVisible();
        // The right password alone opened nothing: a page behind a sign-in
        // still sends this very browser (same cookies) to the login page.
        const probe = await page.request.get('/account', { maxRedirects: 0 });
        expect(probe.status(), 'a wrong code must open no session').toBe(302);
        expect(probe.headers().location ?? '').toContain('/login');
        await expect(page).toHaveURL(/\/login$/);
    }

    await codeField.fill(await app.code());
    await passwordTab.getByRole('button', { name: 'Se connecter' }).click();
    await page.waitForURL('**/', { waitUntil: 'domcontentloaded' });
    await expectSignedIn(page);
}

/**
 * Tick or untick « Animateurs » on Membres › Sécurité de la connexion, as
 * the super-admin, in a browser of their own.
 *
 * @param {import('@playwright/test').Browser} browser
 * @param {boolean} required
 * @returns {Promise<string>} the confirmation the page flashed
 */
async function requireForAnimateurs(browser, required) {
    const context = await browser.newContext();
    try {
        const page = await context.newPage();
        const errors = watchForErrors(page);
        await autoConfirm(page);
        await loginAsAdmin(page);
        await page.goto('/admin/members/securite', { waitUntil: 'domcontentloaded' });
        await expect(page.getByRole('heading', { name: 'Connexion renforcée exigée' })).toBeVisible();
        const animateurs = page.getByRole('checkbox', { name: 'Animateurs' });
        if ((await animateurs.isChecked()) === required) {
            expectNoErrors(errors, 'the unit staff\'s setting');

            return '';
        }
        await animateurs.setChecked(required);
        await page.getByRole('button', { name: 'Enregistrer' }).click();
        const flash = page.getByRole('alert').filter({ hasText: 'Rôles enregistrés.' });
        await expect(flash).toBeVisible();
        await expect(animateurs).toBeChecked({ checked: required });
        expectNoErrors(errors, 'the unit staff\'s setting');

        return (await flash.innerText()).replace(/\s+/g, ' ').replace(/ ?Fermer$/, '').trim();
    } finally {
        await context.close();
    }
}

/**
 * Untick « Animateurs » whatever happened before: the requirement is a
 * site-wide setting, and no later spec may meet it.
 *
 * @param {import('@playwright/test').Browser} browser
 */
async function liftRequirement(browser) {
    await requireForAnimateurs(browser, false);
}

/**
 * Step 1 — a member turns the connexion renforcée on for themselves, from
 * Mon compte › Sécurité, then signs in again with the password and the code.
 *
 * @param {import('@playwright/test').Page} page
 * @param {{ email: string, password: string }} member
 * @param {boolean} onPhone
 * @returns {Promise<AuthenticatorApp>}
 */
async function enableForOneself(page, member, onPhone) {
    // A password alone, as before: the member has no app yet.
    await submitPassword(page, member.email, member.password);
    await page.waitForURL('**/', { waitUntil: 'domcontentloaded' });
    await expectSignedIn(page);

    await page.goto('/account/security', { waitUntil: 'domcontentloaded' });
    const strongAuthSwitch = page.getByRole('switch', { name: 'Connexion renforcée' });
    await expect(strongAuthSwitch).not.toBeChecked();
    await strongAuthSwitch.click();
    await page.waitForURL(ASSISTANT_URL, { waitUntil: 'domcontentloaded' });
    // Chosen from Mon compte: the way out is « Annuler », not a sign-out.
    await expect(page.getByRole('link', { name: 'Annuler' })).toBeVisible();

    const app = await walkAssistant(page, { onPhone });
    await page.getByRole('link', { name: 'Continuer vers le site' }).click();
    await page.waitForURL(/\/account\/security/, { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('switch', { name: 'Connexion renforcée' })).toBeChecked();
    await expect(page.getByRole('switch', { name: 'Connexion renforcée' })).toBeEnabled();

    await signOut(page);
    await signInWithCode(page, member.email, member.password, app, { wrongCodeFirst: true });

    return app;
}

/**
 * Step 3 — required for the Animateurs, an animateur with no password signs
 * in by magic link: the session is limited to the assistant, which they
 * follow to the end.
 *
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Browser} browser
 * @param {{ email: string }} chief
 * @param {{ password: string, createKey?: string, onPhone: boolean }} options
 * @returns {Promise<AuthenticatorApp>}
 */
async function guidedFromTheMagicLink(page, browser, chief, options) {
    await signInByMagicLink(page, browser, chief.email);
    await page.waitForURL(ASSISTANT_URL, { waitUntil: 'domcontentloaded' });
    await expectSignedIn(page);
    await expect(page.getByText("L'unité demande une connexion renforcée aux animateurs")).toBeVisible();

    // Limited (D14): every other page brings the session back here.
    for (const elsewhere of ['/account', '/account/security', '/chefs/staffs']) {
        await page.goto(elsewhere, { waitUntil: 'domcontentloaded' });
        await expect(page, `${elsewhere} must lead back to the assistant`).toHaveURL(ASSISTANT_URL);
    }
    // Imposed at sign-in: the way out is signing out, not « Annuler ».
    await expect(page.getByRole('link', { name: 'Annuler' })).toHaveCount(0);

    const app = await walkAssistant(page, options);
    await page.getByRole('link', { name: 'Continuer vers le site' }).click();
    await page.waitForLoadState('domcontentloaded');
    await expect(page).not.toHaveURL(/\/account\/strong-auth/);

    // No longer limited: the account page opens, and says why the switch is
    // on and cannot be turned off (D8).
    await page.goto('/account/security', { waitUntil: 'domcontentloaded' });
    await expect(page).toHaveURL(/\/account\/security$/);
    const strongAuthSwitch = page.getByRole('switch', { name: 'Connexion renforcée' });
    await expect(strongAuthSwitch).toBeChecked();
    await expect(strongAuthSwitch).toBeDisabled();
    await expect(page.getByText("Exigée par l'unité pour les animateurs.")).toBeVisible();

    return app;
}

// The scenarios untick « Animateurs » in a `finally` on the normal path. A
// test that runs out of time is abandoned without waiting for that
// `finally`, and the browser may already be closing; an afterEach hook has
// its own time budget, so the setting is unticked once more there whenever
// a test did not end as expected. The original failure stays the one
// reported first.
test.afterEach(async ({ browser }, testInfo) => {
    if (testInfo.status !== testInfo.expectedStatus) {
        await liftRequirement(browser);
    }
});

test.describe('on a computer', () => {
    test('the connexion renforcée, from choosing it to the unit requiring it and the lost phone', async ({ page, browser }) => {
        // Thirty-second periods to wait out, mail round trips, two assistants,
        // and a pass of the scheduler, whose length depends on every spec
        // before this one.
        test.setTimeout(scaled(300_000));
        const errors = watchForErrors(page);
        const { self, chief } = await seedStrongAuthAccounts(stamp());

        // ---------------------------------------------------------------
        // 1. Turned on for oneself; then password + code, and a wrong code
        //    opens nothing.
        // ---------------------------------------------------------------
        await enableForOneself(page, self, false);
        await signOut(page);

        // ---------------------------------------------------------------
        // 2. A magic link asked for that account: the same answer as for
        //    anyone, no link, and the e-mail that explains (D11).
        // ---------------------------------------------------------------
        const { mail, before } = await requestMagicLink(
            page,
            self.email,
            (message) => message.subject.includes('Votre connexion'),
        );
        // The very screen anyone gets: the waiting code and the same choices.
        await expect(page.getByText(self.email)).toBeVisible();
        await expect(page.getByText('En attente de confirmation…')).toBeVisible();
        await expect(page.locator('#match-code')).toHaveText(/^\d{3} \d{3}$/);
        await expect(page.getByRole('button', { name: 'Utiliser une autre adresse' })).toBeVisible();
        expect(mail.text).toContain('La connexion renforcée est active sur votre compte');
        expect(mail.text).toContain('mot de passe puis le code de votre application');
        expect(mail.text, 'the explanation carries no sign-in link').not.toMatch(/\/auth\/verify/);
        // That mail landing proves the request was handled through to the
        // sending; no link went out beside it.
        expect(
            readMailbox().filter((message) => !before.has(message.raw)
                && message.to.includes(self.email)
                && message.subject.includes('Votre lien de connexion')),
            'a magic link was sent to an account in connexion renforcée',
        ).toEqual([]);

        try {
            // -----------------------------------------------------------
            // 3. Required for the Animateurs; an animateur with no password
            //    signs in by magic link and is guided all the way, the
            //    optional key included.
            // -----------------------------------------------------------
            const required = await requireForAnimateurs(browser, true);
            expect(required).toBe('Rôles enregistrés.');

            const cdp = await page.context().newCDPSession(page);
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

            const chiefPassword = newPassword();
            await guidedFromTheMagicLink(page, browser, chief, {
                password: chiefPassword,
                createKey: 'Ordinateur E2E',
                onPhone: false,
            });
            await page.goto('/account/security', { waitUntil: 'domcontentloaded' });
            await expect(page.getByText('Ordinateur E2E')).toBeVisible();

            // -----------------------------------------------------------
            // 4. The lost phone: the super-admin removes the app from the
            //    member's card. The animateur's sessions are closed, and
            //    the next sign-in leads to the assistant again.
            // -----------------------------------------------------------
            let removedAt = Date.now();
            const adminContext = await browser.newContext();
            try {
                const adminPage = await adminContext.newPage();
                const adminErrors = watchForErrors(adminPage);
                await autoConfirm(adminPage);
                await loginAsAdmin(adminPage);
                await adminPage.goto(`/admin/members/${chief.member_year_id}`, { waitUntil: 'domcontentloaded' });
                const row = adminPage.locator('#member-sign-in [data-sign-in-account]').filter({ hasText: chief.email });
                await expect(row.getByText('Connexion renforcée · exigée pour son rôle')).toBeVisible();
                await expect(row.getByText('Défini')).toBeVisible();
                await expect(row.getByText('Ajoutée le ')).toBeVisible();
                await row.getByRole('button', { name: "Retirer l'application d'authentification" }).click();
                await expect(adminPage.getByRole('alert').filter({ hasText: "Application d'authentification retirée, sessions fermées. Son rôle exige" })).toBeVisible();
                removedAt = Date.now();
                await expect(row.getByText('Connexion renforcée · exigée pour son rôle · à configurer')).toBeVisible();
                await expect(row.getByRole('button', { name: "Retirer l'application d'authentification" })).toHaveCount(0);
                await expect(row.getByText('Aucune', { exact: true }).first()).toBeVisible();
                expect(adminErrors.serverErrors).toEqual([]);
                expect(adminErrors.pageErrors).toEqual([]);
            } finally {
                await adminContext.close();
            }
            await waitForMail(
                (message) => message.to.includes(chief.email)
                    && message.subject.includes("Un responsable a retiré l'application d'authentification"),
                { description: `the security e-mail telling ${chief.email} the staff removed the app` },
            );

            // The animateur's own session is over.
            await page.goto('/account', { waitUntil: 'domcontentloaded' });
            await expect(page).toHaveURL(/\/login/);

            // The removal ended every session issued before a stamp dated two
            // seconds ahead (UserAccountRepository::endingStamp()): a sign-in
            // in those two seconds is ended too, and only signing in again
            // would work. A person never comes back that fast; the scenario
            // lets the stamp go by rather than sign in twice.
            const stampPassed = (Math.floor(removedAt / 1000) + 3) * 1000;
            await expect.poll(() => Date.now(), { timeout: 5_000, intervals: [100] }).toBeGreaterThanOrEqual(stampPassed);

            // The password is still theirs; with no app, the session it opens is
            // limited to the assistant — the app's steps only this time.
            await submitPassword(page, chief.email, chiefPassword);
            await page.waitForURL(ASSISTANT_URL, { waitUntil: 'domcontentloaded' });
            const chiefApp = await walkAssistant(page, { onPhone: false });
            await page.getByRole('link', { name: 'Continuer vers le site' }).click();
            await page.waitForLoadState('domcontentloaded');
            await expect(page).not.toHaveURL(/\/account\/strong-auth/);
            await signOut(page);

            // ...and from then on, password + code, like any account in
            // connexion renforcée.
            await signInWithCode(page, chief.email, chiefPassword, chiefApp);
            await signOut(page);

            // -----------------------------------------------------------
            // 5. Unticked: the animateur, who never chose it, goes back to
            //    the normal sign-in and is told so (D9).
            // -----------------------------------------------------------
            const lifted = await requireForAnimateurs(browser, false);
            expect(lifted).toMatch(/^Rôles enregistrés\. \d+ comptes? repass/);

            const checkContext = await browser.newContext();
            try {
                const adminPage = await checkContext.newPage();
                const cardErrors = watchForErrors(adminPage);
                await loginAsAdmin(adminPage);
                await adminPage.goto(`/admin/members/${chief.member_year_id}`, { waitUntil: 'domcontentloaded' });
                const row = adminPage.locator('#member-sign-in [data-sign-in-account]').filter({ hasText: chief.email });
                await expect(row.getByText('Connexion normale')).toBeVisible();
                // The app stays configured (D4, D9).
                await expect(row.getByText('Ajoutée le ')).toBeVisible();
                expectNoErrors(cardErrors, 'the member\'s page');
            } finally {
                await checkContext.close();
            }

            await deferAutoBackup();
            await runScheduler();
            await waitForMail(
                (message) => message.to.includes(chief.email)
                    && message.subject.includes("La connexion renforcée n'est plus exigée pour votre rôle"),
                { description: `the security e-mail telling ${chief.email} the requirement was lifted` },
            );
            // The magic link is theirs again.
            await requestMagicLink(page, chief.email, (message) => message.subject.includes('Votre lien de connexion'));
        } finally {
            await liftRequirement(browser);
        }

        expect(errors.serverErrors, 'the application returned a server error').toEqual([]);
        expect(errors.pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
    });

    test('the installed application keeps its session 90 days, a browser tab 30', async ({ browser }) => {
        // D17 (Core\Security\SessionManager, SessionRevalidator): the session
        // cookie of the installed application is sent again to live 90 days
        // from its last use; a browser keeps the 30 days counted from the
        // sign-in. The installed application is known by what its own page
        // says (display-mode.js writes `sm_display=standalone` when the
        // window is standalone), so the one thing arranged here is the
        // standalone display a headless browser cannot have.
        const day = 24 * 60 * 60;

        /**
         * @param {boolean} installed
         * @returns {Promise<number>} days the session cookie has left
         */
        const sessionDaysLeft = async (installed) => {
            const context = await browser.newContext();
            try {
                if (installed) {
                    await context.addInitScript(() => {
                        Object.defineProperty(window.navigator, 'standalone', { value: true, configurable: true });
                    });
                }
                const page = await context.newPage();
                const pageErrors = watchForErrors(page);
                const { email, password } = { email: process.env.E2E_MEMBER_EMAIL ?? '', password: process.env.E2E_MEMBER_PASSWORD ?? '' };
                expect(email && password, 'E2E_MEMBER_* must be set — run through `npm run e2e`').toBeTruthy();
                await submitPassword(page, email, password);
                await page.waitForURL('**/', { waitUntil: 'domcontentloaded' });
                await expectSignedIn(page);
                // One more page, signed in: the first request of the session
                // that says it comes from the installed application.
                await page.goto('/account', { waitUntil: 'domcontentloaded' });

                const cookies = await context.cookies();
                const marker = cookies.find((cookie) => cookie.name === 'sm_display');
                expect(marker?.value, 'the page itself says whether it is the installed application')
                    .toBe(installed ? 'standalone' : undefined);
                const session = cookies.find((cookie) => cookie.name === 'SM_SESSION');
                expect(session, 'the session cookie').toBeTruthy();
                expectNoErrors(pageErrors, installed ? 'the installed application' : 'a browser tab');

                return ((session?.expires ?? 0) - Date.now() / 1000) / day;
            } finally {
                await context.close();
            }
        };

        const inBrowser = await sessionDaysLeft(false);
        const installed = await sessionDaysLeft(true);
        expect(inBrowser).toBeGreaterThan(29.9);
        expect(inBrowser).toBeLessThanOrEqual(30.01);
        expect(installed).toBeGreaterThan(89.9);
        expect(installed).toBeLessThanOrEqual(90.01);
    });
});

test.describe('on a phone', () => {
    test('a member turns it on, and an animateur is guided from the magic link', async ({ browser }) => {
        // Thirty-second periods to wait out, mail round trips, two assistants.
        test.setTimeout(scaled(240_000));
        const context = await browser.newContext({ ...PHONE });
        try {
            const page = await context.newPage();
            const errors = watchForErrors(page);
            const { self, chief } = await seedStrongAuthAccounts(stamp());

            // 1. Turned on for oneself, on the phone: the app is added by its
            //    otpauth:// button there, then password + code.
            await enableForOneself(page, self, true);
            await signOut(page);

            // 3. Required for the Animateurs, and the animateur guided from the
            //    magic link, on the phone.
            try {
                const required = await requireForAnimateurs(browser, true);
                expect(required).toBe('Rôles enregistrés.');
                await guidedFromTheMagicLink(page, browser, chief, { password: newPassword(), onPhone: true });
                await signOut(page);
            } finally {
                await liftRequirement(browser);
            }

            expect(errors.serverErrors, 'the application returned a server error').toEqual([]);
            expect(errors.pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
        } finally {
            await context.close();
        }
    });
});
