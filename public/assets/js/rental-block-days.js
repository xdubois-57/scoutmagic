/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * Blocking dates straight on an asset's managed calendar (#708, IT-07).
 *
 * **The gesture.** Put a finger on a day and slide straight away over other
 * days: every day between the first and the current one is treated
 * together, across weeks as well. Nothing waits (#1657 removed the long
 * press): the first movement's direction tells a selection from a scroll.
 * A stroke that starts sideways or diagonally selects; one that starts
 * clearly up or down scrolls the page as usual — the grid carries
 * `touch-action: pan-y`, so the browser makes the same call and only ever
 * scrolls vertically from it. Once a selection runs, the finger may go
 * anywhere on the grid, down to the next weeks included. The one stroke
 * this cannot read as a selection is a purely vertical one down a single
 * column: it scrolls, and starting it with a small sideways move selects.
 * With a mouse, button down then drag. A plain tap, a click, or Enter/Space
 * on the focused day toggles that one day; that is also the no-drag
 * alternative accessibility asks for.
 *
 * **The first day decides the mode.** A day not blocked by the unit — free,
 * half-taken, or taken by a booking — makes the whole gesture BLOCK; a day
 * the unit already blocked makes it RELEASE.
 *
 * **It decides nothing durable.** The grid is updated at once and the server
 * is asked once, at release, with the days and the mode; it recomputes the
 * unit's periods (Availability\BlockDayPlanner) and answers with what
 * actually changed. A refusal puts the grid back and says why. The toast
 * that follows only reports (#1657): changing one's mind is another
 * gesture on the grid, never a button in a toast.
 *
 * Past days and the padding days of the neighbouring months do not react: a
 * gesture reaching the edge of the month stops there.
 */

/**
 * How far a finger travels before its direction is read. Distance, never
 * time: under it the stroke is still a tap.
 */
export const AXIS_SLOP_PX = 8;

/**
 * Whether a finger's first movement selects (sideways or diagonal) or
 * scrolls (clearly vertical) — `null` while it is still too short to say.
 *
 * @param {number} dx
 * @param {number} dy
 * @returns {'select'|'scroll'|null}
 */
export function strokeIntent(dx, dy) {
    const x = Math.abs(dx);
    const y = Math.abs(dy);
    if (Math.max(x, y) < AXIS_SLOP_PX) {
        return null;
    }

    return y > x ? 'scroll' : 'select';
}

/**
 * The mode a gesture starting on this day runs in.
 *
 * @param {boolean} blockedByUnit Whether the unit already blocks the first day.
 * @returns {'block'|'release'}
 */
export function modeFor(blockedByUnit) {
    return blockedByUnit ? 'release' : 'block';
}

/**
 * Every day from `start` to `current`, in either direction, clamped to the
 * displayed month and stripped of past days.
 *
 * @param {string} start `YYYY-MM-DD`, the day the gesture began on.
 * @param {string} current `YYYY-MM-DD`, the day under the pointer now.
 * @param {string} month `YYYY-MM`, the month the grid shows.
 * @param {string} today `YYYY-MM-DD`.
 * @returns {string[]} Sorted, `YYYY-MM-DD`.
 */
export function gestureDays(start, current, month, today) {
    if (!start || !current) {
        return [];
    }

    let from = start < current ? start : current;
    let to = start < current ? current : start;
    const firstOfMonth = month + '-01';
    const lastOfMonth = lastDayOf(month);

    if (from < firstOfMonth) {
        from = firstOfMonth;
    }
    if (to > lastOfMonth) {
        to = lastOfMonth;
    }
    if (from < today) {
        from = today;
    }

    const days = [];
    for (let day = from; day <= to; day = nextDay(day)) {
        days.push(day);
    }

    return days;
}

/**
 * The days of a gesture that it would actually change: in BLOCK mode the
 * ones the unit does not block yet, in RELEASE mode the ones it does.
 *
 * @param {string[]} days
 * @param {'block'|'release'} mode
 * @param {(day: string) => boolean} isBlocked
 * @returns {string[]}
 */
export function daysToChange(days, mode, isBlocked) {
    return days.filter(function (day) {
        return mode === 'block' ? !isBlocked(day) : isBlocked(day);
    });
}

/**
 * The confirmation a gesture leaves on screen.
 *
 * @param {number} count
 * @param {'block'|'release'} mode
 * @returns {string}
 */
export function summaryFor(count, mode) {
    if (count === 0) {
        return 'Rien n\'a changé : ces dates étaient déjà dans cet état.';
    }
    const days = count === 1 ? '1 jour' : count + ' jours';
    if (mode === 'block') {
        return days + (count === 1 ? ' bloqué' : ' bloqués');
    }

    return days + ' remis en location';
}

/**
 * @param {string} day `YYYY-MM-DD`
 * @returns {string}
 */
export function nextDay(day) {
    const date = new Date(day + 'T12:00:00Z');
    date.setUTCDate(date.getUTCDate() + 1);

    return date.toISOString().slice(0, 10);
}

/**
 * @param {string} month `YYYY-MM`
 * @returns {string}
 */
export function lastDayOf(month) {
    const [year, monthNumber] = month.split('-').map(Number);
    const date = new Date(Date.UTC(year, monthNumber, 0, 12));

    return date.toISOString().slice(0, 10);
}

/**
 * Wire one managed calendar.
 *
 * Expects `#rental-block-calendar` with `data-month` (`YYYY-MM`),
 * `data-today` (`YYYY-MM-DD`) and `data-url` (the POST endpoint), around the
 * shared day grid whose days carry `data-date` and, when the unit blocks
 * them, `data-unit-block="1"`.
 *
 * @param {HTMLElement} root
 * @returns {void}
 */
export function wireBlockCalendar(root) {
    const month = root.dataset.month || '';
    const today = root.dataset.today || '';
    const url = root.dataset.url || '';
    if (!month || !today || !url) {
        return;
    }

    /** @type {{start: string, current: string, mode: 'block'|'release', pointerId: number, touch: boolean, x: number, y: number, selecting: boolean}|null} */
    let gesture = null;
    let swallowNextClick = false;

    /** @param {string} day */
    const cellFor = function (day) {
        return /** @type {HTMLElement|null} */ (root.querySelector('[data-date="' + day + '"]'));
    };

    /** @param {string} day */
    const isBlocked = function (day) {
        const cell = cellFor(day);
        return cell?.dataset.unitBlock === '1';
    };

    /** @param {EventTarget|null} target */
    const actionableDay = function (target) {
        const element = /** @type {HTMLElement|null} */ (target instanceof Element ? target.closest('[data-date]') : null);
        if (!element || !root.contains(element)) {
            return '';
        }
        const day = element.dataset.date || '';

        return day.startsWith(month) && day >= today ? day : '';
    };

    const paint = function () {
        root.querySelectorAll('.is-gesture').forEach(function (cell) {
            cell.classList.remove('is-gesture');
        });
        if (!gesture?.selecting) {
            return;
        }
        gestureDays(gesture.start, gesture.current, month, today).forEach(function (day) {
            cellFor(day)?.classList.add('is-gesture');
        });
    };

    const end = function () {
        gesture = null;
        root.classList.remove('is-selecting');
        paint();
    };

    /**
     * @param {string[]} days
     * @param {boolean} blocked
     */
    const mark = function (days, blocked) {
        days.forEach(function (day) {
            const cell = cellFor(day);
            if (!cell) {
                return;
            }
            if (blocked) {
                cell.dataset.unitBlock = '1';
            } else {
                delete cell.dataset.unitBlock;
            }
        });
    };

    /**
     * @param {string[]} days
     * @param {'block'|'release'} mode
     */
    const commit = function (days, mode) {
        const changing = daysToChange(days, mode, isBlocked);
        if (changing.length === 0) {
            return;
        }

        mark(changing, mode === 'block');

        window.ScoutMagicApi.postJson(url, { mode: mode, days: changing }).then(function (res) {
            if (!res.ok || res.data?.success !== true) {
                mark(changing, mode !== 'block');
                window.ScoutMagicToast.show(
                    res.data?.error || 'Les dates n\'ont pas pu être enregistrées.',
                    { variant: 'error' }
                );

                return;
            }

            // Another tab or another manager may have got there first: the
            // count is what the server changed, not what was asked.
            const count = Object.keys(res.data.changed || {}).length;
            window.ScoutMagicToast.show(summaryFor(count, mode), { variant: count === 0 ? 'info' : 'success' });
        }).catch(function () {
            // Nothing reached the server: the days go back to what they were.
            mark(changing, mode !== 'block');
            window.ScoutMagicToast.show('Erreur réseau : les dates n\'ont pas été enregistrées.', { variant: 'error' });
        });
    };

    /** @param {PointerEvent} event */
    const startSelecting = function (event) {
        if (!gesture) {
            return;
        }
        gesture.selecting = true;
        root.classList.add('is-selecting');
        const over = actionableDay(document.elementFromPoint(event.clientX, event.clientY));
        if (over) {
            gesture.current = over;
        }
        paint();
    };

    /**
     * Before a selection: whether this move starts one, scrolls the page
     * instead, or is still too short to tell.
     *
     * @param {NonNullable<typeof gesture>} current
     * @param {PointerEvent} event
     */
    const decide = function (current, event) {
        if (current.touch) {
            // No waiting: the first few pixels say which it is.
            const intent = strokeIntent(event.clientX - current.x, event.clientY - current.y);
            if (intent === 'scroll') {
                // The page scrolls; the browser will cancel the pointer.
                end();
            } else if (intent === 'select') {
                startSelecting(event);
            }

            return;
        }
        // A mouse scrolls nothing: dragging onto another day is the gesture.
        const over = actionableDay(document.elementFromPoint(event.clientX, event.clientY));
        if (over && over !== current.start) {
            startSelecting(event);
        }
    };

    root.addEventListener('pointerdown', function (event) {
        if (event.button !== 0) {
            return;
        }
        // A flag left by an earlier drag never outlives the next press.
        swallowNextClick = false;
        const day = actionableDay(event.target);
        if (!day) {
            return;
        }

        gesture = {
            start: day,
            current: day,
            mode: modeFor(isBlocked(day)),
            pointerId: event.pointerId,
            touch: event.pointerType !== 'mouse',
            x: event.clientX,
            y: event.clientY,
            selecting: false,
        };
    });

    root.addEventListener('pointermove', function (event) {
        if (event.pointerId !== gesture?.pointerId) {
            return;
        }

        // A mouse released outside the page lost its pointerup: with no
        // button held any more, the gesture is over.
        if (!gesture.touch && (event.buttons & 1) === 0) {
            end();

            return;
        }

        if (!gesture.selecting) {
            decide(gesture, event);

            return;
        }

        const over = actionableDay(document.elementFromPoint(event.clientX, event.clientY));
        if (over && over !== gesture.current) {
            gesture.current = over;
            paint();
        }
    });

    // Once a selection has started the finger must not scroll the page,
    // whichever way it goes next (down to the next week, typically) — and
    // only a non-passive touchmove can say so where `touch-action` alone
    // is not honoured. Its defaultPrevented also tells pull-to-refresh.js
    // the stroke is taken.
    root.addEventListener('touchmove', function (event) {
        if (gesture?.selecting) {
            event.preventDefault();
        }
    }, { passive: false });

    // On the document, not the grid: a mouse drag released past the edge
    // of the calendar still ends its gesture, up to the last day it was
    // over. A finger needs none of this — touch is captured implicitly.
    const release = function (/** @type {PointerEvent} */ event) {
        if (event.pointerId !== gesture?.pointerId) {
            return;
        }
        const finished = gesture;
        end();
        if (finished.selecting) {
            // The click raised after a selection released on a day must not
            // toggle that day again: a mouse always raises one, and so may a
            // finger whose stroke stayed short. Where none comes — a long
            // stroke, a release off the grid — the flag dies at the next
            // press.
            swallowNextClick = root.contains(/** @type {Node|null} */ (event.target));
            commit(gestureDays(finished.start, finished.current, month, today), finished.mode);
        }
    };
    document.addEventListener('pointerup', release);

    document.addEventListener('pointercancel', function (event) {
        if (event.pointerId === gesture?.pointerId) {
            end();
        }
    });

    root.addEventListener('contextmenu', function (event) {
        // A finger resting on a day opens the system menu on a phone; on
        // this grid nothing should come up under it.
        if (actionableDay(event.target)) {
            event.preventDefault();
        }
    });

    // Enter or Space presses no pointer: clear a flag no click consumed.
    root.addEventListener('keydown', function () {
        swallowNextClick = false;
    });

    // A tap, a click, Enter or Space: one day.
    root.addEventListener('click', function (event) {
        if (swallowNextClick) {
            swallowNextClick = false;

            return;
        }
        const day = actionableDay(event.target);
        if (!day) {
            return;
        }
        commit([day], modeFor(isBlocked(day)));
    });
}

document.addEventListener('DOMContentLoaded', function () {
    const root = document.getElementById('rental-block-calendar');
    if (root) {
        wireBlockCalendar(root);
    }
});
