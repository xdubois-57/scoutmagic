/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Envoi en cours… » — the one way this site says a form is working, and
// the one thing that stops a second tap sending the same file twice
// (issue #756).
//
// The case it was written for: a camp photo on a phone. The visitor picks
// a 4 MB image, presses Envoyer, and for several seconds the page looks
// exactly as it did before — same button, same label, nothing moving. So
// they press it again, and the unit gets the photo twice.
//
// Opt-in, per form: `<form data-submit-lock>`. A form without it behaves
// as it always did, which is why adding this file to a page changes
// nothing until a form asks.
//
// On the first submit, and only the first:
//
//  - every submit button in the form is disabled, so the second tap
//    reaches nothing. Disabled, not merely greyed: a `pointer-events`
//    trick still submits from the keyboard.
//  - the button's label becomes « Envoi en cours… » (or whatever
//    `data-submit-lock-label` says), beside a spinner. The words are what
//    carry it: a spinner alone is invisible to a screen reader and
//    indistinguishable from a decoration to anybody who has not noticed
//    it start.
//  - the form gets `aria-busy="true"`, and the file inputs inside it are
//    locked too — changing the file while its own upload is in flight is
//    the ambiguous state the issue asks to close.
//
// There is deliberately no timeout that unlocks it. These forms post and
// navigate: success and server-side refusal BOTH replace the page, which
// is what returns the button to normal. The one way a locked form can
// come back into view is the back button restoring it from the history
// cache, and `pageshow` is where that is undone — without it, going back
// to this page shows a button that can never be pressed again.

