// Isolated JavaScript unit test — jsdom only. Exercises the REAL
// public/assets/js/news-editor-validation.js and confirm.js (issue #1783).
//
// A save the browser refuses used to name the first missing field in a
// bubble — on a phone, pointing at a cover image that is a visually hidden
// file input. Pinned here: one dialog for the whole attempt, listing every
// missing or wrong field in the editor's French labels, titled after what
// was being done; « Compléter » marks them and brings the focus back to
// the first; nothing typed is lost; a valid form is submitted as before.
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * The editor's markup around what is validated (editor.html.twig).
 *
 * @param {{state?: string, hasCover?: boolean, title?: string, summary?: string}} opts
 */
async function loadEditor({ state = 'draft', hasCover = false, title = '', summary = '' } = {}) {
    document.body.innerHTML = `
        <button type="submit" form="news-editor-form" name="intent" value="publish" id="top-publish">Publier maintenant</button>
        <form id="news-editor-form" data-article-state="${state}">
            <button type="submit" name="intent" value="save" hidden tabindex="-1" aria-hidden="true"></button>
            <label for="image" id="news-image-picker" class="editable-image">Image</label>
            <input type="file" class="visually-hidden" name="image" id="image" ${hasCover ? '' : 'required'}
                   data-validation-label="Photo de couverture" data-validation-target="news-image-picker">
            <label class="visually-hidden" for="news-title">Titre de l'article</label>
            <input type="text" id="news-title" name="title" value="${title}" required
                   data-validation-label="Titre de l'article">
            <label for="summary">Résumé en une phrase <span class="text-danger">*</span></label>
            <input type="text" id="summary" name="summary" maxlength="300" value="${summary}" required
                   data-validation-label="Résumé en une phrase">
            <label for="digest">Adresse du récapitulatif</label>
            <input type="email" id="digest" name="form_digest_email" value="">
            <textarea id="body" name="body">Un texte déjà écrit</textarea>
            <button type="submit" name="intent" value="publish" id="publish">Publier</button>
            <button type="submit" name="intent" value="save" id="save">Enregistrer le brouillon</button>
            <button type="button" data-news-schedule id="schedule">Programmer…</button>
        </form>`;
    vi.resetModules();
    await import('../../public/assets/js/confirm.js?u=' + Math.random());
    await import('../../public/assets/js/news-editor-validation.js?u=' + Math.random());
}

const form = () => /** @type {HTMLFormElement} */ (document.getElementById('news-editor-form'));
const dialog = () => document.getElementById('sm-confirm-modal');
const dialogTitle = () => document.getElementById('sm-confirm-modal-title')?.textContent;
const items = () => [...dialog().querySelectorAll('li')].map((li) => li.textContent);
const tick = () => new Promise((resolve) => { setTimeout(resolve, 0); });

/** Clicks a submit button the way a person does, and lets the report run. */
async function press(id) {
    document.getElementById(id).click();
    await tick();
}

async function complete() {
    dialog().querySelector('.modal-footer button').click();
    await tick();
}

let submitted = 0;
// Once for the file: a listener per test would pile up on `document`.
document.addEventListener('submit', (e) => { e.preventDefault(); submitted++; });

beforeEach(() => {
    delete window.bootstrap;
    submitted = 0;
});

