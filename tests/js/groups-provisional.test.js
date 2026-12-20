// Isolated JavaScript unit test — jsdom-simulated DOM only, fetch() mocked.
// Exercises the REAL public/assets/js/groups.js (imported below, never
// reimplemented here): a message, a comment, an edit and a deletion are
// shown at once and reconciled with the server's answer (issue #1896).
// Every request below is held until the test answers it, so what shows
// BEFORE the server has spoken is what is being checked.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

async function loadGroups() {
    vi.resetModules();
    await import('../../public/assets/js/groups.js');
}

class FakeDataTransfer {
    constructor() {
        this._files = [];
        this.items = { add: (file) => { this._files.push(file); } };
    }
    get files() {
        return this._files;
    }
}

/**
 * fetch(), answered only when the test says so.
 *
 * @returns {{fetch: any, calls: Array<{url: string, body: FormData, resolve: Function, reject: Function}>}}
 */
function heldFetch() {
    const calls = [];
    const fetch = vi.fn((url, options) => new Promise((resolve, reject) => {
        calls.push({ url, body: options.body, resolve, reject });
    }));
    return { fetch, calls };
}

function json(data, ok = true) {
    return { ok, redirected: false, json: () => Promise.resolve(data) };
}

function submit(form) {
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

function toastText() {
    return document.querySelector('.toast')?.textContent ?? '';
}

let held;
const pendingTimers = new Set();
const realSetTimeout = globalThis.setTimeout;

beforeEach(() => {
    localStorage.clear();
    document.cookie = 'cookie_consent=' + encodeURIComponent(JSON.stringify({ functional: true })) + '; path=/';
    pendingTimers.clear();
    vi.stubGlobal('setTimeout', (handler, delay, ...args) => {
        const id = realSetTimeout(handler, delay, ...args);
        pendingTimers.add(id);
        return id;
    });
    global.DataTransfer = FakeDataTransfer;
    global.URL.createObjectURL = vi.fn(() => 'blob:fake');
    global.URL.revokeObjectURL = vi.fn();
    held = heldFetch();
    global.fetch = held.fetch;
    window.ScoutMagicToast = {
        show: (message) => {
            document.querySelector('.toast')?.remove();
            const toast = document.createElement('div');
            toast.className = 'toast';
            toast.textContent = message;
            document.body.append(toast);
        },
    };
});

afterEach(async () => {
    // A request a test left unanswered would keep its item's queue busy
    // for the next test, whose module instance shares the document's
    // listeners: every one is settled here.
    held.calls.forEach((call) => call.reject(new Error('test over')));
    await new Promise((resolve) => { realSetTimeout(resolve, 0); });
    for (const id of pendingTimers) clearTimeout(id);
    pendingTimers.clear();
    vi.unstubAllGlobals();
    delete window.ScoutMagicToast;
});

describe('a message, shown before the server answers (issue #1896)', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="groups-feed"><article id="post-7" class="card">Plus ancien</article></div>
            <form id="groups-post-form" action="/groups/1/posts" data-max-media="4" data-group-id="1" data-draft-ttl-minutes="60">
                <textarea id="post-body" name="body"></textarea>
                <input type="text" name="poll_question">
                <input type="text" name="poll_options[]">
                <input type="text" name="poll_options[]">
                <div id="groups-media-previews"></div>
                <input type="file" name="media[]" id="groups-media-hidden" class="d-none" multiple>
                <p class="d-none" id="groups-post-error"></p>
                <button type="submit">Publier</button>
            </form>
        `;
        Object.defineProperty(document.getElementById('groups-media-hidden'), 'files', {
            writable: true,
            configurable: true,
            value: [],
        });
    });

    function textarea() {
        return document.getElementById('post-body');
    }

    function provisional() {
        return document.querySelector('#groups-feed .groups-provisional');
    }

    async function send(text) {
        await loadGroups();
        textarea().value = text;
        submit(document.getElementById('groups-post-form'));
    }

    it('appears at the top of the feed at once, as plain text, while the composer keeps what was sent', async () => {
        await send('<img src=x onerror=alert(1)> Rendez-vous\nà 14 h');

        expect(held.calls).toHaveLength(1);
        const card = provisional();
        expect(card).not.toBeNull();
        expect(document.getElementById('groups-feed').firstElementChild).toBe(card);
        expect(card.getAttribute('aria-busy')).toBe('true');
        expect(card.querySelector('[role="status"]').textContent).toBe('Envoi en cours…');
        expect(card.querySelector('.groups-post-body').textContent).toBe('<img src=x onerror=alert(1)> Rendez-vous\nà 14 h');
        expect(card.querySelector('img')).toBeNull();
        // Nothing an id would be needed for: no form, no button, no link.
        expect(card.querySelector('form, button, a')).toBeNull();
        expect(card.id).toBe('');
        expect(textarea().value).toBe('<img src=x onerror=alert(1)> Rendez-vous\nà 14 h');
        expect(textarea().disabled).toBe(true);
    });

    it('hides « Aucun message » while the first message is on its way, and shows it again if it is refused', async () => {
        document.getElementById('post-7').remove();
        document.body.insertAdjacentHTML('afterbegin', '<p id="groups-feed-empty">Aucun message dans ce groupe pour le moment.</p>');
        await send('Le tout premier');
        expect(document.getElementById('groups-feed-empty').classList.contains('d-none')).toBe(true);

        held.calls[0].resolve(json({ error: 'Ce message a été refusé.' }, false));
        await vi.waitFor(() => expect(provisional()).toBeNull());
        expect(document.getElementById('groups-feed-empty').classList.contains('d-none')).toBe(false);
    });

    it('locks the whole composer while sending — the poll too — and gives it back as it was', async () => {
        await loadGroups();
        const form = document.getElementById('groups-post-form');
        const question = form.querySelector('[name="poll_question"]');
        const photos = document.getElementById('groups-media-hidden');
        photos.disabled = true;
        textarea().value = 'Avec un sondage';
        question.value = 'Quel jour ?';
        submit(form);

        expect(question.disabled).toBe(true);
        expect(form.querySelector('[name="poll_options[]"]').disabled).toBe(true);
        held.calls[0].resolve(json({ error: 'Ce message a été refusé.' }, false));
        await vi.waitFor(() => expect(question.disabled).toBe(false));
        expect(form.querySelector('[name="poll_options[]"]').disabled).toBe(false);
        expect(question.value).toBe('Quel jour ?');
        // What was disabled before the send stays so.
        expect(photos.disabled).toBe(true);
    });

    it('shows the poll it carries, and its photos from the files themselves', async () => {
        await loadGroups();
        const form = document.getElementById('groups-post-form');
        form.querySelector('[name="poll_question"]').value = 'Quel jour ?';
        form.querySelectorAll('[name="poll_options[]"]')[0].value = 'Samedi';
        form.querySelectorAll('[name="poll_options[]"]')[1].value = 'Dimanche';
        document.getElementById('groups-media-hidden').files = [new File(['x'], 'camp.jpg', { type: 'image/jpeg' })];
        // jsdom's FormData reads files from a real FileList only.
        const realFormData = global.FormData;
        vi.stubGlobal('FormData', class extends realFormData {
            constructor(element) {
                super(element);
                if (element === form) {
                    this.append('media[]', new File(['x'], 'camp.jpg', { type: 'image/jpeg' }));
                }
            }
        });
        submit(form);

        const card = provisional();
        expect(card.querySelector('.fw-semibold').textContent).toBe('Quel jour ?');
        expect([...card.querySelectorAll('li')].map((li) => li.textContent)).toEqual(['Samedi', 'Dimanche']);
        expect(card.querySelector('.groups-provisional-media img').getAttribute('src')).toBe('blob:fake');
    });

    it('gives way to the server card once published — one card, in the same place', async () => {
        await send('Bonjour');
        held.calls[0].resolve(json({ html: '<article id="post-42" class="card">Bonjour</article>', post_id: 42 }));

        await vi.waitFor(() => expect(document.getElementById('post-42')).not.toBeNull());
        expect(provisional()).toBeNull();
        expect(document.getElementById('groups-feed').firstElementChild.id).toBe('post-42');
        expect(document.querySelectorAll('#groups-feed article')).toHaveLength(2);
        expect(textarea().value).toBe('');
    });

    it('goes away on a refusal, the composer still holding the whole message', async () => {
        await send('Texte refusé');
        held.calls[0].resolve(json({ error: 'Ce message a été refusé.' }, false));

        await vi.waitFor(() => expect(document.getElementById('groups-post-error').textContent).toBe('Ce message a été refusé.'));
        expect(provisional()).toBeNull();
        expect(textarea().value).toBe('Texte refusé');
        expect(textarea().disabled).toBe(false);
    });

    it('goes away when the answer is lost, never claiming the message failed', async () => {
        await send('Peut-être parti');
        held.calls[0].reject(new TypeError('Failed to fetch'));

        await vi.waitFor(() => expect(document.getElementById('groups-post-error').textContent)
            .toContain('impossible de savoir si le message est parti'));
        expect(provisional()).toBeNull();
        expect(textarea().value).toBe('Peut-être parti');
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});

describe('a comment, shown before the server answers (issue #1896)', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="groups-feed">
                <article id="post-9">
                    <details class="groups-thread" open>
                        <summary><span class="groups-thread-count" data-count="1">1 commentaire</span></summary>
                        <div class="groups-replies"><div class="groups-reply" id="reply-1">Premier</div></div>
                        <form class="groups-reply-form" action="/groups/1/posts/9/replies" data-group-id="1" data-post-id="9">
                            <input type="text" name="body">
                            <input type="file" name="image[]">
                            <p class="groups-reply-error d-none"></p>
                            <button type="submit">Envoyer</button>
                        </form>
                    </details>
                </article>
            </div>
        `;
    });

    function input() {
        return document.querySelector('.groups-reply-form input[name="body"]');
    }

    function count() {
        return document.querySelector('.groups-thread-count');
    }

    async function send(text) {
        await loadGroups();
        input().value = text;
        submit(document.querySelector('.groups-reply-form'));
    }

    it('appears under the thread at once and counts, the box read-only meanwhile', async () => {
        await send('Je viens <b>aussi</b>');

        const item = document.querySelector('.groups-replies .groups-provisional');
        expect(item).not.toBeNull();
        expect(document.querySelector('.groups-replies').lastElementChild).toBe(item);
        expect(item.querySelector('.groups-post-body').textContent).toBe('Je viens <b>aussi</b>');
        expect(item.querySelector('b')).toBeNull();
        expect(count().textContent).toBe('2 commentaires');
        expect(input().readOnly).toBe(true);
        expect(input().value).toBe('Je viens <b>aussi</b>');
    });

    it('gives way to the server reply once published, counted once', async () => {
        await send('Je viens');
        held.calls[0].resolve(json({ html: '<div class="groups-reply" id="reply-2">Je viens</div>' }));

        await vi.waitFor(() => expect(document.getElementById('reply-2')).not.toBeNull());
        expect(document.querySelector('.groups-provisional')).toBeNull();
        expect(count().textContent).toBe('2 commentaires');
        expect(input().value).toBe('');
        expect(input().readOnly).toBe(false);
    });

    it('goes away on a refusal, the count back and the text kept', async () => {
        await send('Refusée');
        held.calls[0].resolve(json({ error: 'Cette réponse a été refusée.' }, false));

        await vi.waitFor(() => expect(document.querySelector('.groups-reply-error').textContent).toBe('Cette réponse a été refusée.'));
        expect(document.querySelector('.groups-provisional')).toBeNull();
        expect(count().textContent).toBe('1 commentaire');
        expect(input().value).toBe('Refusée');
        expect(input().readOnly).toBe(false);
    });

    it('goes away when the answer is lost, with the count back', async () => {
        await send('Perdue');
        held.calls[0].reject(new TypeError('Failed to fetch'));

        await vi.waitFor(() => expect(document.querySelector('.groups-reply-error').textContent).toContain('Connexion perdue'));
        expect(document.querySelector('.groups-provisional')).toBeNull();
        expect(count().textContent).toBe('1 commentaire');
        expect(input().value).toBe('Perdue');
    });
});

