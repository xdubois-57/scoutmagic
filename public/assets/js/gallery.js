/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Gallery module front-end: lightbox/player (album.html.twig), drag-and-drop
// batch upload + media reorder/delete/cover (album_form.html.twig). Pure JS,
// no external library — same IIFE/var/fetch style as list-editor.js.
(function () {
    // The local postJson() copy this file carried resolved straight to the
    // parsed body, substituting {success:false, error:'…'} on transport
    // failures. Requests now go through the shared
    // window.ScoutMagicApi.postJson envelope ({ok, status, data}) — this
    // maps a response back to the body every call site below branches on,
    // keeping the exact failure messages the local copy produced.
    /**
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {Object}
     */
    function envelopeData(res) {
        if (res.data === null) {
            return { success: false, error: res.status === 0 ? 'Erreur réseau.' : 'Réponse inattendue du serveur.' };
        }
        return res.data;
    }

    // ------------------------------------------------------------------
    // Lightbox (album.html.twig)
    // ------------------------------------------------------------------
    (function initLightbox() {
        var triggers = Array.from(document.querySelectorAll('.gallery-lightbox-trigger'));
        var box = document.getElementById('gallery-lightbox');
        if (!triggers.length || !box) return;

        var imageEl = /** @type {HTMLImageElement} */ (document.getElementById('gallery-lightbox-image'));
        var videoEl = /** @type {HTMLVideoElement} */ (document.getElementById('gallery-lightbox-video'));
        var closeBtn = document.getElementById('gallery-lightbox-close');
        var prevBtn = document.getElementById('gallery-lightbox-prev');
        var nextBtn = document.getElementById('gallery-lightbox-next');
        var downloadBtn = /** @type {HTMLAnchorElement} */ (document.getElementById('gallery-lightbox-download'));

        var items = [];
        var currentIndex = -1;

        function preload(index) {
            var item = items[index];
            if (item?.type === 'photo') {
                var img = new Image();
                img.src = item.mediumUrl;
            }
        }

        function show(index) {
            if (index < 0 || index >= items.length) return;
            currentIndex = index;
            var item = items[index];

            videoEl.pause();
            videoEl.removeAttribute('src');
            videoEl.load();

            if (item.type === 'video') {
                imageEl.classList.add('d-none');
                videoEl.src = item.mediumUrl;
                videoEl.classList.remove('d-none');
            } else {
                videoEl.classList.add('d-none');
                imageEl.src = item.mediumUrl;
                imageEl.classList.remove('d-none');
            }

            // One control, and it saves rather than shows: the route behind
            // it streams the best rendition this site kept, named the way the
            // album's zip names it (Controller\GalleryController::
            // downloadMedia()). Hidden outright when a trigger carries no
            // download URL — an older page, or a media still processing —
            // rather than offering a button that would 404.
            if (item.downloadUrl) {
                downloadBtn.href = item.downloadUrl;
                downloadBtn.textContent = item.type === 'video'
                    ? 'Télécharger la vidéo'
                    : 'Télécharger en haute qualité';
                downloadBtn.classList.remove('d-none');
            } else {
                downloadBtn.classList.add('d-none');
            }

            prevBtn.classList.toggle('d-none', index === 0);
            nextBtn.classList.toggle('d-none', index === items.length - 1);

            preload(index - 1);
            preload(index + 1);
        }

        function open(index) {
            show(index);
            box.classList.remove('d-none');
            document.body.style.overflow = 'hidden';
        }

        function close() {
            box.classList.add('d-none');
            document.body.style.overflow = '';
            videoEl.pause();
            videoEl.removeAttribute('src');
            videoEl.load();
        }

        // Only triggers that actually have a rendition to show get an index and
        // a click handler. Mapping every trigger onto a filtered list by URL
        // meant a still-processing (or failed) thumbnail resolved to index -1,
        // and open(-1) un-hid the overlay anyway: a fullscreen black screen
        // with nothing in it.
        triggers.forEach(/** @param {HTMLElement} btn */ function (btn) {
            var mediumUrl = btn.dataset.mediumUrl;
            if (!mediumUrl) {
                btn.setAttribute('aria-disabled', 'true');
                return;
            }
            var index = items.length;
            items.push({
                type: btn.dataset.type,
                mediumUrl: mediumUrl,
                downloadUrl: btn.dataset.downloadUrl
            });
            btn.addEventListener('click', function () { open(index); });
        });
        if (!items.length) return;

        closeBtn.addEventListener('click', close);
        box.addEventListener('click', function (e) { if (e.target === box) close(); });
        prevBtn.addEventListener('click', function () { show(currentIndex - 1); });
        nextBtn.addEventListener('click', function () { show(currentIndex + 1); });
        document.addEventListener('keydown', function (e) {
            if (box.classList.contains('d-none')) return;
            if (e.key === 'Escape') close();
            else if (e.key === 'ArrowLeft') show(currentIndex - 1);
            else if (e.key === 'ArrowRight') show(currentIndex + 1);
        });

        // Touch swipe
        var touchStartX = null;
        box.addEventListener('touchstart', function (e) {
            touchStartX = e.changedTouches[0].clientX;
        }, { passive: true });
        box.addEventListener('touchend', function (e) {
            if (touchStartX === null) return;
            var dx = e.changedTouches[0].clientX - touchStartX;
            if (Math.abs(dx) > 50) show(currentIndex + (dx < 0 ? 1 : -1));
            touchStartX = null;
        }, { passive: true });
    })();

    // ------------------------------------------------------------------
    // Upload zone (album_form.html.twig) — parallel batches of 5 XHR
    // requests, one file per request (server route accepts a single file).
    // ------------------------------------------------------------------
    (function initUpload() {
        var zone = document.getElementById('gallery-upload-zone');
        var input = /** @type {HTMLInputElement} */ (document.getElementById('gallery-upload-input'));
        var progressWrap = document.getElementById('gallery-upload-progress');
        var progressBar = document.getElementById('gallery-upload-progress-bar');
        var progressLabel = document.getElementById('gallery-upload-progress-label');
        if (!zone || !input) return;

        var uploadUrl = zone.dataset.uploadUrl;
        var CONCURRENCY = 5;
        // How long the page waits for the best-effort « batch finished » call before reloading anyway.
        var JOURNAL_CALL_TIMEOUT_MS = 5000;

        function uploadOne(file) {
            // Large files go up as ~8 MB chunks through the same route
            // (audit M2 — the document-root-wide post_max_size no longer
            // covers whole videos); small files keep the single POST.
            var chunker = window.ScoutMagicChunkedUpload;
            if (chunker && file.size > chunker.CHUNK_THRESHOLD) {
                return chunker.uploadInChunks(file, uploadUrl, {
                    csrfToken: window.ScoutMagicApi.csrfToken(),
                    lastFields: { name: file.name || 'media' }
                }).then(function (result) {
                    return { file: file, success: true, media_id: result.data.media_id };
                }).catch(function (err) {
                    return { file: file, success: false, error: err?.message || 'Erreur réseau.' };
                });
            }
            return new Promise(function (resolve) {
                var xhr = new XMLHttpRequest();
                var formData = new FormData();
                formData.append('file', file);
                formData.append('_csrf_token', window.ScoutMagicApi.csrfToken());
                xhr.open('POST', uploadUrl, true);
                xhr.onload = function () {
                    var data = {};
                    try { data = JSON.parse(xhr.responseText); } catch (e) { /* ignore */ }
                    resolve({ file: file, success: xhr.status === 200 && data.success, error: data.error, media_id: data.media_id });
                };
                xhr.onerror = function () { resolve({ file: file, success: false, error: 'Erreur réseau.' }); };
                xhr.send(formData);
            });
        }

        function uploadAll(files) {
            var queue = Array.from(files);
            var total = queue.length;
            var done = 0;
            var errors = [];
            var uploadedIds = [];

            progressWrap.classList.remove('d-none');
            progressBar.style.width = '0%';
            progressLabel.textContent = '0 / ' + total;

            function updateProgress() {
                var pct = Math.round((done / total) * 100);
                progressBar.style.width = pct + '%';
                progressLabel.textContent = done + ' / ' + total;
            }

            function worker() {
                var file = queue.shift();
                if (!file) return Promise.resolve();
                return uploadOne(file).then(function (result) {
                    done++;
                    if (!result.success) errors.push((result.file.name || 'fichier') + ' : ' + (result.error || 'échec'));
                    else if (result.media_id) uploadedIds.push(result.media_id);
                    updateProgress();
                    return worker();
                });
            }

            var workers = [];
            for (var i = 0; i < Math.min(CONCURRENCY, total); i++) workers.push(worker());

            return Promise.all(workers).then(function () {
                if (errors.length) {
                    window.ScoutMagicToast.show('Certains fichiers n\'ont pas pu être envoyés :\n' + errors.join('\n'), { variant: 'error' });
                }
                return journalThenReload(uploadedIds);
            });
        }

        /**
         * One journal line for the whole batch, not one per file: the
         * server counts only the ids that really belong to the album.
         * The page reloads whatever the answer — the line is a trace,
         * not part of the upload.
         *
         * @param {Array<number>} uploadedIds
         * @returns {Promise<void>}
         */
        function journalThenReload(uploadedIds) {
            var reloaded = false;
            var reload = function () {
                if (reloaded) return;
                reloaded = true;
                window.location.reload();
            };
            if (!uploadedIds.length || !zone.dataset.uploadedUrl) {
                reload();
                return Promise.resolve();
            }
            // Bounded: a request that never answers must not keep the
            // page on the progress screen, the files are already stored.
            var timer = setTimeout(reload, JOURNAL_CALL_TIMEOUT_MS);
            var done = function () { clearTimeout(timer); reload(); };
            return window.ScoutMagicApi.postJson(zone.dataset.uploadedUrl, { media_ids: uploadedIds })
                .then(done, done);
        }

        function handleFiles(fileList) {
            if (!fileList?.length) return;
            // uploadOne() resolves every failure into its result, so this never rejects.
            void uploadAll(fileList);
        }

        // Drag, drop, click-to-pick and the highlight are the shared zone
        // (public/assets/js/drop-zone.js); this file only says what to do
        // with the files.
        window.ScoutMagicDropZone.bind(zone, handleFiles, { input: input });
    })();

    // ------------------------------------------------------------------
    // Existing-media grid (album_form.html.twig): desktop-only drag-and-drop
    // reorder, delete, set-cover.
    // ------------------------------------------------------------------
    (function initMediaGrid() {
        var grid = document.getElementById('gallery-existing-media');
        if (!grid) return;

        var reorderUrl = grid.dataset.reorderUrl;

        function persistOrder() {
            var ids = Array.from(grid.querySelectorAll('.gallery-media-item')).map(/** @param {HTMLElement} el */ function (el) {
                return Number.parseInt(el.dataset.mediaId, 10);
            });
            void window.ScoutMagicApi.postJson(reorderUrl, { ordered_ids: ids }).then(function (res) {
                var data = envelopeData(res);
                if (!data.success) {
                    window.ScoutMagicToast.show(data.error || 'Erreur lors de la réorganisation.', { variant: 'error' });
                }
            });
        }

        // A grid, so the midpoint that decides « before or after » is the
        // horizontal one — the only thing that differs from the vertical
        // lists using the same shared toolbox
        // (public/assets/js/sortable.js).
        window.ScoutMagicSortable.bind(grid, {
            itemSelector: '.gallery-media-item',
            axis: 'x',
            onReorder: persistOrder,
        });

        grid.querySelectorAll('.gallery-media-delete').forEach(/** @param {HTMLElement} btn */ function (btn) {
            btn.addEventListener('click', async function () {
                var confirmed = await window.ScoutMagicConfirm.ask({
                    message: 'Supprimer ce média ?',
                    confirmLabel: 'Supprimer'
                });
                if (!confirmed) return;
                var item = btn.closest('.gallery-media-item');
                void window.ScoutMagicApi.postJson(btn.dataset.url, {}).then(function (res) {
                    var data = envelopeData(res);
                    if (data.success) {
                        item.remove();
                    } else {
                        window.ScoutMagicToast.show(data.error || 'Erreur lors de la suppression.', { variant: 'error' });
                    }
                });
            });
        });

        // « Réessayer » on a failed media (#2148). Disabled at the first
        // press, and the server queues one processing however many arrive.
        grid.querySelectorAll('.gallery-media-retry').forEach(/** @param {HTMLButtonElement} btn */ function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                btn.disabled = true;
                void window.ScoutMagicApi.postJson(btn.dataset.url, {}).then(function (res) {
                    var data = envelopeData(res);
                    if (data.success) {
                        window.location.reload();
                    } else {
                        btn.disabled = false;
                        window.ScoutMagicToast.show(data.error || 'Le traitement n\'a pas pu être relancé.', { variant: 'error' });
                    }
                });
            });
        });

        grid.querySelectorAll('.gallery-media-set-cover').forEach(/** @param {HTMLElement} btn */ function (btn) {
            btn.addEventListener('click', function () {
                void window.ScoutMagicApi.postJson(btn.dataset.url, { media_id: Number.parseInt(btn.dataset.mediaId, 10) }).then(function (res) {
                    var data = envelopeData(res);
                    if (data.success) {
                        window.location.reload();
                    } else {
                        window.ScoutMagicToast.show(data.error || 'Erreur.', { variant: 'error' });
                    }
                });
            });
        });
    })();

    // ------------------------------------------------------------------
    // Refresh OG metadata button (album_form.html.twig, external albums)
    // ------------------------------------------------------------------
    (function initRefreshOg() {
        var btn = /** @type {HTMLButtonElement} */ (document.getElementById('gallery-refresh-og'));
        if (!btn) return;
        btn.addEventListener('click', function () {
            btn.disabled = true;
            void window.ScoutMagicApi.postJson(btn.dataset.url, {}).then(function (res) {
                var data = envelopeData(res);
                btn.disabled = false;
                if (data.success) {
                    window.location.reload();
                } else {
                    window.ScoutMagicToast.show(data.error || 'Erreur lors de la récupération des métadonnées.', { variant: 'error' });
                }
            });
        });
    })();

    // ------------------------------------------------------------------
    // Album type toggle (album_form.html.twig, create mode)
    // ------------------------------------------------------------------
    (function initTypeToggle() {
        var radios = document.querySelectorAll('input[name="type"]');
        var externalField = document.querySelector('.gallery-external-field');
        var externalInput = /** @type {HTMLInputElement} */ (document.getElementById('album-external-url'));
        var titleInput = /** @type {HTMLInputElement} */ (document.getElementById('album-title'));
        var titleHint = document.querySelector('.gallery-title-optional-hint');
        var localField = document.querySelector('.gallery-local-field');
        if (!radios.length || !externalField) return;

        function sync() {
            var checked = /** @type {HTMLInputElement} */ (document.querySelector('input[name="type"]:checked'));
            var isExternal = checked?.value === 'external';

            externalField.classList.toggle('d-none', !isExternal);
            if (externalInput) externalInput.required = isExternal;
            if (localField) localField.classList.toggle('d-none', isExternal);

            // The title is fetched from the link's own og:title when left
            // blank for an external album — never required upfront the
            // way a local album (no such fallback) still must be.
            if (titleInput) titleInput.required = !isExternal;
            if (titleHint) titleHint.classList.toggle('d-none', !isExternal);
        }
        radios.forEach(function (r) { r.addEventListener('change', sync); });
        sync();
    })();

    // ------------------------------------------------------------------
    // Delete album button (album_form.html.twig, edit mode)
    // ------------------------------------------------------------------
    (function initDeleteAlbum() {
        var btn = document.getElementById('gallery-delete-album');
        if (!btn) return;
        btn.addEventListener('click', async function () {
            var confirmed = await window.ScoutMagicConfirm.ask({
                message: 'Supprimer définitivement cet album et tous ses médias ?',
                confirmLabel: 'Supprimer'
            });
            if (!confirmed) return;
            void window.ScoutMagicApi.postJson(btn.dataset.url, {}).then(function (res) {
                var data = envelopeData(res);
                if (data.success) {
                    window.location.href = '/gallery/manage';
                } else {
                    window.ScoutMagicToast.show(data.error || 'Erreur lors de la suppression.', { variant: 'error' });
                }
            });
        });
    })();
})();
