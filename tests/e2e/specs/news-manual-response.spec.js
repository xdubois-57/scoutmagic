// End-to-end: « Ajouter une réponse » (issue #2201) — a superadmin takes
// over a registration the former site had received, with the structured
// communication the family was given there and the transfer it already made.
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
import { openModal } from '../support/modal.js';
import { saveDraftThenPublish } from '../support/news-publish.js';

const ARTICLE_TITLE = `Souper repris ${Date.now()}`;
const FAMILY_EMAIL = 'famille-reprise@example.invalid';
const SECOND_EMAIL = 'autre-reprise@example.invalid';
// Valid, and given by no other scenario: the site gives one only once.
const COMMUNICATION = '+++220/1000/00164+++';
// Its own IBAN, used by no other spec: the import files a statement under
// the account that carries it.
const ACCOUNT_NAME = 'Compte reprises E2E';
const ACCOUNT_IBAN = 'BE02 0012 2201 0040';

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

test('a superadmin adds a response under the communication the family already has, and its transfer pays for it', async ({ page }) => {
    /** @type {string[]} */
    const problems = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            problems.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });
    page.on('pageerror', (error) => problems.push(error.message));

    await loginAsAdmin(page);

    // The account, and a statement whose line carries the old communication.
    await page.goto('/config/finance/accounts', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'Nouveau compte' }).click();
    await page.getByLabel(/^Nom \*$/).fill(ACCOUNT_NAME);
    await page.getByLabel('IBAN').fill(ACCOUNT_IBAN);
    await page.getByLabel('Nom du titulaire').fill('Unité de test E2E');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('row', { name: new RegExp(ACCOUNT_NAME) }).getByText('Actif')).toBeVisible();

    const date = today();
    const header = "\ufeffNº de séquence;Date d'exécution;Date valeur;Montant;Devise du compte;Numéro de compte;"
        + 'Type de transaction;Contrepartie;Nom de la contrepartie;Communication;Détails;Statut;Motif du refus';
    const line = `2026-;${date};${date};36,00;EUR;${ACCOUNT_IBAN.replace(/ /g, '')};Virement en euros;BE00000000000004;`
        + `Famille Reprise;${COMMUNICATION};VIREMENT EN EUROS FAMILLE REPRISE COMMUNICATION : ${COMMUNICATION} `
        + 'REFERENCE BANQUE : 2026002201 ;Accepté;';
    await page.goto('/finance/import', { waitUntil: 'load' });
    await page.getByLabel('Fichier du relevé').setInputFiles({
        name: 'releve-bnp.csv', mimeType: 'text/csv', buffer: Buffer.from([header, line].join('\n'), 'utf8'),
    });
    await page.getByLabel('Solde après ce relevé').fill('36,00');
    await page.getByRole('button', { name: 'Importer' }).click();
    await expect(page.getByRole('heading', { name: "Résultat de l'import" })).toBeVisible();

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
    await expect(dialog.getByRole('checkbox', { name: /36,00/ })).toBeChecked();
    await expect(dialog.getByText('36,00 € rattachés sur 36,00 € dus.')).toBeVisible();
    await expect(dialog.getByLabel('Envoyer un e-mail de confirmation au répondant')).not.toBeChecked();
    await save.click();

    await expect(page.getByText('Réponse ajoutée. 36,00 € rattachés : elle est payée.')).toBeVisible();
    const added = page.getByRole('table').getByRole('row', { name: new RegExp(`^${FAMILY_EMAIL}`) });
    await expect(added.getByText('Payé')).toBeVisible();
    await expect(added.getByText('Ajoutée à la main')).toBeVisible();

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

    expect(problems, 'a server error or an uncaught JavaScript error').toEqual([]);
});
