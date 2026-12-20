/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Groups module front-end: composer media picker, the live link-preview
// card, dynamic reactions, polling for a still-processing photo/video,
// "Charger plus"/"Voir plus de réponses" in-place pagination, inline
// edit toggles, reply image filename display (show.html.twig), and the
// invite-member search box (members.html.twig). Pure JS, no external
// library — same IIFE/var/fetch style as gallery.js/retro-board.js.
// Every block below guards on its own DOM elements first, so the same
// script loads on both pages (and any future one) with no effect from
// whichever page's markup is actually absent.
//
// Server-supplied config comes from #groups-post-form's own data-*
// attributes (max_media_per_post), the same convention retro-board.js
// uses on its own container — an external file has no Twig
// interpolation to lean on.
(function () {
    /**
     * A response together with its JSON body (null when it has none), so the
     * step after it reads one value instead of nesting a promise in a promise.
     *
     * @param {Response} response
     * @returns {Promise<{ok: boolean, data: any, redirected: boolean}>}
     */
    function readResult(response) {
        return response.json().catch(function () { return null; }).then(function (data) {
            return { ok: response.ok, data: data, redirected: response.redirected === true };
        });
    }

    // What an action that could not be confirmed tells the member (issue
    // #1896). These used to fall back to the plain form submit — which
    // replayed the POST after a lost answer, when the server may already
    // have done it: a reaction or a vote taken back, a deletion sent
    // twice. Nothing here is ever sent again on its own any more.
    var SESSION_EXPIRED_MESSAGE = 'Votre session a expiré. Rechargez la page et réessayez.';
    var NOT_RECORDED_MESSAGE = 'L\'action n\'a pas pu être enregistrée. Rechargez la page et réessayez.';
    var CONNECTION_LOST_MESSAGE = 'Connexion perdue : l\'action n\'a peut-être pas été enregistrée. Rechargez la page pour vérifier.';

    /**
     * The sentence for a failed action: the server's own refusal when it
     * sent one; an expired session when the answer was the redirect a
     * stale CSRF token gets (fetch() follows it, and lands on a page
     * rather than on JSON); "not recorded" for any other answer; and,
     * with no answer at all (`result` null), a lost connection — which
     * says it MAY have been recorded, because it may.
     *
     * @param {{ok: boolean, data: any, redirected: boolean}|null} result
     * @returns {string}
     */
    function failureMessage(result) {
        if (!result) {
            return CONNECTION_LOST_MESSAGE;
        }
        if (result.data && typeof result.data.error === 'string') {
            return result.data.error;
        }
        return result.redirected ? SESSION_EXPIRED_MESSAGE : NOT_RECORDED_MESSAGE;
    }

    /**
     * @param {{ok: boolean, data: any, redirected: boolean}|null} result
     */
    function showFailure(result) {
        window.ScoutMagicToast?.show(failureMessage(result), { variant: 'error' });
    }

    /**
     * The identifier of one attempt at publishing (issue #1896,
     * Modules\Groups\Support\RequestToken): drawn for the first attempt,
     * sent again with a retry of the SAME text — so a retry whose first
     * answer was lost gets back the message already published rather than
     * a second copy — and dropped once the server has confirmed. Changing
     * any text, or the photos, after a failed attempt makes it a new
     * attempt. The draft caches below keep it beside the text they keep,
     * so a reload in between does not turn the retry into a new attempt.
     * A browser without crypto.randomUUID() sends none and publishes as
     * before.
     *
     * @param {HTMLFormElement} form
     * @param {FormData} payload
     */
    function attachRequestToken(form, payload) {
        if (typeof crypto === 'undefined' || typeof crypto.randomUUID !== 'function') {
            return;
        }
        // Every field, not only the message: a poll question corrected,
        // or a photo swapped, after a failed attempt makes it a new
        // attempt too — the server skips the attachments of an attempt it
        // already published. A file counts by what identifies it rather
        // than its bytes, so re-picking the same photo is the same post.
        var parts = [];
        payload.forEach(function (value, name) {
            // An empty file input still sends a nameless File, stamped
            // with the current time — it says nothing about the attempt.
            if (name === '_csrf_token' || name === 'request_token' || (typeof value !== 'string' && value.name === '')) {
                return;
            }
            parts.push(typeof value === 'string'
                ? name + '=' + value
                : name + '=file:' + value.name + ':' + value.size + ':' + value.lastModified);
        });
        var text = parts.join('\n');
        if (!form.dataset.requestToken || form.dataset.requestTokenText !== text) {
            form.dataset.requestToken = crypto.randomUUID();
            form.dataset.requestTokenText = text;
        }
        payload.set('request_token', form.dataset.requestToken);
    }

    /**
     * @param {HTMLFormElement} form
     */
    function forgetRequestToken(form) {
        delete form.dataset.requestToken;
        delete form.dataset.requestTokenText;
    }

    /**
     * The form's current attempt, as a draft cache stores it beside the
     * text — nothing when no attempt has been sent yet.
     *
     * @param {HTMLFormElement} form
     * @returns {{requestToken?: string, requestTokenText?: string}}
     */
    function savedRequestToken(form) {
        return form.dataset.requestToken && form.dataset.requestTokenText !== undefined
            ? { requestToken: form.dataset.requestToken, requestTokenText: form.dataset.requestTokenText }
            : {};
    }

    /**
     * Puts back the attempt a restored draft was sent with, so resending
     * it unchanged after a reload is still the same attempt.
     * attachRequestToken() draws a new one the moment anything differs.
     *
     * @param {HTMLFormElement} form
     * @param {any} draft
     */
    function restoreRequestToken(form, draft) {
        if (typeof draft?.requestToken === 'string' && typeof draft?.requestTokenText === 'string') {
            form.dataset.requestToken = draft.requestToken;
            form.dataset.requestTokenText = draft.requestTokenText;
        }
    }

    /**
     * What a message or a comment will look like, drawn the moment it is
     * sent (issue #1896) and shown to its author only, on this device:
     * nothing of it leaves the page, it is never announced to anybody,
     * and it carries no action — no reply, reaction, edit or link — since
     * none can exist before the server has given the message its id.
     * Everything the member typed is set with textContent; their photos
     * are shown from the files themselves (object URLs, never an upload),
     * a video as its icon. The server's own card replaces it once it
     * answers, and a refusal takes it away again.
     *
     * @param {'post'|'reply'} kind
     * @param {FormData} payload what is being sent
     * @returns {HTMLElement}
     */
    function buildProvisionalItem(kind, payload) {
        var item = document.createElement(kind === 'post' ? 'article' : 'div');
        item.className = kind === 'post'
            ? 'card mb-2 groups-provisional groups-provisional-post'
            : 'd-flex gap-2 mt-2 groups-provisional groups-provisional-reply';
        item.setAttribute('aria-busy', 'true');
        var inner = document.createElement('div');
        // Its own class, not the server card's `groups-reply-bubble`: nothing
        // looking for a published comment may find this one.
        inner.className = kind === 'post' ? 'card-body py-3' : 'flex-grow-1 min-width-0 groups-provisional-bubble';
        item.append(inner);

        var status = document.createElement('small');
        status.className = 'd-flex align-items-center gap-1 text-body-secondary groups-pending-status';
        status.setAttribute('role', 'status');
        var spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm';
        spinner.setAttribute('aria-hidden', 'true');
        status.append(spinner, 'Envoi en cours…');
        inner.append(status);

        var text = formText(payload, 'body').trim();
        if (text !== '') {
            var body = document.createElement('p');
            body.className = 'mb-0 mt-1 groups-post-body groups-provisional-text';
            body.textContent = text;
            inner.append(body);
        }
        appendProvisionalPoll(inner, payload);
        appendProvisionalMedia(inner, payload, kind === 'post' ? 'media[]' : 'image[]');
        return item;
    }

    /**
     * A text field of a form's data, '' when absent (or, for a name that
     * is a file field, not text).
     *
     * @param {FormData} payload
     * @param {string} name
     * @returns {string}
     */
    function formText(payload, name) {
        var value = payload.get(name);
        return typeof value === 'string' ? value : '';
    }

    /**
     * @param {HTMLElement} inner
     * @param {FormData} payload
     */
    function appendProvisionalPoll(inner, payload) {
        var question = formText(payload, 'poll_question').trim();
        if (question === '') {
            return;
        }
        var title = document.createElement('p');
        title.className = 'fw-semibold mt-2 mb-1';
        title.textContent = question;
        var list = document.createElement('ul');
        list.className = 'list-unstyled small mb-0';
        payload.getAll('poll_options[]').forEach(function (option) {
            var label = typeof option === 'string' ? option.trim() : '';
            if (label !== '') {
                var entry = document.createElement('li');
                entry.textContent = label;
                list.append(entry);
            }
        });
        inner.append(title, list);
    }

    /**
     * @param {HTMLElement} inner
     * @param {FormData} payload
     * @param {string} field
     */
    function appendProvisionalMedia(inner, payload, field) {
        var files = payload.getAll(field).filter(function (value) {
            return typeof value !== 'string' && value.name !== '';
        });
        if (files.length === 0) {
            return;
        }
        var grid = document.createElement('div');
        grid.className = 'd-flex flex-wrap gap-2 mt-2';
        files.forEach(function (value) {
            var file = /** @type {File} */ (value);
            var cell = document.createElement('div');
            cell.className = 'd-flex align-items-center justify-content-center text-body-secondary'
                + ' groups-provisional-media';
            if (file.type.startsWith('image/') && typeof URL.createObjectURL === 'function') {
                var img = document.createElement('img');
                img.alt = '';
                img.src = URL.createObjectURL(file);
                cell.append(img);
            } else {
                var icon = document.createElement('i');
                icon.className = 'bi bi-camera-video fs-4';
                icon.setAttribute('aria-hidden', 'true');
                cell.append(icon);
            }
            grid.append(cell);
        });
        inner.append(grid);
    }

    /**
     * Takes a provisional item off the page, with the object URLs its
     * photos were shown from.
     *
     * @param {HTMLElement|null} item
     */
    function removeProvisionalItem(item) {
        if (!item) {
            return;
        }
        item.querySelectorAll('.groups-provisional-media img').forEach(function (img) {
            var src = /** @type {HTMLImageElement} */ (img).src;
            if (src.startsWith('blob:') && typeof URL.revokeObjectURL === 'function') {
                URL.revokeObjectURL(src);
            }
        });
        item.remove();
    }

    /**
     * Functional cookie consent, read from the client-readable
     * `cookie_consent` cookie (httponly:false on purpose — see
     * Core\Cookie\CookieConsentService::writeCookie()). No cookie, or
     * unparseable content, means no consent.
     *
     * **Why this file needs it.** The two draft caches below are
     * FUNCTIONAL storage, and AGENTS.md's rule is that no non-essential
     * key is written before the visitor has said yes. They were written
     * unconditionally (issue #234) while the camps map, whose fold is the
     * same kind of convenience, already asked. Without consent the
     * drafts simply live in the box the writer is typing in — nothing is
     * stored, nothing is restored, and publishing works exactly as it
     * always did.
     *
     * Deliberately its own copy of the reader in camps-map.js and
     * theme.js rather than a call into either: these are unbundled
     * classic scripts, and a four-line cookie parse is not worth a
     * cross-script dependency that would silently make a module's drafts
     * depend on another file having loaded.
     *
     * @returns {boolean}
     */
    function hasFunctionalConsent() {
        var cookies = document.cookie ? document.cookie.split(';') : [];
        for (const pair of cookies) {
            var eq = pair.indexOf('=');
            if (eq === -1) continue;
            if (pair.slice(0, eq).trim() !== 'cookie_consent') continue;
            try {
                var data = JSON.parse(decodeURIComponent(pair.slice(eq + 1).trim()));
                return !!(data?.functional);
            } catch {
                // A malformed consent cookie is not consent.
                return false;
            }
        }
        return false;
    }

    // The composer as a whole: the media picker, the live link-preview
    // card, the localStorage draft cache, and the dynamic submit itself.
    // One IIFE rather than several, because all four have to coordinate
    // on the same reset (a published post clears the picker's own
    // selectedFiles[], the link-preview card, AND the cached draft
    // together) — splitting them the way earlier prompts did would need
    // some cross-closure signalling (a custom event, or state hung off
    // the form element) for no benefit, since none of the four is reused
    // outside this one composer.
    (function initComposer() {
        var form = /** @type {HTMLFormElement} */ (document.getElementById('groups-post-form'));
        var previews = document.getElementById('groups-media-previews');
        var hiddenInput = /** @type {HTMLInputElement} */ (document.getElementById('groups-media-hidden'));
        var countLabel = document.getElementById('groups-media-count');
        var limitWarning = document.getElementById('groups-media-limit-warning');
        var textarea = /** @type {HTMLTextAreaElement} */ (document.getElementById('post-body'));
        var linkPreviewContainer = document.getElementById('groups-link-preview');
        var errorBox = document.getElementById('groups-post-error');
        var submitBtn = /** @type {HTMLButtonElement} */ (form ? form.querySelector('button[type="submit"]') : null);
        if (!form || !previews || !hiddenInput || !textarea) {
            return;
        }

        var maxMedia = Number.parseInt(form.dataset.maxMedia, 10) || 4;
        var selectedFiles = [];

        // --- Media picker: the visible <input type="file"> is a UI-only
        // source of File objects — never submitted itself. Selected files
        // accumulate in selectedFiles[], capped client-side at maxMedia (a
        // convenience: the server enforces the real ceiling and rejects
        // the whole post over it, never truncating —
        // Service\PostMediaService::MAX_MEDIA_PER_POST). Before submit,
        // they're copied onto the one hidden <input name="media[]"> that
        // actually gets posted, via the DataTransfer API (the only way to
        // programmatically set an <input>'s .files).
        function renderMediaPreviews() {
            previews.innerHTML = '';
            selectedFiles.forEach(function (file, index) {
                var cell = document.createElement('div');
                cell.className = 'position-relative';
                cell.style.cssText = 'width:72px;height:72px;border-radius:.375rem;overflow:hidden;background:#eee;';

                if (file.type.indexOf('image/') === 0) {
                    var img = document.createElement('img');
                    img.src = URL.createObjectURL(file);
                    img.className = 'w-100 h-100';
                    img.style.objectFit = 'cover';
                    cell.appendChild(img);
                } else {
                    var icon = document.createElement('div');
                    icon.className = 'd-flex align-items-center justify-content-center h-100 text-body-secondary';
                    icon.innerHTML = '<i class="bi bi-camera-video fs-4"></i>';
                    cell.appendChild(icon);
                }

                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'btn btn-sm btn-dark position-absolute top-0 end-0 p-0 d-flex align-items-center justify-content-center';
                remove.style.cssText = 'width:22px;height:22px;border-radius:50%;opacity:.85;';
                remove.setAttribute('aria-label', 'Retirer ce média');
                remove.innerHTML = '<i class="bi bi-x" style="font-size:.9rem;"></i>';
                remove.addEventListener('click', function () {
                    selectedFiles.splice(index, 1);
                    syncMedia();
                });
                cell.appendChild(remove);

                previews.appendChild(cell);
            });
        }

        function syncMedia() {
            var dataTransfer = new DataTransfer();
            selectedFiles.forEach(function (file) { dataTransfer.items.add(file); });
            hiddenInput.files = dataTransfer.files;
            if (countLabel) countLabel.textContent = selectedFiles.length + ' / ' + maxMedia + ' médias';
            renderMediaPreviews();
            // A photo on its own is a publishable post, and picking one
            // fires no 'input' event on the form.
            refreshSubmitState();
        }

        function addFiles(fileList) {
            var overflowed = false;
            Array.from(fileList).forEach(function (file) {
                if (selectedFiles.length >= maxMedia) {
                    overflowed = true;
                    return;
                }
                selectedFiles.push(file);
            });
            if (limitWarning) limitWarning.classList.toggle('d-none', !overflowed);
            syncMedia();
        }

        function resetMedia() {
            selectedFiles = [];
            syncMedia();
            if (limitWarning) limitWarning.classList.add('d-none');
        }

        // One picker only: every mobile OS already offers "take a photo"
        // inside its own file chooser, so a separate camera button was a
        // second door onto the same room.
        var mediaInput = /** @type {HTMLInputElement} */ (document.getElementById('groups-media-input'));
        if (mediaInput) {
            mediaInput.addEventListener('change', function () {
                if (mediaInput.files) addFiles(mediaInput.files);
                mediaInput.value = '';
            });
        }

        // --- Live link preview: no manual "Lien" field — the first URL
        // typed anywhere in the message is detected automatically and
        // previewed live, exactly as it will look once the post is saved
        // (Controller\PostController::linkPreview(),
        // Service\PostLinkService::livePreview() — the same preview a
        // real submit would produce, just not written anywhere yet).
        // Debounced on typing (never per keystroke — the fetch is
        // throttled server-side, Service\LinkFetchThrottleService, shared
        // with the post's own final fetch on submit) and fired
        // immediately on blur/paste, so leaving the field or pasting a
        // link shows the card without waiting out the debounce.
        var linkDebounceTimer = null;
        var lastRequestedBody = null;
        var linkRequestToken = 0;

        function csrfToken() {
            var meta = /** @type {HTMLMetaElement} */ (document.querySelector('meta[name="csrf-token"]'));
            return meta ? meta.content : '';
        }

        function hideLinkPreview() {
            if (linkPreviewContainer) {
                linkPreviewContainer.classList.add('d-none');
                linkPreviewContainer.innerHTML = '';
            }
        }

        function showLinkPreviewSpinner() {
            if (!linkPreviewContainer) {
                return;
            }
            linkPreviewContainer.innerHTML = '';
            var spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm text-body-secondary';
            spinner.setAttribute('role', 'status');
            spinner.setAttribute('aria-hidden', 'true');
            linkPreviewContainer.appendChild(spinner);
            linkPreviewContainer.classList.remove('d-none');
        }

        // Built with textContent throughout, never innerHTML string
        // concatenation: title/description come straight from a REMOTE
        // page's own og:title/og:description, which this member did not
        // write and this site does not control — the same untrusted-input
        // rule as anywhere else a value crosses a trust boundary.
        function renderLinkPreviewCard(data) {
            if (!linkPreviewContainer) {
                return;
            }
            linkPreviewContainer.innerHTML = '';
            var card = document.createElement('a');
            card.href = data.url;
            card.target = '_blank';
            card.rel = 'noopener noreferrer nofollow';
            card.className = 'card text-decoration-none groups-link-preview';

            if (data.image_data_uri) {
                var img = document.createElement('img');
                img.src = data.image_data_uri;
                img.alt = '';
                img.className = 'groups-link-preview-image';
                card.appendChild(img);
            }

            var body = document.createElement('div');
            body.className = 'card-body py-2 px-3';

            var host = document.createElement('p');
            host.className = 'text-body-tertiary text-uppercase mb-1';
            host.style.fontSize = '0.7rem';
            try {
                host.textContent = new URL(data.url).hostname;
            } catch (e) {
                host.textContent = data.url;
            }
            body.appendChild(host);

            if (data.title) {
                var title = document.createElement('p');
                title.className = 'fw-semibold mb-1 text-body';
                title.textContent = data.title;
                body.appendChild(title);
            }
            if (data.description) {
                var description = document.createElement('p');
                description.className = 'text-body-secondary mb-0 groups-link-preview-description';
                description.textContent = data.description;
                body.appendChild(description);
            }
            if (!data.title && !data.description) {
                var plain = document.createElement('p');
                plain.className = 'text-body mb-0 text-truncate';
                plain.textContent = data.url;
                body.appendChild(plain);
            }

            card.appendChild(body);
            linkPreviewContainer.appendChild(card);
            linkPreviewContainer.classList.remove('d-none');
        }

        function fetchLinkPreview() {
            if (!linkPreviewContainer) {
                return;
            }
            var body = textarea.value;
            if (body === lastRequestedBody) {
                return;
            }
            lastRequestedBody = body;
            // Bumped unconditionally, even on the no-fetch path below: an
            // earlier call's fetch() may still be in flight, and this
            // call's own decision (nothing to show) has to win once it is
            // made — not get silently overwritten a moment later when that
            // older request finally resolves.
            var token = ++linkRequestToken;

            // Cheap guard before spending a network round trip (and,
            // server-side, a throttle slot only actually gets consumed
            // once a URL is genuinely found — but there is no reason to
            // ask at all for a message with no "http" in it whatsoever).
            if (!body.includes('http://') && !body.includes('https://')) {
                hideLinkPreview();
                return;
            }

            showLinkPreviewSpinner();

            fetch(linkPreviewContainer.dataset.previewUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: 'body=' + encodeURIComponent(body)
            }).then(function (response) {
                return response.ok ? response.json() : { url: null };
            }).then(function (data) {
                // A later request may have already resolved while this
                // one was in flight — discard a stale answer rather than
                // flashing an outdated card back over a newer one.
                if (token !== linkRequestToken) {
                    return;
                }
                if (data.url) {
                    renderLinkPreviewCard(data);
                } else {
                    hideLinkPreview();
                }
            }).catch(function () {
                if (token === linkRequestToken) {
                    hideLinkPreview();
                }
            });
        }

        function resetLinkPreview() {
            hideLinkPreview();
            lastRequestedBody = null;
            linkRequestToken += 1;
        }

        if (linkPreviewContainer) {
            textarea.addEventListener('input', function () {
                clearTimeout(linkDebounceTimer);
                linkDebounceTimer = setTimeout(fetchLinkPreview, 800);
            });
            textarea.addEventListener('blur', function (event) {
                clearTimeout(linkDebounceTimer);
                // Not when the field is being left FOR the publish button,
                // and this is not a nicety: pressing it moves focus, which
                // fires this blur, which reveals the preview container
                // (spinner first) — and that container sits directly above
                // the button. The button therefore slid out from under the
                // pointer between mousedown and mouseup, no `click` was
                // ever produced, and a message containing a link silently
                // did nothing the first time "Publier" was pressed. There
                // is nothing to preview at this instant anyway: the post is
                // being published, and its card will carry the real,
                // server-resolved link a moment later.
                if (submitBtn && event.relatedTarget === submitBtn) {
                    return;
                }
                fetchLinkPreview();
            });
            textarea.addEventListener('paste', function () {
                // The pasted text is not yet in .value while this handler
                // runs (paste is fired before the browser inserts it) —
                // defer to the next tick so fetchLinkPreview() reads the
                // field AFTER the paste has actually landed.
                clearTimeout(linkDebounceTimer);
                setTimeout(fetchLinkPreview, 0);
            });
        }

        // --- Draft cache: a not-yet-posted message survives a lost
        // connection or a failed submit in the member's OWN browser
        // (never the server), so a retry does not mean retyping
        // everything (module spec). Text only — attached files/the link
        // preview cannot round-trip through JSON/localStorage, and are
        // not worth the complexity for what is, at worst, re-picking a
        // photo. Cleared the moment a post actually publishes; never
        // touched by the network failure path, so the draft is exactly
        // as recoverable after a failed retry as before the first one.
        var draftTtlMinutes = Number.parseInt(form.dataset.draftTtlMinutes, 10) || 60;
        var draftKey = 'groups-draft-' + (form.dataset.groupId || '0');
        var draftSaveTimer = null;

        function saveDraft() {
            // Functional storage: nothing is written before the writer
            // has agreed to it (AGENTS.md § Cookie consent). Refusing
            // costs the recovery of an interrupted draft, never the
            // ability to write or publish one.
            if (!hasFunctionalConsent()) {
                clearDraft();
                return;
            }

            var body = textarea.value;
            if (body.trim() === '') {
                clearDraft();
                return;
            }
            try {
                localStorage.setItem(
                    draftKey,
                    JSON.stringify({ body: body, savedAt: Date.now(), ...savedRequestToken(form) })
                );
            } catch (e) {
                // Storage full, disabled, or private browsing — the draft
                // is simply not cached; nothing else here depends on it.
            }
        }

        function clearDraft() {
            try {
                localStorage.removeItem(draftKey);
            } catch (e) {
                // Same as above.
            }
        }

        function restoreDraft() {
            // Consent gates the READ as well, and the read clears what it
            // may not use: somebody who agreed, typed, then withdrew that
            // consent must stop being remembered, and nothing else here
            // would ever come back to remove what they left behind.
            if (!hasFunctionalConsent()) {
                clearDraft();
                return;
            }

            var raw;
            try {
                raw = localStorage.getItem(draftKey);
            } catch (e) {
                return;
            }
            if (!raw) {
                return;
            }
            var draft;
            try {
                draft = JSON.parse(raw);
            } catch (e) {
                clearDraft();
                return;
            }
            if ((Date.now() - draft.savedAt) / 60000 > draftTtlMinutes) {
                clearDraft();
                return;
            }
            // Never overrides text the AI moderation just handed back for
            // THIS composer (rejected_draft, already filled in server-side
            // — show.html.twig) — that one is more specific than a merely
            // locally-cached draft.
            if (textarea.value.trim() === '') {
                textarea.value = draft.body;
                restoreRequestToken(form, draft);
                fetchLinkPreview();
            }
        }

        textarea.addEventListener('input', function () {
            clearTimeout(draftSaveTimer);
            draftSaveTimer = setTimeout(saveDraft, 500);
        });

        restoreDraft();

        // --- Folded down to one line until it is asked for.
        //
        // show.html.twig renders the bar HIDDEN and the form open, so a
        // browser that never runs this file keeps the composer it has
        // always had — the fold is an enhancement, never the only way in.
        // Everything below therefore only ever HIDES the form after
        // having something to put in its place.
        //
        // Two states open it on arrival instead, and they are the same
        // fact seen from two sides: this composer already holds text
        // nobody has published yet.
        //
        //  - a local draft, just restored by restoreDraft() above (a
        //    lost connection, a refused submit, a closed tab);
        //  - a message the AI moderation refused and handed back to its
        //    author, filled in server-side (data-rejected-draft, set by
        //    show.html.twig for the shape that fills THIS composer). The
        //    panel above it has just said the text was kept in the form
        //    below; folding that form away would hide exactly what the
        //    member was told to look for.
        //
        // Reading the textarea covers the first case and would cover the
        // second on its own; the attribute is still consulted, because a
        // rule the server states is not one to re-derive from a symptom.
        //
        // Opening is one-way: publishing a message does NOT fold the
        // composer back. Somebody who has just written is the one person
        // on the page likely to write again, and taking the form away
        // from under them would read as the post having failed.
        var openButton = document.getElementById('groups-composer-open');
        if (openButton) {
            var startsOpen = textarea.value.trim() !== '' || form.dataset.rejectedDraft === '1';

            if (!startsOpen) {
                form.classList.add('d-none');
                openButton.classList.remove('d-none');
                openButton.classList.add('d-flex');
            }

            openButton.addEventListener('click', function () {
                form.classList.remove('d-none');
                openButton.classList.add('d-none');
                openButton.classList.remove('d-flex');
                // The click meant "I want to write", so the caret goes
                // where the writing happens rather than leaving one more
                // tap between the member and the field they just asked
                // for.
                textarea.focus();
            });
        }

        // --- "Publier", offered only when there is something to publish.
        //
        // The same four things the server accepts a post for (Service\
        // PostService::isPostable()): some text, a photo, a link, or a
        // poll with a question and at least two choices. Pressing the
        // button with none of them used to spend a round trip to be told
        // « Un message ne peut pas être vide. », which is a sentence
        // nobody should ever have to read about a form they can see is
        // empty — and which Controller\PostController::create() has
        // always assumed the composer prevented.
        //
        // Client-side convenience only: the server still refuses an empty
        // post on its own, exactly as before, because this button is not
        // a boundary.
        var pollQuestion = /** @type {HTMLInputElement} */ (form.querySelector('[name="poll_question"]'));

        function hasSomethingToPost() {
            if (textarea.value.trim() !== '' || selectedFiles.length > 0) {
                return true;
            }
            // A poll is only a poll with a question AND two real choices,
            // the same rule Service\PollService::normalise() applies — so
            // a half-filled one must not light the button up either.
            if (!pollQuestion || pollQuestion.value.trim() === '') {
                return false;
            }
            var filled = Array.prototype.filter.call(
                form.querySelectorAll('[name="poll_options[]"]'),
                function (option) { return option.value.trim() !== ''; }
            );

            return filled.length >= 2;
        }

        function refreshSubmitState() {
            if (submitBtn && !form.classList.contains('groups-composer-busy')) {
                submitBtn.disabled = !hasSomethingToPost();
            }
        }

        // 'input' on the form itself rather than on each field: it bubbles
        // from every control inside it, so the poll boxes, the message and
        // anything added to the composer later are all covered by one
        // listener. The media picker calls it directly (syncMedia), since
        // choosing a file fires no 'input' on the form.
        form.addEventListener('input', refreshSubmitState);
        refreshSubmitState();

        // --- The poll's own boxes: always exactly one empty one at the
        // end, and never more than the server's own maximum.
        //
        // The rule is the whole control: typing in the last box adds a
        // fresh empty one after it, clearing a box removes the spare
        // empties so only one is left waiting, and removing a row never
        // takes the count below the two a poll needs. With no JavaScript
        // the three boxes the server rendered are simply what you get,
        // and Service\PollService::normalise() drops the blank ones
        // either way — this makes a long poll pleasant to type, it is not
        // where the rules live.
        var pollDetails = /** @type {HTMLElement|null} */ (form.querySelector('#groups-poll-details'));
        var pollOptions = form.querySelector('#groups-poll-options');

        /** @returns {HTMLInputElement[]} */
        function pollInputs() {
            return /** @type {HTMLInputElement[]} */ (
                Array.prototype.slice.call(form.querySelectorAll('[name="poll_options[]"]'))
            );
        }

        function pollMaxOptions() {
            var declared = pollDetails ? Number.parseInt(pollDetails.dataset.maxOptions || '', 10) : Number.NaN;

            // Number.isNaN rather than the global: they differ only for
            // non-numbers, and `declared` is a number either way here.
            return Number.isNaN(declared) ? 10 : declared;
        }

        /** @param {number} index */
        function buildPollRow(index) {
            var row = document.createElement('div');
            row.className = 'd-flex align-items-center gap-2 mb-1 groups-poll-option';
            var label = document.createElement('label');
            label.className = 'visually-hidden';
            label.setAttribute('for', 'poll-option-' + index);
            label.textContent = 'Choix ' + index;
            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-control';
            input.id = 'poll-option-' + index;
            input.name = 'poll_options[]';
            input.style.minHeight = '44px';
            input.placeholder = 'Choix ' + index + ' (facultatif)';
            var first = pollInputs()[0];
            if (first?.maxLength > 0) {
                input.maxLength = first.maxLength;
            }
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-outline-secondary d-flex align-items-center groups-poll-option-remove';
            remove.style.minHeight = '44px';
            remove.setAttribute('aria-label', 'Retirer le choix ' + index);
            remove.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';
            row.appendChild(label);
            row.appendChild(input);
            row.appendChild(remove);

            return row;
        }

        function syncPollOptions() {
            if (!pollOptions) {
                return;
            }

            var inputs = pollInputs();
            var max = pollMaxOptions();

            // Trailing empties, collapsed to one. Never touches a box
            // somebody is typing in: only the ones AFTER the last filled
            // one, and only past the first of them.
            var lastFilled = -1;
            inputs.forEach(function (input, index) {
                if (input.value.trim() !== '') {
                    lastFilled = index;
                }
            });

            // Never below the shape the server renders: two answer boxes
            // plus the one waiting at the end. A poll needs two answers,
            // and taking the spare away from an empty form would make the
            // control smaller the moment somebody cleared it.
            for (var i = inputs.length - 1; i > lastFilled + 1; i--) {
                if (inputs[i] !== document.activeElement && inputs.length > 3) {
                    var row = inputs[i].closest('.groups-poll-option');
                    if (row) {
                        row.remove();
                    }
                    inputs = pollInputs();
                }
            }

            // ...and one waiting at the end, unless the poll is already
            // as long as the server will accept.
            var current = pollInputs();
            var lastValue = current.length > 0 ? current.at(-1).value.trim() : '';
            if (lastValue !== '' && current.length < max) {
                pollOptions.appendChild(buildPollRow(current.length + 1));
            }

            // The remove buttons only make sense while there is something
            // to remove down to: three boxes — two answers and the spare —
            // is the floor.
            var rows = form.querySelectorAll('.groups-poll-option');
            rows.forEach(function (row) {
                var button = row.querySelector('.groups-poll-option-remove');
                if (button) {
                    /** @type {HTMLButtonElement} */ (button).disabled = rows.length <= 3;
                }
            });
        }

        if (pollOptions) {
            pollOptions.addEventListener('input', syncPollOptions);
            pollOptions.addEventListener('click', function (event) {
                var button = /** @type {HTMLElement} */ (event.target).closest('.groups-poll-option-remove');
                if (!button) {
                    return;
                }
                var row = button.closest('.groups-poll-option');
                if (row && form.querySelectorAll('.groups-poll-option').length > 3) {
                    row.remove();
                }
                syncPollOptions();
                refreshSubmitState();
            });
            syncPollOptions();
        }

        // --- Dynamic submit: greys out the composer while the post
        // publishes in the background (module spec: "no reload to
        // publish a post"), instead of the plain form POST + redirect
        // this degrades to on any failure below.
        // Every control of the composer, not only the text: the request
        // token stands for the form's exact content (issue #1896), so a
        // photo removed or a poll answer typed while a send is on its way
        // would turn the retry of a lost answer into a second message.
        // The ones already disabled before (a poll's remove buttons at
        // three rows) stay as they were.
        /** @type {HTMLElement[]} */
        var lockedControls = [];

        function setBusy(busy) {
            if (busy) {
                lockedControls = /** @type {HTMLElement[]} */ (
                    [...form.querySelectorAll('input, textarea, select, button')]
                ).filter(function (control) {
                    return !(/** @type {HTMLInputElement} */ (control).disabled);
                });
                lockedControls.forEach(function (control) {
                    /** @type {HTMLInputElement} */ (control).disabled = true;
                });
                previews.querySelectorAll('button').forEach(function (button) {
                    /** @type {HTMLButtonElement} */ (button).disabled = true;
                });
            } else {
                lockedControls.forEach(function (control) {
                    /** @type {HTMLInputElement} */ (control).disabled = false;
                });
                lockedControls = [];
                previews.querySelectorAll('button').forEach(function (button) {
                    /** @type {HTMLButtonElement} */ (button).disabled = false;
                });
            }
            textarea.disabled = busy;
            if (submitBtn) submitBtn.disabled = busy;
            form.classList.toggle('groups-composer-busy', busy);
            if (!busy) {
                // Back to whatever the composer's own contents justify —
                // never unconditionally enabled, or a failed submit would
                // leave an empty composer offering to publish nothing.
                refreshSubmitState();
            }
        }

        function showComposerError(message) {
            if (!errorBox) {
                return;
            }
            errorBox.textContent = message;
            errorBox.classList.remove('d-none');
        }

        function clearComposerError() {
            if (errorBox) {
                errorBox.textContent = '';
                errorBox.classList.add('d-none');
            }
            // A stale suggestion goes with the stale error: the next
            // refusal brings its own, or none.
            clearModerationSuggestion(form);
        }

        function resetComposer() {
            form.reset();
            // The poll's extra boxes are DOM this script added, so
            // form.reset() empties them without removing them: a second
            // poll would open on however many rows the first one grew to.
            // Back to the three the server renders, then the usual sync.
            var extraRows = Array.prototype.slice.call(form.querySelectorAll('.groups-poll-option')).slice(3);
            extraRows.forEach(function (row) { row.remove(); });
            // form.reset() restores every CONTROL's default value, and a
            // <details> is not one: without this the poll section stayed
            // open after publishing, showing a set of freshly emptied
            // boxes as if a second poll were expected.
            form.querySelectorAll('details[open]').forEach(function (section) {
                /** @type {HTMLDetailsElement} */ (section).open = false;
            });
            resetMedia();
            resetLinkPreview();
            clearComposerError();
            syncPollOptions();
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            clearComposerError();

            // Snapshotted BEFORE setBusy(true), and that order is the
            // whole point: a disabled control is excluded from a form's
            // data set by the HTML standard, so building this after
            // greying the composer out submitted every field EXCEPT the
            // message itself — the server then saw an empty body and
            // refused the post with "Un message ne peut pas être vide."
            // (or, for a post that also carried a photo, published it
            // with the text silently dropped).
            var payload = new FormData(form);
            attachRequestToken(form, payload);
            // At once, not on the typing debounce: the attempt has to be
            // in the cache before its answer can be lost.
            clearTimeout(draftSaveTimer);
            saveDraft();

            // The composer keeps everything it holds until the server has
            // answered — greyed out, so nothing new is typed into an
            // attempt already sent — and the message shows in the feed at
            // once meanwhile, to its author alone (issue #1896). A
            // refusal or a lost answer takes the provisional card away
            // and leaves the composer exactly as it was sent: the text,
            // the photos, the poll, ready to revise or to retry under the
            // same request token.
            setBusy(true);
            var feed = document.getElementById('groups-feed');
            var provisional = feed ? buildProvisionalItem('post', payload) : null;
            if (feed && provisional) {
                feed.prepend(provisional);
                refreshFeedEmptyState();
                // Where the real card will land, and for the same reason
                // as scrollToPost(): on a phone it is below the composer.
                centreInView(provisional);
            }

            void fetch(form.action, {
                method: 'POST',
                body: payload,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(readResult).then(function (result) {
                removeProvisionalItem(provisional);
                refreshFeedEmptyState();
                if (result.ok && result.data && typeof result.data.html === 'string') {
                    if (feed) {
                        // The post just published is the newest thing in
                        // the group — goes at the very top of the
                        // (non-pinned) stream, exactly where a refreshed
                        // page would put it.
                        feed.insertAdjacentHTML('afterbegin', result.data.html);
                        kickOffMediaPolling();
                        // …which also means the group is no longer empty.
                        refreshFeedEmptyState();
                        restoreReplyDrafts();
                        // And then bring it into view. On a phone the
                        // composer fills the screen, so a message
                        // published from it lands entirely below the
                        // fold: nothing visibly happens, and the honest
                        // reading of that is "did it send?". Centred
                        // rather than scrolled to the top, so the start
                        // of the message is never left under a sticky
                        // header.
                        scrollToPost(result.data.post_id);
                    }
                    resetComposer();
                    clearDraft();
                    forgetRequestToken(form);
                } else if (result.data && typeof result.data.error === 'string') {
                    // A refusal the server actually returned (moderation,
                    // rate limit, media ceiling, an empty draft slipping
                    // past the UI) — shown inline, draft left untouched so
                    // the member can revise and resend.
                    showComposerError(result.data.error === 'empty' ? 'Un message ne peut pas être vide.' : result.data.error);
                    // And when the moderation offered a rewording, the
                    // panel the reload path has always had.
                    showModerationSuggestion(form, textarea, result.data.suggestion);
                } else {
                    // Not the JSON this expects — the redirect a stale
                    // CSRF token gets, an error page. Said where the
                    // member is looking, with the draft left in place;
                    // never sent again behind their back (issue #1896).
                    showComposerError(failureMessage(result));
                }
            }).catch(function () {
                removeProvisionalItem(provisional);
                refreshFeedEmptyState();
                // A genuine network failure or lost connection: the
                // draft is already cached (the debounced save above), so
                // this only has to tell the member to retry, never to
                // reload — a reload here would be the one thing that
                // could actually lose what they typed if they are
                // offline. A retry is safe even if this one was in fact
                // published: it carries the same request token, and the
                // server answers with the message it already has.
                showComposerError('Connexion perdue : impossible de savoir si le message est parti. Il reste dans le formulaire ; réessayer ne le publiera pas deux fois.');
            }).finally(function () {
                setBusy(false);
            });
        });
    })();

    // members.html.twig's invite form: a search-as-you-type box in place
    // of the giant <select>'s dropdown. The <select> itself stays the
    // real form control throughout — this only ever sets its .value when
    // a search result is clicked — so the form still POSTs member_id
    // exactly as before, and nothing here changes what the server
    // validates. Without JS, or if it fails to load, the box stays
    // hidden and the plain dropdown (with its own "— Choisir —"
    // placeholder) works exactly as it always did.
    (function initInviteMemberSearch() {
        var input = /** @type {HTMLInputElement} */ (document.getElementById('invite-member-search'));
        var results = document.getElementById('invite-member-results');
        var select = /** @type {HTMLSelectElement} */ (document.getElementById('invite-member'));
        if (!input || !results || !select) {
            return;
        }

        input.classList.remove('d-none');
        results.classList.remove('d-none');
        select.classList.add('d-none');

        var searchTimer = null;

        function showResults(members) {
            results.innerHTML = '';
            members.forEach(function (member) {
                var item = document.createElement('li');
                item.className = 'list-group-item list-group-item-action';
                item.style.cursor = 'pointer';
                item.textContent = member.label;
                item.addEventListener('click', function () {
                    select.value = member.id;
                    input.value = member.label;
                    results.innerHTML = '';
                    results.classList.add('d-none');
                });
                results.appendChild(item);
            });
            results.classList.toggle('d-none', members.length === 0);
        }

        input.addEventListener('input', function () {
            clearTimeout(searchTimer);
            // Typing again after picking someone means that choice may no
            // longer match what's visible — clear it so a stray click on
            // "Inviter" cannot submit a stale member_id the text box no
            // longer names.
            select.value = '';

            var query = input.value.trim();
            if (query.length < 2) {
                results.innerHTML = '';
                results.classList.add('d-none');
                return;
            }

            searchTimer = setTimeout(function () {
                fetch(input.dataset.searchUrl + '?q=' + encodeURIComponent(query), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (response) {
                    return response.ok ? response.json() : [];
                }).then(showResults).catch(function () {
                    results.innerHTML = '';
                    results.classList.add('d-none');
                });
            }, 250);
        });

        // Closes the results list on an outside click without discarding
        // whatever choice was already made.
        document.addEventListener('click', function (event) {
            var target = /** @type {Node} */ (event.target);
            if (target !== input && !results.contains(target)) {
                results.classList.add('d-none');
            }
        });
    })();

    // The "@" autocomplete, shared by the composer and every reply box —
    // any field carrying data-mention-url (show.html.twig, partials/
    // post_card.html.twig).
    //
    // It only ever inserts PLAIN TEXT: picking a name types "@Marie
    // Dupont" into the field and nothing else. No hidden id travels with
    // the message, because the server resolves the names back out of the
    // stored body itself (Service\MentionService) — which is also why a
    // member with no JavaScript can mention somebody by simply typing
    // their name, and why this whole block is optional.
    (function () {
        // One menu for the whole page, positioned under whichever field
        // is being typed into. Appended to <body> rather than next to the
        // field: the composer and a reply box sit in very different
        // boxes, and an absolutely-positioned child would need each of
        // them to be a positioning context.
        var menu = null;
        var activeField = null;
        var activeStart = -1;
        var searchTimer = null;

        function closeMenu() {
            if (menu) {
                menu.classList.add('d-none');
            }
            activeField = null;
            activeStart = -1;
        }

        function ensureMenu() {
            // `isConnected`, not just "have we built one": a menu that has
            // been detached from the document can never be seen, and
            // re-using it would leave the autocomplete answering keystrokes
            // into nothing. Cheap, and it means the cache can never outlive
            // the node it points at.
            if (menu?.isConnected) {
                return menu;
            }
            if (menu) {
                document.body.appendChild(menu);

                return menu;
            }
            menu = document.createElement('ul');
            menu.id = 'groups-mention-menu';
            menu.className = 'list-group shadow-sm d-none';
            menu.style.position = 'absolute';
            menu.style.zIndex = '1080';
            menu.style.maxHeight = '15rem';
            menu.style.overflowY = 'auto';
            menu.setAttribute('role', 'listbox');
            document.body.appendChild(menu);

            return menu;
        }

        function placeMenu(field) {
            var rect = field.getBoundingClientRect();
            menu.style.left = (rect.left + window.scrollX) + 'px';
            menu.style.top = (rect.bottom + window.scrollY + 2) + 'px';
            menu.style.minWidth = rect.width + 'px';
        }

        // The "@…" being typed right before the caret, or null. Bounded to
        // two words so a message that merely contains an "@" somewhere
        // does not keep querying for the rest of the sentence.
        function tokenBeforeCaret(field) {
            var caret = field.selectionStart;
            if (typeof caret !== 'number') {
                return null;
            }
            var match = /@(\p{L}[\p{L}\-']*(?:\s\p{L}[\p{L}\-']*)?)?$/u.exec(field.value.slice(0, caret));
            if (!match) {
                return null;
            }

            return { start: caret - match[0].length, query: match[1] || '' };
        }

        function insertName(label) {
            if (!activeField || activeStart < 0) {
                return;
            }
            var caret = activeField.selectionStart;
            var before = activeField.value.slice(0, activeStart);
            var after = activeField.value.slice(caret);
            activeField.value = before + '@' + label + ' ' + after;
            var newCaret = (before + '@' + label + ' ').length;
            activeField.setSelectionRange(newCaret, newCaret);
            activeField.focus();
            // The composer caches drafts on its own input listener, so the
            // inserted name has to look like typing to it.
            activeField.dispatchEvent(new Event('input', { bubbles: true }));
            closeMenu();
        }

        function render(members) {
            if (members.length === 0) {
                closeMenu();
                return;
            }
            menu.innerHTML = '';
            members.forEach(function (member, index) {
                var item = document.createElement('li');
                item.className = 'list-group-item list-group-item-action groups-mention-option';
                item.style.cursor = 'pointer';
                item.style.minHeight = '44px';
                item.setAttribute('role', 'option');
                // Two different strings on purpose: the row SHOWS the
                // account and its memberships so two people can be told
                // apart, and INSERTS the account's name alone, which is
                // what MentionService::resolve() reads back out of the
                // stored body. `mention` is absent from nothing the
                // server sends today; the fallback is for a cached page
                // served by an older one.
                item.dataset.label = member.mention || member.label;
                item.textContent = member.label;
                if (index === 0) {
                    item.classList.add('active');
                }
                menu.appendChild(item);
            });
            menu.classList.remove('d-none');
        }

        function highlighted() {
            return menu && !menu.classList.contains('d-none')
                ? /** @type {HTMLElement} */ (menu.querySelector('.groups-mention-option.active'))
                : null;
        }

        function move(step) {
            var current = highlighted();
            if (!current) {
                return;
            }
            var options = Array.prototype.slice.call(menu.querySelectorAll('.groups-mention-option'));
            var next = options[(options.indexOf(current) + step + options.length) % options.length];
            current.classList.remove('active');
            next.classList.add('active');
        }

        document.addEventListener('input', function (event) {
            var field = /** @type {HTMLInputElement|HTMLTextAreaElement} */ (
                /** @type {HTMLElement} */ (event.target).closest('[data-mention-url]')
            );
            if (!field) {
                return;
            }

            clearTimeout(searchTimer);
            var token = tokenBeforeCaret(field);
            // Two letters before querying, same floor as the invite box:
            // "@" alone in a group of forty is not a search.
            if (!token || token.query.length < 2) {
                closeMenu();
                return;
            }

            activeField = field;
            activeStart = token.start;
            searchTimer = setTimeout(function () {
                fetch(field.dataset.mentionUrl + '?q=' + encodeURIComponent(token.query), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (response) {
                    return response.ok ? response.json() : [];
                }).then(function (members) {
                    if (activeField !== field) {
                        return;
                    }
                    ensureMenu();
                    placeMenu(field);
                    render(members);
                }).catch(closeMenu);
            }, 250);
        });

        // Enter would submit a reply box and Tab would leave the field, so
        // both are intercepted while the menu is open — and only then.
        document.addEventListener('keydown', function (event) {
            var option = highlighted();
            if (!option || !activeField) {
                return;
            }

            if (event.key === 'Escape') {
                closeMenu();
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                move(event.key === 'ArrowDown' ? 1 : -1);
                return;
            }
            if (event.key === 'Enter' || event.key === 'Tab') {
                event.preventDefault();
                insertName(option.dataset.label);
            }
        });

        document.addEventListener('click', function (event) {
            var target = /** @type {HTMLElement} */ (event.target);
            var option = /** @type {HTMLElement} */ (target.closest('.groups-mention-option'));
            if (option) {
                event.preventDefault();
                insertName(option.dataset.label);
                return;
            }
            if (menu && !menu.contains(target)) {
                closeMenu();
            }
        });
    })();

    // Polls for a photo/video still being resized in the background so
    // the real thumbnail appears in place the moment it is ready, with no
    // page reload. Every 'pending'/'processing' media cell already
    // carries data-media-id/data-status (partials/post_media_grid.html.twig,
    // partials/reply_card.html.twig); without this script they stay
    // spinners until the next full page load, exactly as before this
    // existed. A plain function (not its own IIFE, unlike the blocks
    // above) so kickOffMediaPolling() can be called again after "Charger
    // plus"/"Voir plus de réponses" insert content that might itself
    // carry a still-pending photo.
    var mediaPollTimer = null;
    var mediaPollAttempt = 0;
    var MEDIA_POLL_DELAYS_MS = [2000, 2000, 3000, 5000, 5000, 10000, 10000, 10000, 10000, 10000, 10000, 10000];

    function pendingMediaIds() {
        return Array.from(document.querySelectorAll(
            '[data-media-id][data-status="pending"], [data-media-id][data-status="processing"]'
        )).map(function (el) { return /** @type {HTMLElement} */ (el).dataset.mediaId; });
    }

    /**
     * Fill a media cell that has just finished processing, from DATA.
     *
     * This used to be `cell.innerHTML = item.html`, with the server
     * sending the rendered `media_thumb.html.twig`. Nothing user-supplied
     * ever travelled through it — that partial holds an integer id and an
     * enum — but an innerHTML sink fed by a fetch response is a DOM-XSS
     * sink regardless of what flows through it today, and it would have
     * become a real one the first time somebody put a caption in that
     * template. The server now sends {id, status, media_type} and nothing
     * here ever parses HTML.
     *
     * Deliberately mirrors media_thumb.html.twig's `done`/`failed`
     * branches, which stay the source for the FIRST render — the two are
     * only ever seen one after the other on the same cell, so a
     * divergence would show up immediately as a thumbnail that changes
     * appearance the moment it loads.
     *
     * @param {HTMLElement} cell
     * @param {{id: number|string, status: string, media_type?: string}} item
     */
    function renderResolvedMedia(cell, item) {
        cell.textContent = '';

        if (item.status === 'failed') {
            var failed = document.createElement('span');
            failed.className = 'd-flex align-items-center justify-content-center h-100 text-danger';
            failed.title = 'Échec du traitement de ce média';
            var warning = document.createElement('i');
            warning.className = 'bi bi-exclamation-triangle';
            warning.setAttribute('aria-hidden', 'true');
            failed.appendChild(warning);
            cell.appendChild(failed);

            return;
        }

        var image = document.createElement('img');
        // The same rendition media_thumb.html.twig picks, and for the same
        // reason (issue #330): the 300px thumbnail is too small for a cell
        // that fills a phone's width on a screen with 2 to 3 physical
        // pixels per CSS pixel. A video keeps its poster — its 'medium' is
        // an MP4, and the poster is already the video's own resolution.
        //
        // Built from the id the server just sent back, never from a URL
        // it sent: a path this file assembles cannot be pointed elsewhere.
        image.src = '/gallery/media/' + encodeURIComponent(String(item.id))
            + (item.media_type === 'video' ? '/thumb' : '/medium');
        image.alt = '';
        image.className = 'w-100 h-100';
        image.style.objectFit = 'cover';
        image.loading = 'lazy';
        cell.appendChild(image);

        if (item.media_type === 'video') {
            var badge = document.createElement('span');
            badge.className = 'position-absolute top-50 start-50 translate-middle text-white';
            badge.style.fontSize = '1.75rem';
            badge.style.textShadow = '0 0 6px rgba(0,0,0,.6)';
            var play = document.createElement('i');
            play.className = 'bi bi-play-circle-fill';
            play.setAttribute('aria-hidden', 'true');
            badge.appendChild(play);
            cell.appendChild(badge);
        }
    }

    function pollMediaStatus() {
        var feed = document.getElementById('groups-feed');
        var ids = pendingMediaIds();
        if (!feed || ids.length === 0) {
            mediaPollTimer = null;
            return;
        }

        void fetch('/groups/' + feed.dataset.groupId + '/media-status?ids=' + ids.join(','), {
            headers: { 'X-Requested-With': 'fetch' }
        }).then(function (response) {
            return response.ok ? response.json() : [];
        }).then(function (items) {
            items.forEach(function (item) {
                if (item.status === 'pending' || item.status === 'processing') {
                    return;
                }
                var cell = /** @type {HTMLElement} */ (document.querySelector('[data-media-id="' + item.id + '"]'));
                if (cell) {
                    cell.dataset.status = item.status;
                    renderResolvedMedia(cell, item);
                }
            });
        }).catch(function () {
            // A dropped request just gets retried on the next backoff
            // step below — the spinner it left behind is still accurate.
        }).finally(function () {
            scheduleNextMediaPoll();
        });
    }

    function scheduleNextMediaPoll() {
        if (pendingMediaIds().length === 0 || mediaPollAttempt >= MEDIA_POLL_DELAYS_MS.length) {
            mediaPollTimer = null;
            return;
        }
        var delay = MEDIA_POLL_DELAYS_MS[mediaPollAttempt];
        mediaPollAttempt += 1;
        mediaPollTimer = setTimeout(pollMediaStatus, delay);
    }

    function kickOffMediaPolling() {
        if (mediaPollTimer !== null || pendingMediaIds().length === 0) {
            return;
        }
        mediaPollAttempt = 0;
        scheduleNextMediaPoll();
    }

    kickOffMediaPolling();
    restoreReplyDrafts();

    // Tells components.css that the reaction picker may be folded away on
    // a phone, because there is now something able to unfold it again.
    // Set here rather than written into the template: a page whose
    // JavaScript failed to load must keep the picker visible, and the only
    // honest proof that this file is running is this file running.
    document.documentElement.classList.add('groups-js');

    // A collapsed conversation, opened for the two cases where the reader
    // has already said they want it.
    (function initThreads() {
        // 1. A deep link. Every notification about a group points at
        // /groups/{id}/posts/{postId}, which redirects to the feed
        // anchored on #post-{postId} (Controller\GroupController::post()).
        // For a "somebody answered you" notification the answer is inside
        // the fold, so landing on a closed thread would show the reader
        // the message they already knew about and nothing else.
        var anchored = /^#post-\d+$/.test(window.location.hash)
            ? /** @type {HTMLDetailsElement} */ (
                document.getElementById('post-thread-' + window.location.hash.slice('#post-'.length))
            )
            : null;
        if (anchored) {
            anchored.open = true;
            // The anchor was resolved by the browser before this ran, so
            // the page is scrolled to where the card USED to end. Bring it
            // back into view now that it is taller.
            anchored.scrollIntoView({ block: 'nearest' });
        }

        // 2. Opening a thread that has no comments at all. The summary
        // reads "Commenter" in that case, so there is nothing to read and
        // exactly one thing the reader can have meant. A thread that does
        // have comments is left alone: focusing its input would scroll
        // past them and, on a phone, raise the keyboard over what the
        // reader opened it to see.
        document.addEventListener('toggle', function (event) {
            var thread = /** @type {HTMLDetailsElement} */ (event.target);
            if (!thread.classList?.contains('groups-thread') || !thread.open) {
                return;
            }
            var count = /** @type {HTMLElement} */ (thread.querySelector('.groups-thread-count'));
            if (!count || (Number.parseInt(count.dataset.count, 10) || 0) > 0) {
                return;
            }
            /** @type {HTMLInputElement} */ (
                thread.querySelector('.groups-reply-form input[name="body"]')
            )?.focus();
        }, true);
    })();

    // Delete/reply/react all still post and redirect with no JS at all —
    // every branch below only upgrades that same POST to a fetch() so the
    // page never reloads, each falling back to the real form submit on
    // anything its own JSON path does not recognise (a stale CSRF token,
    // an unexpected response).
    // "Supprimer", on a post or on a reply. The confirmation itself is
    // base.html.twig's, site-wide, and has already been answered by the
    // time this runs — see the delegated submit listener below for why
    // that ordering holds. This only decides what a confirmed deletion
    // does: remove the item where it stands instead of reloading.
    // --- A not-yet-sent COMMENT, cached in this browser and nowhere else.
    //
    // The message composer has kept a local draft since the module
    // shipped, for the case that actually happens: a lost connection or a
    // refused submit, after which retyping everything is the real cost. A
    // comment is shorter but exactly as annoying to lose, and its box
    // sits inside a collapsed thread — close it by accident and, without
    // this, the text was gone.
    //
    // Text only, same as the composer's: an attached image cannot
    // round-trip through JSON, and re-picking one is not what makes a
    // retry painful. Stored per (group, post), read from the form's own
    // data-* attributes; the TTL is the composer's own setting, since it
    // is the same "how long is a draft still worth restoring" question
    // (Modules\Groups: groups_draft_ttl_minutes).
    /**
     * The prefix is spelled here rather than kept in a `var` above:
     * restoreReplyDrafts() runs during this file's own evaluation, before
     * any `var` further down has been ASSIGNED (only its declaration is
     * hoisted), so a constant declared below would have been `undefined`
     * at exactly the moment the first restore needs it — which is how
     * every key came out as "undefined1-9" the first time this was
     * written.
     *
     * @param {HTMLFormElement} form
     * @return {string|null} null when the form does not identify itself,
     *         which is the signal to cache nothing rather than to invent a
     *         key two different posts could share.
     */
    function replyDraftKey(form) {
        var groupId = form.dataset.groupId;
        var postId = form.dataset.postId;

        return groupId && postId ? 'groups-reply-draft-' + groupId + '-' + postId : null;
    }

    function replyDraftTtlMinutes() {
        var composer = /** @type {HTMLFormElement} */ (document.getElementById('groups-post-form'));

        return (composer && Number.parseInt(composer.dataset.draftTtlMinutes, 10)) || 60;
    }

    /**
     * @param {HTMLFormElement} form
     */
    function saveReplyDraft(form) {
        var key = replyDraftKey(form);
        var input = /** @type {HTMLInputElement} */ (form.querySelector('input[name="body"]'));
        if (!key || !input) {
            return;
        }
        // Same functional-storage gate as the composer's own draft above.
        if (!hasFunctionalConsent()) {
            clearReplyDraft(form);
            return;
        }
        try {
            if (input.value.trim() === '') {
                localStorage.removeItem(key);
            } else {
                localStorage.setItem(
                    key,
                    JSON.stringify({ body: input.value, savedAt: Date.now(), ...savedRequestToken(form) })
                );
            }
        } catch (e) {
            // Storage full, disabled, or private browsing — the draft is
            // simply not cached; nothing else here depends on it.
        }
    }

    /**
     * @param {HTMLFormElement} form
     */
    function clearReplyDraft(form) {
        var key = replyDraftKey(form);
        if (!key) {
            return;
        }
        try {
            localStorage.removeItem(key);
        } catch (e) {
            // Same as above.
        }
    }

    // Called on load and again after anything inserts reply boxes ("Charger
    // plus", "Voir plus de réponses", a freshly published message). Never
    // overwrites a box that already has something in it: the server's own
    // rejected_draft (partials/post_card.html.twig) is more specific than
    // a merely locally-cached one, exactly as in the message composer.
    function restoreReplyDrafts() {
        var allowed = hasFunctionalConsent();

        document.querySelectorAll('.groups-reply-form').forEach(function (element) {
            var form = /** @type {HTMLFormElement} */ (element);
            // Consent gates the read, and the read clears what it may not
            // use — same rule as the composer's own draft.
            if (!allowed) {
                clearReplyDraft(form);
                return;
            }
            var key = replyDraftKey(form);
            var input = /** @type {HTMLInputElement} */ (form.querySelector('input[name="body"]'));
            if (!key || input?.value.trim() !== '') {
                return;
            }

            var raw;
            try {
                raw = localStorage.getItem(key);
            } catch (e) {
                return;
            }
            if (!raw) {
                return;
            }

            var draft;
            try {
                draft = JSON.parse(raw);
            } catch (e) {
                clearReplyDraft(form);
                return;
            }
            if ((Date.now() - draft.savedAt) / 60000 > replyDraftTtlMinutes()) {
                clearReplyDraft(form);
                return;
            }

            input.value = draft.body;
            restoreRequestToken(form, draft);
            // A thread with something waiting to be sent in it is opened,
            // for the same reason one with a new comment is: a draft
            // nobody is shown is a draft nobody finishes.
            var thread = /** @type {HTMLDetailsElement} */ (form.closest('.groups-thread'));
            if (thread) {
                thread.open = true;
            }
        });
    }

    var replyDraftTimers = new WeakMap();

    // Delegated, because reply boxes arrive with content inserted long
    // after load — the same reason every other handler in this file is.
    document.addEventListener('input', function (event) {
        var input = /** @type {HTMLInputElement} */ (
            /** @type {HTMLElement} */ (event.target).closest('.groups-reply-form input[name="body"]')
        );
        if (!input) {
            return;
        }
        var form = /** @type {HTMLFormElement} */ (input.closest('.groups-reply-form'));
        clearTimeout(replyDraftTimers.get(form));
        replyDraftTimers.set(form, setTimeout(function () { saveReplyDraft(form); }, 500));
    });

    // "Aucun message dans ce groupe pour le moment." — shown exactly while
    // the group really is empty, as messages come and go without a reload.
    // The line is rendered by show.html.twig and only toggled here, so the
    // sentence lives in one place; every post card carries an id starting
    // "post-", which is what counts as a message whether it sits in the
    // stream or in the pinned block above it.
    function refreshFeedEmptyState() {
        var line = document.getElementById('groups-feed-empty');
        if (line) {
            // A message waiting on its deletion is gone as far as the
            // reader is concerned (submitDeleteInPlace()).
            // One on its way counts: it is on screen (buildProvisionalItem()).
            var shown = document.querySelectorAll(
                'article[id^="post-"]:not(.groups-pending-delete), article.groups-provisional-post'
            ).length;
            line.classList.toggle('d-none', shown > 0);
        }
    }

    /**
     * Brings a just-published message into view, centred.
     *
     * The card is inserted at the top of the feed, which on a phone is
     * below a composer tall enough to fill the screen — so publishing
     * looked like nothing happening at all. The anchor is the one the
     * card already carries (`#post-{id}`), the same one a notification's
     * deep link uses, so the two can never point at different things.
     *
     * Silent about everything it cannot do: no id (an older server
     * response), no such card, or a browser with no scrollIntoView
     * options support — the message is published either way, and this is
     * only where the eye lands.
     *
     * @param {number|string|undefined} postId
     */
    function scrollToPost(postId) {
        if (!postId) {
            return;
        }
        centreInView(document.getElementById('post-' + postId));
    }

    /**
     * @param {Element|null} card
     */
    function centreInView(card) {
        if (!card || typeof card.scrollIntoView !== 'function') {
            return;
        }

        // Honouring "less movement" the same way the reaction picker's
        // own animation does (components.css): the same landing place,
        // without the travel.
        var reduced = typeof window.matchMedia === 'function'
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        card.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
    }

    // A message's collapsed conversation (partials/post_card.html.twig's
    // <details>): keeping the "3 commentaires" line honest as comments are
    // added and removed without a reload. The number lives in data-count
    // and the sentence is rewritten from it, so the plural can never drift
    // from the figure beside it.
    //
    // The wording is duplicated from the template on purpose, and it is
    // the same trade the media counter already makes: the alternative is a
    // round trip to the server for three words.
    /**
     * @param {HTMLElement|null} anyElementInsideTheThread
     * @param {number} delta
     */
    function adjustThreadCount(anyElementInsideTheThread, delta) {
        var thread = /** @type {HTMLDetailsElement} */ (
            anyElementInsideTheThread ? anyElementInsideTheThread.closest('.groups-thread') : null
        );
        if (!thread) {
            return;
        }
        var label = /** @type {HTMLElement} */ (thread.querySelector('.groups-thread-count'));
        if (!label) {
            return;
        }

        var count = Math.max(0, (Number.parseInt(label.dataset.count, 10) || 0) + delta);
        label.dataset.count = String(count);
        if (count === 0) {
            label.textContent = 'Commenter';
        } else if (count === 1) {
            label.textContent = '1 commentaire';
        } else {
            label.textContent = count + ' commentaires';
        }
    }

    /**
     * A reply's own delete/report/restore form lives inside its
     * `.groups-reply` bubble; a post's does not — so this is "which of
     * the two am I" for all three, in one place rather than resolved
     * (and passed down) by whichever code matched the form in the first
     * place.
     *
     * @param {HTMLFormElement} form
     * @returns {string}
     */
    function replyOrPostSelector(form) {
        return form.closest('.groups-reply') ? '.groups-reply' : 'article';
    }

    /**
     * A deletion, already confirmed by the member (base.html.twig's
     * data-confirm), takes the item off at once (issue #1896): hidden
     * rather than removed, and the thread's count or the feed's "no
     * message" line updated with it, so a refusal or a lost answer can
     * put everything back exactly as it was. Only the server's
     * `{deleted: true}` removes it for good — never merely a 2xx: the
     * redirect a stale CSRF token gets is a 200 once fetch() has
     * followed it.
     *
     * @param {HTMLFormElement} form
     */
    function submitDeleteInPlace(form) {
        var removeSelector = replyOrPostSelector(form);
        var isReply = removeSelector === '.groups-reply';
        var container = form.closest(removeSelector);
        // Resolved BEFORE the fetch: once the card is gone, the form is
        // detached and can no longer find the thread it was in.
        var thread = /** @type {HTMLElement} */ (form.closest('.groups-thread'));
        var payload = new FormData(form);

        // Only a reply changes a thread's count — deleting the post takes
        // the whole thread with it, and may empty the group.
        /** @param {number} delta */
        function countAs(delta) {
            if (isReply) {
                adjustThreadCount(thread, delta);
            } else {
                refreshFeedEmptyState();
            }
        }

        // The card on screen when the answer comes: an edit answered in
        // the meantime swaps a reply's whole card, and carries the marker
        // over (confirmEdit()).
        var key = String(++pendingDeleteCount);
        function live() {
            return document.querySelector('[data-pending-delete="' + key + '"]') ?? container;
        }

        function restore() {
            var item = live();
            item?.classList.remove('groups-pending-delete');
            item?.removeAttribute('aria-hidden');
            if (item instanceof HTMLElement) {
                delete item.dataset.pendingDelete;
            }
            countAs(1);
        }

        markPendingDelete(container, key);
        countAs(-1);

        void fetch(form.action, {
            method: 'POST',
            body: payload,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(readResult).then(function (result) {
            if (result.ok && result.data?.deleted === true) {
                live()?.remove();
                countAs(0);
                return;
            }
            restore();
            showFailure(result);
        }).catch(function () {
            restore();
            showFailure(null);
        });
    }

    var pendingDeleteCount = 0;

    /**
     * @param {Element|null} item
     * @param {string} key
     */
    function markPendingDelete(item, key) {
        if (!(item instanceof HTMLElement)) {
            return;
        }
        item.classList.add('groups-pending-delete');
        item.setAttribute('aria-hidden', 'true');
        item.dataset.pendingDelete = key;
    }

    // In-flight inline edits, one queue per item (keyed by the edit
    // form's action): what the server last confirmed, how many requests
    // are still to answer, and the text the member asked for last.
    /** @type {Map<string, EditQueue>} */
    var editQueues = new Map();

    /**
     * @typedef {object} EditQueue
     * @property {Node|null} confirmed the body as the server last rendered it
     * @property {Promise<void>} chain
     * @property {number} pending
     * @property {string} latest
     */

    /**
     * What an edit's answer replaces: a post's own <p> body, so the reply
     * thread expanded underneath survives the edit; a reply's whole card,
     * which has no thread of its own (and carries the edit form itself,
     * so closing it is implicit in the swap). Looked up afresh each time:
     * an earlier answer may have replaced it.
     *
     * @param {string} prefix 'post' or 'reply'
     * @param {string} id
     * @returns {Element|null}
     */
    function editTarget(prefix, id) {
        if (prefix === 'post') {
            return document.getElementById('post-body-' + id);
        }
        return document.getElementById('reply-edit-' + id)?.closest('.groups-reply')
            ?? document.getElementById('reply-body-' + id)?.closest('.groups-reply')
            ?? null;
    }

    /**
     * @param {string} prefix
     * @returns {string}
     */
    function editItemSelector(prefix) {
        return prefix === 'post' ? 'article' : '.groups-reply';
    }

    /**
     * The new text, shown at once in place of the old (issue #1896) — as
     * plain text, set with textContent: the server's rendering (links,
     * mentions) replaces it once it answers. The item is marked busy and
     * says « Enregistrement en cours », and the form closes the way a
     * successful edit closes it — always, whatever the text. A text left
     * empty (a reply that keeps only its photo) empties the body; a reply
     * that had none gets one when a newer edit gives it text again.
     *
     * @param {string} prefix
     * @param {string} id
     * @param {string} text
     */
    function showProvisionalEdit(prefix, id, text) {
        toggleEditForm(prefix, id, false);
        var body = document.getElementById(prefix + '-body-' + id) ?? createReplyBody(prefix, id, text);
        var anchor = body ?? document.getElementById(prefix + '-edit-' + id);
        if (!anchor) {
            return;
        }
        if (body) {
            body.textContent = text.trim() === '' ? '' : text;
            body.classList.add('groups-provisional-text');
        }
        anchor.closest(editItemSelector(prefix))?.setAttribute('aria-busy', 'true');
        if (!document.getElementById(prefix + '-pending-' + id)) {
            var status = document.createElement('small');
            status.id = prefix + '-pending-' + id;
            status.className = 'd-block text-body-secondary groups-pending-status';
            status.setAttribute('role', 'status');
            status.textContent = 'Enregistrement en cours…';
            if (body) {
                body.after(status);
            } else {
                anchor.before(status);
            }
        }
    }

    /**
     * The body a reply with only a photo did not have, for a pending edit
     * that gives it text — placed where the server renders it, above the
     * photo.
     *
     * @param {string} prefix
     * @param {string} id
     * @param {string} text
     * @returns {HTMLElement|null}
     */
    function createReplyBody(prefix, id, text) {
        var card = prefix === 'reply' ? document.getElementById('reply-edit-' + id)?.closest('.groups-reply') : null;
        var bubble = card?.querySelector('.groups-reply-bubble');
        if (!bubble || text.trim() === '') {
            return null;
        }
        var body = document.createElement('p');
        body.id = 'reply-body-' + id;
        body.className = 'mb-0 groups-post-body';
        var image = bubble.querySelector('.groups-reply-image-link');
        if (image) {
            image.before(body);
        } else {
            bubble.append(body);
        }
        return body;
    }

    /**
     * @param {string} prefix
     * @param {string} id
     */
    function clearProvisionalEdit(prefix, id) {
        var status = document.getElementById(prefix + '-pending-' + id);
        status?.closest(editItemSelector(prefix))?.removeAttribute('aria-busy');
        status?.remove();
        var body = document.getElementById(prefix + '-body-' + id);
        body?.classList.remove('groups-provisional-text');
        body?.closest(editItemSelector(prefix))?.removeAttribute('aria-busy');
    }

    /**
     * An inline edit, shown at once and sent in the background (issue
     * #1896). Edits of one item go out one at a time, in order; each
     * answer is swapped in as it comes — an edit SETS the text, so the
     * newest one answered is the truth — and while a newer one is still
     * on its way, its text is drawn again over the older answer. A
     * failure of the last one puts back what the server last confirmed
     * and reopens the form with the member's text in it, so they can
     * revise and resend; resending an edit is safe, whatever happened
     * the first time.
     *
     * @param {HTMLFormElement} form
     * @param {string} prefix 'post' or 'reply'
     * @param {string} id
     */
    function submitInlineEdit(form, prefix, id) {
        if (!editTarget(prefix, id)) {
            // Nothing on the page to swap: the plain form does the whole
            // job, as it does without JavaScript. Nothing was sent yet.
            form.submit();
            return;
        }
        var payload = new FormData(form);
        var text = formText(payload, 'body');
        var action = form.action;
        var key = form.getAttribute('action') || action;
        var queue = editQueues.get(key);
        if (!queue) {
            var body = document.getElementById(prefix + '-body-' + id);
            queue = { confirmed: body ? body.cloneNode(true) : null, chain: Promise.resolve(), pending: 0, latest: '' };
            editQueues.set(key, queue);
        }
        var entry = queue;
        entry.pending++;
        entry.latest = text;
        showProvisionalEdit(prefix, id, text);

        entry.chain = entry.chain.then(function () {
            return fetch(action, {
                method: 'POST',
                body: payload,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
        }).then(readResult).then(function (result) {
            if (result.ok && result.data && typeof result.data.html === 'string') {
                confirmEdit(prefix, id, entry, result.data.html);
            } else {
                failEdit(prefix, id, entry, text, result);
            }
        }).catch(function () {
            failEdit(prefix, id, entry, text, null);
        }).finally(function () {
            entry.pending--;
            if (entry.pending === 0 && editQueues.get(key) === entry) {
                editQueues.delete(key);
            }
        });
    }

    /**
     * @param {string} prefix
     * @param {string} id
     * @param {EditQueue} entry
     * @param {string} html
     */
    function confirmEdit(prefix, id, entry, html) {
        clearProvisionalEdit(prefix, id);
        var target = editTarget(prefix, id);
        // A reply whose deletion is on its way stays hidden under the card
        // that replaces it, and that deletion still finds it.
        var pendingDelete = target instanceof HTMLElement ? target.dataset.pendingDelete : undefined;
        if (target) {
            target.outerHTML = html;
        }
        if (pendingDelete) {
            markPendingDelete(editTarget(prefix, id), pendingDelete);
        }
        var body = document.getElementById(prefix + '-body-' + id);
        entry.confirmed = body ? body.cloneNode(true) : null;
        kickOffMediaPolling();
        if (entry.pending > 1) {
            showProvisionalEdit(prefix, id, entry.latest);
        }
    }

    /**
     * @param {string} prefix
     * @param {string} id
     * @param {EditQueue} entry
     * @param {string} text the text this request carried
     * @param {{ok: boolean, data: any, redirected: boolean}|null} result
     */
    function failEdit(prefix, id, entry, text, result) {
        // A newer edit is still on its way: it decides what shows.
        if (entry.pending === 1) {
            clearProvisionalEdit(prefix, id);
            var body = document.getElementById(prefix + '-body-' + id);
            if (body && entry.confirmed) {
                body.replaceWith(entry.confirmed.cloneNode(true));
            } else {
                // A body only this page drew (a photo-only reply).
                body?.remove();
            }
            var field = /** @type {HTMLTextAreaElement|null} */ (
                document.getElementById(prefix + '-edit-body-' + id)
            );
            if (field) {
                field.value = text;
            }
            toggleEditForm(prefix, id, true);
        }
        // A refusal the server returned (the moderation layer, most
        // often), or no usable answer at all.
        showFailure(result);
    }

    // "Signaler", on a message or on a reply — its data-confirm answered
    // by base.html.twig, like every other one. Reporting used to reload the
    // whole group to show one line of reassurance; the line now appears
    // next to the item that was reported, which is also where the reader
    // is looking.
    //
    // The confirmation is whatever the server sends and nothing else, and
    // the entry is taken out of the menu afterwards: a second report by
    // the same member is refused by the UNIQUE index anyway, and offering
    // it again would invite the reporter to read something into the fact
    // that nothing visibly happened.
    /**
     * @param {HTMLFormElement} form
     */
    function submitReportInPlace(form) {
        var item = form.closest(replyOrPostSelector(form));
        var entry = form.closest('li');
        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(readResult).then(function (result) {
            if (!result.ok || result.data?.reported !== true) {
                showFailure(result);
                return;
            }
            var note = /** @type {HTMLElement} */ (
                item ? item.querySelector('.groups-report-confirmation') : null
            );
            if (note) {
                note.textContent = result.data.message || '';
                note.classList.remove('d-none');
            }
            if (entry) {
                entry.remove();
            }
        }).catch(function () {
            showFailure(null);
        });
    }

    // "Rétablir", the moderator's answer to an auto-hidden item. Nothing
    // about the item itself changes — a restored message is the message
    // as it already reads underneath its own warning — so the warning and
    // the dimming simply come off where it stands, with no fragment to
    // fetch and no reload.
    /**
     * @param {HTMLFormElement} form
     */
    function submitRestoreInPlace(form) {
        var item = /** @type {HTMLElement} */ (form.closest(replyOrPostSelector(form)));
        var banner = form.closest('.groups-hidden-banner');
        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(readResult).then(function (result) {
            if (result.ok && result.data?.restored === true) {
                if (banner) {
                    banner.remove();
                }
                if (item) {
                    item.classList.remove('groups-post-hidden');
                    // A reply dims its bubble rather than its own wrapper.
                    item.querySelectorAll('.groups-post-hidden').forEach(function (dimmed) {
                        dimmed.classList.remove('groups-post-hidden');
                    });
                }
            } else {
                // A moderator trying to restore their own reported content
                // — the one refusal this endpoint has, and one the member
                // has to actually read — or no usable answer at all.
                showFailure(result);
            }
        }).catch(function () {
            showFailure(null);
        });
    }

    // The AI moderation's proposed rewording, shown where the refusal
    // happened. The server sends it alongside the refusal itself
    // (PostController::refuse() / ReplyController's JSON shape:
    // {error, type, suggestion}), and the no-JS path already renders it
    // as a panel above the composer (show.html.twig's rejected_draft
    // block, Support\RejectedDraft) — this is the same panel, same
    // classes, built for the fetch() path that never reloads. The
    // suggestion is a remote model's output over a minor's own words:
    // textContent throughout, never innerHTML, exactly like the link
    // preview's og: fields above.
    /**
     * @param {HTMLFormElement} form the composer or reply form the refusal answered
     * @param {HTMLTextAreaElement|HTMLInputElement} field where "Reprendre cette formulation" writes the suggestion
     * @param {*} suggestion the server's `suggestion` value — ignored unless a non-empty string
     */
    function showModerationSuggestion(form, field, suggestion) {
        clearModerationSuggestion(form);
        if (!field || typeof suggestion !== 'string' || suggestion === '') {
            return;
        }

        var panel = document.createElement('div');
        panel.className = 'alert alert-warning mt-2 mb-0 groups-moderation-suggestion';
        panel.setAttribute('role', 'alert');

        var intro = document.createElement('p');
        intro.className = 'mb-1 small';
        intro.textContent = 'Voici une reformulation possible, que vous pouvez reprendre telle quelle :';
        panel.appendChild(intro);

        var text = document.createElement('p');
        text.className = 'mb-2 fst-italic groups-rejected-suggestion';
        text.textContent = suggestion;
        panel.appendChild(text);

        var take = document.createElement('button');
        // type="button": the panel lives inside the form, and this
        // button must never re-submit the refused text it replaces.
        take.type = 'button';
        take.className = 'btn btn-sm btn-outline-secondary groups-suggestion-take';
        take.textContent = 'Reprendre cette formulation';
        take.addEventListener('click', function () {
            field.value = suggestion;
            // The same event typing would fire, so the submit button's
            // enabled state and the draft cache follow the new text.
            field.dispatchEvent(new Event('input', { bubbles: true }));
            panel.remove();
            field.focus();
        });
        panel.appendChild(take);

        // Right under the form's own error line when it has one (the
        // refusal the panel answers is printed there), at the end of the
        // form otherwise.
        var anchor = form.querySelector('#groups-post-error, .groups-reply-error');
        if (anchor) {
            anchor.after(panel);
        } else {
            form.appendChild(panel);
        }
    }

    /**
     * @param {HTMLFormElement} form
     */
    function clearModerationSuggestion(form) {
        var panel = form.querySelector('.groups-moderation-suggestion');
        if (panel) {
            panel.remove();
        }
    }

    // Replying to a post still posts and redirects with no JS at all —
    // this upgrades it to a fetch() exactly like a reaction's own form
    // (see mutateOptimistically()), appending the new reply under the
    // post instead of reloading. Same X-Requested-With signal, same
    // fallback to a real form submit on anything the JSON path does not
    // recognise.
    /**
     * @param {HTMLFormElement} form
     */
    function submitReplyInPlace(form) {
        var repliesContainer = form.closest('article')?.querySelector('.groups-replies');
        var replyError = form.querySelector('.groups-reply-error');
        var replySubmitBtn = /** @type {HTMLButtonElement} */ (form.querySelector('button[type="submit"]'));
        if (replyError) {
            replyError.textContent = '';
            replyError.classList.add('d-none');
        }
        clearModerationSuggestion(form);
        // Snapshotted before anything in the form is disabled, for the
        // same reason the composer's own submit does it in that order: a
        // disabled control contributes nothing to a form's data set (see
        // initComposer()'s submit handler).
        var replyPayload = new FormData(form);
        attachRequestToken(form, replyPayload);
        clearTimeout(replyDraftTimers.get(form));
        saveReplyDraft(form);
        // Shown at once to its author, the box keeping what was sent
        // until the server answers (issue #1896) — read-only meanwhile,
        // so nothing typed after the send can be lost when the box is
        // emptied on success. A refusal or a lost answer takes the
        // provisional comment away and gives the count back; the box
        // still holds the text and the photo, ready to revise or retry
        // under the same request token.
        var replyInput = /** @type {HTMLInputElement|null} */ (form.querySelector('input[name="body"]'));
        var replyImage = /** @type {HTMLInputElement|null} */ (form.querySelector('input[type="file"]'));
        if (replySubmitBtn) replySubmitBtn.disabled = true;
        if (replyInput) replyInput.readOnly = true;
        if (replyImage) replyImage.disabled = true;
        // Its photo can be taken off by a button of its own, which would
        // change the attempt under its request token.
        var replyImageRemove = /** @type {HTMLButtonElement|null} */ (form.querySelector('.groups-reply-image-remove'));
        if (replyImageRemove) replyImageRemove.disabled = true;
        var provisional = repliesContainer ? buildProvisionalItem('reply', replyPayload) : null;
        if (repliesContainer && provisional) {
            repliesContainer.append(provisional);
            if (typeof provisional.scrollIntoView === 'function') {
                provisional.scrollIntoView({ block: 'nearest' });
            }
        }
        adjustThreadCount(form, 1);
        var counted = true;
        var giveCountBack = function () {
            removeProvisionalItem(provisional);
            if (counted) {
                adjustThreadCount(form, -1);
                counted = false;
            }
        };

        void fetch(form.action, {
            method: 'POST',
            body: replyPayload,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(readResult).then(function (result) {
            if (result.ok && result.data && typeof result.data.html === 'string') {
                removeProvisionalItem(provisional);
                if (repliesContainer) {
                    // At the very end, after the "Voir plus de réponses"
                    // button when there is one — and that is deliberate,
                    // not an oversight. Comments are shown oldest first
                    // and that button loads the ones BETWEEN what is on
                    // screen and this new one, so slipping it in above
                    // the button would place it before comments written
                    // before it. Loading the rest folds it back into
                    // place; scrolling to it is what answers "where did
                    // mine go?" meanwhile.
                    repliesContainer.insertAdjacentHTML('beforeend', result.data.html);
                    var posted = repliesContainer.lastElementChild;
                    if (posted && typeof posted.scrollIntoView === 'function') {
                        posted.scrollIntoView({ block: 'nearest' });
                    }
                    kickOffMediaPolling();
                }
                form.reset();
                clearReplyDraft(form);
                clearReplyImagePreview(form);
                forgetRequestToken(form);
                return;
            }
            giveCountBack();
            if (result.data && typeof result.data.error === 'string' && replyError) {
                replyError.textContent = result.data.error === 'empty' ? 'Une réponse ne peut pas être vide.' : result.data.error;
                replyError.classList.remove('d-none');
                // Same rewording panel as the composer's, under this
                // reply's own error line.
                showModerationSuggestion(form, /** @type {HTMLInputElement} */ (form.querySelector('input[name="body"]')), result.data.suggestion);
            } else if (replyError) {
                // Not the JSON this expects (issue #1896): said under the
                // reply, its text left in place, never sent again on its own.
                replyError.textContent = failureMessage(result);
                replyError.classList.remove('d-none');
            }
        }).catch(function () {
            giveCountBack();
            if (replyError) {
                replyError.textContent = 'Connexion perdue : impossible de savoir si la réponse est partie. Réessayer ne la publiera pas deux fois.';
                replyError.classList.remove('d-none');
            }
        }).finally(function () {
            if (replySubmitBtn) replySubmitBtn.disabled = false;
            if (replyInput) replyInput.readOnly = false;
            if (replyImage) replyImage.disabled = false;
            if (replyImageRemove) replyImageRemove.disabled = false;
        });
    }

    // Pinning: exclusive, and for a chosen length of time — both of which
    // the moderator has to be told before it happens, so the submit waits
    // on a dialog instead of going straight out.
    /**
     * @param {HTMLFormElement} form
     */
    function submitPinForm(form) {
        void askPinDuration(form).then(function (chosen) {
            if (chosen) {
                form.submit();
            }
        });
    }

    // A poll option, upgraded the same way a reaction's own form is (see
    // mutateOptimistically() below): its form posts and redirects
    // perfectly well with no JS (partials/poll.html.twig's own docblock
    // promise). A member-scoped poll asks WHOSE answer this is before
    // recording it — the small dialog below, in place of the select the
    // page renders for a visitor with no JavaScript. One member to choose
    // from means there is nothing to ask.
    /**
     * @param {HTMLFormElement} form
     */
    function submitPollVote(form) {
        void askPollVoter(form).then(function (proceed) {
            var live = proceed ? livePollForm(form) : null;
            if (live) {
                syncPollStateField(live);
                mutateOptimistically(live, '.groups-poll-form', '.groups-poll', applyPollVote);
            }
        });
    }

    /**
     * The form a vote is cast with once the "whose answer?" dialog has
     * closed (issue #1896): while it was open, an earlier vote on the same
     * poll may have been answered and the whole block redrawn, leaving
     * `form` in a block that is no longer on the page — and that block's
     * markup must never become a checkpoint again. The same option's form
     * in the live block takes the voter chosen; null when the option is
     * not on the page any more, and nothing is sent.
     *
     * @param {HTMLFormElement} form
     * @returns {HTMLFormElement|null}
     */
    function livePollForm(form) {
        if (form.isConnected) {
            return form;
        }
        var action = form.getAttribute('action');
        var optionId = fieldValue(form, 'input[name="option_id"]');
        var live = /** @type {HTMLFormElement[]} */ ([...document.querySelectorAll('.groups-poll-form')]).find(
            function (candidate) {
                return candidate.getAttribute('action') === action
                    && fieldValue(candidate, 'input[name="option_id"]') === optionId;
            }
        );
        if (!live) {
            return null;
        }
        var voter = /** @type {HTMLInputElement|null} */ (form.querySelector('.groups-poll-voter-input'));
        var liveVoter = /** @type {HTMLInputElement|null} */ (live.querySelector('.groups-poll-voter-input'));
        if (voter && liveVoter) {
            liveVoter.value = voter.value;
        }

        return live;
    }

    /**
     * The state a poll option's form asks for (issue #1896) depends on
     * WHOSE answer it is in a member-scoped poll: the server rendered it
     * for the default voter, and the dialog above may have chosen
     * another. Re-read from what that member already holds
     * (data-own-by-member, partials/poll.html.twig), so the request says
     * "hold this option" or "let it go" rather than "flip it" — which a
     * doubled or replayed submit would undo. An account-scoped poll has
     * one voter and its rendered state is already right.
     *
     * @param {HTMLFormElement} form
     */
    function syncPollStateField(form) {
        var poll = /** @type {HTMLElement|null} */ (form.closest('.groups-poll'));
        var stateField = /** @type {HTMLInputElement|null} */ (form.querySelector('.groups-poll-state-input'));
        var voterField = /** @type {HTMLInputElement|null} */ (form.querySelector('.groups-poll-voter-input'));
        var optionField = /** @type {HTMLInputElement|null} */ (form.querySelector('input[name="option_id"]'));
        // No voter named (one member to answer as, so no picker): the
        // state the template rendered already belongs to that member.
        if (!poll || !stateField || !voterField?.value || !optionField || poll.dataset.ownByMember === undefined) {
            return;
        }
        var ownByMember;
        try {
            ownByMember = JSON.parse(poll.dataset.ownByMember || '{}');
        } catch {
            return;
        }
        var held = ownByMember?.[voterField.value];
        stateField.value = Array.isArray(held) && held.map(String).includes(optionField.value) ? 'off' : 'on';
    }

    document.addEventListener('submit', function (event) {
        var target = /** @type {HTMLElement} */ (event.target);

        // The "êtes-vous sûr ?" behind data-confirm is asked ONCE, by
        // base.html.twig's site-wide handler, and this listener only reads
        // its verdict — preventDefault() means "not answered yes (yet)".
        //
        // That handler shows ScoutMagicConfirm, which is asynchronous, so
        // it stops the submit it sees and replays it (requestSubmit, with
        // data-confirmed="1") once the member has actually confirmed. The
        // replayed submit is the one that reaches the code below.
        //
        // The ordering is a guarantee, not a coincidence: base.html.twig's
        // handler is an inline classic script, and this file is loaded
        // with `defer`, which the HTML standard runs after every inline
        // script in the document — whatever order the two tags appear in.
        //
        // This file used to call confirm() itself as well, on the belief
        // that it ran first and could stopImmediatePropagation() the other
        // one away. It never did run first, so deleting a message asked
        // twice — and answering the second prompt with "Annuler" left the
        // deletion already sent.
        if (event.defaultPrevented) {
            return;
        }

        var pinForm = /** @type {HTMLFormElement} */ (target.closest('.groups-pin-form'));
        if (pinForm) {
            event.preventDefault();
            submitPinForm(pinForm);
            return;
        }

        var deleteForm = /** @type {HTMLFormElement} */ (
            target.closest('.groups-post-delete-form, .groups-reply-delete-form')
        );
        if (deleteForm) {
            event.preventDefault();
            submitDeleteInPlace(deleteForm);
            return;
        }

        var reportForm = /** @type {HTMLFormElement} */ (target.closest('.groups-report-form'));
        if (reportForm) {
            event.preventDefault();
            submitReportInPlace(reportForm);
            return;
        }

        var restoreForm = /** @type {HTMLFormElement} */ (target.closest('.groups-restore-form'));
        if (restoreForm) {
            event.preventDefault();
            submitRestoreInPlace(restoreForm);
            return;
        }

        // Editing a post: only its own <p> body is swapped (see
        // submitInlineEdit) so the replies underneath are left alone.
        var postEditForm = /** @type {HTMLFormElement} */ (target.closest('.groups-edit-form'));
        if (postEditForm) {
            event.preventDefault();
            submitInlineEdit(postEditForm, 'post', postEditForm.id.replace('post-edit-', ''));
            return;
        }

        // Editing a reply: the whole card comes back, since a reply has no
        // thread of its own to preserve underneath it.
        var replyEditForm = /** @type {HTMLFormElement} */ (target.closest('.groups-reply-edit-form'));
        if (replyEditForm) {
            event.preventDefault();
            submitInlineEdit(replyEditForm, 'reply', replyEditForm.id.replace('reply-edit-', ''));
            return;
        }

        var replyForm = /** @type {HTMLFormElement} */ (target.closest('.groups-reply-form'));
        if (replyForm) {
            event.preventDefault();
            submitReplyInPlace(replyForm);
            return;
        }

        // A reaction button's form still posts and redirects with no JS
        // at all (partials/reactions.html.twig's own docblock promise) —
        // this only upgrades that same POST to a fetch() so the page
        // never reloads. See mutateOptimistically() below.
        var pollForm = /** @type {HTMLFormElement} */ (target.closest('.groups-poll-form'));
        if (pollForm) {
            event.preventDefault();
            submitPollVote(pollForm);
            return;
        }

        var form = /** @type {HTMLFormElement} */ (target.closest('.groups-reaction-form'));
        if (!form) {
            return;
        }
        event.preventDefault();
        mutateOptimistically(form, '.groups-reaction-form', '.groups-reactions', applyReaction);
    });

    // In-flight optimistic mutations, one queue per target (issue #1896):
    // the reactions of one post or reply, the poll of one post — keyed by
    // the form's own action, which names exactly that target.
    /**
     * @typedef {{ url: string, body: FormData }} PendingMutation
     * @typedef {{
     *     confirmedHtml: string,
     *     queue: PendingMutation[],
     *     running: boolean,
     *     formSelector: string,
     *     containerSelector: string,
     *     container: Element
     * }} MutationQueue
     */
    /** @type {Map<string, MutationQueue>} */
    var mutationQueues = new Map();

    /**
     * The block a target currently renders as — looked up again rather
     * than held, because something else may have redrawn it since (an
     * edited reply swaps its whole card, reactions included).
     *
     * @param {string} key
     * @param {MutationQueue} entry
     * @returns {Element|null}
     */
    function mutationContainer(key, entry) {
        for (var form of document.querySelectorAll(entry.formSelector)) {
            if (form.getAttribute('action') === key) {
                return form.closest(entry.containerSelector);
            }
        }
        return null;
    }

    /**
     * Shared by a reaction button and a poll option (issue #1896): show
     * the new state at once, then POST the form and let the server's
     * freshly rendered fragment have the last word. The `X-Requested-With`
     * header is what tells the controller to return that fragment (JSON:
     * {html}) instead of its usual redirect.
     *
     * - `apply` draws the new state on the block straight away, from what
     *   it already shows; the request carries the form as it stood BEFORE
     *   that, i.e. the state it asks for.
     * - Requests on one target go out one at a time, in the order they
     *   were made: each form names the state it asks for (`state=on|off`)
     *   against the state the previous one left, so the server walks the
     *   same steps the screen did, and an older answer can never land on
     *   top of a newer intent. Other targets are never held up.
     * - The block is swapped for the server's fragment once the last
     *   request on it has been answered — not after each one, which would
     *   flicker a later tap back to an earlier state.
     * - A failure is SAID, never replayed: the queued requests behind it
     *   are dropped and the block goes back to the last state the server
     *   confirmed. This used to fall through to the plain form submit,
     *   which after a lost answer sent the same toggle a second time —
     *   taking back the reaction or the vote the first one had just
     *   recorded. With no answer at all the toast says it MAY have been
     *   recorded, because it may.
     *
     * @param {HTMLFormElement} form
     * @param {string} formSelector
     * @param {string} containerSelector
     * @param {(container: Element, form: HTMLFormElement) => void} apply
     */
    function mutateOptimistically(form, formSelector, containerSelector, apply) {
        var key = form.getAttribute('action') || '';
        var container = form.closest(containerSelector);
        if (!container) {
            return;
        }
        var entry = mutationQueues.get(key);
        if (!entry) {
            entry = {
                confirmedHtml: container.outerHTML,
                queue: [],
                running: false,
                formSelector: formSelector,
                containerSelector: containerSelector,
                container: container
            };
            mutationQueues.set(key, entry);
        } else if (entry.container !== container) {
            // Redrawn by something else while requests were out (an edited
            // reply swaps its whole card, reactions included): that render
            // is the server's newer word, and the checkpoint from now on.
            entry.confirmedHtml = container.outerHTML;
            entry.container = container;
        }
        entry.queue.push({ url: form.action, body: new FormData(form) });
        apply(container, form);
        container.setAttribute('aria-busy', 'true');
        runMutationQueue(key, entry);
    }

    /**
     * @param {string} key
     * @param {MutationQueue} entry
     */
    function runMutationQueue(key, entry) {
        if (entry.running) {
            return;
        }
        var next = entry.queue.shift();
        if (!next) {
            settleMutationQueue(key, entry);
            return;
        }
        entry.running = true;
        // Both rejections — no answer, an unreadable one — are turned
        // into an outcome below, so nothing is left to reject.
        void fetch(next.url, {
            method: 'POST',
            body: next.body,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(readResult).then(function (result) {
            return result.ok && typeof result.data?.html === 'string'
                ? { html: /** @type {string} */ (result.data.html), failure: null }
                : { html: null, failure: result };
        }, function () {
            return { html: null, failure: null };
        }).then(function (outcome) {
            entry.running = false;
            if (outcome.html !== null) {
                entry.confirmedHtml = outcome.html;
                runMutationQueue(key, entry);
                return;
            }
            entry.queue.length = 0;
            settleMutationQueue(key, entry, true);
            showFailure(outcome.failure);
        });
    }

    /**
     * The server's answer to the last request replaces the block; after a
     * failure, the last confirmed state does — unless something else has
     * redrawn the block since the last tap (an edited reply), which is a
     * newer server render than any checkpoint held here, and stays.
     *
     * @param {string} key
     * @param {MutationQueue} entry
     * @param {boolean} [failed]
     */
    function settleMutationQueue(key, entry, failed) {
        mutationQueues.delete(key);
        var container = mutationContainer(key, entry);
        if (!container) {
            return;
        }
        if (failed && container !== entry.container) {
            container.removeAttribute('aria-busy');
            return;
        }
        container.outerHTML = entry.confirmedHtml;
    }

    /**
     * The value of the first field under `root` matching `selector`, or ''.
     *
     * @param {ParentNode} root
     * @param {string} selector
     * @returns {string}
     */
    function fieldValue(root, selector) {
        return /** @type {HTMLInputElement|null} */ (root.querySelector(selector))?.value || '';
    }

    /**
     * A reaction's new state, drawn at once (issue #1896): the pressed
     * button, the state every button asks for next, and the tally — one
     * more on the key now held, one fewer on the key given up. Built with
     * textContent only; nothing the member typed is ever involved. A form
     * that names no state (a page served before it existed) is left to the
     * server: a plain toggle's outcome is not this side's to guess.
     *
     * @param {Element} container
     * @param {HTMLFormElement} form
     */
    function applyReaction(container, form) {
        var key = fieldValue(form, 'input[name="reaction"]');
        var state = fieldValue(form, 'input[name="state"]');
        if (!key || (state !== 'on' && state !== 'off')) {
            return;
        }
        var forms = /** @type {HTMLFormElement[]} */ ([...container.querySelectorAll('.groups-reaction-form')]);
        /** @type {string|null} */
        var own = null;
        /** @type {string[]} */
        var keys = [];
        /** @type {Record<string, string>} */
        var emojis = {};
        forms.forEach(function (reactionForm) {
            var formKey = fieldValue(reactionForm, 'input[name="reaction"]');
            var button = reactionForm.querySelector('.groups-reaction-btn');
            keys.push(formKey);
            emojis[formKey] = button?.querySelector('span')?.textContent || '';
            if (button?.getAttribute('aria-pressed') === 'true') {
                own = formKey;
            }
        });
        /** @type {string|null} */
        var next = key;
        if (state === 'off') {
            next = own === key ? null : own;
        }
        if (next === own) {
            return;
        }

        forms.forEach(function (reactionForm) {
            var formKey = fieldValue(reactionForm, 'input[name="reaction"]');
            var held = formKey === next;
            var button = reactionForm.querySelector('.groups-reaction-btn');
            var stateField = /** @type {HTMLInputElement|null} */ (reactionForm.querySelector('input[name="state"]'));
            button?.classList.toggle('groups-reaction-btn-own', held);
            button?.setAttribute('aria-pressed', held ? 'true' : 'false');
            if (stateField) {
                stateField.value = held ? 'off' : 'on';
            }
        });

        redrawReactionTally(container, keys, emojis, own, next);
    }

    /**
     * @param {Element} container
     * @param {string[]} keys the picker's own order, the tally's too
     * @param {Record<string, string>} emojis
     * @param {string|null} own the key held before
     * @param {string|null} next the key held now
     */
    function redrawReactionTally(container, keys, emojis, own, next) {
        var reactorsUrl = /** @type {HTMLElement} */ (container).dataset.reactorsUrl;
        var tally = container.querySelector('.groups-reaction-tally');
        // A block rendered before the tally carried its keys: nothing to
        // count from, so the counts wait for the server.
        if (reactorsUrl === undefined || (tally && !tally.querySelector('[data-reaction-key]'))) {
            return;
        }
        /** @type {Record<string, number>} */
        var counts = {};
        tally?.querySelectorAll('.groups-reaction-count[data-reaction-key]').forEach(function (entry) {
            var entryKey = /** @type {HTMLElement} */ (entry).dataset.reactionKey || '';
            counts[entryKey] = Number.parseInt(entry.getAttribute('title') || '0', 10) || 0;
        });
        if (own) {
            counts[own] = Math.max(0, (counts[own] || 0) - 1);
        }
        if (next) {
            counts[next] = (counts[next] || 0) + 1;
        }

        var entries = keys.filter(function (key) { return (counts[key] || 0) > 0; }).map(function (key) {
            var entry = document.createElement('span');
            entry.className = 'groups-reaction-count' + (key === next ? ' groups-reaction-own' : '');
            entry.title = String(counts[key]);
            entry.dataset.reactionKey = key;
            var emoji = document.createElement('span');
            emoji.setAttribute('aria-hidden', 'true');
            emoji.textContent = emojis[key] || '';
            entry.append(emoji, String(counts[key]));
            return entry;
        });
        if (entries.length === 0) {
            tally?.remove();
            return;
        }
        if (!tally) {
            tally = document.createElement('button');
            tally.setAttribute('type', 'button');
            tally.className = 'groups-reaction-tally btn btn-link p-0 border-0 d-inline-flex align-items-center'
                + ' gap-1 text-decoration-none';
            /** @type {HTMLElement} */ (tally).dataset.reactorsUrl = reactorsUrl;
            tally.setAttribute('aria-haspopup', 'dialog');
            container.prepend(tally);
        }
        tally.replaceChildren(...entries);
    }

    /**
     * A vote's new state, drawn at once (issue #1896), by the rules
     * Service\PollService::vote() and forPosts() apply: on a single-answer
     * poll "on" replaces the voter's answer and "off" changes nothing; on
     * a multiple-answer one each option is held or let go on its own. The
     * counts follow — votes per option, respondents (voters, not ballots)
     * and each percentage out of respondents, rounded and capped at 100 —
     * from the numbers the block already shows. When whose answer it is
     * cannot be told (a member-scoped poll with no voter named) nothing is
     * drawn: the server's answer will say.
     *
     * @param {Element} container
     * @param {HTMLFormElement} form
     */
    function applyPollVote(container, form) {
        var poll = /** @type {HTMLElement} */ (container);
        var optionId = pollOptionOf(form);
        var state = fieldValue(form, '.groups-poll-state-input');
        if (!optionId || (state !== 'on' && state !== 'off')) {
            return;
        }
        var memberScope = poll.dataset.ownByMember !== undefined;
        var forms = [...poll.querySelectorAll('.groups-poll-form')];

        var voter = memberScope ? fieldValue(form, '.groups-poll-voter-input') : '';
        var ownByMember = memberScope && voter ? pollOwnByMember(poll) : null;
        if (memberScope && !ownByMember) {
            return;
        }
        var held = ownByMember
            ? heldByVoter(ownByMember, voter)
            : forms.filter(isPollOptionPressed).map(pollOptionOf);
        var next = nextPollAnswer(held, optionId, state, poll.dataset.multiple === '1');
        if (next === held) {
            return;
        }

        if (ownByMember) {
            ownByMember[voter] = next;
            poll.dataset.ownByMember = JSON.stringify(ownByMember);
        }
        // What lights a button: every ballot the viewer's members hold,
        // the same union the server renders (`is_own`).
        var byMember = ownByMember;
        var lit = byMember ? allHeldAnswers(byMember) : next;

        var totalField = /** @type {HTMLElement|null} */ (poll.querySelector('.groups-poll-total'));
        var total = respondentsAfter(totalField, held, next);

        forms.forEach(function (pollForm) {
            var id = pollOptionOf(pollForm);
            lightPollOption(pollForm, lit.includes(id));
            setPollOptionState(pollForm, id, byMember, next);
            redrawPollCount(pollForm, id, total, held, next);
        });

        redrawPollTotal(totalField, total);
    }

    /**
     * @param {Element} pollForm
     * @param {boolean} isLit
     */
    function lightPollOption(pollForm, isLit) {
        var button = pollForm.querySelector('button');
        button?.classList.toggle('btn-primary', isLit);
        button?.classList.toggle('btn-outline-secondary', !isLit);
        button?.setAttribute('aria-pressed', isLit ? 'true' : 'false');
    }

    /**
     * Every answer the viewer's members hold together.
     *
     * @param {Record<string, number[]>} ownByMember
     * @returns {number[]}
     */
    function allHeldAnswers(ownByMember) {
        return Object.keys(ownByMember).reduce(function (all, member) {
            return all.concat(heldByVoter(ownByMember, member));
        }, /** @type {number[]} */ ([]));
    }

    /**
     * Respondents once this tap counts — voters, not ballots — or NaN
     * when the block shows no total to count from.
     *
     * @param {HTMLElement|null} totalField
     * @param {number[]} held
     * @param {number[]} next
     * @returns {number}
     */
    function respondentsAfter(totalField, held, next) {
        if (!totalField) {
            return Number.NaN;
        }
        var total = Number(totalField.dataset.total || 0);
        return total + (next.length > 0 ? 1 : 0) - (held.length > 0 ? 1 : 0);
    }

    /**
     * @param {HTMLElement|null} totalField
     * @param {number} total
     */
    function redrawPollTotal(totalField, total) {
        if (!totalField || Number.isNaN(total)) {
            return;
        }
        var noun = totalField.dataset.noun || 'personne';
        totalField.dataset.total = String(total);
        totalField.textContent = total + ' ' + noun + (total > 1 ? 's ont' : ' a') + ' répondu';
    }

    /**
     * @param {Element} pollForm
     * @returns {number}
     */
    function pollOptionOf(pollForm) {
        return Number(fieldValue(pollForm, 'input[name="option_id"]') || 0);
    }

    /**
     * @param {Element} pollForm
     * @returns {boolean}
     */
    function isPollOptionPressed(pollForm) {
        return pollForm.querySelector('button')?.getAttribute('aria-pressed') === 'true';
    }

    /**
     * Each member's answers on a member-scoped poll, or null when the
     * block's copy of them cannot be read.
     *
     * @param {HTMLElement} poll
     * @returns {Record<string, number[]>|null}
     */
    function pollOwnByMember(poll) {
        try {
            var parsed = JSON.parse(poll.dataset.ownByMember || '{}');
            // json_encode() writes an empty PHP array as [].
            return parsed && !Array.isArray(parsed) ? parsed : {};
        } catch {
            return null;
        }
    }

    /**
     * @param {Record<string, number[]>} ownByMember
     * @param {string} voter
     * @returns {number[]}
     */
    function heldByVoter(ownByMember, voter) {
        var answers = ownByMember[voter];
        return Array.isArray(answers) ? answers.map(Number) : [];
    }

    /**
     * The voter's answers after this tap; `held` itself when nothing
     * changes.
     *
     * @param {number[]} held
     * @param {number} optionId
     * @param {string} state
     * @param {boolean} multiple
     * @returns {number[]}
     */
    function nextPollAnswer(held, optionId, state, multiple) {
        if (state === 'on' && !held.includes(optionId)) {
            return multiple ? held.concat([optionId]) : [optionId];
        }
        if (state === 'off' && multiple) {
            return held.filter(function (id) { return id !== optionId; });
        }
        return held;
    }

    /**
     * The state this option's form asks for next, for the voter it names.
     *
     * @param {Element} pollForm
     * @param {number} id
     * @param {Record<string, number[]>|null} ownByMember
     * @param {number[]} next
     */
    function setPollOptionState(pollForm, id, ownByMember, next) {
        var stateField = /** @type {HTMLInputElement|null} */ (pollForm.querySelector('.groups-poll-state-input'));
        var formVoter = fieldValue(pollForm, '.groups-poll-voter-input');
        if (!stateField || (ownByMember && !formVoter)) {
            return;
        }
        var holds = ownByMember ? heldByVoter(ownByMember, formVoter).includes(id) : next.includes(id);
        stateField.value = holds ? 'off' : 'on';
    }

    /**
     * @param {Element} pollForm
     * @param {number} id
     * @param {number} total
     * @param {number[]} held
     * @param {number[]} next
     */
    function redrawPollCount(pollForm, id, total, held, next) {
        var count = pollForm.querySelector('.groups-poll-count');
        if (!count || Number.isNaN(total)) {
            return;
        }
        var votes = (Number.parseInt(count.textContent || '0', 10) || 0)
            + (next.includes(id) ? 1 : 0) - (held.includes(id) ? 1 : 0);
        var percent = total > 0 ? Math.min(100, Math.round(votes * 100 / total)) : 0;
        count.textContent = votes + ' · ' + percent + ' %';
        var bar = /** @type {HTMLElement|null} */ (pollForm.parentElement?.querySelector('.progress-bar') ?? null);
        if (bar) {
            bar.style.width = percent + '%';
        }
    }

    // The shared "who…?" dialog: a reaction tally's "who reacted, and
    // with what" (Controller\ReactionController's postReactors()/
    // replyReactors()) and a post's "vu par" (Controller\PostController::
    // seenBy()) both land here — one dialog per page, filled with
    // whatever the trigger's own URL renders.
    //
    // Every trigger is a plain <button> with no bootstrap data-*
    // attributes of its own, so nothing breaks if groups.js never loads:
    // the line just stops being clickable and stays a plain summary.
    /**
     * "Vous répondez pour…" — asked at the moment of voting in a
     * member-scoped poll, and only when this account really has several
     * members in the group.
     *
     * Resolves to true once the choice is written into the form's own
     * hidden field (or immediately, when there is nothing to ask), and to
     * false when the person closed the dialog — which cancels the vote
     * rather than recording it for whoever happened to be first.
     *
     * The <select> it reads its options from is the no-JavaScript
     * fallback the server rendered; this hides it and asks the same
     * question in a dialog, so the two can never offer different people.
     *
     * @param {HTMLFormElement} form
     * @returns {Promise<boolean>}
     */
    function askPollVoter(form) {
        var poll = /** @type {HTMLElement} */ (form.closest('.groups-poll'));
        var picker = poll ? /** @type {HTMLSelectElement} */ (poll.querySelector('.groups-poll-voter select')) : null;
        var field = /** @type {HTMLInputElement} */ (form.querySelector('.groups-poll-voter-input'));
        var modalEl = document.getElementById('groups-detail-modal');
        var modalBody = document.getElementById('groups-detail-modal-body');

        if (!picker || !field || !modalEl || !modalBody || typeof bootstrap === 'undefined') {
            return Promise.resolve(true);
        }

        var label = document.getElementById('groups-detail-modal-title');
        if (label) {
            label.textContent = 'Vous répondez pour';
        }

        modalBody.innerHTML = '';
        var list = document.createElement('div');
        list.className = 'list-group';
        // The server groups the options under two <optgroup>s whenever
        // this account reaches members from outside the group as well as
        // inside it (partials/poll.html.twig). The dialog carries the
        // same two headings rather than a flat list of totems the reader
        // cannot place — and reads them off the <select> like everything
        // else here, so the two surfaces can never say different things.
        var lastHeading = null;
        Array.prototype.forEach.call(picker.options, function (option) {
            var parent = option.parentElement;
            var heading = parent?.tagName === 'OPTGROUP' ? parent.label : null;
            if (heading && heading !== lastHeading) {
                var title = document.createElement('div');
                title.className = 'list-group-item bg-body-tertiary text-body-secondary small py-1';
                title.textContent = heading;
                list.appendChild(title);
            }
            lastHeading = heading;

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'list-group-item list-group-item-action d-flex align-items-center';
            button.style.minHeight = '44px';
            button.dataset.memberId = option.value;
            button.textContent = option.textContent || '';
            list.appendChild(button);
        });
        modalBody.appendChild(list);

        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);

        return new Promise(function (resolve) {
            var chosen = false;

            function onPick(event) {
                var button = /** @type {HTMLElement|null} */ (
                    /** @type {HTMLElement} */ (event.target).closest('[data-member-id]')
                );
                if (!button) {
                    return;
                }
                chosen = true;
                field.value = button.dataset.memberId || '';
                picker.value = field.value;
                modal.hide();
            }

            function onHidden() {
                list.removeEventListener('click', onPick);
                modalEl.removeEventListener('hidden.bs.modal', onHidden);
                resolve(chosen);
            }

            list.addEventListener('click', onPick);
            modalEl.addEventListener('hidden.bs.modal', onHidden);
            modal.show();
        });
    }

    /**
     * "Épingler ce message ?" — the two things a moderator has to know
     * before it happens: which message stops being pinned (the group
     * keeps exactly one), and for how long this one stays up.
     *
     * Resolves to true once a duration has been written into the form's
     * own hidden field, and to false when the dialog was closed — which
     * cancels the pin rather than applying the default behind the
     * moderator's back. With no dialog available at all (no Bootstrap,
     * no modal on the page) it resolves true immediately and the form
     * posts with the default the server already rendered: the control is
     * never a dead end.
     *
     * @param {HTMLFormElement} form
     * @returns {Promise<boolean>}
     */
    function askPinDuration(form) {
        var field = /** @type {HTMLInputElement} */ (form.querySelector('input[name="duration"]'));
        var modalEl = document.getElementById('groups-detail-modal');
        var modalBody = document.getElementById('groups-detail-modal-body');

        if (!field || !modalEl || !modalBody || typeof bootstrap === 'undefined') {
            return Promise.resolve(true);
        }

        var label = document.getElementById('groups-detail-modal-title');
        if (label) {
            label.textContent = 'Épingler ce message';
        }

        modalBody.innerHTML = '';

        // Named, never quoted as markup: the label is another member's
        // own words, so it goes in as text (textContent) exactly like
        // every other body this file inserts.
        var replaced = form.dataset.pinnedLabel || '';
        if (replaced) {
            var warning = document.createElement('p');
            warning.className = 'small text-body-secondary';
            warning.textContent = 'Un seul message peut être épinglé : « ' + replaced + ' » sera désépinglé.';
            modalBody.appendChild(warning);
        }

        var question = document.createElement('p');
        question.className = 'small text-body-secondary';
        question.textContent = 'Pendant combien de temps ?';
        modalBody.appendChild(question);

        var list = document.createElement('div');
        list.className = 'list-group';
        [
            { value: 'day', text: '1 jour' },
            { value: 'week', text: '1 semaine' },
            { value: 'month', text: '1 mois' },
            { value: 'forever', text: "Jusqu'à ce qu'un modérateur le retire" }
        ].forEach(function (choice) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'list-group-item list-group-item-action d-flex align-items-center';
            button.style.minHeight = '44px';
            button.dataset.duration = choice.value;
            button.textContent = choice.text;
            list.appendChild(button);
        });
        modalBody.appendChild(list);

        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);

        return new Promise(function (resolve) {
            var settled = false;

            function cleanup() {
                list.removeEventListener('click', onPick);
                modalEl.removeEventListener('hidden.bs.modal', onHidden);
            }

            // Resolved on the CHOICE, never on the closing animation.
            //
            // This used to set a flag, call modal.hide(), and resolve from
            // 'hidden.bs.modal' — so the form was submitted only once the
            // fade-out had finished. Bootstrap's hide() returns early and
            // fires nothing while the modal is still transitioning IN
            // (`_isShown`/`_isTransitioning`), and a click can land inside
            // that window: the dialog is already at its final position
            // while its opacity is still animating. The promise then never
            // settled, the form was never submitted, and the message was
            // simply never pinned — with no error and no feedback. Rare by
            // hand, reliable under load: it is how the end-to-end suite
            // came to poll for « Désépingler » 122 times over a full
            // minute and never see it.
            function onPick(event) {
                var button = /** @type {HTMLElement|null} */ (
                    /** @type {HTMLElement} */ (event.target).closest('[data-duration]')
                );
                if (!button || settled) {
                    return;
                }
                settled = true;
                field.value = button.dataset.duration || '';
                cleanup();
                // Best-effort tidying: the form submit below navigates
                // away, so whether the fade-out completes is immaterial.
                modal.hide();
                resolve(true);
            }

            // Dismissal keeps hanging off 'hidden.bs.modal', which is the
            // right signal for it: closing without choosing must do
            // nothing, so an event that never arrives costs nothing.
            function onHidden() {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                resolve(false);
            }

            list.addEventListener('click', onPick);
            modalEl.addEventListener('hidden.bs.modal', onHidden);
            modal.show();
        });
    }

    async function openDetailDialog(url, title, errorText) {
        var modalEl = document.getElementById('groups-detail-modal');
        var modalBody = document.getElementById('groups-detail-modal-body');
        // No URL means nothing to open — never fetch('') , which is a
        // request for the CURRENT page and would answer HTML the JSON
        // parse below then chokes on, leaving the dialog spinning.
        if (!url || !modalEl || !modalBody || typeof bootstrap === 'undefined') {
            return;
        }
        var label = document.getElementById('groups-detail-modal-title');
        if (label && title) {
            label.textContent = title;
        }
        modalBody.innerHTML = '<div class="text-center py-3"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span></div>';
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();

        // Every failure lands on the same message rather than on an
        // unhandled rejection: a dropped connection, a non-2xx, or a body
        // that is not the JSON this expects all used to leave the dialog
        // showing its spinner for good, with nothing to close it but the
        // × in the corner.
        try {
            var response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) {
                throw new Error('request failed');
            }
            var data = await response.json();
            if (typeof data.html !== 'string') {
                throw new TypeError('unexpected payload');
            }
            modalBody.innerHTML = data.html;
        } catch {
            // A failed request and an unexpected payload are the same
            // thing to the reader: the message could not be shown.
            modalBody.textContent = errorText;
        }
    }

    // The member picker a member-scoped poll renders is the no-JavaScript
    // fallback: with this script running, the same question is asked in a
    // dialog at the moment of voting (askPollVoter()), so the inline
    // <select> would be a second control asking it twice. Hidden rather
    // than removed — it is where the dialog reads its options from, and
    // where the chosen value is written back.
    //
    // Each step below is its own top-level function, rather than nested
    // inline like the rest of this file's small handlers, purely to keep
    // the MutationObserver callback shallow — inlined, it nested five
    // functions deep (observer callback > mutations.forEach > a mutation's
    // addedNodes.forEach > the added-node check > its own querySelectorAll
    // .forEach), past what a reader can hold in their head at once.

    /**
     * @param {Document|HTMLElement} root
     */
    function hidePollVotersIn(root) {
        root.querySelectorAll('.groups-poll-voter').forEach(function (block) {
            block.classList.add('d-none');
        });
    }

    /**
     * @param {Node} node
     */
    function hidePollVotersInAddedNode(node) {
        if (node instanceof HTMLElement) {
            hidePollVotersIn(node);
        }
    }

    /**
     * @param {MutationRecord} mutation
     */
    function hidePollVotersInMutation(mutation) {
        mutation.addedNodes.forEach(hidePollVotersInAddedNode);
    }

    hidePollVotersIn(document);

    // The fragment the server returns after a vote carries its own picker,
    // so the same rule has to hold for it. One delegated observer rather
    // than a call at every swap site: the feed, the search page and
    // "Charger plus" all insert cards this way.
    var pollVoterObserver = new MutationObserver(function (mutations) {
        mutations.forEach(hidePollVotersInMutation);
    });
    pollVoterObserver.observe(document.body, { childList: true, subtree: true });

    // Shared by "Charger plus" (the feed) and "Voir plus de réponses" (a
    // post's replies) — both append the next keyset page in place and
    // remove their own "more" button/wrapper the same way.
    async function loadMoreInPlace(button, wrapperSelector) {
        button.disabled = true;
        var response = await fetch(button.dataset.url, { headers: { 'X-Requested-With': 'fetch' } });
        if (response.ok) {
            var wrapper = /** @type {HTMLElement} */ (button.closest(wrapperSelector));
            wrapper.insertAdjacentHTML('beforebegin', await response.text());
            wrapper.remove();
            kickOffMediaPolling();
            restoreReplyDrafts();
        } else {
            button.disabled = false;
        }
    }

    // "Copier le lien" on a post. The absolute URL is built here from the
    // relative one the template renders, so the copied link works when
    // pasted anywhere — a bare "/groups/3/posts/12" would not.
    //
    // navigator.clipboard needs a secure context (https, or localhost) and
    // is simply absent otherwise; showing the URL, pre-selected, is the
    // honest fallback — the member can still copy it by hand, rather than
    // the entry silently doing nothing. The dialog is the site's own
    // (design.md §7.5): window.prompt renders the origin above the
    // sentence and labels its buttons in the browser's language, which for
    // a "here, copy this" moment is pure noise.
    async function copyMessageLink(button) {
        var url = new URL(button.dataset.url, window.location.origin).href;
        var original = button.textContent;

        try {
            if (!navigator.clipboard) {
                throw new Error('clipboard unavailable');
            }
            await navigator.clipboard.writeText(url);
            button.textContent = 'Lien copié';
            setTimeout(function () { button.textContent = original; }, 2000);
        } catch {
            // No clipboard, or the write refused: hand the link over to be
            // copied by hand rather than let the button do nothing.
            await window.ScoutMagicConfirm.prompt({
                message: 'Copiez le lien de ce message :',
                title: 'Lien du message',
                value: url,
                readonly: true,
                inputType: 'url',
                confirmLabel: 'Fermer',
            });
        }
    }

    function toggleEditForm(prefix, id, showEdit) {
        document.getElementById(prefix + '-edit-' + id)?.classList.toggle('d-none', !showEdit);
        document.getElementById(prefix + '-body-' + id)?.classList.toggle('d-none', showEdit);
    }

    // "Charger plus" appends the next keyset page in place, and the inline
    // edit form toggles without leaving the feed. Both degrade to a plain
    // page reload if this script never runs: the button is a real link target
    // server-side, and every action is a normal form POST.
    document.addEventListener('click', async function (event) {
        var target = /** @type {HTMLElement} */ (event.target);

        // A media cell is a REAL <a> to the media's large rendition, so it
        // works with no JS at all. gallery.js's lightbox binds its own
        // click on the same element without preventing that navigation —
        // so suppressing it is this file's job, and only when the viewer
        // is genuinely on the page AND the cell has a rendition to show.
        // A still-processing or failed media keeps the plain link, which
        // is exactly what its missing data-medium-url already signals.
        var mediaCell = /** @type {HTMLElement} */ (target.closest('.groups-media-cell.gallery-lightbox-trigger'));
        if (mediaCell?.dataset.mediumUrl && document.getElementById('gallery-lightbox')) {
            event.preventDefault();
            return;
        }

        // "Réagir" on a phone: reveals the six emoji in place of itself.
        // One-way on purpose — the next thing the member does is pick one,
        // and reacting re-renders the whole block closed again anyway
        // (Controller\ReactionController answers with a fresh fragment).
        var reactionToggle = /** @type {HTMLElement} */ (target.closest('.groups-reaction-toggle'));
        if (reactionToggle) {
            reactionToggle.setAttribute('aria-expanded', 'true');
            reactionToggle.closest('.groups-reactions')?.classList.add('groups-reactions-open');
            return;
        }

        var copyLink = /** @type {HTMLElement} */ (target.closest('.groups-copy-link'));
        if (copyLink) {
            await copyMessageLink(copyLink);
            return;
        }

        var tally = /** @type {HTMLElement} */ (target.closest('.groups-reaction-tally'));
        if (tally) {
            await openDetailDialog(tally.dataset.reactorsUrl, 'Réactions', 'Impossible de charger les réactions.');
            return;
        }

        var seenBy = /** @type {HTMLElement} */ (target.closest('.groups-seen-by'));
        if (seenBy) {
            await openDetailDialog(seenBy.dataset.url, seenBy.dataset.dialogTitle, 'Impossible de charger la liste.');
            return;
        }

        var loadMore = /** @type {HTMLButtonElement} */ (target.closest('.groups-load-more'));
        if (loadMore) {
            await loadMoreInPlace(loadMore, '.groups-load-more-wrapper');
            return;
        }

        var editToggle = /** @type {HTMLElement} */ (target.closest('.groups-edit-toggle'));
        if (editToggle) {
            toggleEditForm('post', editToggle.dataset.post, true);
            return;
        }

        var editCancel = /** @type {HTMLElement} */ (target.closest('.groups-edit-cancel'));
        if (editCancel) {
            toggleEditForm('post', editCancel.dataset.post, false);
            return;
        }

        // "Voir les commentaires précédents" — same in-place pagination as
        // "Charger plus" above, degrading the same way if this script
        // never runs. It needs no special casing for its direction: the
        // partial renders its button ABOVE the cards it returns
        // (partials/reply_page.html.twig), and the wrapper being replaced
        // already sits above the thread, so older comments land above the
        // ones already on screen and the next button ends up at the top.
        var repliesMore = /** @type {HTMLButtonElement} */ (target.closest('.groups-replies-more'));
        if (repliesMore) {
            await loadMoreInPlace(repliesMore, '.groups-replies-more-wrapper');
            return;
        }

        var replyEditToggle = /** @type {HTMLElement} */ (target.closest('.groups-reply-edit-toggle'));
        if (replyEditToggle) {
            toggleEditForm('reply', replyEditToggle.dataset.reply, true);
            return;
        }

        var replyEditCancel = /** @type {HTMLElement} */ (target.closest('.groups-reply-edit-cancel'));
        if (replyEditCancel) {
            toggleEditForm('reply', replyEditCancel.dataset.reply, false);
        }
    });

    // The comment composer's photo: shown before the comment is sent, not
    // merely named.
    //
    // It used to print the filename and nothing else, which answers "did
    // the picker work?" but not "is this the right photo?" — the question
    // people actually have, and the one that otherwise costs a comment
    // sent, looked at, and deleted. The thumbnail is drawn from the File
    // itself through an object URL: nothing is uploaded until the comment
    // is, and abandoning the composer uploads nothing at all.
    //
    // One image per comment (the input has no `multiple`, and the server
    // refuses a second), so this is a single thumbnail rather than the
    // message composer's grid.
    //
    // Every element it fills is in partials/post_card.html.twig and starts
    // empty and hidden, so a browser that never runs this file keeps the
    // plain file input working exactly as before.

    /**
     * The object URL currently drawn in each composer, so it can be
     * revoked when it is replaced or cleared — an object URL keeps its
     * File alive until it is, and a member picking photo after photo
     * would otherwise hold every one of them for the life of the page.
     *
     * @type {WeakMap<HTMLElement, string>}
     */
    var replyImageUrls = new WeakMap();

    /**
     * @param {HTMLFormElement} form
     */
    function clearReplyImagePreview(form) {
        var preview = /** @type {HTMLElement} */ (form.querySelector('.groups-reply-image-preview'));
        if (!preview) {
            return;
        }

        var previous = replyImageUrls.get(preview);
        if (previous) {
            URL.revokeObjectURL(previous);
            replyImageUrls.delete(preview);
        }

        var image = /** @type {HTMLImageElement} */ (preview.querySelector('.groups-reply-image-thumb-img'));
        if (image) {
            image.removeAttribute('src');
        }
        var name = preview.querySelector('.groups-reply-image-name');
        if (name) {
            name.textContent = '';
        }
        preview.classList.add('d-none');
        preview.classList.remove('d-flex');
    }

    /**
     * @param {HTMLFormElement} form
     */
    function renderReplyImagePreview(form) {
        var input = /** @type {HTMLInputElement} */ (form.querySelector('.groups-reply-image'));
        var preview = /** @type {HTMLElement} */ (form.querySelector('.groups-reply-image-preview'));
        if (!input || !preview) {
            return;
        }

        clearReplyImagePreview(form);

        var file = input.files?.length > 0 ? input.files[0] : null;
        if (!file) {
            return;
        }

        var image = /** @type {HTMLImageElement} */ (preview.querySelector('.groups-reply-image-thumb-img'));
        if (image) {
            var url = URL.createObjectURL(file);
            replyImageUrls.set(preview, url);
            image.src = url;
        }
        var name = preview.querySelector('.groups-reply-image-name');
        if (name) {
            name.textContent = file.name;
        }
        preview.classList.remove('d-none');
        preview.classList.add('d-flex');
    }

    document.addEventListener('change', function (event) {
        var input = /** @type {HTMLInputElement} */ (
            /** @type {HTMLElement} */ (event.target).closest('.groups-reply-image')
        );
        var form = /** @type {HTMLFormElement} */ (input ? input.closest('form') : null);
        if (form) {
            renderReplyImagePreview(form);
        }
    });

    // Changing your mind before sending. Emptying the input's own .files
    // is what actually detaches the photo — the preview is only what the
    // member sees, and clearing one without the other would send a photo
    // nothing on screen still showed.
    document.addEventListener('click', function (event) {
        var remove = /** @type {HTMLElement} */ (
            /** @type {HTMLElement} */ (event.target).closest('.groups-reply-image-remove')
        );
        var form = /** @type {HTMLFormElement} */ (remove ? remove.closest('form') : null);
        if (!form) {
            return;
        }

        var input = /** @type {HTMLInputElement} */ (form.querySelector('.groups-reply-image'));
        if (input) {
            input.value = '';
        }
        clearReplyImagePreview(form);
    });
})();