describe('a save refused before it leaves the browser', () => {
    it('lists every missing element in one dialog, not just the first', async () => {
        await loadEditor();
        await press('save');

        expect(dialogTitle()).toBe('Enregistrement impossible');
        expect(dialog().textContent).toContain('Pour enregistrer votre brouillon, veuillez compléter les éléments suivants :');
        expect(items()).toEqual(['Photo de couverture', 'Titre de l\'article', 'Résumé en une phrase']);
        expect(dialog().querySelectorAll('.modal-footer button')).toHaveLength(1);
        expect(dialog().querySelector('.modal-footer button').textContent).toBe('Compléter');
        expect(document.querySelectorAll('#sm-confirm-modal')).toHaveLength(1);
        expect(submitted).toBe(0);
    });

    it('lists only what is missing', async () => {
        await loadEditor({ title: 'Camp', summary: 'Venez !' });
        await press('save');

        expect(items()).toEqual(['Photo de couverture']);
    });

    it('does not count a cover already saved as missing, and lets a valid save through', async () => {
        await loadEditor({ hasCover: true, title: 'Camp', summary: 'Venez !' });
        await press('save');

        expect(dialog()).toBeNull();
        expect(submitted).toBe(1);
    });

    it('says why a value is wrong rather than missing', async () => {
        await loadEditor({ hasCover: true, title: 'Camp', summary: 'Venez !' });
        document.getElementById('digest').value = 'pas-une-adresse';
        await press('save');

        expect(dialog().textContent).toContain('veuillez compléter ou corriger');
        expect(items()).toEqual(['Adresse du récapitulatif : cette adresse e-mail n\'est pas valide']);
    });

    it('says in French what each kind of wrong value needs', async () => {
        await loadEditor({ hasCover: true, title: 'Camp', summary: 'Venez !' });
        document.getElementById('body').insertAdjacentHTML('afterend', `
            <label for="places">Places</label><input type="number" id="places" min="5" value="2">
            <label for="price">Prix</label><input type="number" id="price" max="10" value="12">
            <label for="opens">Ouverture</label><input type="date" id="opens" min="2026-12-31" value="2026-12-01">
            <label for="closes">Fermeture</label><input type="date" id="closes" max="2026-12-31" value="2027-01-02">
            <label for="site">Site</label><input type="url" id="site" value="pas un lien">
            <label for="code">Code</label><input type="text" id="code" pattern="[0-9]{4}" title="quatre chiffres" value="abc">
            <label for="ref">Référence</label><input type="text" id="ref" pattern="[A-Z]+" value="abc">
            <input type="text" id="nickname" aria-label="Surnom" required>
            <input type="text" id="town" placeholder="Localité" required>
            <input type="radio" name="meal" value="yes" required><input type="radio" name="meal" value="no" required>`);
        await press('save');

        expect(items()).toEqual([
            'Places : au moins 5',
            'Prix : au plus 10',
            'Ouverture : au plus tôt le 31/12/2026',
            'Fermeture : au plus tard le 31/12/2026',
            'Site : cette adresse web n\'est pas valide',
            'Code : quatre chiffres',
            'Référence : format incorrect',
            'Surnom',
            'Localité',
            'meal',
        ]);
    });

    it('still says what is missing when the dialog is unavailable', async () => {
        await loadEditor({ hasCover: true, summary: 'Venez !' });
        const show = vi.fn();
        window.ScoutMagicToast = { show };
        const dialogApi = window.ScoutMagicConfirm;
        window.ScoutMagicConfirm = undefined;
        try {
            await press('save');
        } finally {
            window.ScoutMagicConfirm = dialogApi;
            delete window.ScoutMagicToast;
        }

        expect(show).toHaveBeenCalledWith('Enregistrement impossible : Titre de l\'article', { variant: 'error' });
        expect(document.activeElement).toBe(document.getElementById('news-title'));
    });

    it('distinguishes an image still being prepared, and one that was refused', async () => {
        await loadEditor({ title: 'Camp', summary: 'Venez !' });
        const image = /** @type {HTMLInputElement} */ (document.getElementById('image'));
        image.setCustomValidity('l\'image est encore en cours de préparation, patientez un instant puis réessayez');
        await press('save');
        expect(items()).toEqual(['Photo de couverture : l\'image est encore en cours de préparation, patientez un instant puis réessayez']);
        await complete();

        image.setCustomValidity('');
        image.dataset.refusal = 'Impossible de traiter cette image.';
        await press('save');
        expect(items()).toEqual(['Photo de couverture : l\'image choisie a été refusée — impossible de traiter cette image.']);
    });

    it('titles the dialog after the action: publish, schedule, save of a published article', async () => {
        await loadEditor();
        await press('publish');
        expect(dialogTitle()).toBe('Publication impossible');
        expect(dialog().textContent).toContain('Pour publier l\'article');
        await complete();

        await press('top-publish');
        expect(dialogTitle()).toBe('Publication impossible');
        await complete();

        // The « Programmer… » button checks the form before its own
        // dialog (news-publication.js) — reproduced here by its call.
        document.getElementById('schedule').click();
        form().checkValidity();
        await tick();
        expect(dialogTitle()).toBe('Programmation impossible');
        await complete();

        await loadEditor({ state: 'published' });
        await press('save');
        expect(dialog().textContent).toContain('Pour enregistrer l\'article,');
        await complete();

        // A scheduled article is no draft either.
        await loadEditor({ state: 'scheduled' });
        await press('save');
        expect(dialog().textContent).toContain('Pour enregistrer l\'article,');
        expect(dialog().textContent).not.toContain('brouillon');
    });

    it('marks the fields, focuses the first one, and keeps everything typed', async () => {
        await loadEditor({ summary: 'Déjà écrit' });
        document.getElementById('body').value = 'Un long texte';
        await press('save');
        await complete();

        const image = document.getElementById('image');
        expect(image.getAttribute('aria-invalid')).toBe('true');
        expect(document.getElementById('news-image-picker').classList.contains('news-invalid-target')).toBe(true);
        expect(document.getElementById('news-title').classList.contains('is-invalid')).toBe(true);
        expect(document.getElementById('summary').hasAttribute('aria-invalid')).toBe(false);
        expect(document.activeElement).toBe(image);
        expect(document.getElementById('summary').value).toBe('Déjà écrit');
        expect(document.getElementById('body').value).toBe('Un long texte');
    });

    it('clears a mark once the field is filled', async () => {
        await loadEditor();
        await press('save');
        await complete();

        const title = /** @type {HTMLInputElement} */ (document.getElementById('news-title'));
        title.value = 'Camp';
        title.dispatchEvent(new window.Event('input', { bubbles: true }));
        expect(title.classList.contains('is-invalid')).toBe(false);
        expect(title.hasAttribute('aria-invalid')).toBe(false);
    });

    it('drops a field that turned valid before the report, and makes the attempt again', async () => {
        await loadEditor({ title: 'Camp', summary: 'Venez !' });
        const image = /** @type {HTMLInputElement} */ (document.getElementById('image'));
        image.setCustomValidity('en préparation');
        document.getElementById('save').click();
        // Preparation ends between the `invalid` event and the report.
        image.setCustomValidity('');
        image.required = false;
        await tick();

        expect(dialog()).toBeNull();
        expect(image.hasAttribute('aria-invalid')).toBe(false);
        expect(submitted).toBe(1);
    });

        it('keeps the cover marked until the chosen image is settled, and after a refusal', async () => {
        await loadEditor();
        await press('save');
        await complete();
        const image = /** @type {HTMLInputElement} */ (document.getElementById('image'));
        const marked = () => image.getAttribute('aria-invalid') === 'true';
        expect(marked()).toBe(true);

        // A file is chosen: valid for the browser, but not yet prepared.
        image.required = false;
        image.dispatchEvent(new window.Event('change', { bubbles: true }));
        expect(marked()).toBe(true);

        // Refused: the field is emptied, and stays marked.
        image.required = true;
        image.dispatchEvent(new window.Event('news:image-settled', { bubbles: true }));
        expect(marked()).toBe(true);
        expect(document.getElementById('news-image-picker').classList.contains('news-invalid-target')).toBe(true);

        // Accepted: the mark goes.
        image.required = false;
        image.dispatchEvent(new window.Event('news:image-settled', { bubbles: true }));
        expect(marked()).toBe(false);
    });
});
