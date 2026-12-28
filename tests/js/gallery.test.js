// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no MySQL, no real network: fetch() is mocked below. Exercises the REAL
// implementation in public/assets/js/gallery.js (imported below, never
// reimplemented here). That file is a plain IIFE that reads the DOM at
// import time rather than waiting for DOMContentLoaded, so every test builds
// its DOM first and then imports the module through a reset registry.
import { beforeEach, describe, expect, it, vi } from 'vitest';

async function loadGallery() {
    vi.resetModules();
    // The real site-wide toolboxes, loaded by base.html.twig before every
    // page script — same order here.
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/toast.js');
    await import('../../public/assets/js/drop-zone.js');
    await import('../../public/assets/js/sortable.js');
    await import('../../public/assets/js/gallery.js');
}

/** The text of the last toast currently shown, or null when there is none. */
function lastToastText() {
    const bodies = document.querySelectorAll('.toast-body');
    return bodies.length ? bodies[bodies.length - 1].textContent : null;
}

function renderLightbox(triggers) {
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    document.body.innerHTML = `
        <div class="row" id="gallery-media-grid">
            ${triggers.map((t, i) => `
                <button type="button" class="gallery-lightbox-trigger" data-index="${i}"
                        data-type="${t.type}" data-medium-url="${t.mediumUrl}" data-download-url="${t.downloadUrl ?? ''}">
                    <img src="${t.mediumUrl}" alt="">
                </button>
            `).join('')}
        </div>
        <div id="gallery-lightbox" class="d-none">
            <button id="gallery-lightbox-close"></button>
            <button id="gallery-lightbox-prev"></button>
            <button id="gallery-lightbox-next"></button>
            <img id="gallery-lightbox-image" class="d-none" src="" alt="">
            <video id="gallery-lightbox-video" class="d-none"></video>
            <a href="#" id="gallery-lightbox-download" class="d-none" download>Télécharger en haute qualité</a>
        </div>
    `;
}

const isOpen = () => !document.getElementById('gallery-lightbox').classList.contains('d-none');

