/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Acheminement » (issue #1831, mock-up
// docs/chantiers/maquettes/acheminement-exceptions.html).
//
// Two dialogs need script; the exception dialogs are plain forms.
//
// **« Ordre par défaut » edits a draft.** Moving a relay or switching it
// off changes nothing until « Enregistrer »; « Annuler » (or closing the
// dialog) puts the dialog back as the page rendered it. Saving goes
// through the two endpoints the chains already had — one re-order per
// lane, then the switches, the ones turned ON first so that a lane is
// never left with nothing active between two requests — and reloads the
// page, whose table is drawn by the server.
//
// **« Nouvelle exception »** switches between the family select and the
// domain field, and says when a typed domain is one of a family's public
// aliases. The aliases come from the page (public knowledge written in the
// code), never from a request: nothing typed here leaves the browser
// before « Enregistrer ».
(function () {
    'use strict';

    /**
     * @param {HTMLElement} list
     */
    function refreshLane(list) {
        var rows = /** @type {HTMLElement[]} */ (Array.from(list.querySelectorAll('li[data-id]')));
        var rank = 0;
        rows.forEach(function (row, index) {
            var input = /** @type {HTMLInputElement} */ (row.querySelector('[data-active]'));
            var active = input.checked;
            var rankNode = row.querySelector('[data-rank]');
            if (active) {
                rank++;
            }
            if (rankNode) {
                rankNode.textContent = active ? rank + '.' : '';
            }
            row.classList.toggle('text-body-secondary', !active);

            var local = row.dataset.local === '1';
            var next = rows[index + 1];
            var up = /** @type {HTMLButtonElement} */ (row.querySelector('[data-move="up"]'));
            var down = /** @type {HTMLButtonElement} */ (row.querySelector('[data-move="down"]'));
            // The local send stays where it is, last: it is the last resort
            // of every lane (mock-up), never something to put in front.
            up.disabled = index === 0 || local;
            down.disabled = local || !next || next.dataset.local === '1';

            var discouraged = row.querySelector('[data-discouraged]');
            if (discouraged) {
                discouraged.classList.toggle('d-none', !active);
            }
        });

        var fieldset = list.closest('fieldset');
        var empty = fieldset ? fieldset.querySelector('[data-lane-empty]') : null;
        if (empty) {
            empty.classList.toggle('d-none', rank > 0 || rows.length === 0);
        }

        return rank;
    }

    /**
     * @param {HTMLElement} editor
     */
    function bindDefaultEditor(editor) {
        var modal = editor.closest('.modal');
        var pristine = editor.innerHTML;

        function lists() {
            return /** @type {HTMLElement[]} */ (Array.from(editor.querySelectorAll('[data-lane-list]')));
        }

        function bind() {
            lists().forEach(function (list) {
                refreshLane(list);
            });
        }

        editor.addEventListener('click', function (event) {
            var button = /** @type {HTMLElement} */ (event.target).closest('[data-move]');
            if (!(button instanceof HTMLButtonElement) || button.disabled) {
                return;
            }
            var row = /** @type {HTMLElement} */ (button.closest('li[data-id]'));
            var list = /** @type {HTMLElement} */ (row.parentElement);
            if (button.dataset.move === 'up' && row.previousElementSibling) {
                list.insertBefore(row, row.previousElementSibling);
            } else if (button.dataset.move === 'down' && row.nextElementSibling) {
                list.insertBefore(row.nextElementSibling, row);
            }
            refreshLane(list);
            // Keep the focus on the moved relay, on whichever of its two
            // buttons is still usable.
            var direction = button.dataset.move;
            var same = /** @type {HTMLButtonElement} */ (row.querySelector('[data-move="' + direction + '"]'));
            var other = /** @type {HTMLButtonElement} */ (
                row.querySelector('[data-move]:not([data-move="' + direction + '"])')
            );
            (same.disabled ? other : same).focus();
        });

        editor.addEventListener('change', function (event) {
            var input = /** @type {HTMLElement} */ (event.target);
            if (input.matches('[data-active]')) {
                refreshLane(/** @type {HTMLElement} */ (input.closest('[data-lane-list]')));
            }
        });

        if (modal) {
            modal.addEventListener('hidden.bs.modal', function () {
                // Part of a save already went through: the page as
                // rendered no longer matches the server, so it is read again
                // rather than put back.
                // Closed while a save is still on its way: whatever it
                // stores, the page is read again once it has finished, never
                // before (a reload now would miss what is still on its way).
                if (editor.dataset.saving === '1') {
                    editor.dataset.closed = '1';
                    return;
                }
                if (editor.dataset.stored === '1') {
                    window.location.reload();
                    return;
                }
                editor.innerHTML = pristine;
                bind();
            });
        }

        var save = modal ? modal.querySelector('[data-save-default]') : null;
        if (save instanceof HTMLButtonElement) {
            var button = save;
            button.addEventListener('click', function () {
                void saveDefault(editor, button);
            });
        }

        bind();
    }

    /**
     * @param {HTMLElement} editor
     * @param {HTMLButtonElement} save
     */
    async function saveDefault(editor, save) {
        var error = /** @type {HTMLElement} */ (editor.querySelector('[data-error]'));
        error.classList.add('d-none');

        var lists = /** @type {HTMLElement[]} */ (Array.from(editor.querySelectorAll('[data-lane-list]')));
        if (lists.some(function (list) { return refreshLane(list) === 0 && list.querySelector('li[data-id]'); })) {
            error.textContent = 'Chaque voie doit garder au moins un fournisseur actif.';
            error.classList.remove('d-none');
            return;
        }

        var base = editor.dataset.routingUrl || '';
        save.disabled = true;

        /** @typedef {{url: string, body: object, row?: HTMLElement, enabled?: string, list?: HTMLElement, order?: string}} SaveCall */
        /** @type {SaveCall[]} */
        var orders = [];
        /** @type {SaveCall[]} */
        var enables = [];
        /** @type {SaveCall[]} */
        var disables = [];

        lists.forEach(function (list) {
            var fieldset = /** @type {HTMLElement} */ (list.closest('fieldset'));
            var lane = fieldset.dataset.lane || '';
            var rows = /** @type {HTMLElement[]} */ (Array.from(list.querySelectorAll('li[data-id]')));
            if (rows.length === 0) {
                return;
            }
            var ids = rows.map(function (row) { return Number.parseInt(row.dataset.id || '', 10); });
            // An order the server already holds is not sent again: each
            // reorder is a line in the security journal, and saving an
            // untouched dialog would record changes nobody made.
            if (ids.join(',') !== list.dataset.storedOrder) {
                orders.push({
                    url: base + '/' + encodeURIComponent(lane) + '/ordre',
                    body: { ids: ids },
                    list: list,
                    order: ids.join(',')
                });
            }
            rows.forEach(function (row) {
                var active = /** @type {HTMLInputElement} */ (row.querySelector('[data-active]')).checked;
                if (active === (row.dataset.enabled === '1')) {
                    return;
                }
                var call = {
                    url: base + '/' + encodeURIComponent(lane) + '/activation',
                    body: { id: Number.parseInt(row.dataset.id || '', 10), active: active },
                    row: row,
                    enabled: active ? '1' : '0'
                };
                (active ? enables : disables).push(call);
            });
        });

        var calls = orders.concat(enables, disables);
        editor.dataset.saving = '1';
        for (const done of calls) {
            const res = await window.ScoutMagicApi.postJson(done.url, done.body);
            if (!res.ok || res.data?.success !== true) {
                delete editor.dataset.saving;
                if (editor.dataset.closed === '1') {
                    window.location.reload();
                    return;
                }
                error.textContent = res.data?.error
                    || 'L’enregistrement n’a pas abouti. Rechargez la page pour voir ce qui a été pris en compte.';
                error.classList.remove('d-none');
                save.disabled = false;
                return;
            }
            // Each switch is stored on its own: once one has gone through,
            // the row's state is the server's, so a retry after a later
            // failure compares against it rather than against page load.
            editor.dataset.stored = '1';
            if (done.row && done.enabled) {
                done.row.dataset.enabled = done.enabled;
            }
            if (done.list && done.order !== undefined) {
                done.list.dataset.storedOrder = done.order;
            }
        }

        window.location.reload();
    }

    /**
     * @param {HTMLFormElement} form
     */
    function bindNewException(form) {
        var family = /** @type {HTMLSelectElement|null} */ (form.querySelector('#new-family'));
        var domain = /** @type {HTMLInputElement|null} */ (form.querySelector('#new-domain'));
        var hint = form.querySelector('#new-domain-hint');
        var radios = /** @type {HTMLInputElement[]} */ (Array.from(form.querySelectorAll('input[name="kind"]')));
        /** @type {Record<string, string>} */
        var aliases = {};
        try {
            aliases = JSON.parse(domain?.dataset.aliases || '{}');
        } catch {
            aliases = {};
        }

        function sync() {
            var kind = radios.find(function (radio) { return radio.checked; });
            var isFamily = kind ? kind.value === 'family' : false;
            if (family) {
                family.disabled = !isFamily;
                if (isFamily && family.selectedOptions.length && family.selectedOptions[0].disabled) {
                    var free = Array.from(family.options).find(function (option) { return !option.disabled; });
                    if (free) {
                        family.value = free.value;
                    }
                }
            }
            if (domain) {
                domain.disabled = isFamily;
                domain.required = !isFamily;
            }
        }

        radios.forEach(function (radio) { radio.addEventListener('change', sync); });

        if (domain && hint) {
            domain.addEventListener('input', function () {
                var value = domain.value.trim().toLowerCase().replace(/\.$/, '');
                var owner = Object.hasOwn(aliases, value) ? aliases[value] : '';
                hint.textContent = owner
                    ? '⚠ ' + value + ' fait déjà partie de la famille ' + owner + '. Une exception exacte remplacera '
                        + 'la règle ' + owner + ' pour ce seul domaine, sur les trois voies.'
                    : '';
            });
        }

        var modal = form.closest('.modal');
        if (modal) {
            modal.addEventListener('shown.bs.modal', function () {
                var focus = domain && !domain.disabled ? domain : family;
                if (focus) {
                    focus.focus();
                }
            });
        }

        sync();
    }

    function init() {
        var editor = document.getElementById('routing-default-editor');
        if (editor) {
            bindDefaultEditor(editor);
        }
        var form = document.querySelector('form[data-routing-new]');
        if (form instanceof HTMLFormElement) {
            bindNewException(form);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
