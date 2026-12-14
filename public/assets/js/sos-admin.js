/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// SOS Staff d'U admin pages (modules/sos_staff/views/): one script for the
// three sub-pages of /admin/sos (issue #1026), each of which loads it and
// uses only its own part —
//   - the dashboard: the « Réactiver / Resynchroniser la redirection » button
//     and the AJAX pagination of the planned-redirections list;
//   - the planning: the duty roster in its two layouts;
//   - the settings: the default-number / transition-hour / notification
//     controls.
// Extracted from the template's inline <script> so the Vitest suite can
// exercise the production code directly (tests/js/sos-admin.test.js) — an
// inline template script is invisible to both Vitest and `npm run typecheck`.
//
// TWO LAYOUTS, ONE STATE
// ----------------------------------------------------------------------------
// The desktop grid is a table of one-glyph cells (`.sos-oncall-cell`, a <td>)
// whose click CYCLES on call → indisponible → rien. The phone layout has no
// grid at all: a list of days, and three named buttons per member
// (`.sos-state-button`, carrying `data-state`) that SET a state outright. The
// phone list used to render every member inside every day — roughly 250
// stacked buttons for a month of eight people, first names truncated to one
// word at 0.65rem, with ✓/✗/— and no legend. Moving the members into a single
// day sheet is what fixed that; this file is the half of it that has to keep
// both renderings of a member/day pair in step.
//
// Both shapes carry `data-member-id` and `data-date`, and both are repainted
// from repaintCells(). The day sheet renders ONE copy of the roster for the
// whole month, so its buttons start with an empty `data-date` that
// openDaySheet() stamps — repainting is therefore naturally scoped to the day
// currently open.
//
// The month being displayed, the duty states it starts from and the ROSTER
// ORDER come from the server through the `sos-admin-data` JSON island the
// template renders, read with ScoutMagicApi.pageData() — the site-wide
// server-data-to-a-page pattern. Nothing in that payload is a phone number,
// and nothing in it is a member's NAME either: it is dates, member ids and
// the two duty states (AGENTS.md § Security checklist, SECURITY.md). The
// names this file writes into a day row are read back out of the DOM, where
// the template rendered them server-side.
//
// WHY THE ROSTER ORDER IS HERE AT ALL
// ----------------------------------------------------------------------------
// A day row names the person who ACTUALLY receives the calls, which is the
// first roster member marked on call that day (module spec §2.6 — several
// people can be marked, only the first is used). The server resolves it
// through OnCallService::resolveTargetsForMonth() for the initial render;
// this file re-resolves it after an edit, from the same ordered id list, so
// the row stops being a lie the moment a state changes. Both implementations
// read the same rule off the same order — and the browser's one never decides
// anything: the month is posted whole and the server resolves it again for
// the redirection itself.
//
// Fetches ride the site-wide ScoutMagicApi envelope ({ok, status, data}),
// which also owns the CSRF token this file used to read through a local
// csrf() helper. `ok` is HTTP-level only: the business verdict of every JSON
// endpoint here is `data.success`, and the two are deliberately kept apart.
// The one non-JSON call — the transitions list, which answers with the same
// server-rendered partial as the initial page load — is a plain guarded
// fetch, because the toolbox has no HTML envelope: it now checks the HTTP
// status before writing the response into the page, where an unchecked 500
// error page used to be injected as the list itself.
(function () {
    var data = window.ScoutMagicApi.pageData('sos-admin-data') || {};

    var defaultNumberSelect = /** @type {HTMLSelectElement|null} */ (document.getElementById('default-number-member'));
    var transitionHourInput = /** @type {HTMLInputElement|null} */ (document.getElementById('transition-hour'));
    var emailToggle = /** @type {HTMLInputElement|null} */ (document.getElementById('email-notifications-toggle'));
    var transitionsList = document.getElementById('planned-transitions-list');
    var saveStatus = document.getElementById('oncall-save-status');
    var sheet = document.getElementById('sos-day-sheet');
    var dayList = document.getElementById('sos-day-list');
    var statusBlock = document.getElementById('sos-status-banner');

    // A no-op on every other page of the site: this file is a page script.
    if (!defaultNumberSelect && !transitionHourInput && !emailToggle && !transitionsList && !saveStatus
        && !statusBlock) {
        return;
    }

    var api = window.ScoutMagicApi;

    /** The duty states of the displayed month, mutated as states are set. */
    /** @type {Object.<string, Object.<string, string>>} */
    var cellStates = data.states || {};
    /** The month as the server last recorded it — what a refused save restores. */
    var savedStates = copyStates(cellStates);
    /**
     * The version of the month savedStates holds (issue #1520). Every save
     * sends it, and the server refuses one prepared from a month somebody
     * else has changed since.
     */
    var monthVersion = typeof data.version === 'string' ? data.version : '';
    /** A save is on its way: the next one waits for its answer. */
    var saving = false;
    /** The month changed while a save was on its way: it goes again after. */
    var savePending = false;
    var currentYear = data.year;
    var currentMonth = data.month;
    // The planning's island carries the month it shows; the dashboard has no
    // island and names the month its list is drawn for on the list itself.
    var monthParam = data.monthParam || transitionsList?.dataset.month || '';
    /** Roster order — decides who "wins" a day several people are marked on. */
    /** @type {number[]} */
    var orderedMemberIds = data.orderedMemberIds || [];
    /**
     * Members with a duty this month who are no longer in the list (issue
     * #1520): their marks are kept and posted back, never followed by the
     * line, and can only be removed.
     *
     * @type {number[]}
     */
    var unlistedMemberIds = data.unlistedMemberIds || [];

    /**
     * The business verdict of one envelope. HTTP `ok` is deliberately not
     * consulted: a 200 carrying {success:false} is a failure just the same,
     * and a non-JSON body (an error page) came back as data:null.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {boolean}
     */
    function succeeded(res) {
        return !!(res.data?.success);
    }

    /**
     * A save's confirmation, with where the calls go now and the next
     * planned change as the server read them (issue #1102): « Enregistré »
     * alone was also what this page said while the line rang for somebody
     * just taken off duty. A line that is not where it should be is a
     * warning — a toast like any other, three seconds (#1657); what lasts
     * is the page's own notice, rendered from the same answer
     * (showRoutingNotice()).
     *
     * @param {string} saved what was saved, e.g. « Enregistré. »
     * @param {{ok: boolean, status: number, data: any}} res
     */
    function toastSaved(saved, res) {
        if (typeof res.data?.message !== 'string' || res.data.message === '') {
            window.ScoutMagicToast.show(saved, { variant: 'success' });
            return;
        }
        var lineOk = res.data.line_ok !== false;
        window.ScoutMagicToast.show(saved + ' ' + res.data.message, {
            variant: lineOk ? 'success' : 'warning'
        });
        showRoutingNotice(lineOk ? '' : res.data.message);
    }

    /**
     * The page's lasting word on where the line is after a save: the
     * warning stays on screen until a later save finds the line in place,
     * where the toast that also says it is gone after three seconds.
     * Text only — the message is the server's.
     *
     * @param {string} message empty clears it
     */
    function showRoutingNotice(message) {
        var notice = document.querySelector('[data-sos-routing-notice]');
        if (!notice) {
            return;
        }
        notice.textContent = message;
        notice.classList.toggle('d-none', message === '');
    }

    /**
     * What to show for a failed call: the server's own French message when
     * it answered JSON, a generic line when it did not.
     *
     * @param {{ok: boolean, status: number, data: any}} res
     * @returns {string}
     */
    function failureMessage(res) {
        return res.data?.error || 'Erreur : réponse serveur invalide.';
    }

    /** @param {{ok: boolean, status: number, data: any}} res */
    function toastFailure(res) {
        window.ScoutMagicToast.show(failureMessage(res), { variant: 'error' });
    }

    // --- Settings (each control saves itself) ---

    // This select decides which phone the unit's SOS number rings on every
    // day nobody is on duty. It used to save on `change`: a mis-click — or
    // an arrow key on a focused select — re-routed the unit's emergency
    // line with nothing to confirm and nothing to cancel. It now takes an
    // explicit press, and the button stays disabled until the value
    // actually differs from what is stored, so an accidental change is
    // visible as a button that just lit up rather than as nothing at all.
    var defaultNumberSave = /** @type {HTMLButtonElement|null} */ (
        document.getElementById('default-number-save')
    );

    if (defaultNumberSelect && defaultNumberSave) {
        var defaultNumberError = document.getElementById('default-number-error');
        var savedNumber = defaultNumberSelect.dataset.savedValue || '';
        var defaultNumberPreview = document.getElementById('default-number-preview');

        var syncSaveState = function () {
            defaultNumberSave.disabled = defaultNumberSelect.value === savedNumber;
        };

        defaultNumberSelect.addEventListener('change', function () {
            if (defaultNumberPreview) {
                defaultNumberPreview.textContent = defaultNumberSelect.selectedOptions[0]?.textContent || '';
            }
            if (defaultNumberError) {
                defaultNumberError.textContent = '';
                defaultNumberError.classList.add('d-none');
            }
            syncSaveState();
        });
        syncSaveState();

        defaultNumberSave.addEventListener('click', async function () {
            if (defaultNumberError) {
                defaultNumberError.textContent = '';
                defaultNumberError.classList.add('d-none');
            }

            var chosen = defaultNumberSelect.value;
            var res = await api.withDisabled(defaultNumberSave, function () {
                return api.postJson('/admin/sos/default-number', {
                    member_id: Number.parseInt(chosen, 10)
                });
            });
            if (succeeded(res)) {
                savedNumber = chosen;
                syncSaveState();
                toastSaved('Numéro par défaut enregistré.', res);
                return;
            }
            // The save failed, so the stored value is still the old one and
            // the button must stay pressable — re-enabling it is how the
            // admin retries.
            syncSaveState();
            // Never the member's number, only the server's own message: this
            // line is next to a control listing mobile numbers.
            if (defaultNumberError) {
                defaultNumberError.textContent = failureMessage(res);
                defaultNumberError.classList.remove('d-none');
            } else {
                toastFailure(res);
            }
        });
    }

    if (transitionHourInput) {
        transitionHourInput.addEventListener('change', async function () {
            var res = await api.withDisabled(transitionHourInput, function () {
                return api.postJson('/admin/sos/settings', { transition_hour: transitionHourInput.value });
            });
            // Both settings saves used to discard the answer entirely — a
            // refused value looked saved until the page was reloaded.
            if (succeeded(res)) {
                window.ScoutMagicToast.show('Heure de changement de garde enregistrée.', { variant: 'success' });
            } else {
                toastFailure(res);
            }
        });
    }

    if (emailToggle) {
        emailToggle.addEventListener('change', async function () {
            var res = await api.withDisabled(emailToggle, function () {
                return api.postJson('/admin/sos/settings', { email_notifications_enabled: emailToggle.checked });
            });
            if (succeeded(res)) {
                window.ScoutMagicToast.show('Préférence de notification enregistrée.', { variant: 'success' });
            } else {
                toastFailure(res);
            }
        });
    }

    // --- Duty roster (full-month auto-save on every change) ---

    /**
     * The next state in the desktop grid's click cycle: on call →
     * unavailable → nothing. The phone layout has no cycle — its three
     * buttons each name the state they set.
     *
     * @param {string|null} state
     * @returns {string|null}
     */
    function cycle(state) {
        if (state === 'oncall') {
            return 'unavailable';
        }
        if (state === 'unavailable') {
            return null;
        }
        return 'oncall';
    }

    /**
     * @param {string} date
     * @param {string} memberId
     * @returns {string|null}
     */
    function stateOf(date, memberId) {
        return cellStates[date]?.[memberId] || null;
    }

    /**
     * @param {Object.<string, Object.<string, string>>} states
     * @returns {Object.<string, Object.<string, string>>} a copy nothing else holds
     */
    function copyStates(states) {
        /** @type {Object.<string, Object.<string, string>>} */
        var copy = {};
        Object.keys(states).forEach(function (date) {
            copy[date] = { ...states[date] };
        });
        return copy;
    }

    /**
     * Puts the month back as the server still has it, repainting every
     * pair that moved since — the screen must never show a duty that was
     * not recorded.
     */
    function restoreSavedStates() {
        /** @type {Object.<string, boolean>} */
        var dates = {};
        Object.keys(cellStates).concat(Object.keys(savedStates)).forEach(function (date) {
            dates[date] = true;
        });
        var current = cellStates;
        cellStates = copyStates(savedStates);
        Object.keys(dates).forEach(function (date) {
            /** @type {Object.<string, boolean>} */
            var members = {};
            Object.keys(current[date] || {}).concat(Object.keys(cellStates[date] || {})).forEach(function (memberId) {
                members[memberId] = true;
            });
            Object.keys(members).forEach(function (memberId) {
                if ((current[date]?.[memberId] || null) !== stateOf(date, memberId)) {
                    repaintCells(date, memberId, stateOf(date, memberId));
                }
            });
            refreshDayRow(date);
        });
    }

    /** @param {string} text */
    function showSaveStatus(text) {
        [saveStatus, document.getElementById('sos-day-sheet-status')].forEach(function (node) {
            if (node) {
                node.textContent = text;
            }
        });
    }

    /**
     * Saves the whole displayed month — the endpoint replaces it wholesale.
     * The line under the grid only says a save is under way; its outcome
     * is a toast, like every other save of the site (design.md §7.13,
     * issue #739).
     *
     * One save at a time (issue #1520). Each carries the version of the
     * month it replaces, and only the answer brings the next version: two
     * saves on their way together would carry the same one, and the second
     * would be refused as if another tab had written. Taps made while a save
     * is on its way are sent together, once it has been answered. A refusal
     * puts the month back as the server last confirmed it — the taps made
     * since included, since they were never recorded.
     */
    async function saveOnCall() {
        if (saving) {
            savePending = true;
            return;
        }
        saving = true;
        showSaveStatus('Enregistrement…');
        try {
            do {
                savePending = false;
                var sent = copyStates(cellStates);
                var res = await postMonth(sent);
                if (!succeeded(res)) {
                    savePending = false;
                    showSaveStatus('');
                    restoreSavedStates();
                    toastFailure(res);
                    return;
                }
                savedStates = sent;
                if (typeof res.data.version === 'string') {
                    monthVersion = res.data.version;
                }
                if (!savePending) {
                    showSaveStatus('');
                    toastSaved('Enregistré.', res);
                }
            } while (savePending);
        } finally {
            saving = false;
        }
    }

    /**
     * @param {Object.<string, Object.<string, string>>} states
     * @returns {Promise<{ok: boolean, status: number, data: any}>}
     */
    function postMonth(states) {
        /** @type {Array<{member_id: number, date: string, state: string}>} */
        var cells = [];
        Object.keys(states).forEach(function (date) {
            Object.keys(states[date]).forEach(function (memberId) {
                cells.push({
                    member_id: Number.parseInt(memberId, 10),
                    date: date,
                    state: states[date][memberId]
                });
            });
        });

        return api.postJson('/admin/sos/oncall', {
            year: currentYear,
            month: currentMonth,
            version: monthVersion,
            cells: cells
        });
    }

    /**
     * Repaints every control standing for one member/day pair — the desktop
     * table cell and the phone layout's three named buttons carry the same
     * data attributes, so both are updated from one place.
     *
     * @param {string} date       ISO date (YYYY-MM-DD)
     * @param {string} memberId
     * @param {string|null} state The new state, null for "nothing planned"
     */
    function repaintCells(date, memberId, state) {
        var pair = '[data-date="' + date + '"][data-member-id="' + memberId + '"]';

        document.querySelectorAll('.sos-oncall-cell' + pair).forEach(function (node) {
            var cell = /** @type {HTMLElement} */ (node);
            cell.classList.remove('state-oncall', 'state-unavailable');
            cell.textContent = '';
            if (state === 'oncall') {
                cell.classList.add('state-oncall');
                cell.textContent = '✓';
            } else if (state === 'unavailable') {
                cell.classList.add('state-unavailable');
                cell.textContent = '✗';
            }
        });

        document.querySelectorAll('.sos-state-button' + pair).forEach(function (node) {
            var button = /** @type {HTMLElement} */ (node);
            // `data-state=""` is the "Rien" button; null is that same state.
            var pressed = (button.dataset.state || null) === state;
            button.classList.remove('btn-success', 'btn-danger', 'btn-secondary', 'btn-outline-secondary');
            if (!pressed) {
                button.classList.add('btn-outline-secondary');
            } else if (state === 'oncall') {
                button.classList.add('btn-success');
            } else if (state === 'unavailable') {
                button.classList.add('btn-danger');
            } else {
                button.classList.add('btn-secondary');
            }
            button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        });
    }

    /**
     * Who actually receives the calls on $date: the FIRST roster member
     * marked on call (module spec §2.6). Null means nobody is, and the
     * default number governs the day.
     *
     * @param {string} date
     * @returns {number|null}
     */
    function targetForDate(date) {
        for (const memberId of orderedMemberIds) {
            if (stateOf(date, String(memberId)) === 'oncall') {
                return memberId;
            }
        }
        return null;
    }

    /**
     * The first member no longer in the list who is marked on call on a
     * day nobody of the list holds (issue #1520) — the day is « non
     * assurée ». Null otherwise.
     *
     * @param {string} date
     * @returns {number|null}
     */
    function uncoveredMemberForDate(date) {
        if (targetForDate(date) !== null) {
            return null;
        }
        for (const memberId of unlistedMemberIds) {
            if (stateOf(date, String(memberId)) === 'oncall') {
                return memberId;
            }
        }
        return null;
    }

    /**
     * How many people are marked on call on $date — one is the normal case,
     * more than one is what the row flags, since the extra marks change
     * nothing.
     *
     * @param {string} date
     * @returns {number}
     */
    function onCallCountForDate(date) {
        var states = cellStates[date] || {};
        return Object.keys(states).filter(function (memberId) {
            return states[memberId] === 'oncall';
        }).length;
    }

    /**
     * A member's display name, read back out of the day sheet where the
     * template rendered it server-side. Never out of the JSON island: that
     * payload carries ids only, deliberately.
     *
     * @param {number} memberId
     * @returns {string|null}
     */
    function memberNameFor(memberId) {
        if (!sheet) {
            return null;
        }
        var block = sheet.querySelector('[data-sheet-member-id="' + memberId + '"] [data-member-name]');
        return block ? block.textContent.trim() : null;
    }

    /**
     * Re-labels one day row after its states changed: who receives the
     * calls, and whether several people are marked for nothing.
     *
     * @param {string} date
     */
    function refreshDayRow(date) {
        if (!dayList) {
            return;
        }
        var row = dayList.querySelector('.sos-day-row[data-date="' + date + '"]');
        if (!row) {
            return;
        }

        var target = targetForDate(date);
        var name = target === null ? null : memberNameFor(target);
        var uncovered = uncoveredMemberForDate(date);
        var uncoveredName = uncovered === null ? null : memberNameFor(uncovered);
        var label = /** @type {HTMLElement|null} */ (row.querySelector('[data-day-target]'));
        if (label) {
            if (name !== null) {
                label.textContent = name;
            } else if (uncoveredName !== null) {
                label.textContent = 'Garde non assurée — ' + uncoveredName;
            } else {
                label.textContent = dayList.dataset.defaultTarget || '';
            }
            label.classList.toggle('text-body-secondary', name === null);
        }

        // The dot says the same as the words (issue #750): green, someone
        // is on call; amber, a duty nobody will hold (issue #1520); grey,
        // the default number; red, nobody at all.
        var dot = /** @type {HTMLElement|null} */ (row.querySelector('[data-day-dot]'));
        if (dot) {
            var hasDefault = dayList.dataset.defaultHasMember === '1';
            var isUncovered = name === null && uncoveredName !== null;
            dot.classList.toggle('text-success', name !== null);
            dot.classList.toggle('text-warning', isUncovered);
            dot.classList.toggle('text-body-secondary', name === null && !isUncovered && hasDefault);
            dot.classList.toggle('text-danger', name === null && !isUncovered && !hasDefault);
        }

        var flag = /** @type {HTMLElement|null} */ (row.querySelector('[data-day-multiple]'));
        if (flag) {
            flag.classList.toggle('d-none', onCallCountForDate(date) <= 1);
        }
    }

    /**
     * The sections' events of a day, as the server wrote them on its row
     * (« Section — titre »). Never parsed into anything else: the calendar
     * is the calendar module's, and this only lists what it said.
     *
     * @param {HTMLElement} row
     * @returns {string[]}
     */
    function activityOf(row) {
        try {
            var parsed = JSON.parse(row.dataset.activity || '[]');
            return Array.isArray(parsed) ? parsed.map(String) : [];
        } catch {
            return [];
        }
    }

    /**
     * Records one member/day state, repaints every rendering of it, keeps
     * the day row honest, and saves the month. The endpoint replaces the
     * whole month on every call (module spec §2.6) — there is no per-cell
     * delta. Each tap saves at once; only taps made while a save is on its
     * way go together, after it (saveOnCall(), issue #1520).
     *
     * @param {string} date
     * @param {string} memberId
     * @param {string|null} state
     */
    function applyState(date, memberId, state) {
        if (!cellStates[date]) {
            cellStates[date] = {};
        }
        if (state === null) {
            delete cellStates[date][memberId];
        } else {
            cellStates[date][memberId] = state;
        }

        repaintCells(date, memberId, state);
        refreshDayRow(date);
        void saveOnCall();
    }

    // Desktop grid: one cell, three states, cycled by clicking.
    document.querySelectorAll('.sos-oncall-cell').forEach(function (node) {
        var cell = /** @type {HTMLElement} */ (node);
        cell.addEventListener('click', function () {
            var date = cell.dataset.date || '';
            var memberId = cell.dataset.memberId || '';
            if (!date || !memberId) {
                return;
            }
            // A member no longer in the list (issue #1520): a duty of theirs
            // can be removed, never given.
            if (cell.dataset.unlisted !== undefined) {
                if (stateOf(date, memberId) !== null) {
                    applyState(date, memberId, null);
                }
                return;
            }
            applyState(date, memberId, cycle(stateOf(date, memberId)));
        });
    });

    // Phone layout: three named buttons, each setting its own state. Bound
    // directly rather than by delegation — every one of them is on the page
    // at load (the sheet renders the roster once for the whole month), so
    // nothing appears later that a delegated listener would be needed for.
    document.querySelectorAll('.sos-state-button').forEach(function (node) {
        var button = /** @type {HTMLElement} */ (node);
        button.addEventListener('click', function () {
            // Read at click time, never at bind time: the sheet's buttons
            // are stamped with a new `data-date` each time a day is opened.
            var date = button.dataset.date || '';
            var memberId = button.dataset.memberId || '';
            if (!date || !memberId) {
                return;
            }
            applyState(date, memberId, button.dataset.state || null);
        });
    });

    // --- The day sheet (one for the whole month) ---

    /**
     * Fills the sheet with one day and opens it. Stamping `data-date` on
     * every state button is what scopes repaintCells() to the open day —
     * the roster inside the sheet is rendered once, not once per day, which
     * is the whole reason this screen stopped being ~250 buttons long.
     *
     * @param {HTMLElement} row the tapped day row
     */
    function openDaySheet(row) {
        if (!sheet) {
            return;
        }
        var date = row.dataset.date || '';
        if (!date) {
            return;
        }

        sheet.dataset.date = date;

        var title = document.getElementById('sos-day-sheet-title');
        if (title) {
            title.textContent = row.dataset.dateLabel || date;
        }

        var activity = document.getElementById('sos-day-sheet-activity');
        var activityList = document.getElementById('sos-day-sheet-activity-list');
        if (activity && activityList) {
            var items = activityOf(row);
            activityList.replaceChildren(...items.map(function (text) {
                var li = document.createElement('li');
                li.textContent = text;
                return li;
            }));
            activity.classList.toggle('d-none', items.length === 0);
        }

        var status = document.getElementById('sos-day-sheet-status');
        if (status) {
            status.textContent = '';
        }

        sheet.querySelectorAll('.sos-state-button').forEach(function (node) {
            /** @type {HTMLElement} */ (node).dataset.date = date;
        });
        sheet.querySelectorAll('[data-sheet-member-id]').forEach(function (node) {
            var block = /** @type {HTMLElement} */ (node);
            var memberId = block.dataset.sheetMemberId || '';
            repaintCells(date, memberId, stateOf(date, memberId));
            // Somebody no longer in the list appears only on a day they
            // still hold something (issue #1520).
            if (block.dataset.sheetUnlisted !== undefined) {
                block.classList.toggle('d-none', stateOf(date, memberId) === null);
            }
        });

        // Guarded because Bootstrap's bundle is a separate <script>: with it
        // absent (an isolated test, a blocked asset) the sheet's content is
        // still correct and the page still saves — only the animation is
        // missing.
        if (typeof bootstrap !== 'undefined' && bootstrap.Offcanvas) {
            bootstrap.Offcanvas.getOrCreateInstance(sheet).show();
        }
    }

    if (dayList) {
        dayList.addEventListener('click', function (e) {
            var target = /** @type {HTMLElement|null} */ (e.target);
            var row = target ? /** @type {HTMLElement|null} */ (target.closest('.sos-day-row')) : null;
            if (row) {
                openDaySheet(row);
            }
        });
    }

    // --- « Réactiver / Resynchroniser la redirection » (dashboard) ---

    /** One operation at a time: the button is disabled while it runs, and this covers the click that beat the disabling. */
    var redirectInFlight = false;

    /**
     * Asks the server to put the provider's real state back on the
     * destination the planning expects, and redraws the block once — and
     * only once — the server has READ IT BACK from the provider.
     *
     * Nothing is sent but the CSRF token: the destination is worked out on
     * the server, at this moment, and a number from the page could not
     * steer the emergency line. The outcome is the site's toast and nothing
     * else — no confirmation dialog before, no message left in the page
     * after (issue #1026). A refusal leaves the block as it was, button
     * included, which is how the visitor tries again.
     *
     * @param {HTMLButtonElement} button
     * @returns {Promise<void>}
     */
    async function resynchronizeRedirect(button) {
        if (redirectInFlight) {
            return;
        }
        redirectInFlight = true;
        button.setAttribute('aria-busy', 'true');
        button.querySelector('[data-redirect-spinner]')?.classList.remove('d-none');

        try {
            var res = await api.withDisabled(button, function () {
                return api.postJson('/admin/sos/redirection', {});
            });
            if (!succeeded(res)) {
                toastFailure(res);
                return;
            }

            var block = document.getElementById('sos-status-banner');
            if (block && typeof res.data.html === 'string') {
                block.outerHTML = res.data.html;
                bindRedirectButton();
                // The button that had focus is gone with the old block: put
                // the focus on the new block's title so a keyboard or
                // screen-reader visitor lands on the result, not on <body>.
                var title = document.getElementById('sos-status-title');
                if (title) {
                    title.setAttribute('tabindex', '-1');
                    title.focus();
                }
            }
            window.ScoutMagicToast.show(res.data.message || 'Redirection vérifiée.', { variant: 'success' });
        } finally {
            redirectInFlight = false;
            // Only matters when the block was NOT replaced (a refusal): the
            // old button is still the one on screen.
            button.removeAttribute('aria-busy');
            button.querySelector('[data-redirect-spinner]')?.classList.add('d-none');
        }
    }

    /**
     * Binds the correction button, if the block currently has one. Called
     * again after a redrawn block comes in: the old button, and its
     * listener, went with the old block.
     */
    function bindRedirectButton() {
        const button = /** @type {HTMLButtonElement|null} */ (document.getElementById('sos-redirect-sync'));
        if (button) {
            button.addEventListener('click', function () {
                void resynchronizeRedirect(button);
            });
        }
    }

    bindRedirectButton();

    // --- Planned redirections list (AJAX pagination, no page reload) ---

    /**
     * Replaces the list with one page of it. The endpoint answers with the
     * same server-rendered partial as the initial page load, so this is the
     * one call here that is HTML rather than JSON — hence a raw fetch, with
     * the status check the original was missing (an error page used to be
     * written into the list as if it were the list).
     *
     * @param {number} page
     * @returns {Promise<void>}
     */
    async function loadTransitionsPage(page) {
        if (!transitionsList) {
            return;
        }
        var params = new URLSearchParams({ month: monthParam, transitions_page: String(page) });

        try {
            var res = await fetch('/admin/sos/transitions?' + params.toString(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!res.ok) {
                window.ScoutMagicToast.show('Erreur : réponse serveur invalide.', { variant: 'error' });
                return;
            }
            transitionsList.innerHTML = await res.text();
        } catch {
            // A dropped connection and an unreadable body are the same
            // failure from here, and get the same message as !res.ok.
            window.ScoutMagicToast.show('Erreur : réponse serveur invalide.', { variant: 'error' });
        }
    }

    if (transitionsList) {
        transitionsList.addEventListener('click', function (e) {
            var target = /** @type {HTMLElement|null} */ (e.target);
            var link = target ? /** @type {HTMLElement|null} */ (target.closest('[data-transitions-page]')) : null;
            if (!link) {
                return;
            }
            e.preventDefault();

            var page = Number.parseInt(link.dataset.transitionsPage || '', 10);
            if (!Number.isFinite(page) || page < 1) {
                return;
            }
            void loadTransitionsPage(page);
        });
    }

    // Every listener above is now attached, and this says so.
    //
    // Same convention, and the same reason, as groups.js's `groups-js`
    // marker: the day rows and the desktop grid answer clicks from
    // listeners bound HERE, not from markup, so a page whose HTML has
    // rendered is not yet a page that reacts. A tap landing in that window
    // does nothing at all — no error, no effect — and the offcanvas the
    // caller was waiting for simply never opens.
    //
    // Nobody working by hand can lose that race: reading a month and
    // choosing a day takes far longer than this file needs. A browser
    // suite can, and did — tests/e2e/specs/oncall-grid.spec.js clicks a
    // row immediately after a month navigation, which failed in CI under
    // the security scan, whose added latency widens the window.
    //
    // The class is the only honest proof that this file ran: written from
    // here rather than into the template, so a page whose JavaScript
    // failed to load never claims otherwise.
    document.documentElement.classList.add('sos-js');
})();