describe('a deletion, shown before the server answers (issue #1896)', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <p id="groups-feed-empty" class="d-none">Aucun message dans ce groupe pour le moment.</p>
            <div id="groups-feed">
                <article id="post-9">
                    <details class="groups-thread" open>
                        <summary><span class="groups-thread-count" data-count="2">2 commentaires</span></summary>
                        <div class="groups-replies">
                            <div class="groups-reply d-flex" id="reply-3">
                                <form class="groups-reply-delete-form" action="/groups/1/replies/3/delete"><button type="submit">Supprimer</button></form>
                            </div>
                        </div>
                    </details>
                    <form class="groups-post-delete-form" action="/groups/1/posts/9/delete"><button type="submit">Supprimer</button></form>
                </article>
            </div>
        `;
    });

    it('hides a comment at once and counts it out, removing it once confirmed', async () => {
        await loadGroups();
        submit(document.querySelector('.groups-reply-delete-form'));

        const reply = document.getElementById('reply-3');
        expect(reply.classList.contains('groups-pending-delete')).toBe(true);
        expect(reply.getAttribute('aria-hidden')).toBe('true');
        expect(document.querySelector('.groups-thread-count').textContent).toBe('1 commentaire');

        held.calls[0].resolve(json({ deleted: true }));
        await vi.waitFor(() => expect(document.getElementById('reply-3')).toBeNull());
        expect(document.querySelector('.groups-thread-count').textContent).toBe('1 commentaire');
    });

    it('puts a comment back, and its count, when the deletion is refused', async () => {
        await loadGroups();
        submit(document.querySelector('.groups-reply-delete-form'));
        held.calls[0].resolve(json({ error: 'Vous ne pouvez pas supprimer cette réponse.' }, false));

        await vi.waitFor(() => expect(toastText()).toBe('Vous ne pouvez pas supprimer cette réponse.'));
        const reply = document.getElementById('reply-3');
        expect(reply.classList.contains('groups-pending-delete')).toBe(false);
        expect(reply.hasAttribute('aria-hidden')).toBe(false);
        expect(document.querySelector('.groups-thread-count').textContent).toBe('2 commentaires');
    });

    it('hides the last message at once — the group reads empty — and puts it back when the answer is lost', async () => {
        await loadGroups();
        submit(document.querySelector('.groups-post-delete-form'));

        expect(document.getElementById('post-9').classList.contains('groups-pending-delete')).toBe(true);
        expect(document.getElementById('groups-feed-empty').classList.contains('d-none')).toBe(false);

        held.calls[0].reject(new TypeError('Failed to fetch'));
        await vi.waitFor(() => expect(toastText()).toContain('Connexion perdue'));
        expect(document.getElementById('post-9').classList.contains('groups-pending-delete')).toBe(false);
        expect(document.getElementById('groups-feed-empty').classList.contains('d-none')).toBe(true);
    });
});

describe('an edit, shown before the server answers (issue #1896)', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <article id="post-9">
                <p id="post-body-9" class="groups-post-body">Ancien <a href="https://example.org">lien</a></p>
                <form class="groups-edit-form" id="post-edit-9" action="/groups/1/posts/9/edit">
                    <textarea id="post-edit-body-9" name="body"></textarea>
                    <button type="submit">Enregistrer</button>
                </form>
            </article>
        `;
    });

    function body() {
        return document.getElementById('post-body-9');
    }

    function form() {
        return document.getElementById('post-edit-9');
    }

    async function edit(text) {
        document.getElementById('post-edit-body-9').value = text;
        submit(form());
    }

    it('shows the new text at once, as plain text, and closes the form', async () => {
        await loadGroups();
        await edit('Nouveau <script>x</script>');

        expect(body().textContent).toBe('Nouveau <script>x</script>');
        expect(body().querySelector('script, a')).toBeNull();
        expect(document.getElementById('post-9').getAttribute('aria-busy')).toBe('true');
        expect(document.getElementById('post-pending-9').textContent).toBe('Enregistrement en cours…');
        expect(form().classList.contains('d-none')).toBe(true);

        held.calls[0].resolve(json({ html: '<p id="post-body-9" class="groups-post-body">Nouveau rendu</p>' }));
        await vi.waitFor(() => expect(body().textContent).toBe('Nouveau rendu'));
        expect(document.getElementById('post-pending-9')).toBeNull();
        expect(document.getElementById('post-9').hasAttribute('aria-busy')).toBe(false);
    });

    it('closes the form for a text of blanks too, which the server leaves as it was', async () => {
        await loadGroups();
        await edit('   ');

        expect(form().classList.contains('d-none')).toBe(true);
        held.calls[0].resolve(json({ html: '<p id="post-body-9" class="groups-post-body">Ancien</p>' }));
        await vi.waitFor(() => expect(body().textContent).toBe('Ancien'));
        expect(form().classList.contains('d-none')).toBe(true);
        expect(document.getElementById('post-pending-9')).toBeNull();
    });

    it('puts the confirmed text back on a refusal and reopens the form with the member\'s text', async () => {
        await loadGroups();
        await edit('Grossier');
        held.calls[0].resolve(json({ error: 'Ce message a été refusé.' }, false));

        await vi.waitFor(() => expect(toastText()).toBe('Ce message a été refusé.'));
        expect(body().innerHTML).toBe('Ancien <a href="https://example.org">lien</a>');
        expect(form().classList.contains('d-none')).toBe(false);
        expect(document.getElementById('post-edit-body-9').value).toBe('Grossier');
        expect(document.getElementById('post-pending-9')).toBeNull();
    });

    it('sends two quick edits one after the other, and an older answer never shows over the newer text', async () => {
        await loadGroups();
        await edit('Premier');
        await edit('Second');

        expect(held.calls).toHaveLength(1);
        expect(body().textContent).toBe('Second');

        held.calls[0].resolve(json({ html: '<p id="post-body-9" class="groups-post-body">Premier</p>' }));
        await vi.waitFor(() => expect(held.calls).toHaveLength(2));
        expect(held.calls[1].body.get('body')).toBe('Second');
        expect(body().textContent).toBe('Second');
        expect(document.getElementById('post-pending-9')).not.toBeNull();

        held.calls[1].resolve(json({ html: '<p id="post-body-9" class="groups-post-body">Second</p>' }));
        await vi.waitFor(() => expect(document.getElementById('post-pending-9')).toBeNull());
        expect(body().textContent).toBe('Second');
    });

    it('after a confirmed first edit, a failed second one goes back to the first, not to the original', async () => {
        await loadGroups();
        await edit('Premier');
        await edit('Second');
        held.calls[0].resolve(json({ html: '<p id="post-body-9" class="groups-post-body">Premier</p>' }));
        await vi.waitFor(() => expect(held.calls).toHaveLength(2));
        held.calls[1].reject(new TypeError('Failed to fetch'));

        await vi.waitFor(() => expect(toastText()).toContain('Connexion perdue'));
        expect(body().textContent).toBe('Premier');
        expect(document.getElementById('post-edit-body-9').value).toBe('Second');
    });
});

