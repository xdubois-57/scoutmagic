// End-to-end: « Ajouter une réponse » (issue #2201) — a superadmin takes
// over a registration the former site had received, with the structured
// communication the family was given there and the transfer it made in 2024.
// What the family still owes, paid later under the same communication, is
// matched by the bank import alone; and the old site's link to the form
// leads to the new article.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The dialog is read from the server when it opens, checks the
// communication against the bank, and posts the choice made on the list it
// was shown: three round trips whose shapes only meet in a browser. PHPUnit
// writes the posted body itself; Vitest has no server. And the handshake
// news → finance is assembled by public/index.php alone.
//
// Every refusal and every kind of movement are Tests\Modules\News\
// Controller\ManualResponseOnMysqlTest's and Tests\Modules\Finance\Service\
// IssuedCommunicationTest's.
import { expect, test } from '@playwright/test';

import { loginAsAdmin } from '../support/admin-login.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { answerCookieBanner } from '../support/cookie-banner.js';
import { openModal } from '../support/modal.js';
import { saveDraftThenPublish } from '../support/news-publish.js';
import { ensureScoutYear } from '../support/public-year.js';
import { waitForServerResponse } from '../support/response.js';

const ARTICLE_TITLE = `Souper repris ${Date.now()}`;
const FAMILY_EMAIL = 'famille-reprise@example.invalid';
const SECOND_EMAIL = 'autre-reprise@example.invalid';
// Valid, and given by no other scenario: the site gives one only once.
const COMMUNICATION = '+++220/1000/00164+++';
// Its own IBAN, used by no other spec: the import files a statement under
// the account that carries it.
const ACCOUNT_NAME = 'Compte reprises E2E';
const ACCOUNT_IBAN = 'BE02 0012 2201 0040';
const OLD_TRANSFER_DATE = '14/11/2024';
const OLD_PATH = `/v4-reprise-${Date.now()}/nouvelles.php`;

const PIXEL_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64',
);

/** Today in Brussels as `dd/mm/yyyy`: inside the current scout year. */
function today() {
    return new Intl.DateTimeFormat('fr-BE', {
        timeZone: 'Europe/Brussels', year: 'numeric', month: '2-digit', day: '2-digit',
    }).format(new Date());
}

/**
 * Imports a statement of one transfer from the family.
 * @param {import('@playwright/test').Page} page
 * @param {{date: string, amount: string, balance: string, reference: string}} transfer
 */
async function importTransfer(page, { date, amount, balance, reference }) {
    const header = "\ufeffNº de séquence;Date d'exécution;Date valeur;Montant;Devise du compte;Numéro de compte;"
        + 'Type de transaction;Contrepartie;Nom de la contrepartie;Communication;Détails;Statut;Motif du refus';
    const line = `${date.slice(-4)}-;${date};${date};${amount};EUR;${ACCOUNT_IBAN.replace(/ /g, '')};Virement en euros;`
        + `BE00000000000004;Famille Reprise;${COMMUNICATION};VIREMENT EN EUROS FAMILLE REPRISE COMMUNICATION : `
        + `${COMMUNICATION} REFERENCE BANQUE : ${reference} ;Accepté;`;
    await page.goto('/finance/import', { waitUntil: 'load' });
    await page.getByLabel('Fichier du relevé').setInputFiles({
        name: 'releve-bnp.csv', mimeType: 'text/csv', buffer: Buffer.from([header, line].join('\n'), 'utf8'),
    });
    await page.getByLabel('Solde après ce relevé').fill(balance);
    await page.getByRole('button', { name: 'Importer' }).click();
    await expect(page.getByRole('heading', { name: "Résultat de l'import" })).toBeVisible();
}

