// End-to-end: answering a data-subject request (chantier RGPD, IT-11) — the
// copy of a person's data reviewed, prepared in the background, waited for
// and downloaded once as an encrypted ZIP; and an erasure previewed, then
// executed only on the confirmation that cites its counts.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The review, the archive, the build task, the erasure service and both
// controllers are each tested by PHPUnit. Only a browser joins them: the
// request page's link to its answer, the review form as the page posts it
// (checkboxes, the masks textarea, the fingerprint), the password shown in
// the preparation's own answer, the instance's real scheduler building the
// archive, public/assets/js/privacy-export-status.js keeping the password
// on screen once the copy is ready and revealing the link the person
// follows, the download as the browser receives it, and the
// erasure form's typed confirmation.
//
// WHAT IT TOUCHES
// ----------------------------------------------------------------------------
// The copy is of the super-admin's own account (nothing is erased by it).
// The erasure is of an address nobody uses, so it erases nothing another
// scenario relies on. Both requests are closed at the end, in a finally
// block too, so a rerun meets no open request.
import { expect, test } from '@playwright/test';

import { answerConfirmation, waitForConfirmReady } from '../support/confirm-dialog.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { deferAutoBackup, runScheduler } from '../support/scheduler.js';
import { scaled } from '../support/timeouts.js';

const STAMP = Date.now();
const ERASED_ADDRESS = `effacement-${STAMP}@example.org`;

/**
 * Files a request through the real form and answers its page's address.
 *
 * @param {import('@playwright/test').Page} page
 * @param {'account'|'email'} kind
 * @param {string} address
 * @param {string} type
 * @returns {Promise<string>}
 */
async function fileRequest(page, kind, address, type) {
    await page.goto('/config/rgpd/demandes', { waitUntil: 'load' });
    const add = page.locator('#rgpd-request-add');
    if (await add.getAttribute('open') === null) {
        await add.locator('summary').click();
    }
    await add.getByRole('radio', { name: kind === 'account' ? 'Un compte du site' : 'Une adresse e-mail' }).check();
    await add.getByLabel('Adresse e-mail (si « Un compte du site » ou « Une adresse e-mail »)').fill(address);
    await add.getByLabel('Type de demande').selectOption(type);
    // Left as the server prefills it: today in the unit's time zone, which
    // a date computed by this process would not always be.
    await expect(add.getByLabel('Date de réception')).not.toHaveValue('');
    await add.getByLabel('Contenu de la demande').fill(`Scénario IT-11 (${STAMP})`);
    await add.getByRole('button', { name: 'Enregistrer la demande' }).click();
    await page.waitForLoadState('load');
    await expect(page).toHaveURL(/\/config\/rgpd\/demandes\/\d+$/);

    return new URL(page.url()).pathname;
}

/**
 * Closes a request this scenario filed, if it is still open.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string|null} path
 */
async function close(page, path) {
    if (path === null) {
        return;
    }
    await page.goto(path, { waitUntil: 'load' });
    const form = page.locator('#rgpd-request-follow-up');
    if (await form.count() === 0 || await form.getByLabel('Statut').inputValue() === 'completed') {
        return;
    }
    await form.getByLabel('Statut').selectOption('completed');
    await form.getByRole('button', { name: 'Enregistrer le suivi' }).click();
    await page.waitForLoadState('load');
}

/**
 * @param {import('@playwright/test').Page} page
 * @returns {{ pageErrors: string[], serverErrors: string[] }}
 */