(function () {
    // The attribute name in full, NOT a `dataset` key, and used through
    // get/set/has/removeAttribute on purpose. Sonar's `javascript:S7761`
    // asks for `.dataset` here and is wrong for this one: the same marker
    // is also a CSS attribute selector below
    // (`form[data-submit-lock-engaged]`), which `pageshow` needs to find
    // every locked form in the document. Through `dataset` the marker
    // would be spelled two ways — camelCase for the property, kebab-case
    // for the selector — and this constant could no longer serve both.
    // `submitLockBound` further down IS a dataset key, because nothing
    // ever selects on it.
    var LOCKED = 'data-submit-lock-engaged';
    var DEFAULT_LABEL = 'Envoi en cours…';

    /**
     * How long a lock may stand before the page says how to get out of
     * it. See `hint()` for why this reveals a sentence and does NOT
     * unlock, and why the delay is this generous.
     */
    var HINT_AFTER_MS = 60000;

    var HINT_CLASS = 'form-submit-lock-hint';

    /**
     * What each locked button held before it said « Envoi en cours… »,
     * as NODES. See lock() for why not as markup.
     *
     * @type {WeakMap<Element, ChildNode[]>}
     */
    var idleNodes = new WeakMap();

    /**
     * The pending « it is taking a while » timer of each locked form, so
     * unlocking cancels it and a second submit does not stack a second.
     *
     * @type {WeakMap<HTMLFormElement, number>}
     */
    var hintTimers = new WeakMap();

    /**
     * Every control that can send this form. `(HTMLButtonElement|
     * HTMLInputElement)[]` rather than buttons alone, because the
     * selector's last clause matches `input[type="submit"]` — same shape
     * as offline-nav.js's own submit-control query.
     *
     * @param {HTMLFormElement} form
     * @returns {(HTMLButtonElement|HTMLInputElement)[]}
     */
    function submitButtons(form) {
        return /** @type {(HTMLButtonElement|HTMLInputElement)[]} */ (
            Array.from(
                form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]')
            )
        );
    }

    /**
     * @param {HTMLFormElement} form
     * @returns {HTMLInputElement[]}
     */
    function fileInputs(form) {
        return /** @type {HTMLInputElement[]} */ (
            Array.from(form.querySelectorAll('input[type="file"]'))
        );
    }

    /**
     * Says how to get out of a lock that is never going to end, WITHOUT
     * unlocking — and the difference is the whole point.
     *
     * There is a third ending to a submit, besides « the page is replaced »
     * and « the back button brings it back ». The visitor can abort the
     * navigation while it is still in flight: Escape, the browser's stop
     * button. The current document is then never left, so `pageshow` never
     * fires, and nothing else here would ever release the form: the button
     * reads « Envoi en cours… » and the file input is disabled too, so
     * the file cannot even be picked again. Only a reload recovers, and
     * nothing on the page says so. Raised in review on the pull request
     * for issue #756, on the camp-photos form — a multi-megabyte upload
     * on a phone, which is this file's own reason for existing.
     *
     * **A timer that unlocked instead would give the bug back.** Nothing
     * distinguishes « aborted » from « still uploading » for a form that
     * posts and navigates: there is no event for an abort, and no reply to
     * wait for. An unlock on a timer would therefore fire in the middle of
     * the slow uploads this file was written for, re-enable the button,
     * and let the unit receive the photo twice — trading a state a reload
     * fixes for a duplicate nobody can undo. So the lock stands, and the
     * page explains itself.
     *
     * The delay is long on purpose: the sentence must not appear over an
     * upload that is merely slow, only over one that is plainly not
     * finishing. It is true either way — it reports the wait and offers
     * the reload, it does not claim a failure.
     *
     * @param {HTMLFormElement} form
     * @returns {void}
     */
    function hint(form) {
        if (form.querySelector('.' + HINT_CLASS) !== null) {
            return;
        }

        var note = document.createElement('p');
        note.className = HINT_CLASS + ' small text-muted mt-2 mb-0';
        // Announced when it appears, not read over the whole form: the
        // visitor is waiting and watching, and this is the one new thing.
        note.setAttribute('role', 'status');
        note.textContent =
            'L\'envoi est plus long que prévu. S\'il ne se termine pas, '
            + 'rechargez la page pour réessayer.';
        form.appendChild(note);
    }

    /**
     * @param {HTMLFormElement} form
     * @returns {void}
     */
    function lock(form) {
        form.setAttribute(LOCKED, '1');
        form.setAttribute('aria-busy', 'true');

        window.clearTimeout(hintTimers.get(form));
        hintTimers.set(form, window.setTimeout(function () {
            // Still locked a minute later: either a very slow upload or
            // an abort nothing can see. The sentence suits both.
            if (form.hasAttribute(LOCKED)) {
                hint(form);
            }
        }, HINT_AFTER_MS));

        var label = form.dataset.submitLockLabel || DEFAULT_LABEL;

        submitButtons(form).forEach(function (button) {
            // The original CHILD NODES, kept so `pageshow` can put them
            // back — not their markup. Saving `innerHTML` and assigning it
            // again is a « DOM text reinterpreted as HTML » sink, which
            // CodeQL flagged at HIGH on this very file: the round trip
            // re-parses as markup whatever the button happened to contain,
            // and a button renders content a template produced from
            // user-controlled data (AGENTS.md § CodeQL: a value is not safe
            // because it came from your own template). Moving the nodes
            // aside parses nothing at all.
            if (!idleNodes.has(button)) {
                idleNodes.set(button, Array.from(button.childNodes));
            }

            var spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm me-1';
            spinner.setAttribute('aria-hidden', 'true');

            var text = document.createElement('span');
            // textContent, never markup: the label comes from a data
            // attribute, which is author input.
            text.textContent = label;

            button.replaceChildren(spinner, text);
        });

        // DEFERRED, and this is load-bearing: do not inline any of it.
        //
        // The browser builds the form's entry list — the request body —
        // AFTER the `submit` event finishes dispatching, and skips every
        // control that is disabled at that moment. Disabling anything
        // here, synchronously, therefore drops it from the very request
        // this lock exists to protect.
        //
        // That holds for the SUBMIT BUTTON too, and the rule is not
        // waived because the button is the submitter: a named one
        // (`<button type="submit" name="action" value="publier">`, the
        // multi-action shape used elsewhere in this codebase) loses its
        // field, and the server then reads no action at all.
        // `submit-once.js` already documents and defers exactly this for
        // buttons; this file disabled them inline until a review caught
        // it.
        //
        // Measured rather than reasoned, twice, driven through Chromium
        // against a real POST:
        //
        //   file input disabled inline  → no `name="photo"` part at all
        //   named button disabled inline → body `title=…`, no `action`
        //   both deferred as below       → both present
        //
        // A jsdom test cannot see it — jsdom does not implement
        // entry-list construction — which is why the tests beside this
        // one assert instead that both are still ENABLED while the
        // handler runs, and disabled on the next task.
        //
        // The second tap is still refused in the meantime: `lock()` sets
        // the LOCKED attribute synchronously above, and the submit
        // handler turns back anything that arrives while it is there. The
        // button's `disabled` is the visible half of that guard, never
        // the whole of it.
        setTimeout(function () {
            submitButtons(form).forEach(function (button) {
                button.disabled = true;
            });
            fileInputs(form).forEach(function (input) {
                input.disabled = true;
            });
        }, 0);
    }

    /**
     * @param {HTMLFormElement} form
     * @returns {void}
     */
    function unlock(form) {
        form.removeAttribute(LOCKED);
        form.removeAttribute('aria-busy');

        window.clearTimeout(hintTimers.get(form));
        hintTimers.delete(form);
        var note = form.querySelector('.' + HINT_CLASS);
        if (note !== null) {
            note.remove();
        }

        submitButtons(form).forEach(function (button) {
            var idle = idleNodes.get(button);
            if (idle !== undefined) {
                button.replaceChildren(...idle);
                idleNodes.delete(button);
            }
            button.disabled = false;
        });

        fileInputs(form).forEach(function (input) {
            input.disabled = false;
        });
    }

    /**
     * A creation form (« creation_token », Core\Creation\CreationGuard) sent
     * once, then brought back by the back button: its token names the
     * object that send created, and sending the page again as it stands
     * leads there. The first thing changed on it makes it another creation
     * — the brother of the child just registered — and so draws another
     * token; kept, it would answer « Merci » and create nothing.
     *
     * @param {HTMLFormElement} form
     * @returns {void}
     */
    function renewTokenOnChange(form) {
        var token = /** @type {HTMLInputElement|null} */ (form.querySelector('input[name="creation_token"]'));
        if (token === null || typeof crypto === 'undefined' || typeof crypto.randomUUID !== 'function') {
            return;
        }
        var renew = function () {
            form.removeEventListener('input', renew);
            form.removeEventListener('change', renew);
            token.value = crypto.randomUUID();
        };
        form.addEventListener('input', renew);
        form.addEventListener('change', renew);
    }

    /**
     * @param {ParentNode} [root]
     * @returns {void}
     */
    function bind(root) {
        var scope = root || document;
        var forms = /** @type {HTMLFormElement[]} */ (
            Array.from(scope.querySelectorAll('form[data-submit-lock]'))
        );

        forms.forEach(function (form) {
            if (form.dataset.submitLockBound === '1') {
                return;
            }
            form.dataset.submitLockBound = '1';

            form.addEventListener('submit', function (event) {
                // Already sending: this is the second tap, and it stops
                // here. Disabling the button covers the ordinary case;
                // this covers Enter in a text field, and a submit() a
                // script somewhere else might call.
                if (form.hasAttribute(LOCKED)) {
                    event.preventDefault();
                    return;
                }

                // Something that ran BEFORE this listener refused the
                // submit — a capture-phase hook, or a listener bound to
                // this form earlier. Nothing is being sent, so nothing
                // should look like it is.
                if (event.defaultPrevented) {
                    return;
                }

                lock(form);

                // And something that runs AFTER it may refuse too, which
                // this listener cannot see at the line above: it is bound
                // to the FORM, so it fires at the target, while
                // `confirm.js` implements `data-confirm` on `document` in
                // the bubble phase — strictly later. `defaultPrevented`
                // is therefore always false up there when a confirmation
                // is about to intercept.
                //
                // Measured through Chromium on a form carrying both
                // attributes, before this check existed:
                //
                //   « Annuler » → no POST, form still locked, button
                //                  stuck on « Envoi en cours… » for the
                //                  life of the page (only `pageshow`
                //                  unlocks, and the page never left)
                //   « Publier » → NO POST EITHER: confirm.js replays the
                //                  submit with requestSubmit(), this
                //                  listener saw the marker and cancelled
                //                  the replay. The form never sent
                //                  anything at all.
                //
                // Read once the whole dispatch is over, the answer is
                // knowable: the event object keeps `defaultPrevented`, so
                // a refusal from any phase shows up here and the lock is
                // undone. The marker still goes up synchronously above,
                // so the second tap is refused in the meantime.
                //
                // **This is why a form sent with `fetch` must not opt in.**
                // `defaultPrevented` says « the browser was stopped from
                // sending this », which covers a refusal AND a request
                // somebody else has already started. The two cannot be
                // told apart from here, and reading it as a refusal
                // releases the button while the upload is in flight — the
                // double submit this file exists to close. Such a form is
                // guarded by `api.withDisabled`, which holds the button
                // for exactly as long as the request lasts, and
                // `UxConventionsTest::testNoAsyncFormOptsIntoTheSubmitLock`
                // keeps the two apart.
                setTimeout(function () {
                    if (event.defaultPrevented) {
                        unlock(form);
                    }
                }, 0);
            });
        });
    }

    // The back button restoring a page that was locked when it left.
    // `persisted` is the history cache; Safari also fires this on an
    // ordinary load, where there is nothing locked to undo.
    window.addEventListener('pageshow', function () {
        Array.from(document.querySelectorAll('form[' + LOCKED + ']')).forEach(function (element) {
            var form = /** @type {HTMLFormElement} */ (element);
            var buttons = submitButtons(form);

            // Only the instance that LOCKED a form can put its buttons
            // back: the nodes they held live in this copy's own WeakMap.
            // A page carrying a second copy of this script would
            // otherwise have its first listener clear the marker and
            // leave every button reading « Envoi en cours… » for good,
            // because the next listener then finds no form to unlock.
            // So an instance that does not recognise a form leaves it
            // alone, marker included, for the one that does.
            var mine = buttons.length === 0 || buttons.some(function (button) {
                return idleNodes.has(button);
            });
            if (mine) {
                unlock(form);
                renewTokenOnChange(form);
            }
        });
    });

    window.ScoutMagicFormSubmitLock = { bind: bind, lock: lock, unlock: unlock };

    bind(document);
})();