describe('an edit of a comment that has a photo (issue #1896)', () => {
    function card(withBody) {
        document.body.innerHTML = `
            <div class="groups-reply" id="reply-3">
                <div class="groups-reply-bubble">
                    ${withBody ? '<p id="reply-body-3" class="groups-post-body">Légende</p>' : ''}
                    <a class="groups-reply-image-link" href="/gallery/media/5/large"><img alt=""></a>
                </div>
                <form class="groups-reply-edit-form" id="reply-edit-3" action="/groups/1/replies/3/edit">
                    <textarea id="reply-edit-body-3" name="body"></textarea>
                    <button type="submit">Enregistrer</button>
                </form>
            </div>
        `;
    }

    async function edit(text) {
        document.getElementById('reply-edit-body-3').value = text;
        submit(document.getElementById('reply-edit-3'));
    }

    it('empties the text at once when it is taken away, the photo staying', async () => {
        card(true);
        await loadGroups();
        await edit('');

        expect(document.getElementById('reply-body-3').textContent).toBe('');
        expect(document.getElementById('reply-pending-3').textContent).toBe('Enregistrement en cours…');
        expect(document.getElementById('reply-edit-3').classList.contains('d-none')).toBe(true);
        expect(document.querySelector('.groups-reply-image-link')).not.toBeNull();
    });

    it('gives a photo-only comment its new text at once, above the photo, and takes it off again on a refusal', async () => {
        card(false);
        await loadGroups();
        await edit('Une légende');

        const drawn = document.getElementById('reply-body-3');
        expect(drawn.textContent).toBe('Une légende');
        expect(drawn.nextElementSibling.id).toBe('reply-pending-3');
        expect(document.querySelector('.groups-reply-image-link').previousElementSibling).toBe(drawn.nextElementSibling);

        held.calls[0].resolve(json({ error: 'Cette réponse a été refusée.' }, false));
        await vi.waitFor(() => expect(toastText()).toBe('Cette réponse a été refusée.'));
        expect(document.getElementById('reply-body-3')).toBeNull();
        expect(document.getElementById('reply-pending-3')).toBeNull();
        expect(document.getElementById('reply-edit-3').classList.contains('d-none')).toBe(false);
    });
});

