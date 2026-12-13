/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Enregistrement impossible » — what the news editor says when a save is
// refused before it leaves the browser (issue #1783).
//
// The editor's title, summary and cover image are `required`, even for a
// draft (NewsController: every intent saves through the same checks). The
// browser enforced that on its own: it stopped the submission, named the
// FIRST missing field in a bubble, and said nothing of the others. On a
// phone, with the cover image off screen and its file input visually
// hidden, the bubble pointed at nothing visible — the author pressed
// « Enregistrer le brouillon » and saw nothing happen.
//
// So the browser's own validation still decides (the same `required`,
// `maxlength`, `type="email"`, and the custom refusals news-form-builder.js
// sets on the cover while an image is being prepared), but its report is
// replaced: every `invalid` event of one attempt is collected, and ONE
// dialog lists them all, in the editor's French labels, with the reason
// when the value is wrong rather than missing. « Compléter » closes it,
// marks the fields, scrolls to the first one and gives it the focus — for
// the cover, the visible picture rather than the hidden input.
//
// Listening for `submit` would not do: an invalid form never fires it.
// `invalid` fires on each failing control during the browser's own check,
// whatever started it — any submit button of the form, those outside it
// through form="…", Enter in a field, requestSubmit(). It does not bubble,
// so the listener is on the form, in the capture phase.
//
// Nothing here is the protection: the server checks everything again
// (Service\ArticleService), and a page without this script keeps the
// browser's own bubbles.
(function () {
    'use strict';

    // What each intent was trying to do, by the value of the submit button
    // pressed (editor.html.twig) — and « schedule », which the
    // « Programmer… » button asks for before its own dialog.
    const ACTIONS = {
        save_draft: { title: 'Enregistrement impossible', purpose: 'Pour enregistrer votre brouillon' },
        save: { title: 'Enregistrement impossible', purpose: 'Pour enregistrer l\'article' },
        publish: { title: 'Publication impossible', purpose: 'Pour publier l\'article' },
        schedule: { title: 'Programmation impossible', purpose: 'Pour programmer la publication' },
        unpublish: { title: 'Enregistrement impossible', purpose: 'Pour repasser l\'article en brouillon' },
    };

    /** What a value of the wrong kind needs, by input type. */
    const TYPE_MISMATCH = {
        email: 'cette adresse e-mail n\'est pas valide',
        url: 'cette adresse web n\'est pas valide',
    };

    /**
     * A date as the author reads it: 2026-12-31 → 31/12/2026.
     *
     * @param {string} value
     * @returns {string}
     */
    function readableBound(value) {
        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
        return match ? match[3] + '/' + match[2] + '/' + match[1] : value;
    }

    /**
     * The control's name for the author: an explicit
     * data-validation-label first, then its label without the « * »
     * marker, then what assistive technology would read.
     *
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control
     * @returns {string}
     */
    function labelOf(control) {
        if (control.dataset.validationLabel) {
            return control.dataset.validationLabel;
        }
        const label = control.labels?.[0];
        if (label) {
            const copy = /** @type {HTMLElement} */ (label.cloneNode(true));
            copy.querySelectorAll('.text-danger').forEach(function (mark) { mark.remove(); });
            let text = copy.textContent.replace(/\s+/g, ' ').trim();
            if (text.endsWith('*')) {
                text = text.slice(0, -1).trim();
            }
            if (text !== '') {
                return text;
            }
        }
        return (control.getAttribute('aria-label') || control.getAttribute('placeholder') || control.name || 'Champ').trim();
    }

    /**
     * Why the control is refused, in French — null when it is simply
     * empty, which the label alone says. The browser's own
     * validationMessage is used only for a refusal this site wrote
     * (setCustomValidity); the others are in the browser's language.
     *
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control
     * @returns {string|null}
     */
    function reasonOf(control) {
        const validity = control.validity;
        const input = /** @type {HTMLInputElement} */ (control);
        if (validity.customError) {
            return control.validationMessage;
        }
        if (validity.valueMissing) {
            return control.dataset.refusal ? 'l\'image choisie a été refusée — ' + lowerFirst(control.dataset.refusal) : null;
        }
        if (validity.typeMismatch) {
            return TYPE_MISMATCH[input.type] || 'valeur incorrecte';
        }
        if (validity.tooLong) {
            return input.maxLength + ' caractères au plus';
        }
        if (validity.tooShort) {
            return input.minLength + ' caractères au moins';
        }
        return rangeReason(input) || formatReason(control);
    }

    /**
     * A number or a date outside its bounds — null when within them.
     *
     * @param {HTMLInputElement} input
     * @returns {string|null}
     */
    function rangeReason(input) {
        const isDate = input.type === 'date' || input.type === 'datetime-local';
        if (input.validity.rangeUnderflow) {
            return (isDate ? 'au plus tôt le ' : 'au moins ') + readableBound(input.min);
        }
        if (input.validity.rangeOverflow) {
            return (isDate ? 'au plus tard le ' : 'au plus ') + readableBound(input.max);
        }
        return null;
    }

    /**
     * A value the browser could not read, or that does not match the
     * expected format.
     *
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control
     * @returns {string}
     */
    function formatReason(control) {
        if (control.validity.badInput) {
            return 'valeur incomplète ou incorrecte';
        }
        if (control.validity.patternMismatch) {
            return control.getAttribute('title') || 'format incorrect';
        }
        return 'valeur incorrecte';
    }

    /**
     * @param {string} text
     * @returns {string}
     */
    function lowerFirst(text) {
        return text.charAt(0).toLowerCase() + text.slice(1);
    }

    /**
     * One line of the summary, and whether the value is wrong rather than
     * missing.
     *
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control
     * @returns {{text: string, invalid: boolean}}
     */
    function describe(control) {
        const reason = reasonOf(control);
        return reason === null
            ? { text: labelOf(control), invalid: false }
            : { text: labelOf(control) + ' : ' + reason, invalid: true };
    }

    /**
     * Where the author is sent back to: the control itself, or the
     * visible element standing for it (data-validation-target — the
     * cover's picture for its hidden file input).
     *
     * @param {HTMLElement} control
     * @returns {HTMLElement}
     */
    function targetOf(control) {
        const id = control.dataset.validationTarget;
        const target = id ? document.getElementById(id) : null;
        return target || control;
    }

    /**
     * @param {HTMLElement} control
     * @param {boolean} marked
     * @returns {void}
     */
    function mark(control, marked) {
        control.classList.toggle('is-invalid', marked);
        if (marked) {
            control.setAttribute('aria-invalid', 'true');
        } else {
            control.removeAttribute('aria-invalid');
        }
        const target = targetOf(control);
        if (target !== control) {
            target.classList.toggle('news-invalid-target', marked);
        }
    }

    /**
     * Brings the author to the first field to fix, and puts the focus
     * in it.
     *
     * @param {HTMLElement} control
     * @returns {void}
     */
    function goTo(control) {
        const target = targetOf(control);
        target.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
        control.focus({ preventScroll: true });
    }

    /**
     * @param {HTMLFormElement} form
     * @returns {void}
     */
    function init(form) {
        let intent = 'save';
        /** @type {HTMLElement|null} */
        let submitter = null;
        /** @type {Array<HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement>} */
        let refused = [];
        let reporting = false;

        // The button that started the attempt — clicked, or pressed by
        // Enter (implicit submission clicks the form's default button).
        // In the capture phase, before anything else decides anything.
        document.addEventListener('click', function (event) {
            const button = /** @type {HTMLElement} */ (event.target).closest?.('button');
            if (!button) return;
            if (button.matches('[data-news-schedule]')) {
                intent = 'schedule';
                submitter = button;
            } else if (button.type === 'submit' && /** @type {HTMLButtonElement} */ (button).form === form) {
                intent = /** @type {HTMLButtonElement} */ (button).value || 'save';
                submitter = button;
            }
        }, true);

        form.addEventListener('invalid', function (event) {
            // The browser's bubble names one field: this replaces it.
            event.preventDefault();
            const control = /** @type {HTMLInputElement} */ (event.target);
            const sameGroup = control.type === 'radio'
                ? refused.some(function (c) { return c.type === 'radio' && c.name === control.name; })
                : refused.includes(control);
            if (!sameGroup) {
                refused.push(control);
            }
            if (!reporting) {
                reporting = true;
                // A task, not a microtask: the browser fires `invalid` at
                // each control in turn, and a microtask would run after
                // the first listener returns — a summary of one.
                setTimeout(function () {
                    const controls = refused;
                    refused = [];
                    reporting = false;
                    report(controls);
                }, 0);
            }
        }, true);

        /** Makes the refused attempt again, with the same button. */
        function retry() {
            if (submitter) {
                submitter.click();
            } else {
                form.requestSubmit();
            }
        }

        /**
         * @param {Array<HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement>} controls
         * @returns {void}
         */
        function report(controls) {
            // A field can turn valid between its `invalid` event and this
            // report (a cover image whose preparation ends meanwhile): it
            // is no longer listed nor marked.
            controls = controls.filter(function (control) { return !control.validity.valid; });
            if (controls.length === 0) {
                // Everything turned valid meanwhile: the attempt was
                // refused for nothing, so it is made again rather than
                // left without an answer.
                retry();
                return;
            }
            const key = intent === 'save' && form.dataset.articleState === 'draft' ? 'save_draft' : intent;
            const action = ACTIONS[key] || ACTIONS.save;
            const lines = controls.map(describe);
            const anyInvalid = lines.some(function (line) { return line.invalid; });
            const confirm = window.ScoutMagicConfirm;

            controls.forEach(function (control) { mark(control, true); });

            if (!confirm?.inform) {
                // No dialog on this page (a script that failed to load):
                // still never a silent refusal.
                window.ScoutMagicToast?.show(action.title + ' : ' + lines.map(function (l) { return l.text; }).join(', '),
                    { variant: 'error' });
                goTo(controls[0]);
                return;
            }

            void confirm.inform({
                title: action.title,
                message: action.purpose + ', veuillez ' + (anyInvalid ? 'compléter ou corriger' : 'compléter')
                    + ' les éléments suivants :',
                content: [{ kind: 'list', items: lines.map(function (line) { return line.text; }) }],
                confirmLabel: 'Compléter',
            }).then(function () {
                goTo(controls[0]);
            });
        }

        // A mark goes as soon as the field is acceptable — typed into or
        // chosen. A file is judged only once settled: at its `change` (seen
        // here first, in the capture phase) the image is not yet prepared,
        // and it may still be refused, which must leave the mark in place.
        ['input', 'change', 'news:image-settled'].forEach(function (type) {
            form.addEventListener(type, function (event) {
                const control = /** @type {HTMLInputElement} */ (event.target);
                if (control.getAttribute?.('aria-invalid') !== 'true') return;
                if (control.type === 'file' && type !== 'news:image-settled') return;
                if (control.validity.valid) mark(control, false);
            }, true);
        });
    }

    function start() {
        const form = /** @type {HTMLFormElement|null} */ (document.getElementById('news-editor-form'));
        if (form) init(form);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