describe('gallery.js lightbox', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
        document.head.innerHTML = '';
        document.body.innerHTML = '';
        // jsdom implements neither of these on HTMLMediaElement.
        window.HTMLMediaElement.prototype.pause = vi.fn();
        window.HTMLMediaElement.prototype.load = vi.fn();
    });

    it('opens on a processed thumbnail and shows its medium rendition', async () => {
        renderLightbox([{ type: 'photo', mediumUrl: '/gallery/media/1/medium', downloadUrl: '/gallery/media/1/download' }]);
        await loadGallery();

        document.querySelector('.gallery-lightbox-trigger').click();

        expect(isOpen()).toBe(true);
        expect(document.getElementById('gallery-lightbox-image').getAttribute('src')).toBe('/gallery/media/1/medium');
    });

    // Regression: every trigger used to be mapped onto a URL-filtered list, so
    // a still-processing thumbnail resolved to index -1 and open(-1) un-hid the
    // overlay anyway — a fullscreen black screen with nothing in it.
    it('does not open on a thumbnail that has no rendition yet', async () => {
        renderLightbox([
            { type: 'photo', mediumUrl: '' },
            { type: 'photo', mediumUrl: '/gallery/media/2/medium', downloadUrl: '/gallery/media/2/download' },
        ]);
        await loadGallery();

        document.querySelectorAll('.gallery-lightbox-trigger')[0].click();

        expect(isOpen()).toBe(false);
    });

    it('marks an unopenable thumbnail as disabled for assistive tech', async () => {
        renderLightbox([{ type: 'photo', mediumUrl: '' }]);
        await loadGallery();

        expect(document.querySelector('.gallery-lightbox-trigger').getAttribute('aria-disabled')).toBe('true');
    });

    it('never opens when no thumbnail has a rendition at all', async () => {
        renderLightbox([
            { type: 'photo', mediumUrl: '' },
            { type: 'photo', mediumUrl: '' },
        ]);
        await loadGallery();

        document.querySelectorAll('.gallery-lightbox-trigger').forEach((b) => b.click());

        expect(isOpen()).toBe(false);
    });

    // The processed thumbnail is the SECOND trigger but the FIRST item, so a
    // trigger-index/item-index mix-up shows the wrong media.
    it('keeps trigger and item indexes aligned when an earlier thumbnail is skipped', async () => {
        renderLightbox([
            { type: 'photo', mediumUrl: '' },
            { type: 'photo', mediumUrl: '/gallery/media/7/medium', downloadUrl: '/gallery/media/7/download' },
            { type: 'photo', mediumUrl: '/gallery/media/8/medium', downloadUrl: '/gallery/media/8/download' },
        ]);
        await loadGallery();

        document.querySelectorAll('.gallery-lightbox-trigger')[2].click();

        expect(document.getElementById('gallery-lightbox-image').getAttribute('src')).toBe('/gallery/media/8/medium');
    });

    it('plays a video rendition in the video element, and offers to save the video itself', async () => {
        renderLightbox([{ type: 'video', mediumUrl: '/gallery/media/3/medium', downloadUrl: '/gallery/media/3/download' }]);
        await loadGallery();

        document.querySelector('.gallery-lightbox-trigger').click();

        expect(document.getElementById('gallery-lightbox-video').classList.contains('d-none')).toBe(false);
        const download = document.getElementById('gallery-lightbox-download');
        expect(download.classList.contains('d-none')).toBe(false);
        expect(download.textContent).toBe('Télécharger la vidéo');
    });

    // One control now, and it SAVES rather than showing: the two buttons it
    // replaced filled the bottom of a phone screen between them, and neither
    // could actually save a correctly-named file with S3 storage (the
    // rendition URL is cross-origin there, where `download` is ignored).
    it('points the single download control at the application route for this media', async () => {
        renderLightbox([{ type: 'photo', mediumUrl: '/gallery/media/9/medium', downloadUrl: '/gallery/media/9/download' }]);
        await loadGallery();

        document.querySelector('.gallery-lightbox-trigger').click();

        const download = document.getElementById('gallery-lightbox-download');
        expect(download.classList.contains('d-none')).toBe(false);
        expect(download.getAttribute('href')).toBe('/gallery/media/9/download');
        expect(download.hasAttribute('download')).toBe(true);
        expect(download.textContent).toBe('Télécharger en haute qualité');
    });

    it('offers no download at all for a media that carries no download URL', async () => {
        renderLightbox([{ type: 'photo', mediumUrl: '/gallery/media/9/medium' }]);
        await loadGallery();

        document.querySelector('.gallery-lightbox-trigger').click();

        expect(document.getElementById('gallery-lightbox-download').classList.contains('d-none')).toBe(true);
    });

    it('closes on Escape', async () => {
        renderLightbox([{ type: 'photo', mediumUrl: '/gallery/media/1/medium', downloadUrl: '/gallery/media/1/download' }]);
        await loadGallery();
        document.querySelector('.gallery-lightbox-trigger').click();

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect(isOpen()).toBe(false);
    });
});

