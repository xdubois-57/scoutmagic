/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Prepares a renter's signed PDF for its countersignature (#1947), on the
// two pages that countersign one: the dashboard's « Contrat contresigné »
// step and the replacement contract on Documents
// (modules/rental/views/management/_review_copy.html.twig).
//
// « Ouvrir la copie reçue » asks the server first (/mes-locations/
// copie-preparer). It answers `ready` with the review copy Ghostscript
// made — opened at once, in the tab the click opened — or `browser` when
// Ghostscript is absent from the host or failed on this file. The renter's
// PDF is then flattened here, in a Web Worker (pdf-flatten-worker.js) that
// loads MuPDF.js and its WebAssembly only now, and the result is posted to
// /mes-locations/copie-aplatie, which checks it, re-imports it and keeps
// it as the review copy. The manager opens it beside the original before
// countersigning.
//
// When the browser fails too, the area says so plainly and offers
// « Réessayer » and, as a last resort, « Contresigner sans les annotations »
// (the same endpoint, `without_annotations=1`): the signature dialog then
// shows the confirmation the template rendered hidden and disabled, which
// the server checks again. Refusing the copy stays where it always was.
//
// Every review copy prepared here is written into the dialog's hidden
// `review_file_id`: the server refuses a countersignature of a copy
// prepared again since the manager opened theirs.
//
// The panels are re-rendered in place (rental-booking.js), so everything
// is found through the document on each click, never kept from load.
// Without JavaScript the link still opens RentalManagementController::
// signedCopyForReview(), which does all of this but the browser's part.
(function () {
    /** What the worker says it is doing, in the manager's words. */
    var STAGES = {
        loading: 'Chargement de l\'outil de préparation…',
        flattening: 'Dessin des annotations et des champs remplis dans les pages…',
        saving: 'Enregistrement de la copie préparée…',
        checking: 'Vérification de la copie préparée…',
    };

    /** How long the browser may take before it is told to stop, in milliseconds. */
    var WORKER_TIMEOUT_MS = 180000;

    /**
     * The copies being prepared, by document id: kept here rather than on
     * their area alone, which a panel re-rendered meanwhile replaces.
     *
     * @type {Record<string, boolean>}
     */
    var preparing = {};

    var GENERIC_FAILURE = 'Votre navigateur n\'a pas pu dessiner les annotations et les champs remplis de cette '
        + 'copie.';

    /**
     * The area of one copy, or null.
     *
     * @param {string} documentId
     * @returns {HTMLElement|null}
     */
    function areaOf(documentId) {
        return /** @type {HTMLElement|null} */ (withDocument('[data-review-copy]', documentId)[0] || null);
    }

    /**
     * The elements matching `selector` that belong to one copy.
     *
     * @param {string} selector
     * @param {string} documentId
     * @returns {HTMLElement[]}
     */
    function withDocument(selector, documentId) {
        var found = document.querySelectorAll(selector);
        return Array.prototype.filter.call(found, function (/** @type {HTMLElement} */ el) {
            return el.dataset.documentId === documentId;
        });
    }

    /**
     * The area of this copy on the page now: a panel re-rendered while the
     * copy was being prepared replaced it, and the preparation goes on in
     * the new one.
     *
     * @param {HTMLElement} area
     * @returns {HTMLElement}
     */
    function current(area) {
        var now = areaOf(area.dataset.documentId || '') || area;
        if (isBusy(now)) {
            now.dataset.reviewCopyBusy = '';
        }
        return now;
    }

    /**
     * Whether this copy is being prepared, whichever area shows it.
     *
     * @param {HTMLElement} area
     * @returns {boolean}
     */
    function isBusy(area) {
        return preparing[area.dataset.documentId || ''] === true;
    }

    /**
     * Marks the copy as being prepared, or no longer.
     *
     * @param {HTMLElement} area
     * @param {boolean} busy
     */
    function setBusy(area, busy) {
        var documentId = area.dataset.documentId || '';
        if (busy) {
            preparing[documentId] = true;
            area.dataset.reviewCopyBusy = '';
        } else {
            delete preparing[documentId];
            delete area.dataset.reviewCopyBusy;
        }
    }

    /**
     * @param {HTMLElement} area
     * @param {string} name
     * @returns {HTMLElement|null}
     */
    function part(area, name) {
        return /** @type {HTMLElement|null} */ (area.querySelector('[' + name + ']'));
    }

    /**
     * Says where the preparation is, or empties the line.
     *
     * @param {HTMLElement} area
     * @param {string|Node|null} content
     */
    function say(area, content) {
        area = current(area);
        var status = part(area, 'data-review-copy-status');
        if (!status) return;
        status.textContent = '';
        if (content === null) {
            status.hidden = true;
            return;
        }
        if (typeof content === 'string') {
            status.textContent = content;
        } else {
            status.appendChild(content);
        }
        status.hidden = false;
    }

    /**
     * Shows the failure with what to do next, the preparation over, or
     * hides it — leaving a preparation that starts to go on.
     *
     * @param {HTMLElement} area
     * @param {string|null} message
     */
    function fail(area, message) {
        area = current(area);
        var failed = part(area, 'data-review-copy-failed');
        var error = part(area, 'data-review-copy-error');
        if (!failed || !error) return;
        error.textContent = message || '';
        failed.hidden = message === null;
        if (message !== null) {
            setBusy(area, false);
            say(area, null);
        }
    }

    /**
     * The body every POST of this area carries.
     *
     * @param {HTMLElement} area
     * @returns {FormData}
     */
    function bodyOf(area) {
        var body = new FormData();
        var token = /** @type {HTMLInputElement|null} */ (area.querySelector('input[name="_csrf_token"]'));
        body.append('_csrf_token', token ? token.value : '');
        body.append('asset_id', area.dataset.assetId || '');
        body.append('booking_id', area.dataset.bookingId || '');
        body.append('document_id', area.dataset.documentId || '');
        return body;
    }

    /**
     * Posts to the booking's JSON endpoint and reads its answer; refuses
     * with the server's message, or a network failure's.
     *
     * @param {string} url
     * @param {FormData} body
     * @returns {Promise<any>}
     */
    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (data) {
                if (!response.ok || !data || data.success === false) {
                    throw new Error(data?.message || 'La copie n\'a pas pu être préparée. Réessayez.');
                }
                return data;
            });
        }, function () {
            throw new Error('Le serveur ne répond pas. Vérifiez votre connexion et réessayez.');
        });
    }

    /**
     * The renter's PDF flattened by the worker.
     *
     * @param {HTMLElement} area
     * @param {ArrayBuffer} bytes
     * @returns {Promise<ArrayBuffer>}
     */
    function flattenInWorker(area, bytes) {
        return new Promise(function (resolve, reject) {
            var worker;
            try {
                worker = new Worker(area.dataset.workerUrl || '', { type: 'module' });
            } catch {
                reject(new Error(GENERIC_FAILURE + ' Ce navigateur ne permet pas de la préparer.'));
                return;
            }
            var timer = setTimeout(function () {
                worker.terminate();
                reject(new Error(GENERIC_FAILURE + ' La préparation a pris trop de temps.'));
            }, WORKER_TIMEOUT_MS);
            /** @param {Error|null} error @param {ArrayBuffer} [pdf] */
            function finish(error, pdf) {
                clearTimeout(timer);
                worker.terminate();
                if (error) {
                    reject(error);
                } else {
                    resolve(pdf);
                }
            }
            worker.addEventListener('message', function (/** @type {MessageEvent} */ event) {
                var data = event.data || {};
                if (data.type === 'progress') {
                    say(area, STAGES[data.stage] || STAGES.loading);
                } else if (data.type === 'done') {
                    finish(null, data.pdf);
                } else if (data.type === 'error') {
                    finish(new Error(GENERIC_FAILURE + (data.message ? ' ' + data.message : '')));
                }
            });
            worker.addEventListener('error', function (/** @type {Event} */ event) {
                event.preventDefault();
                finish(new Error(GENERIC_FAILURE + ' L\'outil de préparation n\'a pas pu être chargé.'));
            });
            var url = new URL(area.dataset.mupdfUrl || '', window.location.href).href;
            worker.postMessage({ bytes: bytes, mupdfUrl: url }, [bytes]);
        });
    }

    /**
     * The renter's original PDF, as it was received.
     *
     * @param {string} url
     * @returns {Promise<ArrayBuffer>}
     */
    function original(url) {
        return fetch(url, { credentials: 'same-origin' }).then(function (response) {
            if (!response.ok) {
                throw new Error('La copie reçue n\'a pas pu être téléchargée. Réessayez.');
            }
            return response.arrayBuffer();
        }, function () {
            throw new Error('La copie reçue n\'a pas pu être téléchargée. Vérifiez votre connexion et '
                + 'réessayez.');
        });
    }

    /**
     * A link opened in a new tab, its text the manager's.
     *
     * @param {string} href
     * @param {string} text
     * @returns {HTMLAnchorElement}
     */
    function link(href, text) {
        var a = document.createElement('a');
        a.href = href;
        a.target = '_blank';
        a.rel = 'noopener';
        a.textContent = text;
        return a;
    }

    /**
     * Shows the dialog's confirmation in the words that fit the review copy
     * — `pages` for the pages without their annotations, `browser` for pages
     * a browser drew — or hides and disables it when there is none to give.
     *
     * @param {HTMLElement} area
     * @param {HTMLElement} dialog
     * @param {string|null} kind what the server says the copy asks to confirm
     */
    function showConfirmation(area, dialog, kind) {
        var confirmation = /** @type {HTMLElement|null} */ (dialog.querySelector('[data-signature-confirmation]'));
        if (!confirmation) return;
        var box = /** @type {HTMLInputElement|null} */ (confirmation.querySelector('input[type="checkbox"]'));
        var label = confirmation.querySelector('label');
        var text = kind === 'browser' ? area.dataset.confirmBrowser : area.dataset.confirmPages;
        if (label && kind !== null && text) label.textContent = text;
        confirmation.hidden = kind === null;
        if (box) {
            box.disabled = kind === null;
            box.checked = false;
        }
    }

    /**
     * The copy is ready: the dialog posts its id, the page's links open it,
     * and the confirmation appears when it is the pages without their
     * annotations, or pages a browser drew.
     *
     * @param {HTMLElement} area
     * @param {any} prepared the server's answer
     * @param {string} how what made it, said to the manager
     */
    function ready(area, prepared, how) {
        area = current(area);
        var documentId = area.dataset.documentId || '';
        area.dataset.reviewCopyReady = '';
        setBusy(area, false);
        fail(area, null);

        var dialog = document.getElementById(area.dataset.dialog || '');
        if (dialog) {
            var field = /** @type {HTMLInputElement|null} */ (dialog.querySelector('input[name="review_file_id"]'));
            if (field) field.value = String(prepared.review_file_id);
            showConfirmation(area, dialog, prepared.confirmation || null);
        }
        withDocument('[data-review-copy-open]', documentId).forEach(function (opener) {
            /** @type {HTMLAnchorElement} */ (opener).href = prepared.review_url;
        });

        var line = document.createDocumentFragment();
        line.appendChild(document.createTextNode(how + ' '));
        line.appendChild(link(prepared.review_url, 'Ouvrir la copie à contresigner'));
        if (prepared.original_url && prepared.original_url !== prepared.review_url) {
            line.appendChild(document.createTextNode(' · '));
            line.appendChild(link(prepared.original_url, 'Ouvrir la copie reçue telle quelle'));
        }
        say(area, line);
    }

    /**
     * The copy flattened here, from the renter's original, then kept by the
     * server.
     *
     * @param {HTMLElement} area
     * @param {any} prepared the server's answer that asked the browser
     * @returns {Promise<null>}
     */
    function preparedInBrowser(area, prepared) {
        return original(prepared.original_url)
            .then(function (bytes) { return flattenInWorker(area, bytes); })
            .then(function (pdf) {
                say(area, STAGES.saving);
                var body = bodyOf(area);
                body.append('original_file_id', String(prepared.original_file_id));
                var file = new Blob([pdf], { type: 'application/pdf' });
                body.append('flattened_copy', file, 'copie-preparee.pdf');
                return post(area.dataset.flattenUrl || '', body);
            })
            .then(function (kept) {
                ready(area, kept, kept.confirmation === 'browser'
                    ? 'Votre navigateur a préparé la copie à contresigner : ouvrez-la, comparez-la à la copie '
                        + 'reçue, puis confirmez-le dans la fenêtre de contresignature.'
                    : 'La copie à contresigner est prête.');
                return null;
            });
    }

    /**
     * Prepares the copy, by the server or by this browser.
     *
     * @param {HTMLElement} area
     * @param {Window|null} tab the tab the click opened, to show the copy in
     */
    function prepare(area, tab) {
        if (isBusy(area)) return;
        setBusy(area, true);
        fail(area, null);
        say(area, 'Préparation de la copie à contresigner…');

        post(area.dataset.prepareUrl || '', bodyOf(area))
            .then(function (prepared) {
                if (prepared.state === 'ready') {
                    ready(area, prepared, 'La copie à contresigner est prête.');
                    return null;
                }
                if (tab) {
                    tab.close();
                    tab = null;
                }
                say(area, 'Le serveur ne peut pas préparer cette copie : votre navigateur la prépare. '
                    + 'Cela peut prendre une minute pour un long document.');
                return preparedInBrowser(area, prepared);
            })
            .then(function () {
                if (tab) {
                    var opener = areaOpener(area);
                    if (opener) {
                        tab.opener = null;
                        tab.location.href = opener.href;
                    } else {
                        tab.close();
                    }
                }
            }, function (/** @type {Error} */ error) {
                if (tab) tab.close();
                fail(area, error.message);
            });
    }

    /**
     * The page's link that opens this copy.
     *
     * @param {HTMLElement} area
     * @returns {HTMLAnchorElement|null}
     */
    function areaOpener(area) {
        var openers = withDocument('[data-review-copy-open]', area.dataset.documentId || '');
        return /** @type {HTMLAnchorElement|null} */ (openers[0] || null);
    }

    /**
     * The last resort, once both failed: the pages as they are, which the
     * dialog then asks the manager to confirm.
     *
     * @param {HTMLElement} area
     */
    function withoutAnnotations(area) {
        if (isBusy(area)) return;
        setBusy(area, true);
        say(area, 'Préparation des pages sans leurs annotations…');
        var body = bodyOf(area);
        body.append('without_annotations', '1');
        post(area.dataset.prepareUrl || '', body).then(function (prepared) {
            ready(area, prepared, prepared.flattened === false
                ? 'La copie sera contresignée sans ses annotations ni ses champs remplis. Ouvrez-la, puis '
                    + 'confirmez-le dans la fenêtre de contresignature.'
                : 'La copie à contresigner est prête.');
        }, function (/** @type {Error} */ error) {
            fail(area, error.message);
        });
    }

    document.addEventListener('click', function (event) {
        var target = /** @type {Element|null} */ (event.target instanceof Element ? event.target : null);
        if (!target) return;

        var opener = /** @type {HTMLAnchorElement|null} */ (target.closest('[data-review-copy-open]'));
        if (opener) {
            var area = areaOf(opener.dataset.documentId || '');
            if (!area || 'reviewCopyReady' in area.dataset) return;
            // Opened now, while the click allows it, and pointed at the copy
            // once it is ready: a tab opened after the answer is a pop-up
            // the browser blocks.
            event.preventDefault();
            var tab = isBusy(area) ? null : window.open('', '_blank');
            prepare(area, tab);
            return;
        }

        var retry = target.closest('[data-review-copy-retry]');
        if (retry) {
            var retried = /** @type {HTMLElement|null} */ (retry.closest('[data-review-copy]'));
            if (retried) prepare(retried, null);
            return;
        }

        var without = target.closest('[data-review-copy-without]');
        if (without) {
            var chosen = /** @type {HTMLElement|null} */ (without.closest('[data-review-copy]'));
            if (chosen) withoutAnnotations(chosen);
        }
    });
})();