test('a form of the former site is taken over: its communication, its 2024 transfer, what is paid later, its old link', async ({ page, playwright, baseURL }) => {
    /** @type {string[]} */
    const problems = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            problems.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });
    page.on('pageerror', (error) => problems.push(error.message));

    await loginAsAdmin(page);
    await answerCookieBanner(page);

    // The account, and a statement whose line carries the old communication.
    await page.goto('/config/finance/accounts', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'Nouveau compte' }).click();
    await page.getByLabel(/^Nom \*$/).fill(ACCOUNT_NAME);
    await page.getByLabel('IBAN').fill(ACCOUNT_IBAN);
    await page.getByLabel('Nom du titulaire').fill('Unité de test E2E');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('row', { name: new RegExp(ACCOUNT_NAME) }).getByText('Actif')).toBeVisible();

    // A site that was already running in 2024: the import refuses the dates
    // of a year it does not have.
    await ensureScoutYear('2024-2025');
    await importTransfer(page, { date: OLD_TRANSFER_DATE, amount: '20,00', balance: '20,00', reference: '2024002201' });

    // The form, built again on this site.
    await page.goto('/news/manage', { waitUntil: 'domcontentloaded' });
    await page.locator('main').getByRole('link', { name: 'Nouvel article' }).first().click();
    await page.getByLabel("Titre de l'article").fill(ARTICLE_TITLE);
    await page.getByLabel('Résumé en une phrase').fill('Repris de l\'ancien site.');
    await page.locator('#image').setInputFiles({ name: 'affiche.png', mimeType: 'image/png', buffer: PIXEL_PNG });
    await page.getByRole('radio', { name: 'Public', exact: true }).check();
    // `[data-key]` is the identity news-form-builder.js gives each field.
    const row = (index) => page.locator('#news-fields-list > [data-key]').nth(index);
    await row(0).getByRole('textbox', { name: 'Contenu' }).fill('Samedi soir, au local.');
    await page.getByRole('button', { name: 'Ajouter un champ' }).click();
    await page.getByRole('button', { name: 'Nombre' }).click();
    await row(1).getByLabel('Libellé du champ').fill('Repas');
    await row(1).getByLabel('Prix unitaire (€)').fill('18.00');
    const payment = page.locator('#news-payment-settings');
    await payment.getByLabel('Compte destinataire').selectOption({ label: ACCOUNT_NAME });
    await payment.getByLabel('Catégorie').selectOption({ label: 'Weekend de section' });
    await saveDraftThenPublish(page);
    const responsesUrl = new URL(page.url()).pathname.replace(/\/gerer$/, '/form/responses');

    // The response, with the family's communication and its transfer.
    await page.goto(responsesUrl, { waitUntil: 'load' });
    const dialog = await openModal(page, 'manual-response', () =>
        page.getByRole('button', { name: 'Ajouter une réponse' }).click());
    const save = dialog.getByRole('button', { name: 'Enregistrer la réponse' });
    await dialog.getByLabel('Adresse e-mail du répondant').fill(FAMILY_EMAIL);
    await dialog.getByLabel(/Repas/).fill('2');
    await expect(dialog.getByText('36,00 €')).toBeVisible();
    await dialog.getByLabel('Utiliser une communication déjà donnée à la famille').check();
    await expect(save).toBeDisabled();
    await dialog.getByLabel('Communication structurée', { exact: true }).fill(COMMUNICATION.replace(/\D/g, ''));
    await dialog.getByRole('button', { name: 'Vérifier' }).click();
    await expect(dialog.getByRole('checkbox', { name: /20,00/ })).toBeChecked();
    await expect(dialog.getByText('20,00 € rattachés sur 36,00 € dus : il restera 16,00 € à payer.')).toBeVisible();
    await expect(dialog.getByLabel('Envoyer un e-mail de confirmation au répondant')).not.toBeChecked();
    await save.click();

    await expect(page.getByText(/Réponse ajoutée\. 20,00 € rattachés, il reste/)).toBeVisible();
    const added = page.getByRole('table').getByRole('row', { name: new RegExp(`^${FAMILY_EMAIL}`) });
    await expect(added.getByText('Partiel', { exact: true })).toBeVisible();
    await expect(added.getByText('Ajoutée à la main')).toBeVisible();
    // The totals of the column, right under the headings (issue #2247).
    const totals = page.getByRole('table').locator('tr[data-response-totals]');
    await expect(totals.locator('th, td')).toHaveText(['Total (1)', '2', '36,00 €', '20,00 €', '', '']);

    // The site gave it once: a second response cannot have it, and what was
    // typed stays.
    const again = await openModal(page, 'manual-response', () =>
        page.getByRole('button', { name: 'Ajouter une réponse' }).click());
    await again.getByLabel('Adresse e-mail du répondant').fill(SECOND_EMAIL);
    await again.getByLabel(/Repas/).fill('1');
    await again.getByLabel('Utiliser une communication déjà donnée à la famille').check();
    await again.getByLabel('Communication structurée', { exact: true }).fill(COMMUNICATION);
    await again.getByRole('button', { name: 'Vérifier' }).click();
    await expect(again.getByText(/déjà été attribuée/)).toBeVisible();
    await expect(again.getByRole('button', { name: 'Enregistrer la réponse' })).toBeDisabled();
    await expect(again.getByLabel('Adresse e-mail du répondant')).toHaveValue(SECOND_EMAIL);

    // The balance, transferred today under the same communication: nobody
    // attaches it.
    await importTransfer(page, { date: today(), amount: '16,00', balance: '36,00', reference: '2026002202' });
    await page.goto(responsesUrl, { waitUntil: 'load' });
    await expect(added.getByText('Payé', { exact: true })).toBeVisible();

    // The former site's link to this form, as it was shared.
    const articlePath = responsesUrl.replace(/\/form\/responses$/, '');
    // From here only: publishing answers its own confirmation.
    await autoConfirm(page);
    await page.goto('/config/redirections', { waitUntil: 'load' });
    const redirect = await openModal(page, 'redirect-modal', () =>
        page.getByRole('button', { name: 'Ajouter une redirection' }).click());
    const link = redirect.getByLabel('Coller un ancien lien');
    await link.fill(`${OLD_PATH}?uuid=A1`);
    await link.blur();
    await expect(redirect.getByLabel('Valeur du paramètre')).toHaveValue('A1');
    const destination = redirect.getByLabel('Chemin de la destination');
    await destination.fill(articlePath);
    await destination.blur();
    await expect(redirect.getByText(ARTICLE_TITLE)).toBeVisible();
    await redirect.getByRole('button', { name: 'Enregistrer' }).click();
    const rule = page.locator('#redirect-table tbody tr', { hasText: OLD_PATH });
    await expect(rule).toBeVisible();

    const visitor = await playwright.request.newContext({ baseURL });
    const followed = await visitor.get(`${OLD_PATH}?xsrf_token=abc&uuid=A1&utm_source=lettre`, { maxRedirects: 0 });
    expect(followed.status()).toBe(302);
    expect(new URL(followed.headers().location).pathname).toBe(articlePath);
    expect(new URL(followed.headers().location).search).toBe('');
    await visitor.dispose();
    // Only this form's rule: the other scenarios keep a clean list. A page
    // read again, whose buttons are wired.
    await page.goto('/config/redirections', { waitUntil: 'load' });
    await Promise.all([
        waitForServerResponse(page, (response) => response.url().endsWith('/config/redirections/suppression')),
        rule.getByRole('button', { name: /^Supprimer la redirection/ }).click(),
    ]);
    await expect(rule).toHaveCount(0);

    expect(problems, 'a server error or an uncaught JavaScript error').toEqual([]);
});