describe('gallery.js media actions', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
        document.head.innerHTML = '<meta name="csrf-token" content="tok">';
        document.body.innerHTML = `
            <div class="row" id="gallery-existing-media" data-reorder-url="/gallery/5/media/reorder">
                <div class="gallery-media-item" data-media-id="11" draggable="true">
                    <button class="gallery-media-delete" data-url="/gallery/5/media/11/delete"></button>
                </div>
            </div>
        `;
        // The shared dialog, stubbed: this suite pins that it is asked and
        // awaited before a delete leaves — confirm.js's own rendering is
        // tests/js/confirm.test.js's subject.
        window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    });

    it('sends the CSRF token from the meta tag with a delete', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) }));
        await loadGallery();

        document.querySelector('.gallery-media-delete').click();
        await vi.waitFor(() => expect(document.querySelector('.gallery-media-item')).toBeNull());

        expect(JSON.parse(fetch.mock.calls[0][1].body)._csrf_token).toBe('tok');
    });

    // Regression: postJson() had no rejection handler, so a dropped connection
    // became an unhandled rejection and the click silently did nothing. The
    // feedback is a toast now (site-wide alert() replacement).
    it('reports a network failure instead of failing silently', async () => {
        global.fetch = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
        await loadGallery();

        document.querySelector('.gallery-media-delete').click();
        await vi.waitFor(() => expect(lastToastText()).not.toBeNull());

        expect(lastToastText()).toContain('réseau');
        expect(document.querySelector('.gallery-media-item')).not.toBeNull();
    });

    it('reports a non-JSON response instead of failing silently', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ ok: false, status: 500, json: () => Promise.reject(new SyntaxError('Unexpected token <')) }));
        await loadGallery();

        document.querySelector('.gallery-media-delete').click();
        await vi.waitFor(() => expect(lastToastText()).not.toBeNull());

        expect(lastToastText()).toContain('serveur');
    });

    // The other half of issue #449's lot 4: GalleryChiefController answers a
    // refusal as `{success: false, error: <the reason>}` with 422, and those
    // reasons are now covered on the PHP side. They are only worth writing if
    // they are shown — and the two specs above cover the FALLBACK paths
    // (a dropped connection, a non-JSON body), never the reason itself.
    it('shows the reason the server gave rather than a generic sentence', async () => {
        global.fetch = vi.fn(() => Promise.resolve({
            ok: false,
            status: 422,
            json: () => Promise.resolve({
                success: false,
                error: 'Une migration est en cours pour cet album — réessayez une fois celle-ci terminée.',
            }),
        }));
        await loadGallery();

        document.querySelector('.gallery-media-delete').click();
        await vi.waitFor(() => expect(lastToastText()).not.toBeNull());

        expect(lastToastText()).toContain('migration est en cours');
        expect(lastToastText()).toContain('réessayez');
        // Not the fallback — that would tell the chief nothing actionable.
        expect(lastToastText()).not.toBe('Erreur lors de la suppression.');
        expect(document.querySelector('.gallery-media-item')).not.toBeNull();
    });

    // « Réessayer » on a failed media (#2148): one request however many
    // presses, and the server's reason — the original gone — shown.
    it('sends one retry for two presses and shows the reason it was refused', async () => {
        document.querySelector('.gallery-media-item').insertAdjacentHTML(
            'beforeend',
            '<button class="gallery-media-retry" data-url="/gallery/5/media/11/retry"></button>'
        );
        /** @type {(value: unknown) => void} */
        let answer = () => {};
        global.fetch = vi.fn(() => new Promise((resolve) => { answer = resolve; }));
        await loadGallery();

        const retry = /** @type {HTMLButtonElement} */ (document.querySelector('.gallery-media-retry'));
        retry.click();
        retry.click();
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch.mock.calls[0][0]).toBe('/gallery/5/media/11/retry');
        expect(JSON.parse(fetch.mock.calls[0][1].body)._csrf_token).toBe('tok');

        answer({
            ok: false,
            status: 422,
            json: () => Promise.resolve({
                success: false,
                error: "Le fichier d'origine n'est plus disponible : supprimez ce média et renvoyez-le.",
            }),
        });
        await vi.waitFor(() => expect(lastToastText()).not.toBeNull());

        expect(lastToastText()).toContain("n'est plus disponible");
        expect(retry.disabled).toBe(false);
    });

    // And the fallback only when there is nothing to show, so the spec above
    // cannot pass by accident on a toast that ignores `error` entirely.
    it('falls back to its own sentence only when the server names no reason', async () => {
        global.fetch = vi.fn(() => Promise.resolve({
            ok: false,
            status: 422,
            json: () => Promise.resolve({ success: false }),
        }));
        await loadGallery();

        document.querySelector('.gallery-media-delete').click();
        await vi.waitFor(() => expect(lastToastText()).not.toBeNull());

        expect(lastToastText()).toContain('Erreur lors de la suppression');
        expect(document.querySelector('.gallery-media-item')).not.toBeNull();
    });

    it('asks « Supprimer ce média ? » before deleting, and sends nothing when it is declined', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) }));
        window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));
        await loadGallery();

        document.querySelector('.gallery-media-delete').click();
        await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
        await Promise.resolve();

        expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledWith(expect.objectContaining({
            message: 'Supprimer ce média ?',
            confirmLabel: 'Supprimer',
        }));
        expect(fetch).not.toHaveBeenCalled();
        expect(document.querySelector('.gallery-media-item')).not.toBeNull();
    });
});

