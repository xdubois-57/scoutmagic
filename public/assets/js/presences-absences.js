/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The families' « Absences » page (modules/presences/views/absences.html.twig,
// issue #1713): the search field, the « Absent (excusé) » switch and the
// word for the staff.
//
// Everything saves on its own, without a button (design.md §7.13): the
// switch when it changes, the word after a pause in typing and when the
// field is left. **The server decides, and says what it holds**: every
// answer — accepted or refused — carries the row as it now stands, and
// this file paints exactly that. A refusal (the deadline passed while the
// page sat open, the meeting began) therefore puts the switch back where
// it really is, with the sentence that explains why, instead of leaving
// the screen claiming an excuse that was never recorded.
//
// The sentences themselves are written by the server
// (Modules\Presences\Family\FamilyAbsencePageService), never here: the page
// and the answer to a save cannot word them differently.
(function () {
    'use strict';

    var api = window.ScoutMagicApi;
    var shared = window.ScoutMagicPresencesSearch;

    // ---- The search (D10) ---------------------------------------------

    var searchContainer = /** @type {HTMLElement|null} */ (document.getElementById('absences-search'));
    var searchInput = /** @type {HTMLInputElement|null} */ (document.getElementById('absences-search-input'));
    var searchPanel = /** @type {HTMLElement|null} */ (document.getElementById('absences-search-results'));

    // Three groups, in the order the page names them. A result is a link
    // to this same page, filtered: the server builds the address, and
    // shared.row() checks it is a path of this site before using it.
    var GROUPS = [
        ['meetings', 'Réunions'],
        ['children', 'Enfants'],
        ['sections', 'Sections'],
    ];

    if (shared && searchContainer && searchInput && searchPanel) {
        shared.attach({
            container: searchContainer,
            input: searchInput,
            panel: searchPanel,
            emptyText: 'Aucun résultat parmi les réunions à venir de vos enfants.',
            url: function (query) {
                return '/presences/absences/recherche?q=' + encodeURIComponent(query);
            },
            render: function (results, panel) {
                var found = 0;
                GROUPS.forEach(function (group) {
                    var items = results[group[0]] || [];
                    if (items.length === 0) {
                        return;
                    }
                    panel.appendChild(shared.heading(group[1]));
                    items.forEach(function (item) {
                        panel.appendChild(shared.row(item.url, item.label, item.detail || ''));
                    });
                    found += items.length;
                });
                return found > 0;
            }
        });
    }

    // ---- The switch and the word (D11) --------------------------------

    var list = /** @type {HTMLElement|null} */ (document.getElementById('absences-list'));

    // A no-op on a page without meetings, and on every other page.
    if (!api || !list) {
        return;
    }

    var COMMENT_DEBOUNCE_MS = 1200;
    var NETWORK_ERROR = 'Erreur réseau : la modification n\'a pas été enregistrée.';

    /**
     * @param {string} message
     * @param {'success'|'error'|'info'} variant
     */
    function toast(message, variant) {
        window.ScoutMagicToast?.show(message, { variant: variant });
    }

    /**
     * @param {HTMLElement} row
     * @param {string} role
     * @param {string|null} text
     */
    function paintText(row, role, text) {
        var element = /** @type {HTMLElement|null} */ (row.querySelector('[data-role="' + role + '"]'));
        if (!element) {
            return;
        }
        var target = /** @type {HTMLElement|null} */ (element.querySelector('[data-role="' + role + '-text"]'))
            || element;
        target.textContent = text || '';
        element.classList.toggle('d-none', !text);
    }

    /**
     * Paint a row as the server holds it.
     *
     * The word's FIELD is only rewritten when the server refused it:
     * after an accepted save somebody may already be typing the next
     * sentence, and putting back what was sent would eat it.
     *
     * @param {HTMLElement} row
     * @param {Record<string, any>} state the `row` of an answer
     * @param {boolean} resetComment
     */
    function paint(row, state, resetComment) {
        var toggle = /** @type {HTMLInputElement|null} */ (row.querySelector('.absence-excuse'));
        if (toggle) {
            toggle.checked = Boolean(state.excused);
            toggle.disabled = Boolean(state.excuse_locked);
            // Written without a change event: the page-wide listener of
            // nav.js never sees it, so the announced state is ours to sync.
            window.ScoutMagicNav?.syncSwitchAriaChecked?.(toggle);
        }
        paintText(row, 'excuse-meta', state.excuse_meta);
        paintText(row, 'hint', state.hint);
        paintText(row, 'warning', state.warning);

        var field = /** @type {HTMLTextAreaElement|null} */ (row.querySelector('.absence-comment'));
        if (field) {
            field.disabled = Boolean(state.comment_locked);
            if (resetComment) {
                field.value = state.comment || '';
                field.dataset.savedComment = field.value;
            }
        }
        paintText(row, 'comment-meta', state.comment_meta);
    }

    /**
     * The writes of one row, one after another. Two requests for the same
     * child in flight at once could be committed in the wrong order — the
     * older word stored over the newer one — or answered in the wrong
     * order, the older answer painting a switch the server no longer
     * holds. So a row's writes queue: each starts once the previous one is
     * answered, and only the answer to the LAST queued write repaints the
     * row (an older answer would put back a moment already gone). An
     * answer held back that way is kept, and painted once the queue is
     * empty: a write queued behind it may turn out to send nothing (a word
     * left unchanged), and the row must not stay on its old sentences.
     *
     * @typedef {{tail: Promise<unknown>, waiting: number, held: (() => void)|null}} RowQueue
     * @type {WeakMap<HTMLElement, RowQueue>}
     */
    var queues = new WeakMap();

    /**
     * @param {HTMLElement} row
     * @returns {RowQueue}
     */
    function queueOf(row) {
        var queue = queues.get(row);
        if (!queue) {
            queue = { tail: Promise.resolve(), waiting: 0, held: null };
            queues.set(row, queue);
        }
        return queue;
    }

    /**
     * @param {HTMLElement} row
     * @param {() => Promise<unknown>} task
     */
    function enqueue(row, task) {
        var queue = queueOf(row);
        queue.waiting++;
        var done = function () {
            queue.waiting--;
            if (queue.waiting === 0 && queue.held) {
                var held = queue.held;
                queue.held = null;
                held();
            }
        };
        queue.tail = queue.tail.then(task).then(done, done);
    }

    /**
     * One write. Resolves to whether the server recorded it; the row is
     * repainted from the answer, when there is one and no newer write for
     * this row is waiting behind it.
     *
     * @param {string} url
     * @param {HTMLElement} row
     * @param {Record<string, any>} body
     * @param {boolean} isComment
     * @returns {Promise<boolean>}
     */
    function save(url, row, body, isComment) {
        var payload = {
            event_id: Number(row.dataset.eventId || 0),
            member_id: Number(row.dataset.memberId || 0),
            ...body
        };

        return api.postJson(url, payload).then(function (res) {
            var data = res.data || {};
            if (data.row) {
                var queue = queueOf(row);
                var state = data.row;
                var resetComment = isComment && !data.success;
                if (queue.waiting <= 1) {
                    queue.held = null;
                    paint(row, state, resetComment);
                } else {
                    queue.held = function () {
                        paint(row, state, resetComment);
                    };
                }
            }
            if (data.success) {
                if (data.message) {
                    toast(data.message, 'success');
                }
                // A late change: the section's staff was told (D14). A
                // second toast, a beat after the first, as on the mockup.
                if (data.notice) {
                    var notice = String(data.notice);
                    window.setTimeout(function () {
                        toast(notice, 'info');
                    }, 400);
                }
                return true;
            }
            toast(res.status === 0 ? NETWORK_ERROR : data.error || NETWORK_ERROR, 'error');
            return false;
        });
    }

    list.addEventListener('change', function (event) {
        var toggle = /** @type {HTMLInputElement} */ (event.target);
        if (!toggle.classList?.contains('absence-excuse')) {
            return;
        }
        var row = /** @type {HTMLElement|null} */ (toggle.closest('.absence-row'));
        if (!row) {
            return;
        }
        var wanted = toggle.checked;
        var target = row;

        enqueue(target, function () {
            return save('/presences/absences/excuse', target, { excused: wanted }, false).then(function (recorded) {
                // No answer at all (the network): nothing says what the
                // server holds, so the switch goes back to where it was.
                if (!recorded && toggle.checked === wanted && !toggle.disabled) {
                    toggle.checked = !wanted;
                    window.ScoutMagicNav?.syncSwitchAriaChecked?.(toggle);
                }
            });
        });
    });

    // The word: a pause in typing, and leaving the field. The debounce is
    // per field — one shared timer would let the word typed for one child
    // cancel the pending save of the other's.
    /** @type {Record<string, number>} */
    var pending = {};

    /**
     * Queue a save of the word. At most one waits per field, and it reads
     * the field when its turn comes — not when it was queued — so it sends
     * the latest text, compared with what the previous answer recorded:
     * clearing the field while « A » is in flight still sends the deletion
     * once « A » is stored.
     *
     * @param {HTMLTextAreaElement} field
     */
    function saveComment(field) {
        clearTimeout(pending[field.id]);
        delete pending[field.id];

        var row = /** @type {HTMLElement|null} */ (field.closest('.absence-row'));
        if (!row || field.dataset.commentQueued === '1') {
            return;
        }
        var target = row;
        field.dataset.commentQueued = '1';

        enqueue(target, function () {
            delete field.dataset.commentQueued;
            var saved = field.dataset.savedComment !== undefined ? field.dataset.savedComment : field.defaultValue;
            if (field.disabled || field.value === saved) {
                return Promise.resolve();
            }

            // Captured now: somebody still typing while the request is in
            // flight must not have the newer text marked saved by the
            // answer to the older one.
            var sent = field.value;
            return save('/presences/absences/mot', target, { comment: sent }, true).then(function (recorded) {
                if (recorded) {
                    field.dataset.savedComment = sent;
                }
            });
        });
    }

    /**
     * @param {Event} event
     * @returns {HTMLTextAreaElement|null}
     */
    function commentField(event) {
        var target = /** @type {HTMLElement} */ (event.target);
        return target.classList?.contains('absence-comment')
            ? /** @type {HTMLTextAreaElement} */ (target)
            : null;
    }

    list.addEventListener('input', function (event) {
        var field = commentField(event);
        if (!field) {
            return;
        }
        clearTimeout(pending[field.id]);
        pending[field.id] = setTimeout(function () {
            saveComment(field);
        }, COMMENT_DEBOUNCE_MS);
    });

    list.addEventListener('focusout', function (event) {
        var field = commentField(event);
        if (field) {
            saveComment(field);
        }
    });
})();