describe('a comment deleted while its edit is on its way (issue #1896)', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <details class="groups-thread" open>
                <summary><span class="groups-thread-count" data-count="1">1 commentaire</span></summary>
                <div class="groups-replies">
                    <div class="groups-reply d-flex">
                        <div class="groups-reply-bubble"><p id="reply-body-3" class="groups-post-body">Ancien</p></div>
                        <form class="groups-reply-delete-form" action="/groups/1/replies/3/delete"><button type="submit">Supprimer</button></form>
                        <form class="groups-reply-edit-form" id="reply-edit-3" action="/groups/1/replies/3/edit">
                            <textarea id="reply-edit-body-3" name="body"></textarea>
                            <button type="submit">Enregistrer</button>
                        </form>
                    </div>
                </div>
            </details>
        `;
    });

    const servedCard = `
        <div class="groups-reply d-flex">
            <div class="groups-reply-bubble"><p id="reply-body-3" class="groups-post-body">Nouveau</p></div>
            <form class="groups-reply-delete-form" action="/groups/1/replies/3/delete"><button type="submit">Supprimer</button></form>
            <form class="groups-reply-edit-form d-none" id="reply-edit-3" action="/groups/1/replies/3/edit"></form>
        </div>`;

    async function editThenDelete() {
        await loadGroups();
        document.getElementById('reply-edit-body-3').value = 'Nouveau';
        submit(document.getElementById('reply-edit-3'));
        await vi.waitFor(() => expect(held.calls).toHaveLength(1));
        submit(document.querySelector('.groups-reply-delete-form'));
        expect(held.calls).toHaveLength(2);
        held.calls[0].resolve(json({ html: servedCard }));
        await vi.waitFor(() => expect(document.getElementById('reply-body-3').textContent).toBe('Nouveau'));
    }

    it('stays hidden under the edit\'s answer, and goes once the deletion is confirmed', async () => {
        await editThenDelete();

        expect(document.querySelector('.groups-reply').classList.contains('groups-pending-delete')).toBe(true);
        expect(document.querySelector('.groups-reply').getAttribute('aria-hidden')).toBe('true');
        expect(document.querySelector('.groups-thread-count').textContent).toBe('Commenter');

        held.calls[1].resolve(json({ deleted: true }));
        await vi.waitFor(() => expect(document.querySelector('.groups-reply')).toBeNull());
        expect(document.querySelector('.groups-thread-count').textContent).toBe('Commenter');
    });

    it('comes back as the edit left it when the deletion is refused', async () => {
        await editThenDelete();
        held.calls[1].resolve(json({ error: 'Refusé.' }, false));

        await vi.waitFor(() => expect(toastText()).toBe('Refusé.'));
        const reply = document.querySelector('.groups-reply');
        expect(reply.classList.contains('groups-pending-delete')).toBe(false);
        expect(reply.hasAttribute('aria-hidden')).toBe(false);
        expect(reply.textContent).toContain('Nouveau');
        expect(document.querySelector('.groups-thread-count').textContent).toBe('1 commentaire');
    });
});