describe('gallery.js delete-album button', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
        document.head.innerHTML = '<meta name="csrf-token" content="tok">';
        document.body.innerHTML = `
            <button id="gallery-delete-album" data-url="/gallery/5/delete"></button>
        `;
        Object.defineProperty(window, 'location', { configurable: true, value: { href: '/gallery/5/edit' } });
        window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    });

    it('deletes the album and leaves for the manage page once confirmed', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) }));
        await loadGallery();

        document.getElementById('gallery-delete-album').click();
        await vi.waitFor(() => expect(window.location.href).toBe('/gallery/manage'));

        expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledWith(expect.objectContaining({
            message: 'Supprimer définitivement cet album et tous ses médias ?',
            confirmLabel: 'Supprimer',
        }));
        expect(fetch.mock.calls[0][0]).toBe('/gallery/5/delete');
    });

    it('sends nothing at all when the confirmation is declined', async () => {
        global.fetch = vi.fn();
        window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));
        await loadGallery();

        document.getElementById('gallery-delete-album').click();
        await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
        await Promise.resolve();

        expect(fetch).not.toHaveBeenCalled();
        expect(window.location.href).toBe('/gallery/5/edit');
    });
});

describe('gallery.js upload zone — chunked delegation for large files (audit M2)', () => {
    function buildUploadZone() {
        document.head.innerHTML = '<meta name="csrf-token" content="tok">';
        document.body.innerHTML = `
            <div id="gallery-upload-zone" data-upload-url="/gallery/5/media">
                <input type="file" id="gallery-upload-input" multiple>
            </div>
            <div id="gallery-upload-progress" class="d-none">
                <div id="gallery-upload-progress-bar"></div>
                <span id="gallery-upload-progress-label"></span>
            </div>
        `;
    }

    function selectFiles(files) {
        const input = document.getElementById('gallery-upload-input');
        Object.defineProperty(input, 'files', { configurable: true, value: files });
        input.dispatchEvent(new Event('change'));
    }

    function fileOfSize(size, name) {
        const file = new File(['x'], name);
        Object.defineProperty(file, 'size', { value: size });
        return file;
    }

    beforeEach(() => {
        vi.restoreAllMocks();
        delete window.ScoutMagicChunkedUpload;
    });

    it('routes a file above CHUNK_THRESHOLD through uploadInChunks with the CSRF token and its name', async () => {
        buildUploadZone();
        window.ScoutMagicChunkedUpload = {
            CHUNK_THRESHOLD: 24 * 1024 * 1024,
            // Never resolves — keeps the test clear of uploadAll's reload().
            uploadInChunks: vi.fn(() => new Promise(() => {})),
        };
        await loadGallery();

        selectFiles([fileOfSize(100 * 1024 * 1024, 'camp.mp4')]);

        expect(window.ScoutMagicChunkedUpload.uploadInChunks).toHaveBeenCalledWith(
            expect.anything(), '/gallery/5/media',
            expect.objectContaining({ csrfToken: 'tok', lastFields: { name: 'camp.mp4' } }),
        );
    });

    it('keeps a small file on the single-request XHR path', async () => {
        buildUploadZone();
        window.ScoutMagicChunkedUpload = {
            CHUNK_THRESHOLD: 24 * 1024 * 1024,
            uploadInChunks: vi.fn(),
        };
        const sent = [];
        global.XMLHttpRequest = class {
            open() {}
            send(body) { sent.push(body); }
        };
        await loadGallery();

        selectFiles([fileOfSize(1024, 'photo.jpg')]);

        expect(window.ScoutMagicChunkedUpload.uploadInChunks).not.toHaveBeenCalled();
        expect(sent).toHaveLength(1);
    });
    // Issue #1459: a batch of forty photos is ONE journal line, written by the
    // « this batch is finished » call the page makes before it reloads.
    describe('the journal call of a finished batch', () => {
        function buildZoneWithJournalUrl() {
            buildUploadZone();
            document.getElementById('gallery-upload-zone').dataset.uploadedUrl = '/gallery/5/media/uploaded';
            const reload = vi.fn();
            Object.defineProperty(window, 'location', { configurable: true, value: { href: '/gallery/5/edit', reload } });
            global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) }));
            return reload;
        }

        it('reports the ids of the media that arrived, once, then reloads', async () => {
            const reload = buildZoneWithJournalUrl();
            let next = 10;
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 1,
                uploadInChunks: vi.fn(() => Promise.resolve({ data: { media_id: next++ } })),
            };
            await loadGallery();

            selectFiles([fileOfSize(100, 'a.jpg'), fileOfSize(100, 'b.jpg'), fileOfSize(100, 'c.jpg')]);
            await vi.waitFor(() => expect(reload).toHaveBeenCalled());

            expect(fetch).toHaveBeenCalledTimes(1);
            expect(fetch.mock.calls[0][0]).toBe('/gallery/5/media/uploaded');
            const body = JSON.parse(fetch.mock.calls[0][1].body);
            expect(body.media_ids.sort()).toEqual([10, 11, 12]);
            expect(body._csrf_token).toBe('tok');
        });

        it('counts only what arrived: a failed file is not reported', async () => {
            const reload = buildZoneWithJournalUrl();
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 1,
                uploadInChunks: vi.fn((file) => (file.name === 'bad.jpg'
                    ? Promise.reject(new Error('Refusé'))
                    : Promise.resolve({ data: { media_id: 7 } }))),
            };
            await loadGallery();

            selectFiles([fileOfSize(100, 'ok.jpg'), fileOfSize(100, 'bad.jpg')]);
            await vi.waitFor(() => expect(reload).toHaveBeenCalled());

            expect(JSON.parse(fetch.mock.calls[0][1].body).media_ids).toEqual([7]);
        });

        it('sends nothing when no file arrived, and still reloads', async () => {
            const reload = buildZoneWithJournalUrl();
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 1,
                uploadInChunks: vi.fn(() => Promise.reject(new Error('Refusé'))),
            };
            await loadGallery();

            selectFiles([fileOfSize(100, 'bad.jpg')]);
            await vi.waitFor(() => expect(reload).toHaveBeenCalled());

            expect(fetch).not.toHaveBeenCalled();
        });

        it('reloads even when the journal call fails', async () => {
            const reload = buildZoneWithJournalUrl();
            global.fetch = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 1,
                uploadInChunks: vi.fn(() => Promise.resolve({ data: { media_id: 3 } })),
            };
            await loadGallery();

            selectFiles([fileOfSize(100, 'a.jpg')]);
            await vi.waitFor(() => expect(reload).toHaveBeenCalled());
        });

        it('reloads anyway when the journal call never answers', async () => {
            vi.useFakeTimers();
            try {
                const reload = buildZoneWithJournalUrl();
                global.fetch = vi.fn(() => new Promise(() => {}));
                window.ScoutMagicChunkedUpload = {
                    CHUNK_THRESHOLD: 1,
                    uploadInChunks: vi.fn(() => Promise.resolve({ data: { media_id: 3 } })),
                };
                await loadGallery();

                selectFiles([fileOfSize(100, 'a.jpg')]);
                await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
                expect(reload).not.toHaveBeenCalled();

                await vi.advanceTimersByTimeAsync(6000);
                expect(reload).toHaveBeenCalledTimes(1);
            } finally {
                vi.useRealTimers();
            }
        });
    });
});
