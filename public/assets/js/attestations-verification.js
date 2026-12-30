/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The attestations verification screen
// (modules/attestations/views/batch.html.twig).
//
// Three behaviours, and each one exists because getting it wrong publishes
// a batch nobody can audit afterwards — a certificate is readable by its
// family and by nobody else once it is out.
//
//  1. FILTERING HIDES, IT NEVER REMOVES. A filtered row keeps its checkbox
//     and its state. If the filter took nodes out of the DOM, unticking the
//     animateurs and then filtering on « Scout » would silently erase the
//     decisions already taken, and the batch would go out short with
//     nothing on screen saying so.
//
//  2. THE BULK COMMAND ACTS ON WHAT IS SHOWN, AND ITS LABEL SAYS HOW MANY.
//     « Tout désélectionner » on a filtered screen reads as the whole batch
//     and touches part of it. The label carries the count of rows it will
//     tick or untick, and the count shown when some cannot be, recomputed on
//     every change. A row « à vérifier » is one of them (issue #2157): it
//     starts unticked, and ticking the lot is the reader's explicit choice.
//
//  3. UNRESOLVED ROWS ARE NEVER HIDDEN. A row with no member, or whose
//     function is in doubt, has no function to filter on, so any filter
//     would take it away — and it is exactly the row somebody still has to
//     deal with. The bulk command leaves it alone while a filter is on:
//     « les Scouts » must not tick somebody who may not be one.
//
// The counters follow: « N affichées sur M » is about the filter, « N à
// distribuer » is about the batch, and only the second one decides anything.
(function () {
    var FILTER_ID = 'attestations-function-filter';
    var LIST_ID = 'attestations-lines';
    var VISIBLE_COUNT_ID = 'attestations-visible-count';
    var SELECTED_COUNT_ID = 'attestations-selected-count';
    var PUBLISH_ID = 'attestations-publish';
    var PUBLISH_COUNT_ID = 'attestations-publish-count';
    var PUBLISH_NOUN_ID = 'attestations-publish-noun';
    var PENDING_COUNT_ID = 'attestations-pending-count';
    var TOGGLE_ID = 'attestations-toggle-visible';
    var HIDDEN_CLASS = 'd-none';

    /**
     * @param {HTMLElement} list
     * @returns {HTMLElement[]}
     */
    function rowsOf(list) {
        return /** @type {HTMLElement[]} */ (
            Array.prototype.slice.call(list.querySelectorAll('.attestations-line'))
        );
    }

    /**
     * @param {HTMLElement} row
     * @returns {boolean}
     */
    function isVisible(row) {
        return !row.classList.contains(HIDDEN_CLASS);
    }

    /**
     * @param {HTMLElement} row
     * @returns {HTMLInputElement|null}
     */
    function checkboxOf(row) {
        return /** @type {HTMLInputElement|null} */ (row.querySelector('.attestations-line-check'));
    }

    /**
     * A row is shown when nothing is filtered, when its own function is
     * among the chosen ones, or when it is one of the rows that must never
     * be filtered away at all.
     *
     * @param {HTMLElement} row
     * @param {string[]} selectedFunctions
     * @returns {boolean}
     */
    function shouldShow(row, selectedFunctions) {
        if (row.dataset.alwaysVisible === '1') {
            return true;
        }
        if (selectedFunctions.length === 0) {
            return true;
        }
        return selectedFunctions.includes(row.dataset.function || '');
    }

    /**
     * @param {HTMLElement[]} rows
     * @param {string[]} selectedFunctions
     * @returns {number} how many rows are now shown
     */
    function applyFilter(rows, selectedFunctions) {
        var shown = 0;
        rows.forEach(function (row) {
            var show = shouldShow(row, selectedFunctions);
            row.dataset.outsideFilter = selectedFunctions.length > 0
                && !selectedFunctions.includes(row.dataset.function || '') ? '1' : '0';
            row.classList.toggle(HIDDEN_CLASS, !show);
            if (show) {
                shown++;
            }
        });

        return shown;
    }

    /**
     * The two counters, which answer two different questions and must not
     * be confused: how much of the batch is on screen, and how much of it
     * will be distributed.
     *
     * @param {HTMLElement[]} rows
     * @param {HTMLElement|null} visibleEl
     * @param {HTMLElement|null} selectedEl
     * @param {HTMLElement|null} [publishEl] the same number, in « Publier N »
     * @returns {void}
     */
    function refreshCounters(rows, visibleEl, selectedEl, publishEl) {
        var visible = rows.filter(isVisible).length;
        var total = rows.length;
        var selected = rows.filter(function (row) {
            var box = checkboxOf(row);
            return box?.checked === true;
        }).length;

        if (visibleEl) {
            visibleEl.textContent = visible + ' affichée' + (visible > 1 ? 's' : '')
                + ' sur ' + total;
        }
        if (selectedEl) {
            selectedEl.textContent = String(selected);
        }
        if (publishEl) {
            publishEl.textContent = String(selected);
        }
    }

    /**
     * The publish button: « Publier 1 attestation », « Publier 127
     * attestations », and nothing to press while nothing is ticked —
     * publishing then would only delete the batch, which « Abandonner » does
     * under its own name.
     *
     * @param {HTMLElement[]} rows
     * @param {HTMLElement|null} button
     * @param {HTMLElement|null} nounEl
     * @returns {void}
     */
    function refreshPublish(rows, button, nounEl) {
        var selected = rows.filter(function (row) {
            return checkboxOf(row)?.checked === true;
        }).length;

        if (nounEl) {
            nounEl.textContent = (selected > 1 ? nounEl.dataset.many : nounEl.dataset.one) || '';
        }
        if (button) {
            button.toggleAttribute('disabled', selected === 0);
        }
    }

    /**
     * The rows still waiting on a person, counted as the server does: no
     * member yet, or held back for a check and not ticked.
     *
     * @param {HTMLElement[]} rows
     * @param {HTMLElement|null} pendingEl
     * @returns {void}
     */
    function refreshPending(rows, pendingEl) {
        if (!pendingEl) {
            return;
        }
        pendingEl.textContent = String(rows.filter(function (row) {
            return row.dataset.needsMember === '1'
                || (row.dataset.needsCheck === '1' && checkboxOf(row)?.checked !== true);
        }).length);
    }

    /**
     * The rows the bulk command acts on: shown, of a chosen function when a
     * filter is on, and tickable. Whether a row is « à vérifier » or already
     * ticked does not matter (issue #2157).
     *
     * @param {HTMLElement[]} rows
     * @returns {HTMLElement[]}
     */
    function bulkRows(rows) {
        return rows.filter(function (row) {
            var box = checkboxOf(row);
            return isVisible(row) && row.dataset.outsideFilter !== '1' && box !== null && !box.disabled;
        });
    }

    /**
     * Whether every row the command acts on is already ticked — which decides
     * whether it offers to select or to deselect.
     *
     * @param {HTMLElement[]} rows
     * @returns {boolean}
     */
    function allVisibleChecked(rows) {
        var tickable = bulkRows(rows);

        return tickable.length > 0 && tickable.every(function (row) {
            var box = checkboxOf(row);
            return box?.checked === true;
        });
    }

    /**
     * The label carries the number of rows the command will touch, and how
     * many are shown when it cannot touch them all. Every wording is rendered
     * server-side into data attributes, so this script never invents
     * user-facing French of its own.
     *
     * @param {HTMLElement} button
     * @param {HTMLElement[]} rows
     * @returns {void}
     */
    function refreshToggleLabel(button, rows) {
        var count = bulkRows(rows).length;
        var shown = rows.filter(isVisible).length;
        var labels = button.dataset;
        var template = labels.noneLabel;

        if (count > 0) {
            var deselect = allVisibleChecked(rows);
            if (count < shown) {
                template = deselect ? labels.deselectPartLabel : labels.selectPartLabel;
            } else if (count === 1) {
                template = deselect ? labels.deselectOneLabel : labels.selectOneLabel;
            } else {
                template = deselect ? labels.deselectLabel : labels.selectLabel;
            }
        }

        button.textContent = (template || '').replace('{n}', String(count)).replace('{m}', String(shown));
        button.toggleAttribute('disabled', count === 0);
    }

    /**
     * @param {HTMLElement[]} rows
     * @returns {void}
     */
    function toggleVisible(rows) {
        var check = !allVisibleChecked(rows);
        bulkRows(rows).forEach(function (row) {
            var box = checkboxOf(row);
            if (box !== null) {
                box.checked = check;
            }
        });
    }

    function init() {
        var list = document.getElementById(LIST_ID);
        if (!list) {
            return;
        }

        var rows = rowsOf(/** @type {HTMLElement} */ (list));
        var visibleEl = document.getElementById(VISIBLE_COUNT_ID);
        var selectedEl = document.getElementById(SELECTED_COUNT_ID);
        var publishEl = document.getElementById(PUBLISH_COUNT_ID);
        var publishButton = document.getElementById(PUBLISH_ID);
        var publishNoun = document.getElementById(PUBLISH_NOUN_ID);
        var pendingEl = document.getElementById(PENDING_COUNT_ID);
        var toggle = document.getElementById(TOGGLE_ID);
        var filter = document.getElementById(FILTER_ID);

        function refresh() {
            refreshCounters(rows, visibleEl, selectedEl, publishEl);
            refreshPublish(rows, publishButton, publishNoun);
            refreshPending(rows, pendingEl);
            if (toggle) {
                refreshToggleLabel(/** @type {HTMLElement} */ (toggle), rows);
            }
        }

        if (filter) {
            filter.addEventListener('select-bar:change', function (e) {
                var detail = /** @type {CustomEvent} */ (e).detail || {};
                applyFilter(rows, detail.selectedIds || []);
                refresh();
            });
        }

        list.addEventListener('change', function (e) {
            var target = /** @type {HTMLElement} */ (e.target);
            if (target?.classList.contains('attestations-line-check')) {
                refresh();
            }
        });

        if (toggle) {
            toggle.addEventListener('click', function () {
                toggleVisible(rows);
                refresh();
            });
        }

        // A browser that comes back to the page, or reloads it, can put the
        // ticks back after this script has counted them.
        globalThis.addEventListener('pageshow', refresh);

        refresh();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Exposed for the unit tests, which exercise the real production file
    // rather than a reimplementation of its logic (AGENTS.md § Tests).
    window.ScoutMagicAttestationsVerification = {
        applyFilter: applyFilter,
        shouldShow: shouldShow,
        allVisibleChecked: allVisibleChecked,
        refreshToggleLabel: refreshToggleLabel,
        refreshCounters: refreshCounters,
        toggleVisible: toggleVisible,
        rowsOf: rowsOf
    };
})();
