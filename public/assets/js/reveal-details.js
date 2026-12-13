/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// « Click this row to see its detail », in one place.
//
// Three screens had written this by hand — the journal's table rows, the
// journal's cards (design.md §7.6: the same log is a table on a wide
// screen and cards on a narrow one), and the scheduled-actions table —
// each hard-coding the class name of the element it revealed, each in
// its own inline <script>.
//
// Markup-driven instead of class-driven, so a fourth screen needs no
// JavaScript at all:
//
//   <tr class="…" data-reveal="next:.error-row">        the sibling that follows
//   <div class="card" data-reveal=".context-detail">    an element inside
//
// One delegated listener on the document, so rows added after load work
// too, and a control inside a revealing row (a link, a button) still
// does its own job — the handler ignores a click that landed on one.
//
// A click on a table row is a mouse-only gesture: a row is not in the
// keyboard's tab order and a screen reader announces no control at all
// (issue #1513). So the row also carries a real button, which is the
// accessible way in and the one a keyboard or a screen reader uses:
//
//   <button type="button" data-reveal-toggle aria-expanded="false">…</button>
//
// Clicking it — Enter and Space on a button are clicks — does what
// clicking the row does, and either way the button's `aria-expanded`
// follows the detail, so a screen reader hears the real state however
// it was opened. The row's own click stays, as a convenience.
(function () {
    /** @param {HTMLElement} trigger */
    function targetOf(trigger) {
        var spec = trigger.dataset.reveal || '';
        if (spec.startsWith('next:')) {
            var next = trigger.nextElementSibling;
            var selector = spec.slice(5);
            return next?.matches(selector) ? next : null;
        }
        return trigger.querySelector(spec);
    }

    /**
     * Opens or closes the detail of a trigger, and tells every toggle button
     * inside it which of the two it now is.
     *
     * @param {HTMLElement} trigger
     */
    function toggle(trigger) {
        var detail = targetOf(trigger);
        if (!detail) {
            return;
        }

        detail.classList.toggle('d-none');

        var expanded = String(!detail.classList.contains('d-none'));
        trigger.querySelectorAll('[data-reveal-toggle]').forEach(function (button) {
            button.setAttribute('aria-expanded', expanded);
        });
    }

    document.addEventListener('click', function (event) {
        var target = /** @type {HTMLElement|null} */ (event.target);
        if (!target?.closest) {
            return;
        }

        var trigger = /** @type {HTMLElement|null} */ (target.closest('[data-reveal]'));
        if (!trigger) {
            return;
        }

        // The toggle button is the one control inside the row whose meaning
        // IS « reveal ». Any other link or button keeps its own.
        if (!target.closest('[data-reveal-toggle]')
            && target.closest('a, button, input, select, textarea, label')) {
            return;
        }

        toggle(trigger);
    });
})();