function watchErrors(page) {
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

test('an access request is answered by an encrypted copy, downloaded once', async ({ page }) => {
    // A ceiling, not the expected time (a few seconds here): a scheduler
    // pass also migrates the schema and drains whatever earlier scenarios
    // left overdue, which has taken close to a minute on CI.
    test.setTimeout(scaled(180_000));
    const errors = watchErrors(page);
    await loginAsAdmin(page);
    await answerCookieBanner(page);
    /** @type {string|null} */
    let requestPath = null;

    try {
        requestPath = await fileRequest(page, 'account', String(process.env.E2E_ADMIN_EMAIL), 'access');

        await page.locator('#rgpd-request-copy').getByRole('link', { name: 'Relire et préparer la copie' }).click();
        await page.waitForLoadState('load');
        await expect(page).toHaveURL(/\/copie$/);
        const review = page.locator('#rgpd-copy-review');
        await expect(review).toBeVisible();
        await expect(review.locator('.rgpd-copy-module').first()).toBeVisible();
        await review.getByLabel('Passages à masquer').fill(`passage-${STAMP}`);
        await review.getByRole('button', { name: 'Préparer la copie chiffrée' }).click();
        await page.waitForLoadState('load');

        // The password, in the preparation's own answer, once.
        const password = (await page.locator('#rgpd-copy-password-value').textContent())?.trim() ?? '';
        expect(password.length).toBeGreaterThanOrEqual(30);
        await expect(page.locator('#rgpd-copy-status')).toHaveAttribute('data-under-way', '1');
        await expect(page.locator('#rgpd-copy-status')).toHaveAttribute('data-password-shown', '1');
        const proceed = page.getByRole('link', { name: 'J\'ai noté le mot de passe — voir la copie' });
        await expect(proceed).toBeHidden();

        // The instance's real scheduler builds the archive. The automatic
        // backup a fresh instance has due is moved a day ahead first: it
        // would hold the queue for minutes, and it is tested where it is
        // the subject. Then one pass per attempt, as the gallery scenarios
        // do; the page's own script notices the copy is ready and, since
        // this page shows the password, stays: it reveals the link, and the
        // password is still on screen.
        await deferAutoBackup();
        await expect.poll(async () => {
            await runScheduler();
            return (await page.locator('#rgpd-copy-status-label').textContent())?.trim();
        }, {
            message: 'the copy must be built by a scheduler pass',
            timeout: scaled(120_000),
            intervals: [1_000],
        }).toMatch(/^(Prête à télécharger|Échec de la préparation)$/);
        await expect(page.locator('#rgpd-copy-status-label'), 'the build task must not refuse the reviewed copy').toHaveText('Prête à télécharger');
        await expect(proceed).toBeVisible();
        await expect(page.locator('#rgpd-copy-password-value'), 'the page that shows the password is never left on its own').toHaveText(password);
        await expect(page).toHaveURL(/\/copie$/);

        // The person goes on once they have noted the password.
        await proceed.click();
        await page.waitForLoadState('load');
        await expect(page.locator('#rgpd-copy-download')).toBeVisible();
        await expect(page.locator('#rgpd-copy-password')).toHaveCount(0);
        await expect(page.getByText(password)).toHaveCount(0);

        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.locator('#rgpd-copy-download').click(),
        ]);
        expect(download.suggestedFilename()).toMatch(/^copie-donnees-demande-\d+\.zip$/);
        const fs = await import('node:fs/promises');
        const bytes = await fs.readFile(String(await download.path()));
        expect(bytes.subarray(0, 2).toString('latin1')).toBe('PK');
        expect(bytes.includes(Buffer.from('donnees.json'))).toBe(true);
        expect(bytes.includes(Buffer.from(String(process.env.E2E_ADMIN_EMAIL)))).toBe(false);

        // Once: the page now says it was downloaded and offers no button.
        await page.goto(`${requestPath}/copie`, { waitUntil: 'load' });
        await expect(page.locator('#rgpd-copy-status-label')).toHaveText('Téléchargée');
        await expect(page.locator('#rgpd-copy-download')).toHaveCount(0);

        // The request's notes say it, in numbers.
        await page.goto(requestPath, { waitUntil: 'load' });
        await expect(page.locator('#rgpd-request-notes')).toContainText('Copie des données préparée');
        await expect(page.locator('#rgpd-request-notes')).toContainText('Copie des données téléchargée');
    } finally {
        await close(page, requestPath).catch(() => null);
    }

    expect(errors.pageErrors).toEqual([]);
    expect(errors.serverErrors).toEqual([]);
});

test('an erasure request is executed only on the confirmation that cites its counts', async ({ page }) => {
    const errors = watchErrors(page);
    await loginAsAdmin(page);
    await answerCookieBanner(page);
    /** @type {string|null} */
    let requestPath = null;

    try {
        requestPath = await fileRequest(page, 'email', ERASED_ADDRESS, 'erasure');

        await page.locator('#rgpd-request-erasure').getByRole('link', { name: 'Voir l\'aperçu de l\'effacement' }).click();
        await page.waitForLoadState('load');
        await expect(page.locator('#rgpd-erasure-preview')).toBeVisible();
        const confirm = page.locator('#rgpd-erasure-confirm');
        const label = (await confirm.locator('label[for="rgpd-erasure-confirmation"]').textContent()) ?? '';
        const expected = /« (EFFACER \d+) »/.exec(label)?.[1];
        expect(expected).toBeTruthy();

        // The word alone is not enough: nothing is erased.
        await confirm.getByLabel(/J'efface définitivement cette personne/).check();
        await confirm.getByLabel(/Tapez « EFFACER \d+ » pour confirmer/).fill('EFFACER');
        await waitForConfirmReady(page);
        await confirm.getByRole('button', { name: 'Effacer définitivement' }).click();
        await answerConfirmation(page);
        await page.waitForLoadState('load');
        await expect(page.locator('#rgpd-erasure-error')).toContainText('tapez exactement');

        const again = page.locator('#rgpd-erasure-confirm');
        await again.getByLabel(/J'efface définitivement cette personne/).check();
        await again.getByLabel(/Tapez « EFFACER \d+ » pour confirmer/).fill(String(expected));
        await waitForConfirmReady(page);
        await again.getByRole('button', { name: 'Effacer définitivement' }).click();
        // The site's own dialog asks once more, with the counts.
        expect(await answerConfirmation(page)).toContain('le site ne pourra rien en récupérer');
        await page.waitForLoadState('load');
        await expect(page).toHaveURL(new RegExp(`${requestPath}$`));
        await expect(page.locator('#rgpd-request-notes')).toContainText('Effacement exécuté');
    } finally {
        await close(page, requestPath).catch(() => null);
    }

    expect(errors.pageErrors).toEqual([]);
    expect(errors.serverErrors).toEqual([]);
});
