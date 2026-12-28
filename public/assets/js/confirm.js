/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The site's one modal question — window.ScoutMagicConfirm.
//
// Destructive actions were confirmed by window.confirm() in 91 places: the
// delegated form handler in base.html.twig, thirty-one calls across
// public/assets/js/, and sixty more inside templates' inline scripts. A
// native box is the one surface of this site that is not this site — it
// renders the origin ("127.0.0.1:8000 dit :") above a French sentence,
// labels its buttons in the browser's language rather than the page's, and
// gives « Supprimer définitivement cet album » exactly the same two grey
// buttons as « Recréer les catégories par défaut ». On iOS it is a system
// sheet that steals the whole screen. Nothing about it says which action is
// dangerous, and nothing about it can.
//
// Four modes, one dialog:
//   ask(...)    → Promise<boolean>       « Supprimer ce reçu ? »
//   prompt(...) → Promise<string|null>   « Adresse : » [______]
//   form(...)   → Promise<Object|null>   « Texte du lien » [______] [✨]
//                                         « Adresse du lien » [______]
//   inform(...) → Promise<void>          « Connexion requise » [Compris]
//
// prompt() exists so that the ban on native dialogs can be total. Two call
// sites needed a one-field answer rather than a yes/no — the rich-text
// toolbar's link URL, and the clipboard fallback that hands the visitor a
// pre-selected link to copy when navigator.clipboard is unavailable. Both
// were window.prompt(), which on mobile is the worst of the three native
// boxes.
//
// form() is the same dialog with more than one field, each with its own
// label, and optionally a small button beside a field that fills it in —
// the link dialog's « Texte du lien » and its « baguette magique » were the
// first (issue #840). A second dialog builder for them would have been the
// second dialog of the site.
//
// It renders the same modal the rest of the site uses (partials/modal.html.twig's
// conventions, down to the '{id}-title' id), in French, with the danger
// styling design.md §7.4 reserves for a destructive confirmation. On a
// confirmation, focus lands on « Annuler », never on the destructive
// button: a stray Enter after a mis-click must not delete anything. On a
// prompt, focus lands in the field, because there is nothing to destroy and
// the visitor has something to type.
//
// Loaded by base.html.twig before {% block scripts %} on every page, and
// precached by the service worker (public/sw.js) so an offline page still
// has it. IIFE exposing a global, same reasoning as api.js and toast.js.
(function () {
    var MODAL_ID = 'sm-confirm-modal';

    // The dialog currently on screen, if any: its element, its Bootstrap
    // instance when there is one, the resolve callback still owed an
    // answer, the value a dismissal resolves to, the Escape listener to
    // unbind, and the element that had the focus before it opened. Null
    // whenever no dialog is open.
    var open = null;

    // The Bootstrap dialog last told to go, which may still be on screen:
    // its hide is a transition, and the next dialog waits for its end
    // (issue #2160).
    var leaving = null;

    /**
     * The dialog's buttons. No « Annuler » when there is nothing to
     * decline: inform() says why something cannot be done, and its one
     * button acknowledges.
     *
     * @param {{confirmLabel: string, cancelLabel: string, variant: string}} opts
     * @returns {{footer: HTMLElement, confirmBtn: HTMLButtonElement, cancelBtn: (HTMLButtonElement|null)}}
     */
    function buildFooter(opts) {
        var footer = document.createElement('div');
        footer.className = 'modal-footer';
        var cancelBtn = null;
        if (opts.cancelLabel !== '') {
            cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'btn btn-outline-secondary';
            cancelBtn.textContent = opts.cancelLabel;
            // « Annuler » first in the DOM so it is the first thing a
            // screen reader and a Tab press reach (design.md §7.4).
            footer.appendChild(cancelBtn);
        }
        var confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = 'btn btn-' + opts.variant;
        confirmBtn.textContent = opts.confirmLabel;
        footer.appendChild(confirmBtn);
        return { footer: footer, confirmBtn: confirmBtn, cancelBtn: cancelBtn };
    }

    /**
     * A prompt's field with the site's « baguette » beside it (#1836): the
     * wand writes a proposal into the field — under what is already typed,
     * never over it — and the line under the field says where it came from.
     * The same contract as a form() field's `action`, for the one-field
     * dialog; the button is the AI button's (`ScoutMagicAiButton`).
     *
     * @param {HTMLInputElement} field
     * @param {FormFieldAction} action
     * @returns {HTMLElement}
     */
    function buildAssist(field, action) {
        var holder = document.createElement('div');
        holder.className = 'mt-2';
        var row = document.createElement('div');
        row.className = 'd-flex gap-2 align-items-start';
        field.classList.add('flex-grow-1');

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-secondary';
        button.title = action.label;
        button.setAttribute('aria-label', action.label);
        var icon = document.createElement('i');
        icon.className = 'bi ' + action.icon;
        icon.setAttribute('aria-hidden', 'true');
        button.appendChild(icon);

        var note = document.createElement('div');
        note.className = 'form-text mt-1';
        note.id = MODAL_ID + '-input-note';
        note.setAttribute('aria-live', 'polite');
        field.setAttribute('aria-describedby', note.id);

        /** @type {FormControl} */
        var control = {
            inputs: [field],
            value: function () { return field.value; },
            set: function (name, value) { field.value = value; },
            note: function (name, text) { note.textContent = text; },
            values: function () { return { value: field.value }; }
        };
        button.addEventListener('click', function () {
            setAssistBusy(button, true);
            void Promise.resolve(action.run(control))
                .catch(function () {
                    // A proposal that failed leaves the field as it was.
                })
                .finally(function () {
                    setAssistBusy(button, false);
                });
        });

        row.appendChild(field);
        row.appendChild(button);
        holder.appendChild(row);
        holder.appendChild(note);

        return holder;
    }

    /**
     * @param {HTMLButtonElement} button
     * @param {boolean} busy
     * @returns {void}
     */
    function setAssistBusy(button, busy) {
        var shared = /** @type {any} */ (window).ScoutMagicAiButton;
        if (shared) {
            shared.setBusy(button, busy);
        } else {
            button.disabled = busy;
        }
    }

    /**
     * The one-line or multi-line field of a prompt, with its label and, when
     * the caller offers one, the AI wand beside it (#1836). Appended to `body`.
     *
     * @param {HTMLElement} body
     * @param {{value: string, placeholder: string, inputType: string, readonly: boolean,
     *          multiline: boolean, label: string, maxLength?: number,
     *          action?: FormFieldAction}} input
     * @returns {HTMLInputElement}
     */
    function buildInput(body, input) {
        // A textarea when the answer is a few sentences — a word to a
        // renter alongside a decision — and a single line otherwise.
        /** @type {any} */
        var field = document.createElement(input.multiline ? 'textarea' : 'input');
        if (input.multiline) {
            field.rows = 3;
        } else {
            field.type = input.inputType;
        }
        field.className = input.action ? 'form-control' : 'form-control mt-2';
        field.id = MODAL_ID + '-input';
        field.value = input.value;
        field.placeholder = input.placeholder;
        field.readOnly = input.readonly;
        if (input.maxLength && input.maxLength > 0) {
            field.maxLength = input.maxLength;
        }
        if (input.label) {
            // A second sentence exists, so it is the label rather than
            // the question above it.
            var fieldLabel = document.createElement('label');
            fieldLabel.className = 'form-label mt-3 mb-0';
            fieldLabel.htmlFor = field.id;
            fieldLabel.textContent = input.label;
            body.appendChild(fieldLabel);
        } else {
            // The message is the field's label — there is no second
            // sentence to read, so pointing at it is more useful than an
            // invented one.
            field.setAttribute('aria-labelledby', MODAL_ID + '-body');
        }
        if (input.action) {
            body.appendChild(buildAssist(field, input.action));
        } else {
            body.appendChild(field);
        }
        return field;
    }

    /**
     * Builds the modal element. Not cached between calls: a dialog is
     * short-lived, and rebuilding keeps the DOM free of a hidden modal on
     * every page that never asks anything.
     *
     * @param {{message: string, title: string, confirmLabel: string, cancelLabel: string,
     *          variant: string, content?: Array<{kind?: string, tone?: string, title?: string,
     *          text?: string, items?: string[], note?: string}>,
     *          input: ({value: string, placeholder: string, inputType: string,
     *          readonly: boolean, multiline: boolean, label: string, maxLength?: number,
     *          action?: FormFieldAction}|null),
     *          fields?: FormField[]}} opts
     * @returns {{root: HTMLElement, confirmBtn: HTMLButtonElement,
     *            cancelBtn: (HTMLButtonElement|null), field: (HTMLInputElement|null),
     *            form: (FormControl|null)}}
     */
    function buildModal(opts) {
        var root = document.createElement('div');
        root.className = 'modal fade';
        root.id = MODAL_ID;
        root.tabIndex = -1;
        root.setAttribute('aria-labelledby', MODAL_ID + '-title');
        root.setAttribute('aria-describedby', MODAL_ID + '-body');

        var dialog = document.createElement('div');
        dialog.className = 'modal-dialog modal-dialog-centered';
        var content = document.createElement('div');
        content.className = 'modal-content';

        var header = document.createElement('div');
        header.className = 'modal-header';
        var title = document.createElement('h2');
        title.className = 'h5 modal-title';
        title.id = MODAL_ID + '-title';
        title.textContent = opts.title;
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.setAttribute('aria-label', 'Fermer');
        header.appendChild(title);
        header.appendChild(close);

        var body = document.createElement('div');
        body.className = 'modal-body';

        var messageEl = document.createElement('div');
        messageEl.id = MODAL_ID + '-body';
        // Plain text, always: the message is a sentence, never markup.
        // Newlines in it stay visible as line breaks.
        messageEl.style.whiteSpace = 'pre-line';
        messageEl.textContent = opts.message;
        (opts.content || []).forEach(function (block) {
            messageEl.appendChild(renderBlock(block));
        });
        body.appendChild(messageEl);

        var field = opts.input ? buildInput(body, opts.input) : null;

        var form = opts.fields?.length ? buildFields(body, opts.fields) : null;

        var buttons = buildFooter(opts);
        var footer = buttons.footer;
        var cancelBtn = buttons.cancelBtn;
        var confirmBtn = buttons.confirmBtn;

        content.appendChild(header);
        content.appendChild(body);
        content.appendChild(footer);
        dialog.appendChild(content);
        root.appendChild(dialog);

        // Each control answers for ITS dialog only: a dialog on its way out
        // stays clickable until its transition ends, and must not answer
        // the question that replaced it.
        /** @param {boolean|string|Object<string, string>} result */
        var agree = function (result) {
            if (open?.root === root) {
                settle(result);
            }
        };
        var decline = function () {
            if (open?.root === root) {
                dismiss();
            }
        };
        close.addEventListener('click', decline);
        cancelBtn?.addEventListener('click', decline);
        /** @returns {boolean|string|Object<string, string>} */
        var answer = function () {
            if (form !== null) {
                return form.values();
            }
            return field === null ? true : field.value;
        };
        confirmBtn.addEventListener('click', function () {
            agree(answer());
        });
        form?.inputs.forEach(function (input) {
            // Enter in any field agrees, as it does in a prompt.
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    agree(answer());
                }
            });
        });
        if (field !== null && !opts.input.multiline) {
            // Only for a one-line answer: in a textarea, Enter is how you
            // start a new line, not how you agree.
            field.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    agree(field.value);
                }
            });
        }

        return { root: root, confirmBtn: confirmBtn, cancelBtn: cancelBtn, field: field, form: form };
    }

    /**
     * @typedef {object} FormFieldAction
     * @property {string} label  its accessible name and tooltip
     * @property {string} icon   a Bootstrap icon class (`bi-…`)
     * @property {(control: FormControl) => (Promise<void>|void)} run
     *           what a click does; the button stays disabled until a
     *           returned promise settles, so a slow answer cannot be asked
     *           for twice
     */

    /**
     * @typedef {object} FormField
     * @property {string} name
     * @property {string} label
     * @property {string} [value]
     * @property {string} [placeholder]
     * @property {string} [inputType]
     * @property {FormFieldAction} [action]
     */

    /**
     * What a form()'s caller — and an action's run() — can do with the
     * fields while the dialog is open.
     *
     * @typedef {object} FormControl
     * @property {HTMLInputElement[]} inputs
     * @property {(name: string) => string} value
     * @property {(name: string, value: string) => void} set
     * @property {(name: string, text: string, tone?: 'muted'|'warning'|'danger') => void} note
     *           a short line under a field, read aloud; '' clears it
     * @property {() => Object<string, string>} values
     */

    /**
     * Renders form()'s fields into the body: a label, the field, the
     * optional button beside it, and the line under it that an action uses
     * to say what it found — or that it found nothing.
     *
     * @param {HTMLElement} body
     * @param {FormField[]} fields
     * @returns {FormControl}
     */
    function buildFields(body, fields) {
        /** @type {Object<string, HTMLInputElement>} */
        var byName = {};
        /** @type {Object<string, HTMLElement>} */
        var notes = {};
        /** @type {HTMLInputElement[]} */
        var inputs = [];

        /** @type {FormControl} */
        var control = {
            inputs: inputs,
            value: function (name) { return byName[name] ? byName[name].value : ''; },
            set: function (name, value) {
                if (byName[name]) {
                    byName[name].value = value;
                }
            },
            note: function (name, text, tone) {
                var note = notes[name];
                if (!note) {
                    return;
                }
                note.textContent = text;
                note.className = 'form-text mt-1 ' + ({
                    warning: 'text-warning-emphasis',
                    danger: 'text-danger'
                }[tone || ''] || '');
            },
            values: function () {
                /** @type {Object<string, string>} */
                var out = {};
                inputs.forEach(function (input) { out[input.name] = input.value; });
                return out;
            }
        };

        fields.forEach(function (spec, index) {
            var id = MODAL_ID + '-field-' + index;
            var label = document.createElement('label');
            label.className = 'form-label' + (index > 0 ? ' mt-3' : '');
            label.htmlFor = id;
            label.textContent = spec.label;

            var input = document.createElement('input');
            input.type = spec.inputType || 'text';
            input.className = 'form-control';
            input.id = id;
            input.name = spec.name;
            input.value = spec.value || '';
            input.placeholder = spec.placeholder || '';
            byName[spec.name] = input;
            inputs.push(input);

            var note = document.createElement('div');
            note.className = 'form-text mt-1';
            note.id = id + '-note';
            // Polite: what the button found is worth hearing, not worth
            // interrupting the visitor for.
            note.setAttribute('aria-live', 'polite');
            input.setAttribute('aria-describedby', note.id);
            notes[spec.name] = note;

            body.appendChild(label);
            if (spec.action) {
                var group = document.createElement('div');
                group.className = 'input-group';
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-outline-secondary';
                button.title = spec.action.label;
                button.setAttribute('aria-label', spec.action.label);
                var icon = document.createElement('i');
                icon.className = 'bi ' + spec.action.icon;
                icon.setAttribute('aria-hidden', 'true');
                button.appendChild(icon);
                var action = spec.action;
                button.addEventListener('click', function () {
                    button.disabled = true;
                    void Promise.resolve(action.run(control))
                        .catch(function () {
                            // An action that failed leaves its field as it
                            // was; the button just comes back.
                        })
                        .finally(function () {
                            button.disabled = false;
                        });
                });
                group.appendChild(input);
                group.appendChild(button);
                body.appendChild(group);
            } else {
                body.appendChild(input);
            }
            body.appendChild(note);
        });

        return control;
    }

    /**
     * One block of a structured question — what a confirmation shows when a
     * sentence is not enough: what an action concerns, the list of what it
     * changes, and its consequence set apart in colour. Generic on purpose:
     * the reenrollment settings were the first to need it (issue #796), and
     * a second dialog builder for them would have been the second dialog of
     * the site.
     *
     * Text only, always, as for the message: every string is set with
     * textContent, so nothing a caller passes is ever read as markup.
     *
     *   {kind: 'box',  tone?: 'muted'|'warning'|'success', title?, text?, items?, note?}
     *   {kind: 'list', title?, items: string[]}
     *
     * @param {{kind?: string, tone?: string, title?: string, text?: string,
     *          items?: string[], note?: string}} block
     * @returns {HTMLElement}
     */
    function renderBlock(block) {
        var el = document.createElement('div');
        var toneClass = {
            muted: 'bg-body-tertiary rounded px-3 py-2',
            warning: 'alert alert-warning py-2',
            success: 'alert alert-success py-2'
        }[block.tone || ''];
        el.className = 'mt-3 ' + (block.kind === 'box' ? (toneClass || 'bg-body-tertiary rounded px-3 py-2') : '');
        el.style.whiteSpace = 'normal';

        if (block.title) {
            var title = document.createElement(block.kind === 'list' ? 'div' : 'strong');
            if (block.kind === 'list') {
                title.className = 'small fw-semibold text-body-secondary mb-1';
            }
            title.textContent = block.title;
            el.appendChild(title);
        }
        if (block.text) {
            var text = document.createElement('div');
            text.className = block.kind === 'box' && block.title ? 'small mt-1' : '';
            text.textContent = block.text;
            el.appendChild(text);
        }
        if (block.items?.length) {
            var list = document.createElement('ul');
            list.className = 'mb-0 mt-1';
            block.items.forEach(function (item) {
                var li = document.createElement('li');
                li.textContent = item;
                list.appendChild(li);
            });
            el.appendChild(list);
        }
        if (block.note) {
            var note = document.createElement('div');
            note.className = 'small mt-1';
            note.textContent = block.note;
            el.appendChild(note);
        }

        return el;
    }

    /**
     * Answers the open dialog once and tears it down. Calling it again
     * after the first answer is a no-op — Escape landing on the same frame
     * as a click must not resolve the promise twice.
     *
     * @param {boolean|string|Object<string, string>|null} result
     * @returns {void}
     */
    function settle(result) {
        if (open === null) {
            return;
        }
        var closing = open;
        open = null;
        // Read before the element goes: once removed, the focus is on <body>.
        var focusInside = closing.root.contains(document.activeElement);

        document.removeEventListener('keydown', closing.onKeydown);
        // Give up every id straight away — the root's and the title, body
        // and field ids under it. Bootstrap removes the element only once
        // its hide transition ends, so a dialog opened in the same breath as
        // this one closes would briefly leave two of each in the document,
        // and getElementById would answer with the dying one.
        closing.root.removeAttribute('id');
        closing.root.querySelectorAll('[id^="' + MODAL_ID + '"]').forEach(function (el) {
            el.removeAttribute('id');
        });
        if (closing.instance) {
            hideDialog(closing);
        } else {
            if (closing.backdrop) {
                closing.backdrop.remove();
            }
            closing.root.remove();
        }
        // A modal hands the focus back to whatever opened it — otherwise
        // its button vanishes and the keyboard lands on <body>. Only when
        // the focus is still inside the dialog: a dialog replaced by
        // another must not pull it back. A caller that moves the focus on
        // its own (the validation dialog's first field) does so once the
        // promise resolves, after this.
        var opener = closing.opener;
        if (opener?.isConnected && focusInside) {
            opener.focus({ preventScroll: true });
        }
        closing.resolve(result);
    }

    /**
     * Takes a Bootstrap dialog off the screen, whatever stage its opening
     * has reached. Its `hidden.bs.modal` listener (see show()) removes it.
     *
     * @param {{root: HTMLElement, instance: any, started: boolean, shown: boolean, gone: boolean}} dialog
     * @returns {void}
     */
    function hideDialog(dialog) {
        if (dialog.gone) {
            // Bootstrap closed it itself (backdrop click).
            return;
        }
        if (!dialog.started) {
            // Still waiting behind the one before it: nothing to animate.
            dialog.root.remove();
            return;
        }
        leaving = dialog.root;
        // Mid-opening, Bootstrap ignores hide() without a word: the
        // `shown.bs.modal` listener hides it then.
        dialog.instance.hide();
    }

    /**
     * Closes the dialog the way every "no" closes it — the close button,
     * « Annuler », Escape, the backdrop. What that resolves to depends on
     * the mode: false for a confirmation, null for a prompt.
     *
     * @returns {void}
     */
    function dismiss() {
        if (open !== null) {
            settle(open.cancelValue);
        }
    }

    /**
     * Escape is a dismissal like any other. One function for the whole
     * module: only one dialog is ever open, and `settle()` removes this
     * listener by the reference it stored.
     *
     * @param {KeyboardEvent} e
     * @returns {void}
     */
    function onKeydown(e) {
        if (e.key === 'Escape') {
            dismiss();
        }
    }

    /**
     * Opens the dialog and returns the promise for its answer.
     *
     * Opening a second dialog while one is on screen dismisses the first —
     * two stacked dialogs would leave the visitor unable to tell which
     * question they are answering.
     *
     * @param {{message: string, title: string, confirmLabel: string, cancelLabel: string,
     *          variant: string, content?: Array<{kind?: string, tone?: string, title?: string,
     *          text?: string, items?: string[], note?: string}>,
     *          input: ({value: string, placeholder: string, inputType: string,
     *          readonly: boolean, selectOnOpen: boolean, multiline: boolean, maxLength?: number,
     *          label: string, action?: FormFieldAction}|null), fields?: FormField[]}} opts
     * @param {boolean|null} cancelValue what a dismissal resolves to
     * @returns {Promise<boolean|string|Object<string, string>|null>}
     */
    function show(opts, cancelValue) {
        dismiss();
        var opener = document.activeElement instanceof HTMLElement && document.activeElement !== document.body
            ? document.activeElement : null;

        var built = buildModal(opts);
        document.body.appendChild(built.root);
        var field = built.field;
        var input = opts.input;

        return new Promise(function (resolve) {
            function takeFocus() {
                if (built.form !== null) {
                    built.form.inputs[0].focus();
                    return;
                }
                if (field === null) {
                    // Never the destructive button — and when there is
                    // only one button, it destroys nothing (inform()).
                    (built.cancelBtn || built.confirmBtn).focus();
                    return;
                }
                field.focus();
                if (input?.selectOnOpen) {
                    field.select();
                }
            }

            var Modal = window.bootstrap?.Modal;
            var instance = null;
            var backdrop = null;
            if (Modal) {
                instance = new Modal(built.root);
            } else {
                // No Bootstrap bundle (a stripped page, or jsdom): show the
                // same markup by hand rather than fall back to the native
                // box this file exists to remove.
                built.root.classList.add('show');
                built.root.style.display = 'block';
                backdrop = document.createElement('div');
                backdrop.className = 'modal-backdrop fade show';
                document.body.appendChild(backdrop);
            }

            var dialog = {
                root: built.root,
                instance: instance,
                backdrop: backdrop,
                resolve: resolve,
                onKeydown: onKeydown,
                cancelValue: cancelValue,
                opener: opener,
                started: false,
                shown: false,
                gone: false
            };
            open = dialog;

            document.addEventListener('keydown', onKeydown);
            // Bootstrap dismisses on backdrop click for us; without it, the
            // hand-shown dialog wires the same gesture itself.
            if (!instance) {
                built.root.addEventListener('click', function (e) {
                    if (e.target === built.root) {
                        dismiss();
                    }
                });
            }

            if (!instance) {
                takeFocus();
                return;
            }

            // Both listeners speak for THIS dialog only. A closing dialog's
            // `hidden.bs.modal` arrives after the next one has opened; it
            // used to cancel that one and leave it on screen, dead (#2160).
            built.root.addEventListener('hidden.bs.modal', function () {
                dialog.gone = true;
                if (open === dialog) {
                    dismiss();
                }
                built.root.remove();
            });
            built.root.addEventListener('shown.bs.modal', function () {
                dialog.shown = true;
                if (open === dialog) {
                    takeFocus();
                } else {
                    // Answered or replaced while it was still opening.
                    instance.hide();
                }
            });

            var start = function () {
                if (open === dialog) {
                    dialog.started = true;
                    instance.show();
                }
            };
            // Two Bootstrap modals in transition at once fight over the
            // page (scroll lock, backdrop): let the previous one leave.
            if (leaving?.isConnected) {
                leaving.addEventListener('hidden.bs.modal', start, { once: true });
            } else {
                start();
            }
        });
    }

    /**
     * Asks the visitor to confirm, and resolves to their answer.
     *
     * @param {string|{message: string, title?: string, confirmLabel?: string,
     *                 cancelLabel?: string, variant?: 'danger'|'primary',
     *                 content?: Array<{kind?: string, tone?: string, title?: string,
     *                                  text?: string, items?: string[], note?: string}>}} input
     *        A bare string is the message, which is the common case;
     *        `content` adds structured blocks under it (see renderBlock()).
     * @returns {Promise<boolean>} true when confirmed, false on cancel,
     *          Escape, backdrop click or the close button.
     */
    function ask(input) {
        /** @type {{message?: string, title?: string, confirmLabel?: string, cancelLabel?: string, variant?: string,
         *          content?: Array<{kind?: string, tone?: string, title?: string, text?: string,
         *                           items?: string[], note?: string}>}} */
        var raw = typeof input === 'string' ? { message: input } : (input || {});

        return /** @type {Promise<boolean>} */ (show({
            message: raw.message || '',
            title: raw.title || 'Confirmation',
            confirmLabel: raw.confirmLabel || 'Confirmer',
            cancelLabel: raw.cancelLabel || 'Annuler',
            // Destructive by default: data-confirm exists for POSTs that
            // delete, remove, refuse or revoke (design.md §7.5), which is
            // also what nearly every call site here is doing.
            variant: raw.variant === 'primary' ? 'primary' : 'danger',
            content: Array.isArray(raw.content) ? raw.content : [],
            input: null
        }, false));
    }

    /**
     * Asks the visitor for one short value, and resolves to what they
     * typed — or null if they dismissed the dialog. The replacement for
     * window.prompt().
     *
     * @param {string|{message: string, title?: string, value?: string, placeholder?: string,
     *                 inputType?: string, readonly?: boolean, selectOnOpen?: boolean,
     *                 multiline?: boolean, label?: string, maxLength?: number,
     *                 action?: FormFieldAction,
     *                 confirmLabel?: string, cancelLabel?: string, variant?: 'danger'|'primary'}} input
     * @returns {Promise<string|null>} the value (possibly an empty string)
     *          when confirmed, null on cancel, Escape, backdrop click or
     *          the close button.
     */
    function prompt(input) {
        /** @type {{message?: string, title?: string, value?: string, placeholder?: string,
         *          inputType?: string, readonly?: boolean, selectOnOpen?: boolean,
         *          multiline?: boolean, label?: string, maxLength?: number,
         *          action?: FormFieldAction,
         *          confirmLabel?: string, cancelLabel?: string, variant?: string}} */
        var raw = typeof input === 'string' ? { message: input } : (input || {});
        var value = raw.value || '';

        return /** @type {Promise<string|null>} */ (show({
            message: raw.message || '',
            title: raw.title || 'Saisie',
            confirmLabel: raw.confirmLabel || 'Valider',
            cancelLabel: raw.cancelLabel || 'Annuler',
            // A prompt destroys nothing by itself; danger styling would be a
            // lie — unless the caller says the action behind it does, which
            // is the confirm-with-a-note case.
            variant: raw.variant === 'danger' ? 'danger' : 'primary',
            input: {
                value: value,
                placeholder: raw.placeholder || '',
                inputType: raw.inputType || 'text',
                readonly: raw.readonly === true,
                multiline: raw.multiline === true,
                label: raw.label || '',
                maxLength: raw.maxLength || 0,
                action: raw.action,
                // A pre-filled value is there to be replaced, or — in the
                // clipboard fallback — to be copied. Selecting it serves
                // both.
                selectOnOpen: raw.selectOnOpen !== false && value !== ''
            }
        }, null));
    }

    /**
     * Asks the visitor for several values at once, and resolves to them by
     * name — or null if they dismissed the dialog.
     *
     * @param {{title: string, message?: string, fields: FormField[],
     *          confirmLabel?: string, cancelLabel?: string}} input
     * @returns {Promise<Object<string, string>|null>}
     */
    function form(input) {
        return /** @type {Promise<Object<string, string>|null>} */ (show({
            message: input.message || '',
            title: input.title || 'Saisie',
            confirmLabel: input.confirmLabel || 'Valider',
            cancelLabel: input.cancelLabel || 'Annuler',
            variant: 'primary',
            input: null,
            fields: input.fields
        }, null));
    }

    /**
     * Tells the visitor why something cannot be done, with one button to
     * acknowledge it — no « Annuler », since there is nothing to decline
     * (issue #1783: an option the article's visibility rules out, a save
     * the editor refused). Not a confirmation: nothing waits on the answer
     * except what the caller does once the dialog is closed, which is why
     * every way of closing it — the button, Escape, the backdrop, the close
     * button — resolves the same way.
     *
     * @param {{title: string, message: string, confirmLabel?: string,
     *          content?: Array<{kind?: string, tone?: string, title?: string,
     *                           text?: string, items?: string[], note?: string}>}} input
     * @returns {Promise<void>} once the dialog is closed, however it was.
     */
    function inform(input) {
        return show({
            message: input.message || '',
            title: input.title || 'Information',
            confirmLabel: input.confirmLabel || 'Compris',
            cancelLabel: '',
            variant: 'primary',
            content: Array.isArray(input.content) ? input.content : [],
            input: null
        }, true).then(function () {
            return undefined;
        });
    }

    // The four functions above, as one object — exported below, and used
    // by the delegated handler through it rather than by their bare names.
    // A bare `prompt(...)` anywhere in this repository is the native box
    // this file exists to abolish, and the check that enforces that
    // (UxConventionsTest::testNoNativeBrowserDialogs) is right to read it
    // that way even here.
    var api = { ask: ask, prompt: prompt, form: form, inform: inform };

    /**
     * The wand of a note dialog whose form names `data-confirm-note-ai`
     * (#1836): asks the address for a draft and writes it under what is
     * already typed.
     *
     * @param {string} url
     * @returns {FormFieldAction}
     */
    function draftAction(url) {
        return {
            label: 'Écrire un brouillon avec l\'IA',
            icon: 'bi-magic',
            run: function (control) {
                return window.ScoutMagicApi.postJson(url, {}).then(function (res) {
                    var data = res?.data || {};
                    if (!data.success || typeof data.draft !== 'string' || data.draft === '') {
                        window.ScoutMagicToast.show('Pas de proposition de l\'IA.', { variant: 'error' });
                        return;
                    }
                    var typed = control.value('note');
                    control.set('note', typed.trim() === '' ? data.draft : typed.trimEnd() + '\n\n' + data.draft);
                    control.note('note', 'Brouillon écrit par l\'IA — relisez et complétez avant d\'envoyer.');
                });
            }
        };
    }

    /**
     * Stops the submit of any form carrying data-confirm, asks, and
     * replays it once the visitor agrees. Delegated on `document` once for
     * the whole site.
     *
     * This lived as an inline <script> in base.html.twig, and before that
     * as an identical copy in three page templates — missing from a
     * fourth, where the confirmation therefore never appeared. It is here
     * instead because it is the other half of this file: `ask()` without a
     * caller is not the site's confirmation, this is. Being a real file
     * also means jsdom can exercise it, which an inline template script
     * cannot be.
     *
     * Delegated rather than attached per form at load: a form inserted
     * later by a module's own dynamic JS (groups.js inserting a reply, or
     * "Voir plus" appending a page of them) carries the same markup, and a
     * querySelectorAll() at load time can never see it — the confirmation
     * would silently never fire for anything added after the page
     * rendered.
     *
     * Read from the form — or from the submit button that was pressed,
     * when only that one of a form's buttons needs asking (« Publier »
     * beside « Enregistrer »: one form, one irreversible button):
     *   data-confirm            the question. Required; nothing else fires without it.
     *   data-confirm-title      the dialog's title (default « Confirmation »).
     *   data-confirm-variant    `primary` for an action that destroys
     *                           nothing (« Publier »); anything else keeps
     *                           the danger styling.
     *   data-confirm-label      the wording of the agreeing button.
     *   data-confirm-note       a second question — asks for a free-text
     *                           word to send along with the decision, and
     *                           turns the dialog into a prompt. Its value
     *                           is the field's label.
     *   data-confirm-note-name  the name that word is posted under
     *                           (default `message`).
     *   data-confirm-note-maxlength  the longest note accepted, as the
     *                           field's maxlength. The server still checks:
     *                           this only stops a visitor typing past it.
     *   data-confirm-note-ai    the address that writes a DRAFT of the note
     *                           (#1836): a wand beside the field posts there
     *                           and puts the `draft` it answers under what is
     *                           already typed, never over it. `{success: false}`
     *                           says « Pas de proposition de l'IA. » and
     *                           changes nothing.
     *   data-confirm-note-value a draft already written, which opens in the
     *                           field and is forgotten once shown.
     *
     * @param {Document} doc
     */
    function delegate(doc) {
        // Attached once per document. A page that loads this file twice —
        // a template adding its own <script src> on top of base.html.twig's,
        // which has happened — would otherwise ask the same question twice,
        // the second dialog opening on top of the first.
        if (/** @type {any} */ (doc).scoutMagicConfirmDelegated === true) {
            return;
        }
        /** @type {any} */ (doc).scoutMagicConfirmDelegated = true;

        doc.addEventListener('submit', function (e) {
            var target = /** @type {HTMLElement|null} */ (e.target);
            // Carried along so a form with two submit buttons still sends
            // which one was pressed: form.submit() would drop that, and
            // skip validation with it.
            var submitter = /** @type {HTMLElement|null} */ (
                /** @type {any} */ (e).submitter || null
            );
            if (target === null) {
                return;
            }
            // Where the question is written: the form, else the button
            // that was pressed.
            /** @type {HTMLFormElement|null} */
            var form = target.closest('form[data-confirm]');
            /** @type {HTMLElement|null} */
            var host = form;
            if (form === null && submitter?.dataset.confirm !== undefined) {
                form = target.closest('form');
                host = submitter;
            }
            if (form === null || host === null || form.dataset.confirmed === '1') {
                return;
            }
            e.preventDefault();

            var replay = function () {
                form.dataset.confirmed = '1';
                try {
                    if (form.requestSubmit) {
                        form.requestSubmit(/** @type {any} */ (submitter));
                    } else {
                        form.submit();
                    }
                } finally {
                    // Only the synchronous replay is confirmed. A later
                    // decision (including after history navigation) must ask again.
                    delete form.dataset.confirmed;
                }
            };

            var note = host.dataset.confirmNote || '';
            if (note === '') {
                void api.ask({
                    message: host.dataset.confirm || '',
                    title: host.dataset.confirmTitle || undefined,
                    variant: host.dataset.confirmVariant === 'primary' ? 'primary' : 'danger',
                    confirmLabel: host.dataset.confirmLabel || 'Confirmer'
                }).then(function (confirmed) {
                    if (confirmed) {
                        replay();
                    }
                });
                return;
            }

            // The decision is still the question; the note is optional, and
            // an empty answer is a real answer — only a dismissal (null)
            // cancels. Danger styling because what is behind it is a
            // refusal or a cancellation, not a form to fill in.
            var aiUrl = host.dataset.confirmNoteAi || '';
            var preset = host.dataset.confirmNoteValue || '';
            delete host.dataset.confirmNoteValue;
            void api.prompt({
                message: host.dataset.confirm || '',
                label: note,
                multiline: true,
                value: preset,
                selectOnOpen: false,
                action: aiUrl !== '' ? draftAction(aiUrl) : undefined,
                maxLength: Number(host.dataset.confirmNoteMaxlength || 0),
                variant: 'danger',
                confirmLabel: host.dataset.confirmLabel || 'Confirmer'
            }).then(function (written) {
                if (written === null) {
                    return;
                }
                // Reused rather than appended each time: the visitor can
                // cancel, reopen and answer differently, and two hidden
                // fields of the same name would post the first one.
                var carrier = /** @type {HTMLInputElement|null} */ (
                    form.querySelector('input[type="hidden"][data-confirm-note-field]')
                );
                if (carrier === null) {
                    carrier = doc.createElement('input');
                    carrier.type = 'hidden';
                    carrier.dataset.confirmNoteField = '';
                    form.appendChild(carrier);
                }
                carrier.name = host.dataset.confirmNoteName || 'message';
                carrier.value = written;
                replay();
            });
        });
    }

    window.ScoutMagicConfirm = api;
    delegate(document);
})();
